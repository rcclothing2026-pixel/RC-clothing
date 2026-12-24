<?php

namespace App\Services\StockKeeping;

use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\ReturnRequest;
use App\Models\StockkeeepingLog;

/**
 * The one way a paid order is undone: the admin's order page, the list's bulk change, a refund
 * and the Telegram buttons all come through here, so each of them puts the stock back once,
 * here and at StoqS.
 */
class OrderCancel
{
    /**
     * Move an order to a status, once. True only for the request that made the change: a second
     * click, or a second admin at the same moment, gets false and must do nothing more.
     */
    public static function claim(Order $order, string $status, array $also = []): bool
    {
        $old = (string) $order->status;
        if ($old === $status) {
            return false;
        }
        $won = Order::whereKey($order->getKey())->where('status', $old)
            ->update(['status' => $status, 'updated_at' => now()] + $also) === 1;
        $order->refresh();

        return $won;
    }

    /** The same for a return request: true only for the request that marked it received. */
    public static function claimReceived(ReturnRequest $return, array $also = []): bool
    {
        $won = ReturnRequest::whereKey($return->getKey())->where('status', '!=', ReturnRequest::STATUS_RECEIVED)
            ->update(['status' => ReturnRequest::STATUS_RECEIVED, 'updated_at' => now()] + $also) === 1;
        $return->refresh();

        return $won;
    }

    /** Put a cancelled paid order's items back: this shop's own count, then StoqS. */
    public static function restock(Order $order): void
    {
        $order->loadMissing('items.variant.product');
        $skItems = [];
        foreach ($order->items as $item) {
            $qty = (int) $item->quantity;
            if ($qty <= 0) {
                continue;
            }
            // A kit puts its components back (a kit StoqS knows: its placeholder variant, StoqS expands it).
            $plan = StoqsKits::restock($item->variant, $qty,
                $item->stockkeeping_variant_id ? (int) $item->stockkeeping_variant_id : null, $item->sku ? (string) $item->sku : null, (string) $order->number);
            foreach ($plan['local'] as $id => $n) {
                ProductVariant::where('id', $id)->increment('stock_qty', $n);
            }
            array_push($skItems, ...$plan['stoqs']);
        }

        if (StoqsSites::supports('sale_returns')) {
            StoqsReturns::cancel($order);   // 5.2.138: StoqS restocks itself

            return;
        }
        // An older StoqS: a plain stock change, and only for a sale StoqS has.
        if (! StoqsReturns::dropUnsentSale($order) || $skItems === []) {
            return;
        }
        $ref = 'CXL-'.$order->number;
        try {
            app(StockKeepingClient::class)->adjustStock($skItems, 'website_cancel', $ref);
            StockkeeepingLog::record(StockkeeepingLog::TYPE_CANCEL_RESTOCK, 'out', $ref, $order->id, $skItems);
        } catch (\Throwable $e) {
            report($e);
            StockkeeepingLog::record(StockkeeepingLog::TYPE_CANCEL_RESTOCK, 'out', $ref, $order->id, $skItems,
                'failed', null, $e->getMessage());
        }
    }
}
