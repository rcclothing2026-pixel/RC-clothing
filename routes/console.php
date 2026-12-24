<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Scheduler heartbeat: stamps the time every run so the admin can confirm the
// scheduler is actually ticking — surfaced on the StoqS integration page.
Schedule::call(fn () => Cache::put('scheduler:last_run', now()->timestamp, now()->addDays(2)))
    ->everyMinute()
    ->name('scheduler-heartbeat');

// ELAPSED-TIME SCHEDULING (not clock-minute). Every reconciler below is
// registered ->everyMinute() but gated by $due(): it runs only when at least N
// minutes have passed since its last run. This is deliberate — the scheduler is
// driven both by any real cron AND by web traffic (App\Http\Middleware\
// RunDueSchedule), and traffic doesn't arrive on tidy :00/:10 boundaries. With a
// fixed everyTenMinutes() a task would run ONLY if a tick happened to land on the
// exact due minute; with $due() ANY tick after the interval elapses catches it up.
// So a single page load (or one cron hit) reconciles everything that's due.
//
// IMPORTANT: these run via Schedule::call(Artisan::call(...)) — IN-PROCESS, like
// the admin "manual sync" buttons — not Schedule::command (which needs proc_open,
// often disabled on shared hosts). $due marks BEFORE running so a failing task
// backs off for its interval instead of hammering every minute; the next window
// retries.
$due = function (string $key, int $minutes): bool {
    $k = 'sched:last:'.$key;
    if (now()->timestamp - (int) Cache::get($k, 0) < $minutes * 60) {
        return false;
    }
    Cache::put($k, now()->timestamp, now()->addDays(2));

    return true;
};

// Retry delivery of any stock-keeping events that didn't go through immediately.
Schedule::call(function () use ($due) {
    if ($due('flush', 5)) {
        Artisan::call('stockkeeping:flush');
    }
})->everyMinute()->name('sk-flush')->withoutOverlapping();

// Reconcile local stock from StoqS (authoritative, idempotent). Webhooks handle
// real-time; this guarantees the cache can't drift.
Schedule::call(function () use ($due) {
    if ($due('pull', 10)) {
        Artisan::call('stockkeeping:pull', ['--source' => 'auto']);
    }
})->everyMinute()->name('sk-pull')->withoutOverlapping();

// Import products flagged "Send to website" in StoqS (webhooks handle real-time).
// Full re-sync (not incremental) so a product's active status (enable/disable in
// StoqS) is reconciled even when only `active` changed — that toggle bumps no
// web_published_at cursor and fires no webhook, so an incremental import misses it.
// The lock is shared with the import a StoqS promotions switch queues (stoqs-promotions).
Schedule::call(function () use ($due) {
    if ($due('catalog', 60)) {
        $lock = \App\Services\StockKeeping\StoqsPromotions::catalogLock();
        if ($lock->get()) {
            try {
                Artisan::call('stockkeeping:catalog', ['--full' => true, '--source' => 'auto']);
            } finally {
                $lock->release();
            }
        }
    }
})->everyMinute()->name('sk-catalog')->withoutOverlapping();

// Tell StoqS where each product lives here (/sites/hello + /sites/links), re-try
// rows a missing API scope parked, and register coupons not yet in StoqS. Also runs
// after every full catalog import.
Artisan::command('stoqs:sites', fn () => $this->info(\App\Services\StockKeeping\StoqsSites::sync()))
    ->purpose('Introduce this shop to StoqS and send its product links');

// Read-only: size prices on this shop that differ from StoqS (list prices; a size
// with no own price follows its product). «set by»: StoqS = the import may still
// change it, shop = an admin set it and imports leave it. Changes nothing.
Artisan::command('stoqs:size-price-diff', function (\App\Services\StockKeeping\StockKeepingClient $client) {
    $rows = [];
    foreach ($client->catalog(null) as $sp) {
        $sBase = (int) round((float) ($sp['base_price'] ?? $sp['price'] ?? 0));
        foreach ((array) ($sp['variants'] ?? []) as $sv) {
            $v = \App\Models\ProductVariant::with('product')->where('sku', (string) ($sv['barcode'] ?? $sv['sku'] ?? ''))->first();
            if (! $v || ! $v->product) {
                continue;
            }
            $local = $v->price === null ? \App\Services\StockKeeping\StoqsContent::basePrice($v->product) : (int) $v->price;
            $stoqs = (int) round((float) ($sv['price'] ?? $sBase));
            if ($local !== $stoqs) {
                $rows[] = [$v->sku, $v->product->name, (string) $v->size, $v->price === null ? "$local (product)" : (string) $local,
                    ! empty($sv['price_override']) ? (string) $stoqs : "$stoqs (product)", (string) ($sv['sale_price'] ?? ''),
                    $v->price === null ? '-' : ($v->stoqs_size_price !== null && (int) $v->stoqs_size_price === (int) $v->price ? 'StoqS' : 'shop'),
                    $v->product->stoqs_sync_mode ?? 'auto'];
            }
        }
    }
    $rows ? $this->table(['sku', 'product', 'size', 'shop', 'StoqS', 'StoqS sale', 'set by', 'mode'], $rows) : $this->info('No differences.');
    $this->info(count($rows).' size price(s) differ.');
})->purpose('List local size prices that differ from StoqS (read-only)');
Schedule::call(function () use ($due) {
    if ($due('sites', 1440)) {
        Artisan::call('stoqs:sites');
    }
})->everyMinute()->name('stoqs-sites')->withoutOverlapping();

// Keep local collections in sync with StoqS.
Schedule::call(function () use ($due) {
    if ($due('collections', 1440)) {
        Artisan::call('stockkeeping:collections', ['--source' => 'auto']);
    }
})->everyMinute()->name('sk-collections')->withoutOverlapping();

// Once a day: paid orders, returns and stock that differ from StoqS, told to the managers. The usual
// pull goes first, so that a sale of the last few minutes is not reported as a difference.
Schedule::call(function () use ($due) {
    if ($due('compare', 1440)) {
        Artisan::call('stockkeeping:pull', ['--source' => 'auto']);
        Artisan::call('stoqs:compare');
    }
})->everyMinute()->name('stoqs-compare')->withoutOverlapping();

// Daily low-stock digest to Telegram admins.
Schedule::call(function () use ($due) {
    if ($due('lowstock', 1440)) {
        Artisan::call('alerts:low-stock');
    }
})->everyMinute()->name('sk-lowstock')->withoutOverlapping();

// Abandoned-cart recovery SMS (idle 1–48h carts).
Schedule::call(function () use ($due) {
    if ($due('cart-recover', 60)) {
        Artisan::call('cart:recover');
    }
})->everyMinute()->name('cart-recover')->withoutOverlapping();

// Abandoned-cart recovery email (complements the SMS above).
Schedule::call(function () use ($due) {
    if ($due('cart-recover-email', 60)) {
        Artisan::call('cart:recover-email');
    }
})->everyMinute()->name('cart-recover-email')->withoutOverlapping();

// Reconcile the Scout search index. Uses the model API (makeAllSearchable)
// instead of the `scout:import` Artisan command: Scout registers that command
// ONLY in console context, but the scheduler runs in-process from a web request
// (soft-cron), where it doesn't exist — calling it there throws
// CommandNotFoundException. The Searchable trait already reindexes on every save
// (catalog import, admin edits), so this is just a periodic safety reconcile;
// swallow errors so a search-driver hiccup can't spam the error log.
Schedule::call(function () use ($due) {
    if (! $due('scout-reindex', 60)) {
        return;
    }
    try {
        \App\Models\Product::makeAllSearchable();
        \App\Models\ProductVariant::makeAllSearchable();
    } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::warning('[scheduler] scout reindex failed', ['error' => $e->getMessage()]);
    }
})->everyMinute()->name('scout-reindex')->withoutOverlapping();

Schedule::call(fn () => Artisan::call('campaigns:sync'))
    ->dailyAt('03:30')->name('campaigns-sync')->withoutOverlapping();

// StoqS-managed promotions (campaign planner): pull /promotions (304 when unchanged), apply
// the window prices that hold now, report shop-set size prices, ack. Webhooks do it at once;
// this catches window starts/ends and lost hooks within a minute.
Schedule::call(function () use ($due) {
    if ($due('promotions', 1)) {
        Artisan::call('stoqs:promotions-sync');
    }
})->everyMinute()->name('stoqs-promotions')->withoutOverlapping();
