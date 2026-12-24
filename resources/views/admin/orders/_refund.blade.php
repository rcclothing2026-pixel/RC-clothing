{{-- Give an order's money back. After a request with no clear answer, and on a cancelled order,
     only the gateway's own panel knows, so staff say what they saw there (OrderRefund). --}}
@php($refundPayment = $order->payment)
@if (\App\Services\Payment\OrderRefund::possible($order))
    @if (\App\Services\Payment\OrderRefund::mustLook($order))
        <div class="mt-3 rounded-lg bg-amber-50 p-3 text-xs text-amber-800">
            <p class="font-medium">{{ \App\Services\Payment\OrderRefund::unclear($refundPayment)
                ? 'درخواست بازپرداخت فرستاده شد ولی پاسخ روشنی از درگاه نرسید. این تراکنش را در پنل درگاه ببینید:'
                : 'این سفارش لغو شده است ولی برگشت مبلغ آن اینجا ثبت نشده است. این تراکنش را در پنل درگاه ببینید:' }}</p>
            <div class="mt-2 flex flex-wrap gap-2">
                <form action="{{ route('admin.orders.refund', $order) }}" method="POST" onsubmit="return confirm('در پنل درگاه دیدید که مبلغ به مشتری برگشته است؟ درخواست تازه‌ای به درگاه فرستاده نمی‌شود.')">
                    @csrf
                    <input type="hidden" name="checked" value="returned">
                    <button class="rounded-lg border border-amber-300 px-3 py-1.5 font-medium hover:bg-amber-100">مبلغ برگشته است؛ ثبت شود</button>
                </form>
                <form action="{{ route('admin.orders.refund', $order) }}" method="POST" onsubmit="return confirm('در پنل درگاه دیدید که مبلغ برنگشته است؟ بازپرداخت از درگاه خواسته می‌شود.')">
                    @csrf
                    <input type="hidden" name="checked" value="not_returned">
                    <button class="rounded-lg border border-amber-300 px-3 py-1.5 font-medium hover:bg-amber-100">مبلغ برنگشته است؛ بازپرداخت شود</button>
                </form>
            </div>
        </div>
    @else
        <form action="{{ route('admin.orders.refund', $order) }}" method="POST" class="mt-3" onsubmit="return confirm('سفارش بازپرداخت و لغو شود؟ موجودی به انبار بازمی‌گردد.')">
            @csrf
            <button class="rounded-lg border border-red-200 px-3 py-1.5 text-xs font-medium text-red-600 hover:bg-red-50">↩ بازپرداخت و لغو</button>
        </form>
    @endif
@endif
