@extends('layouts.app')

@section('title', 'بسته‌ها و ست‌ها | Racket Club')
@section('meta_description', app()->getLocale() === 'en'
    ? 'Racket Club bundles and sets: several pieces together for less than buying them one by one.'
    : 'بسته‌ها و ست‌های راکت کلاب؛ چند محصول با هم، ارزان‌تر از خرید تکی.')

@section('content')
    <div class="section-y mx-auto max-w-7xl px-4 sm:px-6">
        <h1 class="h-page text-brand-900">{{ __('Bundles and sets') }}</h1>
        <p class="mt-2 max-w-2xl text-[0.9375rem] leading-7 text-brand-600">{{ __('Several products together, for less than buying them one by one. Set discounts apply automatically in the cart.') }}</p>

        @if ($bundles->isNotEmpty())
            <h2 class="h-section mt-10 mb-5 text-brand-900">{{ __('Bundles') }}</h2>
            <div class="grid grid-cols-2 gap-x-3 gap-y-8 sm:gap-x-5 lg:grid-cols-3 xl:grid-cols-4">
                @foreach ($bundles as $item)
                    <x-product-card :product="$item" :eager="$loop->first" />
                @endforeach
            </div>
        @endif

        @if ($sets)
            <h2 class="h-section mt-12 mb-5 text-brand-900 md:mt-20">{{ __('Sets') }}</h2>
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($sets as $set)
                    <a href="{{ $set['url'] }}" class="group flex gap-4 border border-brand-200 p-3 transition-colors hover:border-brand-900">
                        <div class="h-28 w-20 shrink-0 bg-brand-100">
                            @if ($img = \App\Support\Campaigns::setImage($set))
                                <x-img :src="$img" :alt="$set['name']" sizes="80px" :eager="$loop->first && $bundles->isEmpty()" class="h-full w-full object-cover" />
                            @endif
                        </div>
                        <div class="min-w-0">
                            <p class="font-semibold text-brand-900">{{ $set['name'] }}</p>
                            <p class="mt-1 text-sm leading-6 text-brand-600">{{ $set['text'] }}</p>
                            @if ($set['starts'])
                                <span class="mt-2 inline-block text-meta text-brand-500 fa-num">{{ $set['starts'] }}</span>
                            @endif
                        </div>
                    </a>
                @endforeach
            </div>
        @endif

        @if ($bundles->isEmpty() && ! $sets)
            <p class="mt-10 text-brand-600">{{ __('No bundle or set is active right now.') }}</p>
            <a href="{{ route('shop.index') }}" class="btn-secondary mt-4">{{ __('Go to the shop') }}</a>
        @endif
    </div>
@endsection
