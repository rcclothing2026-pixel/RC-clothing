@php([$label, $unit, $min, $max, $start] = $sliders[$key])
<div class="mt-4">
    <label for="{{ $id }}" class="block text-meta text-brand-700">{{ $label }} <span class="text-brand-500">({{ $unit }})</span></label>
    <div class="mt-1 flex items-center gap-3">
        <input type="range" min="{{ $min }}" max="{{ $max }}" step="1" aria-label="{{ $label }}" class="min-h-11 min-w-0 flex-1 accent-accent-600"
               :value="value({{ $key }}, {{ $start }})" @input="{{ $key }} = num($el.value)" @pointerup="{{ $key }} = num($el.value)">
        <input type="text" id="{{ $id }}" x-model="{{ $key }}" @blur="{{ $key }} = num({{ $key }})" @change="{{ $key }} = num({{ $key }})" inputmode="numeric" autocomplete="off" placeholder="{{ $fa($start) }}" class="{{ $field }}">
    </div>
</div>
