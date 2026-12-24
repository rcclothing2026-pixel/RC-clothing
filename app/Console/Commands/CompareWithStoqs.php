<?php

namespace App\Console\Commands;

use App\Models\IntegrationEvent;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Services\StockKeeping\StockKeepingClient;
use App\Services\Telegram\TelegramNotifier;
use Illuminate\Console\Command;

/**
 * Daily look at both sides: paid orders StoqS does not have, cancels and returns it has not
 * taken, and sizes whose count here is not StoqS's. The ten-minute pull asks only for what has
 * changed, so a size that drifted for another reason stayed wrong unseen. Changes nothing:
 * the managers are told, and «همگام‌سازی کامل» or the order page puts it right.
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
                $parts[] = $this->part('سایزهایی که موجودی سایت با StoqS فرق دارد', $sizes)
                    ."\nبرای درست شدن، در بخش اتصال StoqS «همگام‌سازی کامل» را بزنید.";
            }
        } catch (\Throwable $e) {
            report($e);
            $parts[] = '<b>موجودی مقایسه نشد:</b> StoqS پاسخ نداد.';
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
                $theirs[$sku] = max(0, (int) ($row['stock'] ?? 0));
            }
        }
        $out = [];
        foreach (array_chunk(array_map('strval', array_keys($theirs)), 500) as $skus) {
            $here = ProductVariant::with('product:id,name,stoqs_sync_mode')->whereIn('sku', $skus)
                ->where('updated_at', '<', now()->subMinutes(15))   // one that has just moved is still on its way
                ->orderBy('id')->get();
            foreach ($here as $v) {
                if ($v->product?->stoqs_sync_mode === 'ignore' || (int) $v->stock_qty === $theirs[$v->sku]) {
                    continue;
                }
                $out[] = trim($v->product?->name.' '.$v->size)." ({$v->sku}): سایت {$v->stock_qty}، StoqS {$theirs[$v->sku]}";
            }
        }

        return $out;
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
