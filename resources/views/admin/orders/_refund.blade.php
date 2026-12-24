{{-- Give an order's money back. After a request with no clear answer only the gateway's own panel
     knows what happened, so staff say what they saw there (OrderRefund). --}}
@php($refundPayment = $order->payment)
@if (\App\Services\Payment\OrderRefund::possible($order))
    @if (\App\Services\Payment\OrderRefund::unclear($refundPayment))
        <div class="mt-3 rounded-lg bg-amber-50 p-3 text-xs text-amber-800">
            <p class="font-medium">درخواست بازپرداخت فرستاده شد ولی پاسخ روشنی از درگاه نرسید. این تراکنش را در پنل درگاه ببینید:</p>
            <div class="mt-2 flex flex-wrap gap-2">
                <form action="{{ route('admin.orders.refund', $order) }}" method="POST" onsubmit="return confirm('در پنل درگاه دیدید که مبلغ به مشتری برگشته است؟ درخواست تازه‌ای به درگاه فرستاده نمی‌شود.')">
                    @csrf
                    <input type="hidden" name="checked" value="returned">
                    <button class="rounded-lg border border-amber-300 px-3 py-1.5 font-medium hover:bg-amber-100">مبلغ برگشته است؛ ثبت شود</button>
                </form>
                <form action="{{ route('admin.orders.refund', $order) }}" method="POST" onsubmit="return confirm('در پنل درگاه دیدید که مبلغ برنگشته است؟ بازپرداخت دوباره از درگاه خواسته می‌شود.')">
                    @csrf
                    <input type="hidden" name="checked" value="not_returned">
                    <button class="rounded-lg border border-amber-300 px-3 py-1.5 font-medium hover:bg-amber-100">مبلغ برنگشته است؛ تلاش دوباره</button>
                </form>
            </div>
        </div>
    @elseif ($order->isPaid())
        <form action="{{ route('admin.orders.refund', $order) }}" method="POST" class="mt-3" onsubmit="return confirm('سفارش بازپرداخت و لغو شود؟ موجودی به انبار بازمی‌گردد.')">
            @csrf
            <button class="rounded-lg border border-red-200 px-3 py-1.5 text-xs font-medium text-red-600 hover:bg-red-50">↩ بازپرداخت و لغو</button>
        </form>
    @else
        <form action="{{ route('admin.orders.refund', $order) }}" method="POST" class="mt-3" onsubmit="return confirm('مبلغ این سفارش لغوشده به مشتری بازگردانده شود؟')">
            @csrf
            <button class="rounded-lg border border-red-200 px-3 py-1.5 text-xs font-medium text-red-600 hover:bg-red-50">بازپرداخت مبلغ</button>
        </form>
        <p class="mt-1 text-[11px] text-brand-400">این سفارش لغو شده ولی مبلغ آن هنوز بازگردانده نشده است.</p>
    @endif
@endif
