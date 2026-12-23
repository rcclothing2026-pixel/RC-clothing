@php($categories = \App\Support\Blocks\BlockData::categories($data))
@php($contain = ($data['fit'] ?? 'cover') === 'contain')
@php($layout = ($data['layout'] ?? 'wrap') === 'marquee' ? 'marquee' : 'wrap')
{{-- Unless the admin set a column count, pick the one that leaves no half-empty row. --}}
@php($cols = (int) ($data['columns_desktop'] ?? ($categories->count() % 4 && $categories->count() % 3 === 0 ? 3 : 4)))
@php($colsClass = $cols <= 3 ? 'md:grid-cols-3' : 'md:grid-cols-3 lg:grid-cols-4')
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
        @else
            <div class="grid grid-cols-2 gap-3 md:gap-4 {{ $colsClass }}">
                @foreach ($categories as $category)
                    <x-category-tile :category="$category" :contain="$contain" />
                @endforeach
            </div>
        @endif
    </section>
@endif
