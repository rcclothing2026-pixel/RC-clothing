<div class="sa-step" x-show="step === 3">
    <h3 x-ref="step3" tabindex="-1" class="text-center text-meta text-brand-500">{{ $sizes->count() > 1 ? __('Suggested size for this item') : __('One-size item') }}</h3>
    <p data-advisor-result class="sa-pop text-center font-bold text-brand-900 {{ $sizes->count() > 1 ? 'text-5xl leading-tight' : 'mt-1 text-2xl' }}" dir="auto" x-text="headline()"></p>
    <p class="mt-2 text-sm leading-7 text-brand-700" x-text="reason()" aria-live="polite"></p>
    {{-- Tapping a size only previews it on the figure. --}}
    <div x-show="result?.rows.length > 1" class="mt-3">
        <div class="flex justify-between text-xs text-brand-500" aria-hidden="true">
            <span x-text="result && trackEnd('trackTight')"></span>
            <span x-text="result && trackEnd('trackLoose')"></span>
        </div>
        <ul class="border-t border-brand-200">
            <template x-for="row in result?.rows ?? []" :key="row.size">
                <li class="border-b border-brand-200">
                    <button type="button" data-advisor-size class="sa-row w-full px-2 py-2 text-sm" :class="row.size === result.size ? 'font-bold text-brand-900' : 'text-brand-700'"
                            :aria-pressed="shown() === row.size" @click="preview = row.size">
                        <span class="flex items-center justify-between gap-3">
                            <span class="flex items-center gap-2">
                                <bdi x-text="row.size"></bdi>
                                <span x-show="row.size === result.size" class="sa-badge" x-text="t.recommended"></span>
                            </span>
                            <span class="text-end" x-text="roomText(row)"></span>
                        </span>
                        <span class="sa-track" aria-hidden="true"><span class="sa-mover" :style="`--at: ${dot(row)}`"><span class="sa-dot"></span></span></span>
                    </button>
                </li>
            </template>
        </ul>
        <p x-show="preview && preview !== pick && pick" class="mt-2 text-xs leading-6 text-brand-500" x-text="pick && say('previewNote', { size: pick })"></p>
    </div>
    <button type="button" x-show="fromShoe" @click="measureFoot()" class="{{ $link }} mt-2">{{ __('I will measure my foot (more accurate)') }}</button>
    {{-- Phones: pinned to the bottom of the sheet, so choosing never needs a scroll. --}}
    <div data-advisor-actions class="sticky bottom-0 z-10 -mx-5 mt-2 bg-white px-5 pb-[calc(0.75rem+env(safe-area-inset-bottom))] pt-1 max-sm:border-t max-sm:border-brand-200 sm:static sm:mx-0 sm:px-0 sm:pb-0">
        <p x-show="soldOut" role="alert" class="{{ $error }}" x-text="soldOutText()"></p>
        <button type="button" data-advisor-select x-show="pick" @click="choose(pick)" class="mt-2 w-full" :class="doubtful() ? 'btn-secondary' : 'btn-primary'" x-text="result && selectLabel()"></button>
        <button type="button" data-advisor-notify x-show="canNotify" @click="choose(result.size)" class="btn-secondary mt-2 w-full">{{ __('Tell me when it is back') }}</button>
    </div>
    <button type="button" @click="go(1)" class="{{ $link }} mt-1">{{ __('Edit measurements') }}</button>
</div>
