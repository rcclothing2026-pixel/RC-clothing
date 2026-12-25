<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DiscountRule;
use App\Models\IntegrationEvent;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\StockkeeepingLog;
use App\Services\Payment\OrderRefund;
use App\Services\Payment\PaymentGatewayFactory;
use App\Services\StockKeeping\OrderCancel;
use App\Services\StockKeeping\StockKeepingReporter;
use App\Services\Telegram\TelegramNotifier;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    public function index(Request $request): View
    {
        $orders = Order::with('items')
            ->when($request->string('status')->toString(), fn ($q, $s) => $q->where('status', $s))
            ->when($request->string('q')->toString(), fn ($query, $term) => $query->where(fn ($w) => $w
                ->where('number', 'like', "%{$term}%")
                ->orWhere('customer_name', 'like', "%{$term}%")
                ->orWhere('customer_phone', 'like', "%{$term}%")))
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return view('admin.orders.index', [
            'orders' => $orders,
            'statuses' => Order::STATUS_LABELS,
        ]);
    }

    /** Bulk status update for selected orders. */
    public function bulk(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:'.implode(',', array_keys(Order::STATUS_LABELS))],
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ]);

        // One by one: cancelling a paid order puts its stock back, here and at StoqS, exactly as on
        // the order's own page.
        $changed = $final = 0;
        foreach (Order::whereIn('id', $data['ids'])->get() as $order) {
            if (OrderCancel::move($order, $data['status'])) {
                $changed++;
            } elseif (OrderCancel::refusal($order, $data['status']) !== '') {
                $final++;
            }
        }
        $fa = fn (int $n) => \App\Support\Money::toPersianDigits((string) $n);

        return back()->with('success', $fa($changed).' سفارش به‌روزرسانی شد.'
            .($final ? ' '.$fa($final).' سفارش تغییر نکرد (لغوشده با موجودی برگشته، یا هم‌زمان تغییرکرده).' : ''));
    }

    public function show(Order $order): View
    {
        // The latest StoqS sale-report event for this order, so the panel can
        // show WHY it hasn't reported yet (queued vs failed + the error text)
        // instead of a blind "در صف ارسال".
        $stoqsEvent = IntegrationEvent::where('type', IntegrationEvent::TYPE_SALE_CREATED)
            ->where('payload->order_number', $order->number)
            ->latest('id')->first();

        return view('admin.orders.show', [
            'order' => $order->load('items', 'payment', 'user', 'shippingMethod'),
            'statuses' => Order::STATUS_LABELS,
            'stoqsEvent' => $stoqsEvent,
        ]);
    }

    /** Re-attempt the StoqS sale report for one order, surfacing the real error. */
    public function resendStoqs(Order $order, StockKeepingReporter $reporter): RedirectResponse
    {
        if ($order->status === Order::STATUS_CANCELED) {
            return back()->with('error', 'این سفارش لغو شده است و به StoqS ارسال نمی‌شود.');
        }
        if ($order->stockkeeping_sale_id) {
            return back()->with('success', 'این سفارش قبلاً در StoqS ثبت شده است (کد '.$order->stockkeeping_sale_id.').');
        }

        // Reuse the existing queued/failed sale event so we never create a
        // duplicate sale in StoqS; only build a fresh one if none exists.
        $event = IntegrationEvent::where('type', IntegrationEvent::TYPE_SALE_CREATED)
            ->where('status', '!=', 'sent')
            ->where('payload->order_number', $order->number)
            ->latest('id')->first();

        if ($event) {
            // Rebuild the payload from the order's CURRENT state so a just-added
            // barcode/StoqS mapping is picked up (the stored payload was frozen
            // at purchase time). Only the sale event is touched — income/customer
            // aren't re-enqueued, so nothing double-counts.
            $event->update([
                'payload' => $reporter->buildSalePayload($order),
                'status' => 'pending',
                'attempts' => 0,
                'available_at' => now(),
            ] + ($event->refusal ? ['refusal' => null] : []));   // someone wants it sent, however old it is
            $reporter->flushPending();
        } else {
            $reporter->reportPaidOrder($order->fresh(['items', 'payment', 'user'])); // enqueues + flushes
        }

        $order->refresh();
        if ($order->stockkeeping_sale_id) {
            return back()->with('success', 'سفارش با موفقیت به StoqS ارسال شد. کد فروش: '.$order->stockkeeping_sale_id);
        }

        $err = IntegrationEvent::where('type', IntegrationEvent::TYPE_SALE_CREATED)
            ->where('payload->order_number', $order->number)
            ->latest('id')->value('last_error');

        return back()->with('error', 'ارسال به StoqS ناموفق بود — '.($err ?: 'خطای نامشخص؛ گزارش خطاها را ببینید.'));
    }

    public function invoice(Order $order): View
    {
        return view('orders.invoice', ['order' => $order->load('items', 'payment')]);
    }

    public function updateStatus(Request $request, Order $order, TelegramNotifier $telegram): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', 'string', 'in:'.implode(',', array_keys(Order::STATUS_LABELS))],
        ]);

        $oldStatus = $order->status;
        // Cancelling a paid (and reported) order also puts its stock back, here and at StoqS.
        if (! OrderCancel::move($order, $data['status'])) {
            $why = OrderCancel::refusal($order, $data['status']);

            return $why === '' ? back()->with('success', 'وضعیت سفارش به‌روزرسانی شد.') : back()->with('error', $why);
        }

        if ($data['status'] === Order::STATUS_SHIPPED) {
            try {
                app(\App\Services\Sms\SmsService::class)->notifyOrderShipped($order);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        if ($telegram->enabled() && $data['status'] !== $oldStatus) {
            try {
                $telegram->notifyOrderStatusChanged($order, $oldStatus);
            } catch (\Throwable $e) {
                report($e);
            }
            try {
                $telegram->notifyCustomerStatus($order);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return back()->with('success', 'وضعیت سفارش به‌روزرسانی شد.');
    }

    private const REFUND_UNCLEAR = 'از درگاه پاسخ روشنی نرسید و معلوم نیست مبلغ برگشته است یا نه؛ سفارش تغییری نکرد. پنل درگاه را ببینید و نتیجه را در بخش «پرداخت» همین صفحه ثبت کنید.';

    public function refund(Request $request, Order $order, PaymentGatewayFactory $gateways, TelegramNotifier $telegram): RedirectResponse
    {
        // One refund at a time: a second click must not ask the gateway to pay the customer again.
        $lock = \Illuminate\Support\Facades\Cache::lock('order:refund:'.$order->id, 120);
        if (! $lock->get()) {
            return back()->with('error', 'بازپرداخت این سفارش در حال انجام است؛ چند لحظه بعد دوباره بررسی کنید.');
        }
        try {
            return $this->refundOnce($request, $order->refresh(), $gateways, $telegram);
        } finally {
            $lock->release();
        }
    }

    private function refundOnce(Request $request, Order $order, PaymentGatewayFactory $gateways, TelegramNotifier $telegram): RedirectResponse
    {
        if (! OrderRefund::possible($order)) {
            return back()->with('error', $order->payment?->status === Payment::STATUS_REFUNDED
                ? 'مبلغ این سفارش قبلاً بازگردانده شده است.' : 'فقط سفارش پرداخت‌شده قابل بازپرداخت است.');
        }
        $payment = $order->payment;
        // Only someone who has looked in the gateway's own panel can say whether to ask it
        // (not_returned) or just to record what was already given back (returned).
        $look = OrderRefund::mustLook($order);
        if ($look && ! in_array($request->input('checked'), ['returned', 'not_returned'], true)) {
            return back()->with('error', OrderRefund::unclear($payment) ? self::REFUND_UNCLEAR
                : 'برگشت مبلغ این سفارش لغوشده اینجا ثبت نشده است. پنل درگاه را ببینید و نتیجه را در بخش «پرداخت» همین صفحه ثبت کنید.');
        }

        // Already given back in the panel: nothing is asked, so the gateway need not be set up.
        // Also from a page opened before the order changed: «returned» never sends the money again.
        $returned = $request->input('checked') === 'returned';

        // How to ask for the money back; null = this gateway has no refund of its own.
        $ask = null;
        if (! $returned && $payment && $payment->gateway && ! in_array($payment->gateway, ['gift', 'loyalty', 'free'], true) && $payment->authority) {
            $method = PaymentMethod::where('key', $payment->gateway)->first();
            $gw = $method ? $gateways->make($method) : null;
            if ($gw instanceof \App\Services\Payment\SupportsRefund) {
                $ask = fn () => $gw->refund((string) $payment->authority, (int) $payment->amount);
            }
        }

        $gatewayMsg = 'بازپرداخت را در پنل درگاه به‌صورت دستی انجام دهید.';
        if ($returned) {
            $gatewayMsg = 'مبلغ پیش‌تر در درگاه برگشته بود.';
        } elseif ($ask) {
            $answer = OrderRefund::ask($payment, $ask);
            if ($answer === 'unclear') {
                return back()->with('error', self::REFUND_UNCLEAR);
            }
            // Refused: the customer has not been paid back, so nothing changes here.
            if ($answer === 'refused') {
                return back()->with('error', 'بازپرداخت در درگاه ناموفق بود؛ سفارش «پرداخت‌شده» باقی ماند. دوباره تلاش کنید، یا پس از بازپرداخت دستی در پنل درگاه، سفارش را «لغو شده» کنید و «مبلغ برگشته است» را ثبت کنید.');
            }
            $gatewayMsg = 'بازپرداخت در درگاه ثبت شد.';
        } elseif ($look) {
            return back()->with('error', 'این درگاه بازپرداخت خودکار ندارد. مبلغ را در پنل درگاه برگردانید و سپس «مبلغ برگشته است» را ثبت کنید.');
        }

        $cancelled = OrderCancel::refunded($order, $payment);
        if ($cancelled && $telegram->enabled()) {
            try {
                $telegram->notifyOrderCancelled($order);
            } catch (\Throwable $e) {
                report($e);
            }
            try {
                $telegram->notifyCustomerStatus($order);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return back()->with('success', ($cancelled ? 'سفارش بازپرداخت و لغو شد. ' : 'بازپرداخت این سفارش لغوشده ثبت شد. ').$gatewayMsg);
    }
}
