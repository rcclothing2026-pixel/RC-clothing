@extends('layouts.app')

@section('title', $product->name.' | Racket Club')
@section('meta_description', $product->summary ?: \Illuminate\Support\Str::limit(strip_tags((string) $product->description), 155) ?: (app()->getLocale() === 'en' ? 'Buy '.$product->name.' from Racket Club.'.($product->isExternal() ? '' : ' Nationwide shipping and 7-day returns.') : 'خرید آنلاین '.$product->name.' از راکت کلاب'.($product->isExternal() ? '.' : '؛ ارسال به سراسر کشور و ۷ روز مهلت بازگشت.')))
@section('og_type', 'product')
@if ($product->primary_image_url)
    @section('og_image', url($product->primary_image_url))
@endif

@push('head')
@php $crumbCategory = $product->category?->is_active ? $product->category : null; @endphp
<script type="application/ld+json">{!! \App\Support\Seo::json(\App\Support\Seo::product($product, $site)) !!}</script>
{{-- Breadcrumb structured data (mirrors the visible trail): Home › Shop › [Category] › Product --}}
<script type="application/ld+json">
{!! json_encode([
    '@@context' => 'https://schema.org',
    '@type' => 'BreadcrumbList',
    'itemListElement' => array_values(array_filter([
        ['@type' => 'ListItem', 'position' => 1, 'name' => __('Home'), 'item' => route('home')],
        ['@type' => 'ListItem', 'position' => 2, 'name' => __('Shop'), 'item' => route('shop.index')],
        $crumbCategory ? ['@type' => 'ListItem', 'position' => 3, 'name' => $crumbCategory->name, 'item' => route('shop.index', ['category' => $crumbCategory->slug])] : null,
        ['@type' => 'ListItem', 'position' => $crumbCategory ? 4 : 3, 'name' => $product->name, 'item' => route('product.show', $product)],
    ])),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}
</script>
@endpush

@section('content')
    @php
        $variantData = $product->variants->map(fn ($v) => [
            'id' => $v->id,
            'color' => $v->color,
            'size' => $v->size,
            // availableQty() == stock_qty for normal variants, derived child
            // stock for a bundle's placeholder, so JS treats both uniformly.
            'stock' => $v->inStock() ? $v->availableQty() : 0,
        ])->values();
        $pcats = ($product->categories->isNotEmpty() ? $product->categories : collect([$product->category])->filter())->where('is_active', true);
        $gallery = $product->images->isNotEmpty()
            ? $product->images->map(fn ($i) => ['src' => $i->path, 'alt' => $i->alt ?: $product->name])->values()
            : collect([['src' => '/placeholder?w=900&h=1100', 'alt' => $product->name]]);
        $guide = $product->sizeGuide && $product->sizeGuide->is_active ? $product->sizeGuide : null;
        // Staff can change the advisor's numbers, or switch it off for the whole shop.
        $advisorRules = \App\Models\Setting::get(\App\Http\Controllers\Admin\SizeAdvisorRulesController::KEY);
        $advisor = data_get($advisorRules, 'enabled') !== false && ($guide?->chartRows() ?? []) !== [] && $sizes->isNotEmpty() && ! $product->isExternal();
        $policyPage = \App\Models\Page::query()->published()->where('slug', 'shipping-returns')->first();
        $policy = preg_replace('#<h1\b[^>]*>.*?</h1>#is', '', collect($policyPage?->blocks)->where('type', 'html')->pluck('data.html')->implode(''));
        $freeOver = (int) (\App\Models\ShippingMethod::where('is_active', true)->whereNotNull('free_over')->where('free_over', '>', 0)->min('free_over') ?? 0);
        // Written in one language in the admin: shown inline only when it matches the page.
        $policy = (bool) preg_match('/\p{Arabic}/u', strip_tags($policy)) === (app()->getLocale() === 'fa') ? $policy : '';
        $comma = app()->getLocale() === 'fa' ? '، ' : ', ';
        $sku = $product->variants->first()?->sku;
        $crumb = 'inline-flex min-h-11 min-w-11 items-center justify-center hover:text-brand-900';
        $summaryRow = 'flex min-h-12 cursor-pointer list-none items-center justify-between gap-4 text-[0.9375rem] font-semibold text-brand-900 [&::-webkit-details-marker]:hidden';
    @endphp

    <div class="section-y mx-auto max-w-7xl px-4 sm:px-6">
        <nav aria-label="{{ __('Breadcrumb') }}" class="-mt-3 mb-3 flex flex-wrap items-center gap-x-2 text-meta text-brand-500">
            <a href="{{ route('home') }}" class="{{ $crumb }}">{{ __('Home') }}</a>
            <span aria-hidden="true">/</span>
            <a href="{{ route('shop.index') }}" class="{{ $crumb }}">{{ __('Shop') }}</a>
            @if ($crumbCategory)
                <span aria-hidden="true">/</span>
                <a href="{{ route('shop.index', ['category' => $crumbCategory->slug]) }}" class="{{ $crumb }}">{{ $crumbCategory->name }}</a>
            @endif
        </nav>

        <div data-product data-variants='@json($variantData)'
             data-product-id="{{ $product->id }}"
             data-product-name="{{ $product->name }}"
             data-product-url="{{ route('product.show', $product) }}"
             data-product-image="{{ $product->primary_image_url ? \App\Support\ImageOptimizer::thumbUrl($product->primary_image_url) : '' }}"
             data-product-price="{{ $product->formattedPrice() }}"
             data-msg-size="{{ __('Please select a size.') }}"
             data-msg-color="{{ __('Please select a colour.') }}"
             data-msg-both="{{ __('Please select a colour and size.') }}"
             data-msg-oos="{{ __('This colour and size combination is unavailable.') }}"
             data-msg-left="{{ __('Only :n left in stock') }}"
             class="grid gap-x-12 gap-y-8 lg:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)] xl:gap-x-16">

            {{-- Gallery: swipe on phones, thumbnails beside it from sm. --}}
            <div class="flex min-w-0 flex-col gap-3 sm:flex-row-reverse sm:items-start lg:col-start-1 lg:row-start-1">
                <div class="relative min-w-0 flex-1">
                    <div data-lightbox-trigger tabindex="0" role="button" aria-label="{{ __('Zoom product image') }}"
                         class="flex cursor-zoom-in snap-x snap-mandatory overflow-x-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                        @foreach ($gallery as $image)
                            <div data-slide-image class="aspect-[4/5] w-full shrink-0 snap-start overflow-hidden rounded-[4px] bg-brand-100">
                                <x-img :src="$image['src']" :alt="$image['alt']" sizes="(min-width: 1024px) 640px, 100vw"
                                       :eager="$loop->first" :data-main-image="$loop->first" class="h-full w-full object-cover" />
                            </div>
                        @endforeach
                    </div>
                    <x-product-badge-overlay :product="$product" />
                    <div class="contents [&_span]:!text-xs"><x-campaign-tags :product="$product" /></div>
                    @if ($gallery->count() > 1)
                        <p data-gallery-position aria-live="polite" class="pointer-events-none absolute bottom-3 start-3 bg-white px-2 py-1 text-xs text-brand-900 fa-num" dir="ltr">{{ \App\Support\Money::toPersianDigits('1 / '.$gallery->count()) }}</p>
                    @endif
                </div>
                @if ($product->images->count() > 1)
                    <div class="hidden max-h-[44rem] shrink-0 flex-col gap-2 overflow-y-auto p-0.5 sm:flex">
                        @foreach ($product->images as $image)
                            <button type="button" data-thumb="{{ $image->path }}" data-thumb-index="{{ $loop->index }}"
                                    aria-label="{{ __('Image') }} {{ \App\Support\Money::toPersianDigits((string) $loop->iteration) }}" aria-current="{{ $loop->first ? 'true' : 'false' }}"
                                    class="h-20 w-16 shrink-0 bg-brand-100 opacity-70 aria-[current=true]:opacity-100 aria-[current=true]:outline-2 aria-[current=true]:outline-brand-900">
                                <x-img :src="$image->path" :alt="$image->alt ?: $product->name" sizes="64px" class="h-full w-full object-cover" />
                            </button>
                        @endforeach
                    </div>
                @endif
            </div>

            {{-- Lightbox overlay (Alpine) --}}
            @php($lightboxImages = $gallery->map(fn ($i) => ['src' => \App\Support\ImageOptimizer::webpUrl($i['src']) ?? $i['src'], 'alt' => $i['alt']])->values())
            <div class="contents" x-data="productLightbox({{ $lightboxImages->toJson() }})"
                 x-on:open-lightbox.window="open($event.detail?.index ?? 0)"
                 x-on:keydown.escape.window="close()"
                 x-on:keydown.arrow-right.window="visible && {{ app()->getLocale() === 'fa' ? 'prev' : 'next' }}()"
                 x-on:keydown.arrow-left.window="visible && {{ app()->getLocale() === 'fa' ? 'next' : 'prev' }}()"
                 x-cloak>
                <div x-show="visible" x-transition.opacity
                     @click.self="close()"
                     class="fixed inset-0 z-[70] flex items-center justify-center bg-brand-950/90 p-4 sm:p-8"
                     role="dialog" aria-modal="true" aria-label="{{ $product->name }}">

                    <button type="button" data-lightbox-close @click="close()" aria-label="{{ __('Close') }}"
                            class="absolute top-4 end-4 z-10 grid h-11 w-11 place-items-center rounded-full bg-white/10 text-white transition-colors hover:bg-white/20">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M6 6l12 12M18 6 6 18"/></svg>
                    </button>

                    {{-- Prev at the start side, next at the end side; the arrows mirror in RTL. --}}
                    <template x-if="images.length > 1">
                        <button type="button" @click.stop="prev()" aria-label="{{ __('Previous') }}"
                                class="absolute start-4 z-10 grid h-11 w-11 place-items-center rounded-full bg-white/10 text-white transition-colors hover:bg-white/20 sm:start-8">
                            <svg class="h-5 w-5 rtl:-scale-x-100" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="m15 18-6-6 6-6"/></svg>
                        </button>
                    </template>
                    <template x-if="images.length > 1">
                        <button type="button" @click.stop="next()" aria-label="{{ __('Next') }}"
                                class="absolute end-4 z-10 grid h-11 w-11 place-items-center rounded-full bg-white/10 text-white transition-colors hover:bg-white/20 sm:end-8">
                            <svg class="h-5 w-5 rtl:-scale-x-100" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="m9 18 6-6-6-6"/></svg>
                        </button>
                    </template>

                    <div class="relative flex h-full max-h-[88vh] w-full max-w-5xl items-center justify-center"
                         @touchstart.passive="touchStart($event)" @touchend.passive="touchEnd($event)">
                        <img :src="visible ? images[index]?.src : null" :alt="images[index]?.alt" class="max-h-full max-w-full select-none object-contain">
                    </div>

                    <template x-if="images.length > 1">
                        <div class="absolute bottom-5 left-1/2 -translate-x-1/2 rounded-full bg-white/10 px-3 py-1 text-xs font-semibold text-white fa-num" dir="ltr">
                            <span x-text="(index + 1).toLocaleString('{{ app()->getLocale() === 'fa' ? 'fa-IR' : 'en-US' }}') + ' / ' + images.length.toLocaleString('{{ app()->getLocale() === 'fa' ? 'fa-IR' : 'en-US' }}')"></span>
                        </div>
                    </template>
                </div>
            </div>

            {{-- Buy column --}}
            <div class="min-w-0 lg:col-start-2 lg:row-span-2 lg:row-start-1">
                <div class="lg:sticky lg:top-24">
                    @if ($pcats->isNotEmpty())
                        <p class="flex flex-wrap gap-x-3 text-meta text-brand-500">
                            @foreach ($pcats as $pc)<a href="{{ route('shop.index', ['category' => $pc->slug]) }}" class="{{ $crumb }} -my-2">{{ $pc->name }}</a>@endforeach
                        </p>
                    @endif
                    <h1 class="h-page mt-1 break-words text-brand-900">{{ $product->name }}</h1>

                    <div class="mt-3 flex flex-wrap items-baseline gap-x-3 gap-y-1 fa-num">
                        @if ($product->hasDiscount())
                            <span class="text-xl font-bold text-accent-600">{{ $product->formattedPrice() }}</span>
                            <del class="text-[0.9375rem] text-brand-500">{{ $product->formattedCompareAtPrice() }}</del>
                            <span class="text-meta font-medium text-accent-600">{{ \App\Support\Money::toPersianDigits((string) $product->discountPercent()) }}% {{ __('Off') }}</span>
                        @else
                            <span class="text-xl font-bold text-brand-900">{{ $product->formattedPrice() }}</span>
                        @endif
                    </div>

                    <x-stoqs-promo-note :product="$product" class="mt-2 !text-meta" />

                    @if (! empty($badges))
                        <ul class="mt-4 border-t border-brand-200">
                            @foreach ($badges as $badge)
                                <li class="border-b border-brand-200 py-2 text-meta text-brand-800">{{ $badge }}</li>
                            @endforeach
                        </ul>
                    @endif

                    @if ($product->is_bundle && $product->bundleItems->isNotEmpty())
                        <div class="mt-6">
                            <h2 class="mb-2 text-sm font-semibold text-brand-900">{{ __('In This Pack') }}</h2>
                            <ul class="border-t border-brand-200">
                                @foreach ($product->bundleItems as $bi)
                                    @php($cv = $bi->variant)
                                    @php($cp = $cv?->product)
                                    @if ($cv && $cp)
                                        <li class="flex items-center gap-3 border-b border-brand-200 py-2">
                                            <a href="{{ route('product.show', $cp) }}" class="h-16 w-12 shrink-0 bg-brand-100">
                                                @if ($img = $cp->images->first()?->path)
                                                    <x-img :src="$img" :alt="$cp->name" sizes="48px" class="h-full w-full object-cover" />
                                                @endif
                                            </a>
                                            <span class="min-w-0 flex-1">
                                                <span class="block text-sm font-medium text-brand-900">{{ $cp->name }}</span>
                                                <span class="block text-meta text-brand-500">
                                                    @if ($cv->size && $cv->size !== '—') {{ __('Size') }} {{ $cv->size }}@endif
                                                    @if ($cv->color) · {{ $cv->color }}@endif
                                                </span>
                                            </span>
                                            <span class="shrink-0 text-meta font-semibold text-brand-700 fa-num">× {{ \App\Support\Money::toPersianDigits((string) $bi->quantity) }}</span>
                                        </li>
                                    @endif
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    {{-- Colors --}}
                    @if ($colors->isNotEmpty())
                        <div class="mt-5">
                            <span class="mb-2 block text-sm font-semibold text-brand-900">{{ __('Colour') }}</span>
                            <div class="-m-1 flex flex-wrap gap-2 p-1 data-[invalid]:outline-2 data-[invalid]:outline-accent-600" data-colors>
                                @foreach ($colors as $color)
                                    <button type="button" data-color="{{ $color['name'] }}" aria-pressed="false" class="chip">
                                        <span aria-hidden="true" class="h-4 w-4 rounded-full ring-1 ring-black/15" style="background: {{ $color['hex'] ?? '#ddd' }}"></span>
                                        {{ $color['name'] }}
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    {{-- Sizes --}}
                    @if ($sizes->isNotEmpty() && ! $product->isExternal())
                        <div class="mt-5">
                            {{-- The advisor button keeps its space while hidden, so nothing shifts when JS shows it. --}}
                            <div class="mb-1 flex min-h-11 items-center justify-between gap-2" @if ($advisor) x-data="{ usable: false, mine: null }" @size-advisor-state.window="usable = $event.detail.usable; mine = $event.detail.mine" @endif>
                                <span class="min-w-0 text-sm font-semibold text-brand-900">
                                    @if ($advisor)
                                        <span x-show="! mine">{{ __('Size') }}</span>
                                        <span x-show="mine" x-cloak class="text-meta">{{ __('Your suggested size:') }} <bdi x-text="mine"></bdi></span>
                                    @else
                                        {{ __('Size') }}
                                    @endif
                                </span>
                                <span class="flex shrink-0 items-center gap-4">
                                    @if ($advisor)
                                        <button type="button" data-size-advisor-open @click="$dispatch('open-size-advisor')" :class="{ invisible: ! usable }" class="invisible inline-flex min-h-11 items-center gap-1.5 text-meta font-semibold text-accent-600 underline underline-offset-4">
                                            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 16.5 16.5 3 21 7.500 7.500 21zM7 12.500l2 2M10 9.500l2 2M13 6.500l2 2"/></svg>
                                            {{ __('Find my size') }}
                                        </button>
                                    @endif
                                    @if ($guide)
                                        <button type="button" x-data @click="$dispatch('open-size-guide')" class="min-h-11 text-meta font-medium text-brand-900 underline underline-offset-4">{{ __('Size Guide') }}</button>
                                    @endif
                                </span>
                            </div>
                            <div class="-m-1 flex flex-wrap gap-2 p-1 data-[invalid]:outline-2 data-[invalid]:outline-accent-600" data-sizes>
                                @foreach ($sizes as $size)
                                    <button type="button" data-size="{{ $size }}" aria-pressed="false" class="chip min-w-12">{{ $size }}</button>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    <p data-cart-note role="alert" class="mt-3 hidden text-sm font-medium text-accent-600"></p>

                    {{-- Quantity + add to cart --}}
                    <div class="mt-5 flex items-stretch gap-2">
                        @if ($product->isExternal())
                            <a href="{{ $product->external_url }}" target="_blank" rel="noopener nofollow sponsored" class="btn-primary flex-1">{{ __('Buy from Seller') }}</a>
                        @else
                        {{-- Quantity stepper (outside form; JS writes to #qty-input) --}}
                        <div class="flex shrink-0 items-center border border-brand-200">
                            <button type="button" id="qty-minus" aria-label="{{ __('Decrease quantity') }}" class="grid h-11 w-11 place-items-center text-brand-700 disabled:opacity-40">
                                <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M5 12h14"/></svg>
                            </button>
                            <span id="qty-display" class="w-8 select-none text-center text-sm font-semibold text-brand-900 fa-num">{{ \App\Support\Money::toPersianDigits('1') }}</span>
                            <button type="button" id="qty-plus" aria-label="{{ __('Increase quantity') }}" class="grid h-11 w-11 place-items-center text-brand-700">
                                <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></svg>
                            </button>
                        </div>

                        <form action="{{ route('cart.add') }}" method="POST" class="flex min-w-0 flex-1" data-cart-form>
                            @csrf
                            <input type="hidden" name="variant_id" data-variant-id value="">
                            <input type="hidden" name="quantity" id="qty-input" value="1">
                            <button type="submit" data-add-to-cart class="btn-primary w-full !px-3" @disabled(! $product->inStock())>
                                {{ $product->inStock() ? __('Add to Bag') : __('Sold Out') }}
                            </button>
                        </form>
                        @endif

                        {{-- Wishlist form (sibling, not nested) --}}
                        @auth
                            <form action="{{ route('wishlist.toggle', $product) }}" method="POST" class="flex">
                                @csrf
                                <button type="submit"
                                        class="grid w-12 shrink-0 place-items-center border border-brand-200 {{ ($inWishlist ?? false) ? 'text-accent-600' : 'text-brand-500' }}"
                                        aria-label="{{ ($inWishlist ?? false) ? __('Remove from wishlist') : __('Add to wishlist') }}">
                                    <svg class="h-5 w-5" fill="{{ ($inWishlist ?? false) ? 'currentColor' : 'none' }}" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path d="M12 21s-7-4.5-9.5-8.5C.5 9 2 5.5 5.5 5.5 7.5 5.5 9 7 12 9c3-2 4.5-3.5 6.5-3.5 3.5 0 5 3.5 3 7C19 16.5 12 21 12 21z"/></svg>
                                </button>
                            </form>
                        @else
                            <a href="{{ route('login') }}" class="grid w-12 shrink-0 place-items-center border border-brand-200 text-brand-500" aria-label="{{ __('Wishlist') }}">
                                <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path d="M12 21s-7-4.5-9.5-8.5C.5 9 2 5.5 5.5 5.5 7.5 5.5 9 7 12 9c3-2 4.5-3.5 6.5-3.5 3.5 0 5 3.5 3 7C19 16.5 12 21 12 21z"/></svg>
                            </a>
                        @endauth
                    </div>

                    {{-- Stock urgency indicator --}}
                    <div id="stock-indicator" class="mt-3 hidden">
                        <p id="stock-msg" class="text-sm font-medium text-accent-600"><span></span></p>
                    </div>

                    {{-- Back in stock notification --}}
                    <div id="back-in-stock-form" class="mt-3 {{ session('status') ? '' : 'hidden' }}">
                        @if (session('status'))
                            <p data-bis-status role="status" class="border border-brand-300 px-4 py-3 text-sm text-brand-900">{{ session('status') }}</p>
                        @else
                            <div class="border border-brand-200 p-4">
                                <p class="mb-3 text-sm font-medium text-brand-900">{{ __("This size/colour is sold out — we'll let you know when it's back.") }}</p>
                                <form action="{{ route('stock.notify') }}" method="POST" class="flex gap-2">
                                    @csrf
                                    <input type="hidden" name="variant_id" id="notify-variant-id" value="">
                                    <input type="tel" name="phone" placeholder="{{ \App\Support\Money::toPersianDigits('0912') }} *** ****" aria-label="{{ __('Mobile number') }}" dir="ltr" inputmode="numeric" required
                                           class="min-h-11 w-full min-w-0 border border-brand-300 bg-white px-3 text-center text-base">
                                    <button type="submit" class="btn-secondary shrink-0 !px-4">{{ __('Notify Me') }}</button>
                                </form>
                            </div>
                        @endif
                    </div>

                    {{-- Delivery and returns, from the shipping methods and the shipping-returns page (not for items another shop sells). --}}
                    @unless ($product->isExternal())
                    <ul class="mt-5 space-y-1 border-t border-brand-200 pt-4 text-meta text-brand-700">
                        <li>{{ __('Orders are prepared and dispatched once payment is confirmed.') }}</li>
                        @if ($freeOver > 0)
                            <li class="fa-num">{{ __('Free delivery on orders over :amount', ['amount' => \App\Support\Money::toman($freeOver)]) }}</li>
                        @endif
                        <li>{{ __('Unworn items can be returned within 7 days.') }}</li>
                        <li class="text-brand-500">{{ __('Fast Delivery') }} · {{ __('Secure Payment') }} · {{ __('Authenticity Guaranteed') }}</li>
                    </ul>
                    @endunless

                    {{-- Share --}}
                    <div class="mt-2 flex flex-wrap items-center gap-4 text-meta text-brand-600">
                        <a href="https://wa.me/?text={{ urlencode($product->name . ' — ' . route('product.show', $product)) }}"
                           target="_blank" rel="noopener" class="inline-flex min-h-11 items-center gap-1.5 hover:text-brand-900" aria-label="{{ __('Share on WhatsApp') }}">
                            <svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M3 21l1.7-5A9 9 0 1 1 8 19.300z"/></svg>
                            {{ __('WhatsApp') }}
                        </a>
                        <button type="button" id="copy-link-btn" class="inline-flex min-h-11 items-center gap-1.5 hover:text-brand-900"
                                x-data="{ copied: false }"
                                @click="navigator.clipboard.writeText(window.location.href).then(() => { copied = true; setTimeout(() => copied = false, 2000) })">
                            <svg aria-hidden="true" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><rect x="9" y="9" width="11" height="11" rx="1"/><path d="M5 15H4V4h11v1"/></svg>
                            <span x-text="copied ? @js(__('Copied')) : @js(__('Copy Link'))">{{ __('Copy Link') }}</span>
                        </button>
                    </div>
                </div>
            </div>

            {{-- Accordion --}}
            <div class="min-w-0 border-t border-brand-200 lg:col-start-1 lg:row-start-2">
                <details open class="group border-b border-brand-200">
                    <summary class="{{ $summaryRow }}">{{ __('Description') }} <span aria-hidden="true" class="text-lg font-normal transition-transform duration-200 group-open:rotate-45 motion-reduce:transition-none">+</span></summary>
                    <div class="pb-5" dir="auto">
                        @if ($product->summary)
                            <p class="mb-3 text-[0.9375rem] leading-8 text-brand-900">{{ $product->summary }}</p>
                        @endif
                        <div class="prose-sm max-w-[70ch] text-[0.9375rem] leading-8 text-brand-700">{!! $product->description !!}</div>
                    </div>
                </details>
                <details class="group border-b border-brand-200">
                    <summary class="{{ $summaryRow }}">{{ __('Product Details') }} <span aria-hidden="true" class="text-lg font-normal transition-transform duration-200 group-open:rotate-45 motion-reduce:transition-none">+</span></summary>
                    <dl class="grid grid-cols-[auto_1fr] gap-x-6 gap-y-2 pb-5 text-sm text-brand-800">
                        @if ($pcats->isNotEmpty())
                            <dt class="text-brand-500">{{ __('Category') }}</dt><dd>{{ $pcats->pluck('name')->implode($comma) }}</dd>
                        @endif
                        @if ($product->collection)
                            <dt class="text-brand-500">{{ __('Collection') }}</dt><dd>{{ $product->collection->name }}</dd>
                        @endif
                        @if ($product->brand)
                            <dt class="text-brand-500">{{ __('Brand') }}</dt><dd>{{ $product->brand }}</dd>
                        @endif
                        @if ($sizes->isNotEmpty())
                            <dt class="text-brand-500">{{ __('Sizes') }}</dt><dd>{{ $sizes->implode($comma) }}</dd>
                        @endif
                        @if ($colors->isNotEmpty())
                            <dt class="text-brand-500">{{ __('Colours') }}</dt><dd>{{ $colors->pluck('name')->implode($comma) }}</dd>
                        @endif
                        @if ($sku)
                            <dt class="text-brand-500">{{ __('SKU') }}</dt><dd dir="ltr" class="text-end">{{ $sku }}</dd>
                        @endif
                    </dl>
                </details>
                @if ($guide)
                    <details class="group border-b border-brand-200">
                        <summary class="{{ $summaryRow }}">{{ __('Size Guide') }} <span aria-hidden="true" class="text-lg font-normal transition-transform duration-200 group-open:rotate-45 motion-reduce:transition-none">+</span></summary>
                        <div class="pb-5">@include('product._size-guide')</div>
                    </details>
                @endif
                @unless ($product->isExternal())
                <details class="group border-b border-brand-200">
                    <summary class="{{ $summaryRow }}">{{ __('Shipping and returns') }} <span aria-hidden="true" class="text-lg font-normal transition-transform duration-200 group-open:rotate-45 motion-reduce:transition-none">+</span></summary>
                    <div class="pb-5">
                        @if ($policy)
                            <div dir="auto">{!! $policy !!}</div>
                        @endif
                        <a href="{{ route('page', 'shipping-returns') }}" class="mt-2 inline-flex min-h-11 items-center text-meta font-medium text-brand-900 underline underline-offset-4">{{ __('Shipping and returns page') }}</a>
                    </div>
                </details>
                @endunless
            </div>
        </div>

        {{-- Complete the look: categories paired in config/campaigns.php --}}
        @if ($pairs->isNotEmpty())
            <section class="mt-12 md:mt-20">
                <h2 class="h-section mb-5 text-brand-900">{{ __('Complete the look') }}</h2>
                <div class="grid grid-cols-2 gap-x-3 gap-y-8 sm:gap-x-5 lg:grid-cols-4">
                    @foreach ($pairs as $item)
                        <x-product-card :product="$item" />
                    @endforeach
                </div>
            </section>
        @endif

        {{-- Related --}}
        @if ($related->isNotEmpty())
            <section class="mt-12 md:mt-20">
                <h2 class="h-section mb-5 text-brand-900">{{ __('You May Also Like') }}</h2>
                <div class="grid grid-cols-2 gap-x-3 gap-y-8 sm:gap-x-5 lg:grid-cols-4">
                    @foreach ($related as $item)
                        <x-product-card :product="$item" />
                    @endforeach
                </div>
            </section>
        @endif

        {{-- Recently viewed --}}
        <section class="mt-12 md:mt-20" id="recently-viewed" style="display:none">
            <h2 class="h-section mb-5 text-brand-900">{{ __('Recently Viewed') }}</h2>
            <div id="recently-viewed-grid" class="grid grid-cols-2 gap-x-3 gap-y-8 sm:gap-x-5 lg:grid-cols-4"></div>
        </section>
    </div>

    @unless ($product->isExternal())
    {{-- Sticky buy bar (below lg). Sits directly above the bottom nav; shown while the main
         button is off screen (script below). --}}
    <div id="sticky-atc"
         class="fixed inset-x-0 bottom-[calc(3.5rem+1px+env(safe-area-inset-bottom))] z-20 translate-y-full border-t border-brand-200 bg-paper transition-[transform,visibility] duration-200 motion-reduce:transition-none lg:hidden [&.translate-y-full]:invisible xl:bottom-0"
         aria-hidden="true">
        <div class="flex items-center gap-3 px-4 py-2">
            <div class="min-w-0 flex-1">
                <p class="truncate text-meta text-brand-700">{{ $product->name }}</p>
                <p id="sticky-price" class="text-[0.9375rem] font-bold fa-num {{ $product->hasDiscount() ? 'text-accent-600' : 'text-brand-900' }}">{{ $product->formattedPrice() }}</p>
            </div>
            <form action="{{ route('cart.add') }}" method="POST" id="sticky-cart-form" class="shrink-0">
                @csrf
                <input type="hidden" name="variant_id" id="sticky-variant-id" value="">
                <input type="hidden" name="quantity" id="sticky-qty" value="1">
                <button type="submit" id="sticky-atc-btn" class="btn-primary" @disabled(! $product->inStock())>
                    {{ $product->inStock() ? __('Add to Bag') : __('Sold Out') }}
                </button>
            </form>
        </div>
    </div>
    @endunless

    {{-- Size guide modal — opens over the product page, no navigation away --}}
    @if ($guide)
        <div x-data="{
                open: false, back: null,
                show() { this.back = document.activeElement; this.open = true; setTimeout(() => this.$refs.close.focus(), 60); },
                hide() { if (!this.open) return; this.open = false; this.back?.focus(); }
             }" @open-size-guide.window="show()" x-cloak>
            <div x-show="open" x-transition.opacity class="fixed inset-0 z-[60] flex items-center justify-center p-4" @keydown.escape.window="hide()">
                <div @click="hide()" class="absolute inset-0 bg-brand-950/50"></div>
                <div role="dialog" aria-modal="true" aria-label="{{ __('Size Guide') }}" class="relative z-10 max-h-[85vh] w-full max-w-2xl overflow-auto bg-white p-5">
                    <div class="mb-4 flex items-center justify-between gap-3 border-b border-brand-200 pb-2">
                        <h3 class="text-base font-bold text-brand-900">{{ __('Size Guide') }}</h3>
                        <button type="button" x-ref="close" @click="hide()" class="grid h-11 w-11 shrink-0 place-items-center text-2xl leading-none text-brand-600" aria-label="{{ __('Close') }}">&times;</button>
                    </div>
                    @include('product._size-guide')
                </div>
            </div>
        </div>
        <style>
            .size-guide-content table{width:100%;border-collapse:collapse;margin:8px 0;}
            .size-guide-content th,.size-guide-content td{border:1px solid #e7dfe2;padding:8px 10px;text-align:center;}
            .size-guide-content th{background:#faf6f7;font-weight:600;color:#282828;}
            .size-guide-content h3,.size-guide-content h4{font-weight:700;margin:10px 0 6px;color:#282828;}
            .size-guide-content ul,.size-guide-content ol{padding-inline-start:20px;margin:6px 0;}
        </style>
    @endif

    @if ($advisor)
        @include('product._size-advisor')
    @endif
@endsection

@push('head')
<script defer>
document.addEventListener('DOMContentLoaded', function () {
    var bar = document.getElementById('sticky-atc');
    if (!bar) return;

    var mainForm    = document.querySelector('[data-cart-form]');
    var mainBtn     = document.querySelector('[data-add-to-cart]');
    var mainVariant = mainForm ? mainForm.querySelector('[name="variant_id"]') : null;
    var mainQty     = document.getElementById('qty-input');
    var stickyVar   = document.getElementById('sticky-variant-id');
    var stickyQty   = document.getElementById('sticky-qty');
    var stickyBtn   = document.getElementById('sticky-atc-btn');

    function syncSticky() {
        if (mainVariant) stickyVar.value = mainVariant.value;
        if (mainQty)     stickyQty.value  = mainQty.value;
        if (mainBtn) {
            stickyBtn.disabled    = mainBtn.disabled;
            stickyBtn.textContent = mainBtn.textContent.trim();
        }
    }

    // Sync when user picks a color or size
    document.querySelectorAll('[data-color], [data-size]').forEach(function (el) {
        el.addEventListener('click', function () { setTimeout(syncSticky, 60); });
    });

    // Sync when qty stepper changes
    document.querySelectorAll('#qty-minus, #qty-plus').forEach(function (el) {
        el.addEventListener('click', function () { setTimeout(syncSticky, 60); });
    });

    // Watch the main button's disabled attribute and text (set by app.js variant logic)
    if (mainBtn) {
        new MutationObserver(syncSticky).observe(mainBtn, {
            attributes: true, attributeFilter: ['disabled'],
            childList: true, subtree: true, characterData: true
        });
    }

    // Show/hide bar as main form enters/leaves viewport
    if (mainForm) {
        var io = new IntersectionObserver(function (entries) {
            var visible = entries[0].isIntersecting;
            bar.classList.toggle('translate-y-full', visible);
            bar.setAttribute('aria-hidden', visible ? 'true' : 'false');
            if (!visible) syncSticky();
        }, { threshold: 0.4 });
        io.observe(mainForm);
    }

    syncSticky();
});
</script>
@endpush

@push('head')
{{-- Recently-viewed strip — stored in localStorage so it survives between
     pages without server-side history. The current product is prepended
     (de-duped, capped at 8); prior items render in the strip. --}}
<script id="chiiaco-product-payload" type="application/json">{!! json_encode([
    'id' => $product->id,
    'slug' => $product->slug,
    'name' => $product->name,
    'image' => $product->primary_image_url,
    'image2' => $product->images->skip(1)->first()?->path,
    'price' => \App\Support\Money::toman((int) $product->price),
    'url' => route('product.show', $product),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
<script defer>
@verbatim
(function () {
    var KEY = 'chiiaco_recently_viewed_v1', CAP = 8;
    var payloadEl = document.getElementById('chiiaco-product-payload');
    if (!payloadEl) return;
    var current;
    try { current = JSON.parse(payloadEl.textContent || '{}'); } catch (e) { return; }
    if (!current.id) return;

    var list = [];
    try { list = JSON.parse(localStorage.getItem(KEY) || '[]'); } catch (e) { list = []; }
    if (!Array.isArray(list)) list = [];
    list = list.filter(function (p) { return p && p.id && p.id !== current.id; });
    list.unshift(current);
    list = list.slice(0, CAP);
    try { localStorage.setItem(KEY, JSON.stringify(list)); } catch (e) { /* quota / private mode */ }

    var prior = list.filter(function (p) { return p.id !== current.id; });
    if (!prior.length) return;
    var section = document.getElementById('recently-viewed');
    var grid = document.getElementById('recently-viewed-grid');
    if (!section || !grid) return;

    var escapeHtml = function (s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c];
        });
    };

    grid.innerHTML = prior.slice(0, 4).map(function (p) {
        // Hover image-swap: when a second photo exists, layer it on top and
        // crossfade in on desktop hover (matches the <x-product-card> behaviour).
        // The `@@media` escapes are for Blade — they emit a literal `@media` in
        // the JS string, which is part of Tailwind's arbitrary-variant syntax.
        var hasSwap = p.image && p.image2;
        var primaryCls = 'h-full w-full object-cover transition-opacity duration-500'
            + (hasSwap ? ' [@media(hover:hover)]:group-hover:opacity-0' : ' group-hover:scale-105');
        var img = p.image
            ? ('<img src="' + escapeHtml(p.image) + '" alt="' + escapeHtml(p.name) + '" loading="lazy" class="' + primaryCls + '">'
               + (hasSwap
                   ? '<img src="' + escapeHtml(p.image2) + '" alt="" aria-hidden="true" loading="lazy" class="absolute inset-0 h-full w-full object-cover opacity-0 transition-opacity duration-500 pointer-events-none [@media(hover:hover)]:group-hover:opacity-100">'
                   : ''))
            : '<div class="grid h-full w-full place-items-center text-xs text-brand-300">' + escapeHtml(p.name) + '</div>';
        return '<a href="' + escapeHtml(p.url) + '" class="group block overflow-hidden rounded-2xl bg-brand-50 ring-1 ring-brand-100 transition hover:ring-accent-300">'
             +   '<div class="relative aspect-[3/4] overflow-hidden">' + img + '</div>'
             +   '<div class="p-3"><p class="line-clamp-1 text-sm font-medium text-brand-800">' + escapeHtml(p.name) + '</p>'
             +     '<p class="mt-1 text-xs font-bold text-accent-600 fa-num">' + escapeHtml(p.price) + '</p></div>'
             + '</a>';
    }).join('');
    section.style.display = '';
})();
@endverbatim
</script>
@endpush
