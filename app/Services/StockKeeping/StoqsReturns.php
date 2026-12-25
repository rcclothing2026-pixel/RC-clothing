<?php

namespace App\Services\StockKeeping;

use App\Models\IntegrationEvent;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\ReturnRequest;
use App\Models\StockkeeepingLog;

/**
 * StoqS 5.2.138: refunds and cancels through the returns API (POST /sales/returns) when StoqS
 * advertises `sale_returns` in its hello answer (StoqsSites::supports). StoqS puts the stock back
 * itself (warehouse rows, or the shop's on-hand through the reversal row), so on this path the
 * shop never also calls stock-adjust for the same items. The shop's own local stock is still
 * restocked by the callers, as before.
 *
 * sale_ref = the order number: exactly the external_ref StockKeepingReporter/HttpStockKeepingClient
 * report the sale with.
 *
 * Both go through the outbox (integration_events) the sales use: a cancel or return StoqS could not
 * be told about is sent again until it answers. return_id makes a repeat safe.
 */
class StoqsReturns
{
    /** A received return: kind items, one line per returned item (a kit = ONE line). */
    public static function receive(ReturnRequest $return): void
    {
        $lines = [];
        foreach ((array) $return->items as $it) {
            $qty = (int) ($it['quantity'] ?? 0);
            if ($qty <= 0) {
                continue;
            }
            $variant = ! empty($it['product_variant_id']) ? ProductVariant::with('product')->find($it['product_variant_id']) : null;
            array_push($lines, ...StoqsKits::returnLines($variant, $qty,
                ! empty($it['stockkeeping_variant_id']) ? (int) $it['stockkeeping_variant_id'] : null, ! empty($it['sku']) ? (string) $it['sku'] : null));
        }
        $order = $return->order;
        if ($lines === [] || ! $order) {
            return;
        }
        $payload = [
            'sale_ref' => (string) $order->number,
            'return_id' => 'RET-'.$return->id,
            'kind' => 'items',
            'lines' => $lines,
            'reason' => 'refund',
        ];
        // The return model has no refund amount field, so `refund_amount` is omitted.
        self::queue($payload, (int) $order->id);
    }

    /**
     * A cancelled order: kind full, no lines. A sale still waiting to be sent is taken out of the
     * queue; when StoqS was never even asked to record it, there is nothing to undo there.
     */
    public static function cancel(Order $order): void
    {
        if (! self::dropUnsentSale($order, true)) {
            return;
        }
        self::queue([
            'sale_ref' => (string) $order->number,
            'return_id' => 'CANCEL-'.$order->number,
            'kind' => 'full',
            'reason' => 'cancel',
        ], (int) $order->id);
    }

    /**
     * Take the order's unsent sale out of the queue. False when StoqS does not have the sale.
     * A sale that was tried and got no clear answer may have been recorded: with $maybe that
     * counts as «StoqS may have it» (undoing by reference is safe, StoqS answers 404 if not).
     */
    public static function dropUnsentSale(Order $order, bool $maybe = false): bool
    {
        $events = self::saleEvents((string) $order->number)->get();
        if ($order->stockkeeping_sale_id || $events->isEmpty() || $events->contains('status', 'sent')) {
            return true;
        }
        $tried = false;
        foreach ($events as $ev) {
            $tried = $tried || (int) $ev->attempts > 0 || $ev->last_error;
            if (in_array($ev->status, ['pending', 'failed', 'blocked', 'dead'], true)) {
                $ev->update(['status' => 'dismissed', 'processed_at' => now(), 'last_error' => 'سفارش پیش از ثبت در StoqS لغو شد']);
            }
        }

        return $maybe && $tried;
    }

    private static function saleEvents(string $number): \Illuminate\Database\Eloquent\Builder
    {
        return IntegrationEvent::where('type', IntegrationEvent::TYPE_SALE_CREATED)->where('payload->order_number', $number);
    }

    /** One outbox row per return_id, tried at once and then by the five-minute job. */
    private static function queue(array $payload, int $orderId): void
    {
        $event = IntegrationEvent::where('type', IntegrationEvent::TYPE_SALE_RETURNED)
            ->where('payload->return_id', $payload['return_id'])->first();
        if ($event && $event->status === 'sent') {
            return;
        }
        $event ??= IntegrationEvent::create([
            'type' => IntegrationEvent::TYPE_SALE_RETURNED,
            // order_number: the outbox screen links the row to its order by it.
            'payload' => $payload + ['order_number' => $payload['sale_ref'], 'order_id' => $orderId],
            'status' => 'pending',
            'available_at' => now(),
        ]);
        app(StockKeepingReporter::class)->deliver($event);
    }

    /**
     * Send one queued cancel or return. Throws when it must be tried again (no answer, 5xx, or the
     * order's own sale has not reached StoqS yet). 404/409/422 are answers, not failures to retry:
     * StoqsRefused, except a cancel StoqS has no sale for, which is what a cancel wants, and a closed month.
     */
    public static function deliver(IntegrationEvent $event): string
    {
        $all = (array) $event->payload;
        $orderId = (int) ($all['order_id'] ?? 0) ?: null;
        $payload = array_diff_key($all, ['order_number' => 1, 'order_id' => 1]);
        $ref = (string) ($payload['return_id'] ?? '');
        $type = StockkeeepingLog::TYPE_SALE_RETURN;

        if (($payload['kind'] ?? '') === 'items') {
            $sales = self::saleEvents((string) ($payload['sale_ref'] ?? ''))->pluck('status');
            if (! $sales->contains('sent') && $sales->intersect(['pending', 'failed', 'blocked', 'dead'])->isNotEmpty()) {
                throw new \RuntimeException('فروش این سفارش هنوز در StoqS ثبت نشده است؛ مرجوعی پس از آن ارسال می‌شود');
            }
        }

        try {
            $res = app(StockKeepingClient::class)->returnSale($payload);
        } catch (\Throwable $e) {
            StockkeeepingLog::record($type, 'out', $ref, $orderId, $payload, 'failed', null, $e->getMessage());
            throw $e;
        }
        if ($res === null) {
            StockkeeepingLog::record($type, 'out', $ref, $orderId, $payload, 'failed', null, 'StoqS پاسخی نداد');
            throw new \RuntimeException('StoqS پاسخی نداد');
        }
        if (($res['ok'] ?? false) === true) {
            StockkeeepingLog::record($type, 'out', $ref, $orderId, $payload + ['answer' => $res]);

            return $ref;
        }
        $err = (array) ($res['error'] ?? []);
        $code = (string) ($err['code'] ?? 'error');
        $message = trim($code.': '.(string) ($err['message'] ?? ''));
        StockkeeepingLog::record($type, 'out', $ref, $orderId, $payload + ['answer' => $res], 'failed', null, $message);
        if (($payload['kind'] ?? '') === 'full' && str_contains($code, 'not_found')) {
            return '';
        }
        if ($code === 'month_closed') {
            throw new StoqsApiError(409, $code, $message);   // not now: goes when the month is open
        }
        throw new StoqsRefused($message);
    }
}
