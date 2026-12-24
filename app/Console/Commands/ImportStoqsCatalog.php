<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\StockkeeepingLog;
use App\Services\StockKeeping\CatalogImporter;
use App\Services\StockKeeping\StockKeepingClient;
use App\Services\StockKeeping\StoqsContent;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Import/refresh products flagged "Send to website" in StoqS.
 *
 *   php artisan stockkeeping:catalog          incremental (since last import)
 *   php artisan stockkeeping:catalog --full   re-import everything published
 */
class ImportStoqsCatalog extends Command
{
    protected $signature = 'stockkeeping:catalog {--full : Re-import all published products} {--source=auto : manual|auto}';

    protected $description = 'Create/update local products from StoqS published catalog';

    public function handle(StockKeepingClient $client, CatalogImporter $importer): int
    {
        if (! config('stockkeeping.enabled')) {
            $this->info('StoqS integration disabled — nothing to import.');
            return self::SUCCESS;
        }

        $since = $this->option('full') ? null : Cache::get('stockkeeping:catalog_since');
        $startedAt = Carbon::now();

        try {
            $products = $client->catalog($since);
        } catch (\Throwable $e) {
            $this->error('Catalog pull failed: '.$e->getMessage());
            StockkeeepingLog::record(
                StockkeeepingLog::TYPE_CATALOG_IMPORT, 'in', $this->option('full') ? 'full' : 'incremental',
                null, ['error' => $e->getMessage()], 'failed', null, $e->getMessage(),
                source: $this->option('source'),
            );
            return self::FAILURE;
        }

        // Only import products that currently have stock in StoqS (toggle in
        // admin → StoqS settings). Stock is read from the inventory endpoint and
        // matched by StoqS variant id, falling back to barcode/sku.
        $inStockOnly = (bool) config('stockkeeping.import_in_stock_only', true);
        $stockMap = ['vid' => [], 'bc' => []];
        if ($inStockOnly) {
            try {
                foreach ($client->inventory() as $r) {
                    $st = (int) ($r['stock'] ?? 0);
                    if (! empty($r['variant_id'])) {
                        $stockMap['vid'][(string) $r['variant_id']] = $st;
                    }
                    $bc = (string) ($r['barcode'] ?? $r['sku'] ?? '');
                    if ($bc !== '') {
                        $stockMap['bc'][$bc] = $st;
                    }
                }
            } catch (\Throwable $e) {
                $this->warn('  ⚠ نتوانستم موجودی را از StoqS بخوانم — این بار همهٔ محصولات وارد می‌شوند: '.$e->getMessage());
                $inStockOnly = false;
            }
        }

        $count = 0;
        $errors = 0;
        $skipped = 0;
        $failed = [];
        // barcode set actually seen per website product this run — used to prune
        // variants deleted in StoqS (only on a --full run, see below).
        $seenByProduct = [];
        // website product ids touched this run — used to deactivate products that
        // vanished from StoqS entirely (only on a --full run, see below).
        $importedIds = [];
        foreach ($products as $row) {
            // The in-stock filter only gates CREATING new products (avoid importing
            // never-stocked clutter). Products that already exist locally must still
            // be UPDATED so enable/disable (and price, etc.) keep syncing both ways
            // — critical because a disabled product is absent from the inventory
            // feed, so it always looks "no stock" here and would otherwise be skipped
            // and never get is_active=false on the site.
            if ($inStockOnly && ! $this->rowHasStock($row, $stockMap)) {
                $skId = (int) ($row['product_id'] ?? 0);
                if (! $skId || StoqsContent::holding($skId)->isEmpty()) {   // a merged colour is known too
                    $skipped++;
                    continue;
                }
            }
            try {
                $product = $importer->importProduct($row);
                $importedIds[$product->id] = true;
                foreach ($row['variants'] ?? [] as $v) {
                    $bc = (string) ($v['barcode'] ?? $v['sku'] ?? '');
                    if ($bc !== '') {
                        $seenByProduct[$product->id][$bc] = true;
                    }
                }
                $this->line("  ✓ {$product->name} (#{$product->stockkeeping_id}) — ".count($row['variants'] ?? [])." variants");
                $count++;
            } catch (\Throwable $e) {
                $name = $row['name'] ?? '?';
                $this->warn('  ✗ '.$name.': '.$e->getMessage());
                $errors++;
                $failed[] = ['name' => $name, 'error' => $e->getMessage()];
            }
        }

        if ($this->option('full') && $count > 0) {
            try {
                $this->line('  '.\App\Services\StockKeeping\StoqsSites::sync(false));
            } catch (\Throwable $e) {
                $this->warn('  ⚠ پیوند محصولات به StoqS فرستاده نشد: '.$e->getMessage());
            }
        }

        Cache::put('stockkeeping:catalog_since', $startedAt->copy()->subMinute()->toDateString(), now()->addYears(5));

        // Prune variants deleted in StoqS. Only on a --full run: a full run sees
        // EVERY published product (incl. every colour that merges into a website
        // product), so any imported product's variant whose barcode wasn't seen
        // no longer exists in StoqS and is removed. Incremental runs carry only a
        // subset, so pruning there would wrongly delete untouched variants.
        // Deleting an instance (not a mass query) fires model events so Scout drops
        // it too; order_items.product_variant_id is nullOnDelete, so order history
        // is preserved.
        $pruned = 0;
        if ($this->option('full')) {
            foreach ($seenByProduct as $pid => $seen) {
                $stale = \App\Models\ProductVariant::where('product_id', $pid)
                    ->whereNotNull('sku')->where('sku', '!=', '')
                    ->whereNotIn('sku', array_keys($seen))
                    ->get();
                foreach ($stale as $variant) {
                    $this->line("  ✗ حذف تنوع حذف‌شده در StoqS: {$variant->sku} ({$variant->size} {$variant->color})");
                    $variant->delete();
                    $pruned++;
                }
            }
        }

        // Deactivate products that vanished from StoqS entirely (deleted, or
        // "Send to website" unchecked). Deactivate — never delete — so it's
        // reversible and reappears if StoqS sends it again. Guarded hard: only on
        // a --full run AND only when the feed came back non-empty with at least
        // one successful import, so a truncated/failed feed can never mass-hide
        // the catalogue. A product absent from a healthy full feed is not for sale
        // in StoqS, so it must not be buyable on the site.
        $deactivated = 0;
        if ($this->option('full') && count($products) > 0 && $count > 0) {
            $missing = Product::whereNotNull('stockkeeping_id')
                ->where('is_active', true)
                ->whereNotIn('id', array_keys($importedIds))
                ->get();
            foreach ($missing as $p) {
                // Each StoqS product in it, so its sizes do not come back with another colour.
                foreach (\App\Services\StockKeeping\StoqsContent::pids($p) as $gone) {
                    \App\Services\StockKeeping\StoqsContent::withdraw($p, $gone);
                }
                $p->is_active = false;
                $p->save();
                $this->line("  ✗ غیرفعال شد (در StoqS نیست): {$p->name} (#{$p->stockkeeping_id})");
                $deactivated++;
            }
        }

        $duration = $startedAt->diffInMilliseconds(now());
        $summary = "{$count} محصول وارد/به‌روز شد"
            .($skipped ? "، {$skipped} بدون موجودی رد شد" : '')
            .($pruned ? "، {$pruned} تنوع حذف‌شده پاک شد" : '')
            .($deactivated ? "، {$deactivated} محصول حذف‌شده غیرفعال شد" : '')
            .($errors ? "، {$errors} خطا" : '');
        $this->info($summary);

        StockkeeepingLog::record(
            StockkeeepingLog::TYPE_CATALOG_IMPORT, 'in', $this->option('full') ? 'full' : 'incremental',
            null, ['imported' => $count, 'skipped_no_stock' => $skipped, 'pruned_variants' => $pruned, 'deactivated_products' => $deactivated, 'errors' => $errors, 'total' => count($products), 'failed' => $failed],
            'ok', null, null,
            source: $this->option('source'), summary: $summary, durationMs: $duration,
        );

        return self::SUCCESS;
    }

    /**
     * True if any variant of this StoqS product currently has stock > 0.
     * Reads stock from the product/variant payload when present, else from the
     * inventory map (by StoqS variant id, then barcode/sku).
     *
     * @param  array<string, mixed>  $row
     * @param  array{vid: array<string,int>, bc: array<string,int>}  $map
     */
    private function rowHasStock(array $row, array $map): bool
    {
        if (isset($row['stock']) && (int) $row['stock'] > 0) {
            return true;
        }

        foreach ($row['variants'] ?? [] as $v) {
            $st = null;
            if (isset($v['stock'])) {
                $st = (int) $v['stock'];
            }
            if ($st === null && ! empty($v['variant_id'])) {
                $st = $map['vid'][(string) $v['variant_id']] ?? null;
            }
            if ($st === null) {
                $bc = (string) ($v['barcode'] ?? $v['sku'] ?? '');
                if ($bc !== '') {
                    $st = $map['bc'][$bc] ?? null;
                }
            }
            if ((int) $st > 0) {
                return true;
            }
        }

        return false;
    }
}
