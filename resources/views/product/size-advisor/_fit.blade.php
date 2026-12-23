<div class="sa-step" x-show="step === 2">
    <h3 x-ref="step2" tabindex="-1" class="{{ $heading }}">{{ __('A couple of quick questions') }}</h3>
    <div x-show="need?.fit">
        <span class="mt-4 block text-meta text-brand-700">{{ __('How do you like it to fit?') }}</span>
        <div role="group" aria-label="{{ __('How do you like it to fit?') }}" class="mt-1 flex gap-2">
            @foreach (['snug' => __('Snug'), 'regular' => __('Regular'), 'loose' => __('Loose')] as $key => $label)
                <button type="button" class="chip flex-1" :aria-pressed="fit === '{{ $key }}'" @click="fit = '{{ $key }}'">{{ $label }}</button>
            @endforeach
        </div>
    </div>
    <div x-show="need?.layers">
        <span class="mt-4 block text-meta text-brand-700">{{ __('Will you wear a thick layer under it?') }}</span>
        <div role="group" aria-label="{{ __('Will you wear a thick layer under it?') }}" class="mt-1 flex gap-2">
            <button type="button" class="chip flex-1" :aria-pressed="layers" @click="layers = true">{{ __('Yes') }}</button>
            <button type="button" class="chip flex-1" :aria-pressed="! layers" @click="layers = false">{{ __('No') }}</button>
        </div>
    </div>
    @foreach (['chest' => __('I know my chest'), 'waist' => __('I know my waist'), 'hip' => __('I know my hips'), 'inseam' => __('I know my inside leg')] as $key => $label)
        <div x-show="need?.measures.includes('{{ $key }}')" class="mt-4">
            <label for="advisor-{{ $key }}" class="block text-meta text-brand-700">{{ $label }} <span class="text-brand-500">{{ __('(cm, optional)') }}</span></label>
            <input type="text" id="advisor-{{ $key }}" x-model="{{ $key }}" @keydown.enter="submit()" inputmode="numeric" autocomplete="off" class="{{ $field }} mt-1">
        </div>
    @endforeach
    <p x-show="error" x-text="error" role="alert" class="{{ $error }}"></p>
    <button type="button" data-advisor-next @click="submit()" class="btn-primary mt-5 w-full">{{ __('Show my size') }}</button>
    <button type="button" @click="go(1)" class="{{ $link }} mt-1">{{ __('Back') }}</button>
</div>
