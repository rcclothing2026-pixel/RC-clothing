{{-- «Find my size»: the dialog. Logic in resources/js/size-advisor.js, one partial per step. --}}
@php
    $fa = fn ($n) => \App\Support\Money::toPersianDigits((string) $n);
    $advisorConfig = [
        'chart' => $guide->chart,
        'rules' => $advisorRules,
        'sizes' => $sizes->values(),
        'fa' => app()->getLocale() === 'fa',
        't' => [
            'errMissing' => __('Set your height and weight with the sliders or type them in.'),
            'errHeight' => __('Set your height with the slider or type it in.'),
            'errRange' => __('Height must be 140 to 210 cm and weight 35 to 160 kg.'),
            'errMeasure' => __('Enter a :measure between :min and :max cm, or leave it empty.'),
            'errFoot' => __('Enter a foot length between 20 and 33 cm.'),
            'errShoe' => __('Choose the brand and size of a shoe you wear.'),
            'measures' => ['chest' => __('chest'), 'waist' => __('waist'), 'hip' => __('hips'), 'height' => __('height'), 'foot' => __('foot length'), 'inseam' => __('inside leg')],
            'parts' => ['chest' => __('chest'), 'waist' => __('waist'), 'hip' => __('hips'), 'height' => __('height'), 'foot' => __('foot length')],
            'comma' => __(', '),
            'estimated' => __('From your height and weight, we estimate your :measure at about :value cm.'),
            'measured' => __('Based on your :measure of :value cm.'),
            'errBody' => __('Choose a body type: men or women.'),
            'errShoeNone' => __('We cannot suggest a size from that brand and size. Please measure your foot.'),
            'fromShoe' => __('Based on your :brand size :size. Brands fit differently, so this is approximate.'),
            'good_shoe' => __('We suggest size :size.'),
            'between_shoe' => __('You are between two sizes: we suggest the larger one, :size. The other option is :second.'),
            'good' => __('Size :size is the closest to you for a :fit fit.'),
            'good_plain' => __('Size :size is the closest to your measurements.'),
            'good_foot' => __('Size :size is the closest to your foot.'),
            'between' => __('You are between :small and :large. We suggest :size: take :small for a snugger fit, :large for a looser one.'),
            'between_plain' => __('You are between :small and :large. We suggest :size.'),
            'between_foot' => __('You are between :small and :large. We suggest :size.'),
            'too_big' => __('Even the largest size (:size) may be tight on you.'),
            'too_small' => __('Even the smallest size (:size) may be loose on you.'),
            'too_big_foot' => __('Even the largest size (:size) may be too small for you.'),
            'too_small_foot' => __('Even the smallest size (:size) may be too big for you.'),
            'too_big_height' => __('Even the largest size (:size) may be short on you.'),
            'too_small_height' => __('Even the smallest size (:size) may be long on you.'),
            'partial_too_big' => __('The largest size in the table (:size) may be tight on you. Other sizes are sold too, but the table has no measurements for them.'),
            'partial_too_small' => __('The smallest size in the table (:size) may be loose on you. Other sizes are sold too, but the table has no measurements for them.'),
            'partial_too_big_foot' => __('The largest size in the table (:size) may be too small for you. Other sizes are sold too, but the table has no measurements for them.'),
            'partial_too_small_foot' => __('The smallest size in the table (:size) may be too big for you. Other sizes are sold too, but the table has no measurements for them.'),
            'partial_too_big_height' => __('The largest size in the table (:size) may be short on you. Other sizes are sold too, but the table has no measurements for them.'),
            'partial_too_small_height' => __('The smallest size in the table (:size) may be long on you. Other sizes are sold too, but the table has no measurements for them.'),
            'one_good' => __('This item comes in one size and should fit you.'),
            'one_too_big' => __('This item comes in one size and may be too small for you.'),
            'one_too_small' => __('This item comes in one size and may be too big for you.'),
            'only_good' => __('We only have measurements for size :size. It should fit you.'),
            'only_too_big' => __('We only have measurements for size :size, and it may be too small for you.'),
            'only_too_small' => __('We only have measurements for size :size, and it may be too big for you.'),
            'legsShort' => __('The leg of size :size will be short on you.'),
            'legsLong' => __('The leg of size :size may need hemming.'),
            'oneFits' => __('It should fit you'),
            'oneTight' => __('Probably too small'),
            'oneLoose' => __('Probably too big'),
            'fits' => ['snug' => __('snug'), 'regular' => __('regular'), 'loose' => __('loose')],
            'tighter' => __('Tighter'),
            'ideal' => __('Good'),
            'looser' => __('Looser'),
            'tighter_foot' => __('Smaller'),
            'looser_foot' => __('Bigger'),
            'tighter_height' => __('Shorter'),
            'looser_height' => __('Longer'),
            'select' => __('Choose size :size'),
            'selectOne' => __('Choose this item'),
            'soldOut' => __('Size :size is sold out in the selected colour.'),
            'soldOutAll' => __('Size :size is sold out.'),
            'soldOutAlt' => __('Size :second is in stock and is your other option.'),
            'slightSnug' => __('a little snug'),
            'slightRoomy' => __('a little loose'),
            'slightSnug_foot' => __('a little small'),
            'slightRoomy_foot' => __('a little big'),
            'slightSnug_height' => __('a little short'),
            'slightRoomy_height' => __('a little long'),
            'layersIncluded' => __('Room for a thick layer underneath is included.'),
            'trackTight' => __('Tight'),
            'trackLoose' => __('Loose'),
            'trackTight_foot' => __('Small'),
            'trackLoose_foot' => __('Big'),
            'trackTight_height' => __('Short'),
            'trackLoose_height' => __('Long'),
            'recommended' => __('Our pick'),
            'previewNote' => __('This is only a preview. The button below still selects our suggested size (:size).'),
        ],
    ];
    $tabs = ['advisor' => __('Size advice'), 'chart' => __('Size chart')];
    $sliders = ['height' => [__('Height'), __('cm'), 140, 210, 170], 'weight' => [__('Weight'), __('kg'), 35, 160, 70]];
    $field = 'min-h-11 w-24 border border-brand-300 bg-white px-2 text-center text-base';
    $link = 'min-h-11 text-meta font-medium text-brand-900 underline underline-offset-4';
    $heading = 'text-sm font-semibold text-brand-900';
    $error = 'mt-3 text-sm font-medium text-accent-600';
@endphp
<template data-lazy="sizeAdvisor">
<div x-data="sizeAdvisor({{ \Illuminate\Support\Js::from($advisorConfig) }})" @open-size-advisor.window="show()" @keydown.escape.window="hide()" x-cloak>
    <div x-show="open" x-transition.opacity x-dialog="open" class="fixed inset-0 z-[60] flex items-end justify-center motion-reduce:!transition-none sm:items-center sm:p-4">
        <div @click="hide()" class="absolute inset-0 bg-brand-950/50"></div>
        <div role="dialog" aria-modal="true" aria-labelledby="size-advisor-title" class="sa-sheet relative z-10 flex h-[100dvh] w-full flex-col bg-white sm:h-[min(640px,88vh)] sm:max-w-[760px]">
            <div class="flex items-center justify-between gap-3 px-5 pt-3">
                <h2 id="size-advisor-title" class="text-base font-bold text-brand-900">{{ __('Find my size') }}</h2>
                <button type="button" data-close @click="hide()" class="-me-2 grid h-11 w-11 shrink-0 place-items-center text-2xl leading-none text-brand-600" aria-label="{{ __('Close') }}">&times;</button>
            </div>

            <div role="tablist" class="flex gap-6 border-b border-brand-200 px-5">
                @foreach ($tabs as $key => $label)
                    <button type="button" role="tab" id="size-tab-{{ $key }}" x-ref="tab_{{ $key }}" aria-controls="size-panel-{{ $key }}"
                            :aria-selected="tab === '{{ $key }}'" :tabindex="tab === '{{ $key }}' ? 0 : -1" @click="tab = '{{ $key }}'"
                            @keydown.arrow-left.prevent="switchTab('{{ $key === 'advisor' ? 'chart' : 'advisor' }}')" @keydown.arrow-right.prevent="switchTab('{{ $key === 'advisor' ? 'chart' : 'advisor' }}')"
                            :class="tab === '{{ $key }}' ? 'border-accent-600 text-brand-900' : 'border-transparent text-brand-500'"
                            class="-mb-px min-h-11 border-b-2 text-sm font-semibold">{{ $label }}</button>
                @endforeach
            </div>

            <div class="flex min-h-0 flex-1 flex-col sm:flex-row">
            {{-- One drawing for the whole dialog: every answer changes it, nothing reloads it. --}}
            <div x-show="tab === 'advisor'" class="sa-stage h-[min(230px,30dvh)] shrink-0 border-b border-brand-200 px-4 py-2 sm:h-auto sm:w-[300px] sm:border-b-0 sm:border-e sm:py-6">
                <div data-advisor-figure class="sa-figure sa-nocm h-full w-full" x-effect="draw($el)"></div>
            </div>
            <div x-ref="scroller" class="min-h-0 flex-1 overflow-y-auto overflow-x-hidden overscroll-contain px-5 pt-5 scroll-pb-24 sm:scroll-pb-0">
                <div id="size-panel-advisor" role="tabpanel" aria-labelledby="size-tab-advisor" x-show="tab === 'advisor'" :class="{ 'sa-back': back }">
                    <div class="sa-progress mb-4 flex gap-1.5" aria-hidden="true">
                        <span class="sa-seg"><i class="sa-full"></i></span>
                        <span class="sa-seg"><i :class="{ 'sa-full': step > 1 }"></i></span>
                    </div>
                    @include('product.size-advisor._body')
                    @include('product.size-advisor._height')
                    @include('product.size-advisor._foot')
                    @include('product.size-advisor._fit')
                    @include('product.size-advisor._result')

                    <div class="mt-4 border-t border-brand-200 pt-2 pb-[calc(1.25rem+env(safe-area-inset-bottom))]">
                        <p class="text-xs leading-6 text-brand-500">{{ __('These measurements stay on this device and are never sent to us.') }}</p>
                        <button type="button" x-show="saved" @click="clear()" class="{{ $link }}">{{ __('Clear') }}</button>
                    </div>
                </div>

                <div id="size-panel-chart" role="tabpanel" aria-labelledby="size-tab-chart" x-show="tab === 'chart'">
                    <div class="pb-5">
                        @include('product._size-guide')
                    </div>
                </div>
            </div>
            </div>
        </div>
    </div>
</div>
</template>
