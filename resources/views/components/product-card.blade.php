{{-- One card for every grid. `style="detailed"` (admin option on product_grid) adds the category,
     wishlist and low-stock line. In a [data-view=list] parent it lays out as a row (shop list view).
     `eager` is for the one card that is the first image visible on its page. --}}
@props(['product', 'style' => 'minimal', 'aspect' => 'aspect-[3/4]', 'eager' => false])

@php
    $detailed = $style !== 'minimal';
    $url = route('product.show', $product);
    $img = $product->primary_image_url ?? '/placeholder?w=800&h=1000';
    $secondary = $product->images->skip(1)->first()?->path;
    $sizes = '(min-width: 1280px) 300px, (min-width: 1024px) 33vw, 50vw';
    $inStock = $product->inStock();
    $buyable = $inStock && ! $product->isExternal() ? $product->variants->filter(fn ($v) => $v->inStock())->values() : collect();
    $cartHint = \App\Support\Campaigns::cartHint($product);
    $lift = isset($product->badgeList()['be']) ? 'bottom-12' : 'bottom-2';
    $plus = 'grid h-11 w-11 place-items-center border border-brand-200 bg-white text-brand-900 transition-colors hover:border-brand-900 hover:bg-brand-900 hover:text-white';
@endphp

<article class="group relative flex min-w-0 flex-col in-data-[view=list]:flex-row in-data-[view=list]:items-start in-data-[view=list]:gap-4">
    <div class="relative {{ $aspect }} w-full rounded-[4px] bg-brand-100 in-data-[view=list]:w-28 in-data-[view=list]:shrink-0 sm:in-data-[view=list]:w-36">
        {{-- The name below is the keyboard and screen-reader link; this one is for the pointer. --}}
        <a href="{{ $url }}" tabindex="-1" class="absolute inset-0 block overflow-hidden rounded-[4px]">
            <x-img :src="$img" :alt="$product->name" :sizes="$sizes" :eager="$eager" class="h-full w-full object-cover" />
            @if ($secondary)
                <x-img :src="$secondary" :sizes="$sizes" hover-only aria-hidden="true"
                       class="pointer-events-none absolute inset-0 h-full w-full object-cover opacity-0 transition-opacity duration-200 motion-reduce:transition-none [@media(hover:hover)]:group-hover:opacity-100" />
            @endif
        </a>
        @if ($product->hasDiscount())
            <span class="pointer-events-none absolute start-2 top-2 bg-white px-1.5 py-0.5 text-xs font-medium text-accent-600 fa-num">{{ \App\Support\Money::toPersianDigits((string) $product->discountPercent()) }}%</span>
        @endif
        @unless ($inStock)
            <span class="pointer-events-none absolute start-2 top-2 bg-white px-1.5 py-0.5 text-xs text-brand-700">{{ __('Sold Out') }}</span>
        @endunless
        <x-product-badge-overlay :product="$product" />
        <div class="contents [&_span]:!text-xs"><x-campaign-tags :product="$product" /></div>
        @if ($cartHint)
            <span class="pointer-events-none absolute bottom-2 start-2 end-16 line-clamp-1 bg-accent-600 px-1.5 py-0.5 text-xs font-medium text-white in-data-[view=list]:hidden">{{ $cartHint }}</span>
        @endif

        {{-- Quick add: one in-stock variant adds in one tap; several open a size picker. --}}
        @if ($buyable->count() === 1)
            <form action="{{ route('cart.add') }}" method="POST" class="absolute end-2 {{ $lift }} z-[3]">
                @csrf
                <input type="hidden" name="variant_id" value="{{ $buyable->first()->id }}">
                <input type="hidden" name="quantity" value="1">
                <button type="submit" aria-label="{{ __('Add to bag') }}" class="{{ $plus }}">
                    <svg aria-hidden="true" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></svg>
                </button>
            </form>
        @elseif ($buyable->count() > 1)
            <div x-data="{ open: false }" class="contents" @click.outside="open = false"
                 @keydown.escape="if (open) { open = false; $refs.toggle.focus() }">
                <button type="button" x-ref="toggle" @click="open = !open" :aria-expanded="open" aria-label="{{ __('Select size and add to bag') }}"
                        class="absolute end-2 {{ $lift }} z-[3] {{ $plus }}">
                    <svg aria-hidden="true" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></svg>
                </button>
                <div x-show="open" x-cloak x-transition.opacity
                     class="absolute end-2 bottom-14 z-[4] flex w-max max-w-[calc(100%-1rem)] flex-wrap gap-1 border border-brand-200 bg-white p-2 in-data-[view=list]:end-auto in-data-[view=list]:start-2 in-data-[view=list]:max-w-52">
                    @foreach ($buyable as $v)
                        <form action="{{ route('cart.add') }}" method="POST">
                            @csrf
                            <input type="hidden" name="variant_id" value="{{ $v->id }}">
                            <input type="hidden" name="quantity" value="1">
                            <button type="submit" class="min-h-11 min-w-11 border border-brand-200 px-2 text-meta text-brand-900 transition-colors hover:border-brand-900"
                                    @if ($v->color) aria-label="{{ trim($v->color.' '.$v->size) }}" title="{{ $v->color }}" @endif>
                                @if ($v->color_hex)<span aria-hidden="true" class="me-1 inline-block h-3 w-3 rounded-full ring-1 ring-black/15" style="background: {{ $v->color_hex }}"></span>@endif{{ $v->size ?: __('Add') }}
                            </button>
                        </form>
                    @endforeach
                </div>
            </div>
        @endif
    </div>

    <div class="flex min-w-0 flex-1 items-start gap-2 pt-3 in-data-[view=list]:pt-0">
        <div class="min-w-0 flex-1">
            @if ($detailed && $product->category?->name)
                <p class="text-meta text-brand-500">{{ $product->category->name }}</p>
            @endif
            <a href="{{ $url }}" class="block text-brand-900">
                {{-- Two lines, cut between words only (no ellipsis mid-word). --}}
                <h3 class="max-h-12 overflow-hidden text-[0.9375rem] font-medium leading-6" title="{{ $product->name }}">{{ $product->name }}</h3>
                <p class="mt-1 flex flex-wrap items-baseline gap-x-2 text-[0.9375rem] leading-6 fa-num">
                    @if ($product->hasDiscount())
                        <span class="font-semibold text-accent-600">{{ $product->formattedPrice() }}</span>
                        <del class="text-meta text-brand-500">{{ $product->formattedCompareAtPrice() }}</del>
                    @else
                        <span class="text-brand-700">{{ $product->formattedPrice() }}</span>
                    @endif
                </p>
            </a>
            <x-stoqs-promo-note :product="$product" class="!text-xs" />
            @if ($detailed && $product->totalStock() > 0 && $product->totalStock() <= 5)
                <p class="text-meta text-accent-700 fa-num">{{ __('Only') }} {{ \App\Support\Money::toPersianDigits((string) $product->totalStock()) }} {{ __('left') }}</p>
            @endif
        </div>
        @if ($detailed)
            @auth
                <form action="{{ route('wishlist.toggle', $product) }}" method="POST" class="shrink-0">
                    @csrf
                    <button type="submit" aria-label="{{ __('Add to wishlist') }}" class="grid h-11 w-11 place-items-center text-brand-500 transition-colors hover:text-accent-600">
                        <svg aria-hidden="true" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path d="M12 21s-7-4.5-9.5-8.5C.5 9 2 5.5 5.5 5.5 7.5 5.5 9 7 12 9c3-2 4.5-3.5 6.5-3.5 3.5 0 5 3.5 3 7C19 16.5 12 21 12 21z"/></svg>
                    </button>
                </form>
            @endauth
        @endif
    </div>
</article>
