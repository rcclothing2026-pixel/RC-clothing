<?php

namespace App\Console\Commands;

use App\Models\IntegrationEvent;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Services\StockKeeping\StockKeepingClient;
use App\Services\Telegram\TelegramNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Daily look at both sides: paid orders StoqS does not have, cancels and returns it has not
 * taken, and sizes whose count here is not StoqS's. The ten-minute pull asks only for what has
 * changed, so a size that drifted for another reason stayed wrong unseen. Changes nothing:
 * the managers are told, and the order page or «همگام‌سازی موجودی» puts it right.
 */
class CompareWithStoqs extends Command
{
    private const DAYS = 14;

    /** Lines of one kind in the message; the rest is a number. */
    private const LINES = 15;

    protected $signature = 'stoqs:compare';

    protected $description = 'Compare orders and stock with StoqS and tell the managers what differs (changes nothing)';

    public function handle(StockKeepingClient $client, TelegramNotifier $telegram): int
    {
        if (! config('stockkeeping.enabled')) {
            $this->info('StoqS integration disabled, nothing to compare.');

            return self::SUCCESS;
        }

        $parts = [];
        if ($orders = $this->ordersNotInStoqs()) {
            $parts[] = $this->part('سفارش‌های پرداخت‌شده‌ای که در StoqS ثبت نشده‌اند', $orders);
        }
        if ($returns = $this->returnsNotInStoqs()) {
            $parts[] = $this->part('لغو یا مرجوعی‌هایی که به StoqS نرسیده‌اند', $returns);
        }
        try {
            if ($sizes = $this->stockDifferences($client)) {
                // An order StoqS does not have is a difference too: a pull now would put its goods back on sale.
                $parts[] = $this->part('سایزهایی که موجودی سایت با StoqS فرق دارد', $sizes)
                    .($orders || $returns
                        ? "\nاول سفارش‌ها و لغوهای بالا را به StoqS برسانید، بعد «همگام‌سازی موجودی» را بزنید. اگر زودتر بزنید، کالای فروخته‌شده دوباره برای فروش باز می‌شود."
                        : "\nبرای درست شدن، در بخش اتصال StoqS «همگام‌سازی موجودی» را بزنید.");
            }
        } catch (\Throwable $e) {
            report($e);
            $parts[] = '<b>موجودی مقایسه نشد:</b> از StoqS پاسخ درستی نرسید.';
        }

        if (! $parts) {
            $this->info('No differences.');

            return self::SUCCESS;
        }
        $text = "<b>مقایسهٔ روزانه با StoqS</b>\n\n".implode("\n\n", $parts);
        $this->line(strip_tags($text));
        $telegram->notifyAdmins($text);

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function ordersNotInStoqs(): array
    {
        $orders = Order::query()
            ->whereIn('status', [Order::STATUS_PAID, Order::STATUS_PROCESSING, Order::STATUS_SHIPPED, Order::STATUS_DELIVERED])
            ->whereBetween('paid_at', [now()->subDays(self::DAYS), now()->subHour()])
            ->whereNull('stockkeeping_sale_id')
            ->orderBy('id')->get(['id', 'number']);

        return $orders->reject(fn (Order $o) => IntegrationEvent::where('type', IntegrationEvent::TYPE_SALE_CREATED)
            ->where('payload->order_number', $o->number)->whereIn('status', ['sent', 'dismissed'])->exists())
            ->map(fn (Order $o) => (string) $o->number)->values()->all();
    }

    /** @return list<string> */
    private function returnsNotInStoqs(): array
    {
        return IntegrationEvent::where('type', IntegrationEvent::TYPE_SALE_RETURNED)
            ->whereNotIn('status', ['sent', 'dismissed'])
            ->whereBetween('created_at', [now()->subDays(self::DAYS), now()->subHour()])
            ->orderBy('id')->get()
            ->map(fn (IntegrationEvent $e) => (string) ($e->payload['order_number'] ?? '#'.$e->id))->unique()->values()->all();
    }

    /** @return list<string> */
    private function stockDifferences(StockKeepingClient $client): array
    {
        $theirs = [];
        foreach ($client->inventory(null) as $row) {
            $sku = (string) ($row['barcode'] ?? $row['sku'] ?? '');
            if ($sku !== '') {
                $theirs[self::key($sku)] = max(0, (int) ($row['stock'] ?? 0));
            }
        }
        if (! $theirs) {
            throw new \RuntimeException('StoqS returned no stock at all.');
        }
        $out = [];
        ProductVariant::with('product:id,name,stoqs_sync_mode')->whereNotNull('sku')
            ->where('updated_at', '<', now()->subMinutes(15))   // one that has just moved is still on its way
            ->chunkById(500, function ($here) use ($theirs, &$out) {
                foreach ($here as $v) {
                    $there = $theirs[self::key((string) $v->sku)] ?? null;
                    // Not in StoqS's list: only a size that came from there and is on sale here matters.
                    $gone = $there === null && $v->stockkeeping_variant_id && $v->is_active && (int) $v->stock_qty > 0;
                    if ($v->product?->stoqs_sync_mode === 'ignore' || ($there === null ? ! $gone : (int) $v->stock_qty === $there)) {
                        continue;
                    }
                    $out[] = Str::limit(trim($v->product?->name.' '.$v->size), 60)." ({$v->sku}): سایت {$v->stock_qty}، StoqS ".($there ?? 'ندارد');
                }
            });

        return $out;
    }

    /** MySQL finds a barcode whatever its letter case or trailing blanks; an array key does not. */
    private static function key(string $sku): string
    {
        return mb_strtolower(trim($sku));
    }

    /** @param list<string> $lines */
    private function part(string $title, array $lines): string
    {
        $more = count($lines) - self::LINES;

        return '<b>'.e($title).'</b> ('.count($lines).")\n"
            .implode("\n", array_map(fn ($l) => '• '.e($l), array_slice($lines, 0, self::LINES)))
            .($more > 0 ? "\nو {$more} مورد دیگر" : '');
    }
}
