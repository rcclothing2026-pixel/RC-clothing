@if ($guide->image_path)
    <x-img :src="$guide->image_path" :alt="$guide->name" sizes="(min-width: 672px) 640px, 100vw" class="mb-3 w-full" />
@endif
@if (trim((string) $guide->content) !== '')
    <div class="size-guide-content -mx-1 overflow-x-auto px-1 text-sm leading-7 text-brand-700">
        {!! $guide->content !!}
    </div>
@endif
