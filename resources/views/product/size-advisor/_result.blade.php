<div x-show="step === 3">
    <h3 x-ref="step3" tabindex="-1" class="text-center text-meta text-brand-500">{{ $sizes->count() > 1 ? __('Suggested size for this item') : __('One-size item') }}</h3>
    <p data-advisor-result class="text-center font-bold text-brand-900 {{ $sizes->count() > 1 ? 'text-5xl leading-tight' : 'mt-1 text-2xl' }}" dir="auto" x-text="headline()"></p>
    <p class="mt-2 text-sm leading-7 text-brand-700" x-text="reason()" aria-live="polite"></p>
    <ul x-show="result?.rows.length > 1" class="mt-3 border-t border-brand-200">
        <template x-for="row in result?.rows ?? []" :key="row.size">
            <li class="flex items-center justify-between gap-3 border-b border-brand-200 py-2 text-sm" :class="row.size === result.size ? 'font-bold text-brand-900' : 'text-brand-700'">
                <bdi x-text="row.size"></bdi>
                <span class="text-end" x-text="roomText(row)"></span>
            </li>
        </template>
    </ul>
    <button type="button" x-show="fromShoe" @click="measureFoot()" class="{{ $link }} mt-2">{{ __('I will measure my foot (more accurate)') }}</button>
    <p x-show="soldOut" role="alert" class="{{ $error }}" x-text="soldOutText()"></p>
    <button type="button" data-advisor-select x-show="pick" @click="choose(pick)" class="mt-4 w-full" :class="doubtful() ? 'btn-secondary' : 'btn-primary'" x-text="result && selectLabel()"></button>
    <button type="button" data-advisor-notify x-show="canNotify" @click="choose(result.size)" class="btn-secondary mt-4 w-full">{{ __('Tell me when it is back') }}</button>
    <button type="button" @click="go(1)" class="{{ $link }} mt-1">{{ __('Edit measurements') }}</button>
</div>
