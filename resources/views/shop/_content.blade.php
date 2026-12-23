{{-- Shared shop content: title, category chips, toolbar, filter sheet, product grid, and the
     live-AJAX filtering script. Included by both the /shop view and the `shop_products`
     page-builder block, so the shop can live inside a builder page. Reads $products,
     $categories, $activeCategory, $activeCollection, $sizes, $maxPrice from ShopController. --}}
    @php
        $heading = $activeCollection?->name ?? $activeCategory?->name ?? __('Shop');
        $description = $activeCollection?->description ?? $activeCategory?->description;
        $banner = $activeCollection?->image_path ?? $activeCategory?->image_path;
        $total = \App\Support\Money::toPersianDigits((string) $products->total());
        $filterCount = collect(['size', 'q', 'in_stock'])->filter(fn ($k) => request($k))->count() + (request('min') || request('max') ? 1 : 0);
        $hasFilters = $filterCount > 0;
        $keep = array_filter(request()->except(['category', 'collection', 'shelf', 'page']), fn ($v) => is_string($v) && $v !== '');
        $allActive = ! request('category') && ! request('collection') && ! request('shelf');
    @endphp

    <div class="section-y mx-auto max-w-7xl px-4 sm:px-6">

      {{-- AJAX swap target. Filter changes / sort changes / pagination clicks / category chips
           all stay inside this frame — the script at the bottom of this file fetches the next
           URL, extracts #shop-frame from the response, and replaces it in place. URL stays in
           sync via history.pushState. No full-page reload. --}}
      <div id="shop-frame" x-data="{ view: localStorage.getItem('shop_view') || 'grid', loading: false }"
           x-on:shop-loading.window="loading = true">

        @if ($banner)
            <div class="mb-6 aspect-[16/9] overflow-hidden rounded-[4px] bg-brand-100 md:aspect-[4/1]">
                <x-img :src="$banner" :alt="$heading" sizes="(min-width: 1280px) 1232px, 100vw" eager class="h-full w-full object-cover" />
            </div>
        @endif

        @if ($activeCollection || $activeCategory)
            <p class="text-meta text-brand-500">{{ $activeCollection ? __('Collection') : __('Category') }}</p>
        @endif
        <h1 class="h-page text-brand-900">{{ $heading }}</h1>

        @if ($description)
            <div class="mt-2 max-w-2xl" x-data="{ open: false, more: false }" x-init="$nextTick(() => more = $refs.text.scrollHeight > $refs.text.clientHeight + 1)">
                <p x-ref="text" class="line-clamp-3 text-[0.9375rem] leading-7 text-brand-600" :class="{ 'line-clamp-3': !open }">{{ $description }}</p>
                <button type="button" x-show="more" x-cloak @click="open = !open" :aria-expanded="open"
                        class="min-h-11 text-meta font-medium text-brand-900 underline underline-offset-4" x-text="open ? @js(__('Less')) : @js(__('More'))">{{ __('More') }}</button>
            </div>
        @endif

        {{-- Categories: real links, one scrollable row. --}}
        <nav aria-label="{{ __('Categories') }}" class="-mx-4 mt-4 sm:-mx-6">
            <ul data-category-chips class="flex gap-2 overflow-x-auto px-4 py-1 [scrollbar-width:none] sm:px-6 [&::-webkit-scrollbar]:hidden">
                <li class="flex-none"><a href="{{ route('shop.index', $keep) }}" class="chip" @if ($allActive) aria-current="page" @endif>{{ __('All') }}</a></li>
                @foreach ($categories as $category)
                    <li class="flex-none"><a href="{{ route('shop.index', ['category' => $category->slug] + $keep) }}" class="chip"
                            @if (request('category') === $category->slug) aria-current="page" @endif>{{ $category->name }}</a></li>
                @endforeach
            </ul>
        </nav>

        {{-- Toolbar --}}
        <div class="mt-4 flex flex-wrap items-center gap-2 border-y border-brand-200 py-2">
            <button type="button" id="filter-toggle" aria-haspopup="dialog" aria-controls="filter-drawer" aria-expanded="false" class="chip">
                <svg aria-hidden="true" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path d="M4 7h10M18 7h2M4 17h2M10 17h10"/><circle cx="16" cy="7" r="2"/><circle cx="8" cy="17" r="2"/></svg>
                {{ __('Filter') }}
                @if ($filterCount > 0)
                    <span class="grid h-5 min-w-5 place-items-center rounded-full bg-accent-600 px-1 text-xs font-bold text-white fa-num">{{ \App\Support\Money::toPersianDigits((string) $filterCount) }}</span>
                @endif
            </button>
            <form action="{{ route('shop.index') }}" method="GET" id="sort-form" class="min-w-0">
                @foreach (request()->except('sort', 'page') as $k => $v)
                    <input type="hidden" name="{{ $k }}" value="{{ $v }}">
                @endforeach
                <label class="sr-only" for="shop-sort">{{ __('Sort') }}</label>
                <select id="shop-sort" name="sort" onchange="document.getElementById('sort-form').requestSubmit()"
                        class="min-h-11 max-w-full cursor-pointer border border-brand-200 bg-transparent px-2 text-meta text-brand-900">
                    <option value="" @selected(! request('sort'))>{{ __('Recommended') }}</option>
                    <option value="newest" @selected(request('sort') === 'newest')>{{ __('Newest') }}</option>
                    <option value="price_asc" @selected(request('sort') === 'price_asc')>{{ __('Price: Low to High') }}</option>
                    <option value="price_desc" @selected(request('sort') === 'price_desc')>{{ __('Price: High to Low') }}</option>
                    <option value="popular" @selected(request('sort') === 'popular')>{{ __('Most Viewed') }}</option>
                    <option value="bestseller" @selected(request('sort') === 'bestseller')>{{ __('Best Selling') }}</option>
                </select>
            </form>
            <p class="order-last basis-full text-meta text-brand-600 fa-num sm:order-none sm:ms-auto sm:basis-auto">{{ $total }} {{ __('products') }}</p>
            <div class="ms-auto sm:ms-0">
                <div class="flex border border-brand-200">
                    <button type="button" @click="view = 'grid'; localStorage.setItem('shop_view', 'grid')" :aria-pressed="view === 'grid'"
                            :class="view === 'grid' ? 'bg-brand-900 text-white' : 'text-brand-500'"
                            class="grid h-11 w-11 place-items-center" aria-label="{{ __('Grid view') }}">
                        <svg aria-hidden="true" class="h-4 w-4" fill="currentColor" viewBox="0 0 16 16"><path d="M1 2.5A1.5 1.5 0 0 1 2.5 1h3A1.5 1.5 0 0 1 7 2.5v3A1.5 1.5 0 0 1 5.5 7h-3A1.5 1.5 0 0 1 1 5.5zm8 0A1.5 1.5 0 0 1 10.5 1h3A1.5 1.5 0 0 1 15 2.5v3A1.5 1.5 0 0 1 13.5 7h-3A1.5 1.5 0 0 1 9 5.5zm-8 8A1.5 1.5 0 0 1 2.5 9h3A1.5 1.5 0 0 1 7 10.5v3A1.5 1.5 0 0 1 5.5 15h-3A1.5 1.5 0 0 1 1 13.5zm8 0A1.5 1.5 0 0 1 10.5 9h3a1.5 1.5 0 0 1 1.5 1.5v3a1.5 1.5 0 0 1-1.5 1.5h-3A1.5 1.5 0 0 1 9 13.5z"/></svg>
                    </button>
                    <button type="button" @click="view = 'list'; localStorage.setItem('shop_view', 'list')" :aria-pressed="view === 'list'"
                            :class="view === 'list' ? 'bg-brand-900 text-white' : 'text-brand-500'"
                            class="grid h-11 w-11 place-items-center" aria-label="{{ __('List view') }}">
                        <svg aria-hidden="true" class="h-4 w-4" fill="currentColor" viewBox="0 0 16 16"><path fill-rule="evenodd" d="M2.5 12a.5.5 0 0 1 .5-.5h10a.5.5 0 0 1 0 1H3a.5.5 0 0 1-.5-.5m0-4a.5.5 0 0 1 .5-.5h10a.5.5 0 0 1 0 1H3a.5.5 0 0 1-.5-.5m0-4a.5.5 0 0 1 .5-.5h10a.5.5 0 0 1 0 1H3a.5.5 0 0 1-.5-.5"/></svg>
                    </button>
                </div>
            </div>
        </div>

        {{-- Active filters: each chip removes one. --}}
        @if ($hasFilters)
            @php($x = '<svg aria-hidden="true" class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M6 18L18 6M6 6l12 12"/></svg>')
            <div class="mt-3 flex flex-wrap gap-2">
                @if (request('q'))
                    <a href="{{ request()->fullUrlWithQuery(['q' => null, 'page' => null]) }}" class="chip">{{ __('Search') }}: {{ request('q') }} {!! $x !!}</a>
                @endif
                @if (request('size'))
                    <a href="{{ request()->fullUrlWithQuery(['size' => null, 'page' => null]) }}" class="chip">{{ __('Size') }}: {{ request('size') }} {!! $x !!}</a>
                @endif
                @if (request('min') || request('max'))
                    <a href="{{ request()->fullUrlWithQuery(['min' => null, 'max' => null, 'page' => null]) }}" class="chip !whitespace-normal fa-num">
                        {{ __('Price') }}: {{ request('min') ? __('From').' '.\App\Support\Money::toman((int) request('min')) : '' }} {{ request('max') ? __('to').' '.\App\Support\Money::toman((int) request('max')) : '' }} {!! $x !!}
                    </a>
                @endif
                @if (request()->boolean('in_stock'))
                    <a href="{{ request()->fullUrlWithQuery(['in_stock' => null, 'page' => null]) }}" class="chip">{{ __('In Stock') }} {!! $x !!}</a>
                @endif
                <a href="{{ route('shop.index', array_filter(['category' => request('category'), 'collection' => request('collection')]) + $keep) }}"
                   class="inline-flex min-h-11 items-center px-2 text-meta text-brand-600 underline underline-offset-4">{{ __('Clear All') }}</a>
            </div>
        @endif

        {{-- Filter sheet (every width). Opened and closed by app.js. --}}
        <div id="filter-backdrop" class="fixed inset-0 z-[55] hidden bg-brand-900/40"></div>
        <aside id="filter-drawer" role="dialog" aria-modal="true" aria-labelledby="filter-title"
               class="invisible fixed inset-y-0 start-0 z-[60] w-[min(24rem,100%)] bg-paper transition-[transform,visibility] duration-200 motion-reduce:transition-none ltr:-translate-x-full rtl:translate-x-full data-[open]:visible data-[open]:!translate-x-0">
            <form action="{{ route('shop.index') }}" method="GET" data-filter-form class="flex h-full flex-col">
                <div class="flex items-center justify-between border-b border-brand-200 px-5 py-2">
                    <h2 id="filter-title" class="text-base font-bold text-brand-900">{{ __('Filters') }}</h2>
                    <button type="button" data-filter-close aria-label="{{ __('Close') }}" class="-me-3 grid h-11 w-11 place-items-center text-brand-600">
                        <svg aria-hidden="true" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>

                <div class="min-h-0 flex-1 space-y-6 overflow-y-auto overscroll-contain p-5">
                    @foreach (['category', 'collection', 'shelf', 'sort'] as $k)
                        @if (request($k))
                            <input type="hidden" name="{{ $k }}" value="{{ request($k) }}">
                        @endif
                    @endforeach

                    <div>
                        <label for="shop-q" class="mb-2 block text-sm font-semibold text-brand-900">{{ __('Search') }}</label>
                        <div class="relative" data-search-autocomplete>
                            <input id="shop-q" type="search" name="q" value="{{ request('q') }}" placeholder="{{ __('Product name...') }}" autocomplete="off"
                                   class="min-h-11 w-full border border-brand-300 bg-white px-3 text-base placeholder:text-brand-500">
                            <ul id="search-suggestions" class="absolute inset-x-0 top-full z-10 mt-1 hidden border border-brand-200 bg-white"></ul>
                        </div>
                    </div>

                    <fieldset>
                        <legend class="mb-2 text-sm font-semibold text-brand-900">{{ __('Size') }}</legend>
                        <div class="flex flex-wrap gap-2">
                            @foreach ($sizes as $size)
                                <label class="cursor-pointer">
                                    <input type="radio" name="size" value="{{ $size }}" class="peer sr-only" @checked(request('size') === $size)>
                                    <span class="chip min-w-12 peer-checked:!border-accent-600 peer-checked:!text-accent-700 peer-checked:shadow-[inset_0_0_0_1px_var(--color-accent-600)] peer-focus-visible:outline-2 peer-focus-visible:outline-accent-600">{{ $size }}</span>
                                </label>
                            @endforeach
                        </div>
                    </fieldset>

                    @php($_maxRange = (int) ($maxPrice ?? 5000000))
                    @php($thumb = '[&::-webkit-slider-thumb]:pointer-events-auto [&::-webkit-slider-thumb]:appearance-none [&::-webkit-slider-thumb]:h-11 [&::-webkit-slider-thumb]:w-11 [&::-webkit-slider-thumb]:rounded-full [&::-webkit-slider-thumb]:border-[11px] [&::-webkit-slider-thumb]:border-solid [&::-webkit-slider-thumb]:border-transparent [&::-webkit-slider-thumb]:bg-brand-900 [&::-webkit-slider-thumb]:bg-clip-padding [&::-webkit-slider-thumb]:cursor-grab [&::-moz-range-thumb]:pointer-events-auto')
                    <fieldset x-data="{
                        min: {{ (int) (request('min') ?: 0) }},
                        max: {{ (int) (request('max') ?: $_maxRange) }},
                        top: {{ $_maxRange }},
                        format(n) { return Number(n).toLocaleString('{{ app()->getLocale() === 'fa' ? 'fa-IR' : 'en-US' }}'); }
                    }">
                        <legend class="mb-2 text-sm font-semibold text-brand-900">{{ __('Price Range (Toman)') }}</legend>
                        <p class="text-meta text-brand-600 fa-num" aria-live="polite">{{ __('From') }} <span x-text="format(min)"></span> {{ __('to') }} <span x-text="format(max)"></span> {{ __('Toman') }}</p>
                        <div class="relative h-11">
                            <div class="absolute inset-x-0 top-1/2 h-0.5 -translate-y-1/2 bg-brand-200"></div>
                            <div class="absolute top-1/2 h-0.5 -translate-y-1/2 bg-brand-900"
                                 :style="`inset-inline-start:${min / top * 100}%;inset-inline-end:${(top - max) / top * 100}%`"></div>
                            <input type="range" x-model.number="min" @input="if (min > max) min = max" min="0" max="{{ $_maxRange }}" step="10000" aria-label="{{ __('Minimum price') }}"
                                   class="pointer-events-none absolute inset-0 h-11 w-full appearance-none bg-transparent {{ $thumb }}">
                            <input type="range" x-model.number="max" @input="if (max < min) max = min" min="0" max="{{ $_maxRange }}" step="10000" aria-label="{{ __('Maximum price') }}"
                                   class="pointer-events-none absolute inset-0 h-11 w-full appearance-none bg-transparent {{ $thumb }}">
                        </div>
                        {{-- Submit min/max only when narrowed from the full range,
                             so an untouched slider doesn't add a phantom price filter. --}}
                        <input type="hidden" name="min" :value="min > 0 ? min : ''" value="{{ request('min') }}">
                        <input type="hidden" name="max" :value="max < top ? max : ''" value="{{ request('max') }}">
                    </fieldset>

                    <label class="flex min-h-11 cursor-pointer items-center gap-3 text-[0.9375rem] text-brand-900">
                        <input type="checkbox" name="in_stock" value="1" @checked(request()->boolean('in_stock')) class="h-5 w-5 accent-brand-900">
                        {{ __('In stock only') }}
                    </label>
                </div>

                <div class="flex gap-2 border-t border-brand-200 p-4 pb-[calc(1rem+env(safe-area-inset-bottom))]">
                    <button type="submit" data-shop-show class="btn-primary flex-1 fa-num">{{ __('Show :count products', ['count' => $total]) }}</button>
                    <a href="{{ route('shop.index', array_filter(['category' => request('category'), 'collection' => request('collection')]) + $keep) }}" class="btn-secondary">{{ __('Clear') }}</a>
                </div>
            </form>
        </aside>

        {{-- Results --}}
        <h2 class="sr-only">{{ __('Products') }}</h2>

        {{-- Skeleton while navigating --}}
        <div x-show="loading" x-cloak aria-hidden="true" class="mt-6 grid grid-cols-2 gap-x-3 gap-y-8 sm:gap-x-5 lg:grid-cols-3 xl:grid-cols-4">
            @for ($i = 0; $i < 8; $i++)
                <div class="animate-pulse motion-reduce:animate-none">
                    <div class="aspect-[3/4] bg-brand-100"></div>
                    <div class="mt-3 h-3 w-3/4 bg-brand-100"></div>
                    <div class="mt-2 h-3 w-1/3 bg-brand-100"></div>
                </div>
            @endfor
        </div>

        <div x-show="!loading" class="mt-6">
            @if ($products->isEmpty())
                <x-empty-state
                    icon="search"
                    :title="__('No results found')"
                    :caption="__('Nothing matches these filters. Clear them or try a different search.')"
                    :cta="['label' => __('Clear Filters'), 'href' => route('shop.index')]">
                    <ul class="mt-6 flex flex-wrap justify-center gap-2">
                        @foreach ($categories as $category)
                            <li><a href="{{ route('shop.index', ['category' => $category->slug]) }}" class="chip">{{ $category->name }}</a></li>
                        @endforeach
                    </ul>
                </x-empty-state>
            @else
                <div data-view="grid" :data-view="view"
                     class="grid grid-cols-2 gap-x-3 gap-y-8 sm:gap-x-5 lg:grid-cols-3 xl:grid-cols-4 data-[view=list]:grid-cols-1 data-[view=list]:lg:grid-cols-2">
                    @foreach ($products as $product)
                        <x-product-card :product="$product" :eager="$loop->first && ! $banner" />
                    @endforeach
                </div>
                <div class="mt-10 [&_a]:min-h-11 [&_a]:min-w-11 [&_span[aria-current]]:min-h-11 [&_span[aria-current]]:min-w-11">{{ $products->links('vendor.pagination.chiaco') }}</div>
            @endif
        </div>

      </div>{{-- /shop-frame (AJAX swap target) --}}

        {{-- Scroll-to-top --}}
        <button x-data="{ visible: false }" x-init="window.addEventListener('scroll', () => visible = window.scrollY > 600)" x-show="visible" x-cloak
                @click="window.scrollTo({ top: 0, behavior: 'smooth' })"
                class="fixed bottom-[calc(4.5rem+env(safe-area-inset-bottom))] start-4 z-20 grid h-11 w-11 place-items-center rounded-full bg-brand-900 text-white xl:bottom-6 xl:start-6" style="margin-bottom: var(--bf-lift, 0px)" aria-label="{{ __('Back to top') }}">
            <svg aria-hidden="true" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M5 15l7-7 7 7"/></svg>
        </button>
    </div>

@push('head')
<script defer>
    // AJAX live filter for /shop (and /gift, which reuses the same #shop-frame
    // contract). On any in-frame form submit / select change / link click that
    // would normally reload the page, we fetch the target URL and swap just
    // the #shop-frame content. URL stays in sync via history.pushState. If
    // anything goes wrong we fall through to a real navigation.
    (function () {
        const FRAME = 'shop-frame';

        function triggerLoading() { window.dispatchEvent(new CustomEvent('shop-loading')); }

        async function swapTo(url, push = true) {
            triggerLoading();
            try {
                const res = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' } });
                if (! res.ok) throw new Error('http ' + res.status);
                const html = await res.text();
                const doc = new DOMParser().parseFromString(html, 'text/html');
                const next = doc.getElementById(FRAME);
                const current = document.getElementById(FRAME);
                if (! next || ! current) throw new Error('no frame in response');
                current.replaceWith(next);
                if (push) history.pushState({}, '', url);
                window.scrollTo({ top: 0, behavior: 'smooth' });
                window.dispatchEvent(new CustomEvent('shop-swapped'));
            } catch (e) {
                // Fallback: a real navigation. Better than a stuck screen.
                window.location.href = url;
            }
        }

        function inFrame(el) {
            const frame = document.getElementById(FRAME);
            return frame && frame.contains(el);
        }

        // Form submits (filter rail, sort form) — read action + serialise GET params.
        document.addEventListener('submit', function (e) {
            const form = e.target.closest('form');
            if (! form || ! inFrame(form)) return;
            if ((form.method || 'get').toLowerCase() !== 'get') return;
            e.preventDefault();
            const params = new URLSearchParams(new FormData(form));
            const action = form.getAttribute('action') || window.location.pathname;
            // Strip empty values so the URL stays clean.
            for (const [k, v] of [...params]) if (v === '' || v === null) params.delete(k);
            const qs = params.toString();
            swapTo(qs ? `${action}?${qs}` : action);
        }, true);

        // Link clicks that stay within the same path (pagination, active-pill ×,
        // «clear all» button) — preventDefault and swap.
        document.addEventListener('click', function (e) {
            const link = e.target.closest('a[href]');
            if (! link || ! inFrame(link)) return;
            if (link.target === '_blank' || e.metaKey || e.ctrlKey || e.shiftKey) return;
            const href = link.getAttribute('href');
            // Only intercept same-host links to /shop or /gift (or whatever path
            // the current frame lives on).
            try {
                const url = new URL(href, window.location.href);
                if (url.host !== window.location.host) return;
                if (! url.pathname.startsWith(window.location.pathname.split('?')[0]) &&
                    url.pathname !== window.location.pathname) {
                    // Different path entirely — let the browser handle it.
                    return;
                }
            } catch (_) { return; }
            e.preventDefault();
            swapTo(href);
        });

        // Back/forward — re-fetch and swap.
        window.addEventListener('popstate', function () {
            swapTo(window.location.href, false);
        });
    })();
</script>
@endpush
