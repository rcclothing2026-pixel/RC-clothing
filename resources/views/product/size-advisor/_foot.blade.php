<div class="sa-step" x-show="step === 1 && need?.ask === 'foot'">
    <h3 x-ref="step1_foot" tabindex="-1" class="{{ $heading }}">{{ __('Your foot length') }}</h3>
    {{-- The second way shows only when brand tables exist. --}}
    <div x-show="hasBrands()" role="group" aria-label="{{ __('How to find your size') }}" class="mt-3 flex gap-2">
        <button type="button" class="chip min-w-0 flex-1 !whitespace-normal" :aria-pressed="footMode === 'cm'" @click="footMode = 'cm'; error = ''">{{ __('I know my foot length') }}</button>
        <button type="button" class="chip min-w-0 flex-1 !whitespace-normal" :aria-pressed="footMode === 'shoe'" @click="footMode = 'shoe'; error = ''">{{ __('I know my size in another shoe') }}</button>
    </div>
    <div x-show="footMode === 'cm'">
        <label for="advisor-foot" class="mt-3 block text-meta text-brand-700">{{ __('Foot length') }} <span class="text-brand-500">{{ __('(cm)') }}</span></label>
        <input type="text" id="advisor-foot" x-model="foot" @keydown.enter="submit()" inputmode="decimal" autocomplete="off" class="{{ $field }} mt-1">
        <p class="mt-2 text-meta text-brand-500">{{ __('Stand on paper with your heel against a wall and measure to the tip of your longest toe.') }}</p>
    </div>
    <div x-show="footMode === 'shoe'">
        @include('product.size-advisor._cut', ['label' => __('Shoe range')])
        <label for="advisor-brand" class="mt-3 block text-meta text-brand-700">{{ __('Shoe brand') }}</label>
        <select id="advisor-brand" x-model="brand" @change="shoeSize = ''" :disabled="! body" class="mt-1 min-h-11 w-full border border-brand-300 bg-white px-3 text-base">
            <option value="">{{ __('Choose') }}</option>
            <template x-for="b in brandList()" :key="b.id"><option :value="b.id" :selected="b.id === brand" x-text="b.label"></option></template>
        </select>
        <label for="advisor-shoe" class="mt-3 block text-meta text-brand-700">{{ __('EU size') }}</label>
        <select id="advisor-shoe" x-model="shoeSize" :disabled="! brand" class="mt-1 min-h-11 w-full border border-brand-300 bg-white px-3 text-base">
            <option value="">{{ __('Choose') }}</option>
            <template x-for="s in shoeSizes()" :key="s"><option :value="s" :selected="s === shoeSize" x-text="num(s)"></option></template>
        </select>
    </div>
    <p x-show="error" x-text="error" role="alert" class="{{ $error }}"></p>
    <button type="button" data-advisor-next @click="submit()" class="btn-primary mt-5 w-full">{{ __('Show my size') }}</button>
</div>
