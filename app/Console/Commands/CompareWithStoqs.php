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
    private const LINES = 10;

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
            [$sizes, $gone] = $this->stockDifferences($client);
            if ($sizes) {
                // An order StoqS does not have is a difference too: a pull before it puts its goods back on sale.
                $parts[] = $this->part('سایزهایی که موجودی سایت با StoqS فرق دارد', $sizes)
                    ."\nاول ببینید همهٔ سفارش‌های پرداخت‌شده به StoqS رسیده باشند، بعد در بخش اتصال StoqS «همگام‌سازی موجودی» را بزنید. اگر زودتر بزنید، کالای فروخته‌شده دوباره برای فروش باز می‌شود.";
            }
            if ($gone) {
                $parts[] = $this->part('سایزهایی که سایت می‌فروشد ولی در StoqS نیستند', $gone)
                    ."\nمحصول را در StoqS ببینید؛ شاید سایز آن خاموش یا حذف شده باشد.";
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

    /** @return array{0: list<string>, 1: list<string>} counts that differ, and sizes on sale here that StoqS does not list */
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
        $out = $gone = [];
        ProductVariant::with('product:id,name,stoqs_sync_mode,is_active,is_bundle')->whereNotNull('sku')
            ->where('updated_at', '<', now()->subMinutes(15))   // one that has just moved is still on its way
            ->chunkById(500, function ($here) use ($theirs, &$out, &$gone) {
                foreach ($here as $v) {
                    $p = $v->product;
                    if (! $p || $p->stoqs_sync_mode === 'ignore') {
                        continue;
                    }
                    $there = $theirs[self::key((string) $v->sku)] ?? null;
                    $line = Str::limit(trim($p->name.' '.$v->size), 60)." ({$v->sku}): سایت {$v->stock_qty}";
                    if ($there !== null) {
                        if ((int) $v->stock_qty !== $there) {
                            $out[] = $line."، StoqS {$there}";
                        }
                    } elseif ($v->stockkeeping_variant_id && $v->is_active && $p->is_active && ! $p->is_bundle && (int) $v->stock_qty > 0) {
                        $gone[] = $line;   // archived products and kits are never in StoqS's list; those are fine
                    }
                }
            });

        return [$out, $gone];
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
