<div class="sa-step" x-show="step === 1 && need?.ask === 'body'">
    <h3 x-ref="step1_body" tabindex="-1" class="{{ $heading }}">{{ __('Your height and weight') }}</h3>
    @include('product.size-advisor._slider', ['key' => 'height', 'id' => 'advisor-height'])
    @include('product.size-advisor._slider', ['key' => 'weight', 'id' => 'advisor-weight'])
    @include('product.size-advisor._cut', ['label' => __('Body type')])
    <p x-show="error" x-text="error" role="alert" class="{{ $error }}"></p>
    <button type="button" data-advisor-next @click="next()" class="btn-primary mt-5 w-full">{{ __('Continue') }}</button>
</div>
