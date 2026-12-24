<?php

namespace App\Services\StockKeeping;

use App\Models\Order;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\ReturnRequest;
use App\Models\StockkeeepingLog;
use Illuminate\Support\Facades\DB;

/**
 * The one way an order changes status, is refunded or takes a return back: the admin's order page,
 * the list's bulk change, a refund, the returns page and the Telegram buttons all come through
 * here. Each holds the order's row while it changes the status and this shop's own stock, so a
 * piece goes back once whatever happens at the same moment. StoqS is told after that.
 */
class OrderCancel
{
    /**
     * Move an order to a status, once. True only for the request that made the change: a second
     * click, or a second admin at the same moment, gets false and must do nothing more.
     */
    public static function move(Order $order, string $status, array $also = []): bool
    {
        $seen = (string) $order->status;
        $lines = null;
        $won = DB::transaction(function () use ($order, $status, $also, $seen, &$lines) {
            $lines = null;   // a repeat after a deadlock starts over
            $now = Order::whereKey($order->getKey())->lockForUpdate()->first();
            if (! $now || $now->status !== $seen || $seen === $status || self::isFinal($now) || self::unpays($now, $status)) {
                return false;
            }
            if ($status === Order::STATUS_CANCELED && $now->isPaid()) {
                $lines = self::putOrderBack($now);
            }
            self::write($now, ['status' => $status] + $also);

            return true;
        }, 3);
        $order->refresh();
        if ($lines !== null) {
            self::tellCancelled($order, $lines);
        }

        return $won;
    }

    /** A paid order that was cancelled: its stock is back and StoqS has undone the sale. */
    public static function isFinal(Order $order): bool
    {
        return $order->status === Order::STATUS_CANCELED && $order->paid_at !== null;
    }

    /** «Waiting for payment» or «failed» on an order whose money came in: its stock and sale would be forgotten. */
    private static function unpays(Order $order, string $status): bool
    {
        return $order->isPaid() && $order->paid_at !== null && in_array($status, [Order::STATUS_PENDING, Order::STATUS_FAILED], true);
    }

    /** Why move() changed nothing, for the person who asked ('' = the order already had that status). */
    public static function refusal(Order $order, string $status): string
    {
        if ($order->status === $status) {
            return '';
        }

        if (self::unpays($order, $status)) {
            return 'پول این سفارش دریافت شده است؛ به «در انتظار پرداخت» یا «ناموفق» برنمی‌گردد. اگر انجام نمی‌شود، آن را بازپرداخت یا لغو کنید.';
        }

        return self::isFinal($order)
            ? 'این سفارش پرداخت‌شده لغو شده و کالای آن به موجودی برگشته است؛ وضعیت آن دیگر تغییر نمی‌کند. برای ارسال دوباره، سفارش تازه ثبت کنید.'
            : 'وضعیت این سفارش همین حالا در جای دیگری تغییر کرد؛ آن را دوباره ببینید.';
    }

    /**
     * The money is back with the customer: the payment is refunded, and the order is cancelled
     * whatever it became while the gateway was answering. True when this call cancelled it.
     */
    public static function refunded(Order $order, ?Payment $payment, array $meta = [], array $also = []): bool
    {
        $lines = null;
        DB::transaction(function () use ($order, $payment, $meta, $also, &$lines) {
            $lines = null;
            $now = Order::whereKey($order->getKey())->lockForUpdate()->first();
            if ($payment) {
                $payment->refresh();
                $payment->update([
                    'status' => Payment::STATUS_REFUNDED,
                    'meta' => array_merge(array_diff_key((array) $payment->meta, ['refund_unclear_at' => 1]), $meta, ['refunded_at' => now()->toDateTimeString()]),
                ]);
            }
            if ($now->status !== Order::STATUS_CANCELED) {
                $lines = self::putOrderBack($now);
                $also['status'] = Order::STATUS_CANCELED;
            }
            if ($also) {
                self::write($now, $also);
            }
        }, 3);
        $order->refresh();
        if ($lines !== null) {
            self::tellCancelled($order, $lines);
        }

        return $lines !== null;
    }

    /** Mark a return received, once, and put its goods back. False when it already was. */
    public static function receive(ReturnRequest $return, array $also = []): bool
    {
        $lines = null;
        $won = DB::transaction(function () use ($return, $also, &$lines) {
            $lines = null;
            $order = $return->order_id ? Order::whereKey($return->order_id)->lockForUpdate()->first() : null;
            $won = ReturnRequest::whereKey($return->getKey())->where('status', '!=', ReturnRequest::STATUS_RECEIVED)
                ->update(['status' => ReturnRequest::STATUS_RECEIVED, 'updated_at' => now()] + $also) === 1;
            // Cancelling the order has already put every piece of it back.
            if ($won && $order?->status !== Order::STATUS_CANCELED) {
                $pieces = [];
                foreach ((array) $return->items as $it) {
                    $variant = ! empty($it['product_variant_id']) ? ProductVariant::with('product')->find($it['product_variant_id']) : null;
                    $pieces[] = [$variant, (int) ($it['quantity'] ?? 0), $it['stockkeeping_variant_id'] ?? null, $it['sku'] ?? null];
                }
                // As in putOrderBack(): an order only marked «paid» by hand took nothing from this shop's count.
                $lines = self::putBack($pieces, $order?->number, ! $order || $order->paid_at !== null);
            }

            return $won;
        }, 3);
        $return->refresh();
        if ($lines !== null) {
            self::tellReceived($return, $lines);
        }

        return $won;
    }

    /** What the order still has out: all of it, less what received returns already put back. */
    private static function putOrderBack(Order $order): array
    {
        $order->loadMissing('items.variant.product');
        $key = fn ($variantId, $sku) => $variantId ? 'v'.$variantId : 's'.$sku;
        $returned = [];
        foreach (ReturnRequest::where('order_id', $order->id)->where('status', ReturnRequest::STATUS_RECEIVED)->get() as $return) {
            foreach ((array) $return->items as $it) {
                $k = $key($it['product_variant_id'] ?? null, $it['sku'] ?? '');
                $returned[$k] = ($returned[$k] ?? 0) + (int) ($it['quantity'] ?? 0);
            }
        }
        $pieces = [];
        foreach ($order->items as $item) {
            $k = $key($item->product_variant_id, $item->sku);
            $already = min((int) $item->quantity, $returned[$k] ?? 0);
            $returned[$k] = ($returned[$k] ?? 0) - $already;
            $pieces[] = [$item->variant, (int) $item->quantity - $already, $item->stockkeeping_variant_id, $item->sku];
        }

        // An order staff only marked «paid» never took anything from this shop's count.
        return self::putBack($pieces, (string) $order->number, $order->paid_at !== null);
    }

    /**
     * Pieces back into this shop's own count. Returns the same movement as stock lines for StoqS.
     * A kit puts its components back (a kit StoqS knows: its placeholder variant, StoqS expands it).
     *
     * @param  array<array{0: ?ProductVariant, 1: int, 2: mixed, 3: mixed}>  $pieces  size, quantity, StoqS id, barcode
     */
    private static function putBack(array $pieces, ?string $saleRef, bool $here = true): array
    {
        $local = $lines = [];
        foreach ($pieces as [$variant, $qty, $skVariantId, $sku]) {
            if ($qty <= 0) {
                continue;
            }
            $plan = StoqsKits::restock($variant, $qty, $skVariantId ? (int) $skVariantId : null, $sku ? (string) $sku : null, $saleRef);
            array_push($lines, ...$plan['stoqs']);
            foreach ($plan['local'] as $id => $n) {
                $local[$id] = ($local[$id] ?? 0) + $n;
            }
        }
        ksort($local);   // the same order as takeStock()
        foreach ($here ? $local : [] as $id => $n) {
            ProductVariant::where('id', $id)->increment('stock_qty', $n);
        }

        return $lines;
    }

    /**
     * Take an order's sold pieces off this shop's own count, never below zero. In the order of the
     * sizes' ids, as every put-back does, so two orders with the same sizes never wait on each other.
     */
    public static function takeStock(Order $order): void
    {
        $order->loadMissing(['items.variant.product.bundleItems.variant']);
        $take = [];
        foreach ($order->items as $item) {
            // A bundle's item points at a placeholder with no stock of its own: its real sizes are taken.
            foreach (StoqsKits::restock($item->variant, (int) $item->quantity, null, null)['local'] as $id => $n) {
                $take[$id] = ($take[$id] ?? 0) + $n;
            }
        }
        ksort($take);
        foreach ($take as $id => $n) {
            $variant = ProductVariant::whereKey($id)->lockForUpdate()->first();
            $variant?->decrement('stock_qty', min($n, max(0, (int) $variant->stock_qty)));
        }
    }

    private static function write(Order $order, array $values): void
    {
        Order::whereKey($order->getKey())->update($values + ['updated_at' => now()]);
    }

    /** StoqS undoes the sale. Never breaks the cancel, which is already done here. */
    private static function tellCancelled(Order $order, array $lines): void
    {
        try {
            if (StoqsSites::supports('sale_returns')) {
                StoqsReturns::cancel($order);   // 5.2.138: StoqS restocks itself

                return;
            }
            // An older StoqS: a plain stock change, and only for a sale StoqS has.
            if (StoqsReturns::dropUnsentSale($order) && $lines !== []) {
                self::adjust($lines, 'website_cancel', 'CXL-'.$order->number, StockkeeepingLog::TYPE_CANCEL_RESTOCK, (int) $order->id);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private static function tellReceived(ReturnRequest $return, array $lines): void
    {
        try {
            if (StoqsSites::supports('sale_returns')) {
                StoqsReturns::receive($return);   // 5.2.138: StoqS restocks itself
            } elseif ($lines !== []) {
                self::adjust($lines, 'website_return', 'RET-'.$return->id, StockkeeepingLog::TYPE_RETURN_RESTOCK, $return->order_id ? (int) $return->order_id : null);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private static function adjust(array $lines, string $reason, string $ref, string $type, ?int $orderId): void
    {
        try {
            app(StockKeepingClient::class)->adjustStock($lines, $reason, $ref);
            StockkeeepingLog::record($type, 'out', $ref, $orderId, $lines);
        } catch (\Throwable $e) {
            report($e);
            StockkeeepingLog::record($type, 'out', $ref, $orderId, $lines, 'failed', null, $e->getMessage());
        }
    }
}
