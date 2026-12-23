@php($categories = \App\Support\Blocks\BlockData::withPhotos(\App\Support\Blocks\BlockData::categories($data)))
@php($contain = ($data['fit'] ?? 'cover') === 'contain')
@php($layout = ($data['layout'] ?? 'wrap') === 'marquee' ? 'marquee' : 'wrap')
{{-- Unless the admin set a column count, pick the one that leaves no half-empty row. --}}
@php($cols = (int) ($data['columns_desktop'] ?? ($categories->count() % 4 && $categories->count() % 3 === 0 ? 3 : 4)))
@php($colsMobile = (int) ($data['columns_mobile'] ?? 2))
@php($colsClass = ([3 => 'grid-cols-3', 4 => 'grid-cols-4'][$colsMobile] ?? 'grid-cols-2').' '
    .([3 => 'md:grid-cols-3', 5 => 'md:grid-cols-4 lg:grid-cols-5', 6 => 'md:grid-cols-4 lg:grid-cols-6', 7 => 'md:grid-cols-4 lg:grid-cols-7', 8 => 'md:grid-cols-4 lg:grid-cols-8'][$cols] ?? 'md:grid-cols-3 lg:grid-cols-4'))
@php($labelClass = ($colsMobile > 2 ? 'max-md:px-1.5 max-md:text-xs ' : '').($cols > 6 ? 'lg:text-sm' : ''))
@php($containerClass = match ($data['container'] ?? 'default') { 'wide' => 'max-w-screen-2xl', 'full' => 'max-w-none', default => 'max-w-7xl' })
@php($padClass = ($data['padding'] ?? 'md') === 'none' ? 'py-0' : 'section-y section-y-'.($data['padding'] ?? 'md'))
@php($speedPx = match ($data['speed'] ?? 'med') { 'slow' => 20, 'fast' => 80, default => 40 })
@php($marqueeId = 'cat-marquee-'.\Illuminate\Support\Str::random(6))
@if ($categories->isNotEmpty())
    <section class="mx-auto {{ $containerClass }} {{ $padClass }} px-4 sm:px-6">
        <div class="mb-4 flex items-baseline justify-between gap-4 md:mb-6">
            <h2 class="h-section text-brand-900">{{ ($data['heading'] ?? null) ?: __('Categories') }}</h2>
            <a href="{{ route('shop.index') }}" class="inline-flex min-h-11 shrink-0 items-center text-meta underline underline-offset-4">{{ __('View All') }}</a>
        </div>

        @if ($layout === 'marquee')
            {{-- Auto-scrolling row (app.js); items are doubled for a seamless loop. --}}
            <div class="relative">
            <div id="{{ $marqueeId }}" data-chiiaco-marquee data-speed-px="{{ $speedPx }}"
                 class="cursor-grab overflow-x-auto overscroll-x-contain [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                <div class="flex w-max gap-3 md:gap-4">
                    @for ($pass = 0; $pass < 2; $pass++)
                        @foreach ($categories as $category)
                            <x-category-tile :category="$category" :contain="$contain" sizes="16rem" class="w-[44vw] shrink-0 md:w-64"
                                             aria-hidden="{{ $pass === 1 ? 'true' : 'false' }}" tabindex="{{ $pass === 1 ? -1 : 0 }}" />
                        @endforeach
                    @endfor
                </div>
            </div>
                {{-- Prev / Next arrows. In RTL «next» visually points left
                     (matches the reading flow direction). --}}
                <button type="button" data-marquee-prev="{{ $marqueeId }}"
                        aria-label="{{ __('Previous') }}"
                        class="absolute start-2 top-1/2 z-10 hidden -translate-y-1/2 place-items-center rounded-full bg-white/95 text-brand-900 shadow-md ring-1 ring-brand-100 transition hover:bg-white sm:grid sm:h-10 sm:w-10">
                    <svg class="h-4 w-4 rtl:-scale-x-100" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="m15 18-6-6 6-6"/></svg>
                </button>
                <button type="button" data-marquee-next="{{ $marqueeId }}"
                        aria-label="{{ __('Next') }}"
                        class="absolute end-2 top-1/2 z-10 hidden -translate-y-1/2 place-items-center rounded-full bg-white/95 text-brand-900 shadow-md ring-1 ring-brand-100 transition hover:bg-white sm:grid sm:h-10 sm:w-10">
                    <svg class="h-4 w-4 rtl:-scale-x-100" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="m9 18 6-6-6-6"/></svg>
                </button>
            </div>
        @else
            <div class="grid gap-3 md:gap-4 {{ $colsClass }}">
                @foreach ($categories as $category)
                    <x-category-tile :category="$category" :contain="$contain" :label-class="$labelClass"
                                     sizes="(min-width: 1024px) {{ intdiv(100, max(1, $cols)) }}vw, (min-width: 768px) 33vw, {{ intdiv(100, max(1, $colsMobile)) }}vw" />
                @endforeach
            </div>
        @endif
    </section>
@endif
