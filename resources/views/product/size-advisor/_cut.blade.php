<span class="mt-5 block text-meta text-brand-700">{{ $label }}</span>
<div role="group" aria-label="{{ $label }}" class="mt-1 flex gap-2">
    <button type="button" class="chip flex-1" :aria-pressed="body === 'male'" @click="setBody('male')">{{ __('Men') }}</button>
    <button type="button" class="chip flex-1" :aria-pressed="body === 'female'" @click="setBody('female')">{{ __('Women') }}</button>
</div>
