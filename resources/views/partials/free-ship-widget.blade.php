{{--
    Free-delivery tracker. Reuses the shipping methods' free_over threshold
    (رایگان از). Shows only when the cart has items; live-updates when an item
    is added (mini-cart's `open-mini-cart` event → subtotal_raw). A slim strip in
    the page flow, so it never covers content. Dismissible for the session.
--}}
@php
    $__fsThreshold = (int) (\App\Models\ShippingMethod::where('is_active', true)->whereNotNull('free_over')->where('free_over', '>', 0)->min('free_over') ?? 0);
    $__fsCart = app(\App\Services\Cart\Cart::class);
@endphp
@if ($__fsThreshold > 0 && ! request()->routeIs('cart.*', 'checkout.*'))
    <div id="free-ship-widget"
         x-data="{
            threshold: {{ $__fsThreshold }},
            subtotal: {{ (int) $__fsCart->subtotal() }},
            count: {{ (int) $__fsCart->count() }},
            dismissed: sessionStorage.getItem('fsw_dismissed') === '1',
            get reached() { return this.subtotal >= this.threshold; },
            get remaining() { return Math.max(0, this.threshold - this.subtotal); },
            get pct() { return Math.min(100, Math.round(this.subtotal / this.threshold * 100)); },
            get remainingLabel() { return new Intl.NumberFormat('en-US').format(this.remaining) + @js(app()->getLocale() === 'fa' ? ' تومان' : ' Toman'); },
            get visible() { return !this.dismissed && this.count > 0; },
            dismiss() { this.dismissed = true; sessionStorage.setItem('fsw_dismissed', '1'); },
            init() {
                window.addEventListener('open-mini-cart', (e) => {
                    const d = e.detail || {};
                    if (typeof d.subtotal_raw === 'number') this.subtotal = d.subtotal_raw;
                    if (typeof d.count === 'number') this.count = d.count;
                    this.dismissed = false; sessionStorage.removeItem('fsw_dismissed');
                });
            }
         }"
         x-show="visible" @if ((int) $__fsCart->count() === 0) x-cloak @endif
         class="border-b border-brand-100 bg-paper">
        <div class="mx-auto flex max-w-7xl items-center gap-3 px-4 sm:px-6">
            <p class="min-w-0 flex-1 py-1 text-meta text-brand-700">
                <span x-show="!reached"><span class="fa-num font-bold text-brand-900" x-text="remainingLabel"></span> {{ __('to free shipping') }}</span>
                <span x-show="reached" x-cloak class="font-semibold text-green-800">{{ __('Free shipping unlocked') }}</span>
            </p>
            <div class="h-1 w-20 shrink-0 overflow-hidden rounded-full bg-brand-100 sm:w-40" aria-hidden="true">
                <div class="h-full rounded-full bg-accent-600" :style="`width:${pct}%`"></div>
            </div>
            <button type="button" @click="dismiss()" aria-label="{{ __('Close') }}" class="-me-2 grid h-11 w-11 shrink-0 place-items-center text-brand-600 hover:text-brand-900">
                <svg aria-hidden="true" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.75" viewBox="0 0 24 24"><path d="M6 6l12 12M18 6L6 18"/></svg>
            </button>
        </div>
    </div>
@endif
