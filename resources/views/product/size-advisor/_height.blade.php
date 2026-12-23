<div class="sa-step" x-show="step === 1 && need?.ask === 'height'">
    <h3 x-ref="step1_height" tabindex="-1" class="{{ $heading }}">{{ __('Your height') }}</h3>
    @include('product.size-advisor._slider', ['key' => 'height', 'id' => 'advisor-only-height'])
    <p x-show="error" x-text="error" role="alert" class="{{ $error }}"></p>
    <button type="button" data-advisor-next @click="submit()" class="btn-primary mt-5 w-full">{{ __('Show my size') }}</button>
</div>
