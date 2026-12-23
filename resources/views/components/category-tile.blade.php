{{-- Large photo tile with the name on it. A category without its own photo
     borrows one from its newest product; with neither, a calm brand mark. --}}
@props(['category', 'contain' => false, 'sizes' => '(min-width: 768px) 25vw, 50vw', 'eager' => false, 'labelClass' => ''])
@php($img = $category->tilePhoto())
<a href="{{ route('shop.index', ['category' => $category->slug]) }}" {{ $attributes->merge(['class' => 'relative block aspect-[3/4] overflow-hidden rounded-card bg-brand-100']) }}>
    @if ($img)
        <x-img :src="$img" alt="" :sizes="$sizes" :eager="$eager" draggable="false" class="absolute inset-0 h-full w-full {{ $contain ? 'object-contain p-3' : 'object-cover' }}" />
    @else
        <img src="/brand/mark-navy.svg" alt="" aria-hidden="true" class="absolute inset-0 m-auto w-1/3 rounded-card opacity-40">
    @endif
    <span class="absolute inset-x-0 bottom-0 whitespace-normal bg-brand-950/70 px-3 py-2.5 text-[0.9375rem] font-semibold text-white {{ $labelClass }}">{{ $category->name }}</span>
</a>
