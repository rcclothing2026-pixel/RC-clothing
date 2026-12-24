<?php

namespace App\Services\Payment;

use App\Models\Order;
use App\Models\Payment;
use Throwable;

/**
 * Asking a gateway to give an order's money back, never twice by accident. The question is written
 * on the payment before it is sent: while its answer is missing nobody asks again until someone
 * has looked in the gateway's own panel.
 */
class OrderRefund
{
    /** Is there money here to give back? A cancelled order whose payment was never returned counts. */
    public static function possible(Order $order): bool
    {
        $status = $order->payment?->status;

        return $status !== Payment::STATUS_REFUNDED
            && ($order->isPaid() || ($order->status === Order::STATUS_CANCELED && $status === Payment::STATUS_PAID));
    }

    /** A refund was asked for and no clear answer came. */
    public static function unclear(?Payment $payment): bool
    {
        return $payment !== null && $payment->status !== Payment::STATUS_REFUNDED && ! empty($payment->meta['refund_unclear_at']);
    }

    /**
     * Someone has to look in the gateway's panel before it is asked: an answer is missing, or the
     * order was cancelled with its payment still «paid», which is also how an order looks whose
     * money staff gave back in the panel by hand.
     */
    public static function mustLook(Order $order): bool
    {
        return self::unclear($order->payment) || $order->status === Order::STATUS_CANCELED;
    }

    /**
     * @param  callable(): bool  $ask  true = the gateway gave the money back, false = it refused
     * @return string 'ok' | 'refused' | 'unclear'
     */
    public static function ask(Payment $payment, callable $ask): string
    {
        self::mark($payment, true);
        try {
            $ok = $ask();
        } catch (Throwable $e) {
            report($e);
            if (! GatewayAnswer::refused($e)) {
                return 'unclear';
            }
            $ok = false;
        }
        if (! $ok) {
            self::mark($payment, false);
        }

        return $ok ? 'ok' : 'refused';
    }

    private static function mark(Payment $payment, bool $asked): void
    {
        $meta = array_diff_key((array) $payment->meta, ['refund_unclear_at' => 1]);
        $payment->update(['meta' => $asked ? $meta + ['refund_unclear_at' => now()->toDateTimeString()] : $meta]);
    }
}
