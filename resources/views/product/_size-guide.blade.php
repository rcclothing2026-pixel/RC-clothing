@if ($guide->image_path)
    <x-img :src="$guide->image_path" :alt="__('Size Guide')" sizes="(min-width: 672px) 640px, 100vw" class="mb-3 w-full" />
@endif
@if (trim((string) $guide->content) !== '')
    <div class="size-guide-content -mx-1 overflow-x-auto px-1 text-sm leading-7 text-brand-700">
        {!! $guide->content !!}
    </div>
@endif
@if (! $guide->image_path && trim((string) $guide->content) === '' && collect($guide->chartRows())->contains(fn ($row) => count($row) > 1))
    @php
        $columns = collect(['width' => __('Garment width'), 'length' => __('Garment length'), 'inseam' => __('Inside leg'), 'insole' => __('Brand chart length (insole)'), 'chest' => __('Chest'), 'waist' => __('Waist'), 'hip' => __('Hips'), 'height' => __('Body height'), 'foot' => __('Foot length')])
            ->filter(fn ($label, $key) => collect($guide->chartRows())->contains(fn ($row) => isset($row[$key])));
    @endphp
    <div class="size-guide-content -mx-1 overflow-x-auto px-1 text-sm leading-7 text-brand-700">
        <table>
            <tr><th>{{ __('Size') }}</th>@foreach ($columns as $label)<th>{{ $label }}</th>@endforeach</tr>
            @foreach ($guide->chartRows() as $row)
                <tr>
                    <td><bdi>{{ $row['size'] }}</bdi></td>
                    @foreach ($columns as $key => $label)
                        <td>{{ \App\Support\Money::toPersianDigits(implode('–', array_unique((array) ($row[$key] ?? [])))) }}</td>
                    @endforeach
                </tr>
            @endforeach
        </table>
        <p class="text-xs">{{ __('All measurements are in cm.') }}</p>
    </div>
@endif
@if (! $guide->image_path && trim((string) $guide->content) === '' && $guide->chartRows() && collect($guide->chartRows())->every(fn ($row) => count($row) === 1))
    <p class="text-sm leading-7 text-brand-700">
        {{ __('This product follows the shop\'s body size table.') }}
        @if (view()->exists('pages.size-guide') || \App\Models\Page::query()->published()->where('is_home', false)->where('slug', 'size-guide')->exists())
            <a href="{{ route('page', 'size-guide') }}" class="font-medium underline underline-offset-4">{{ __('See the size guide') }}</a>
        @endif
    </p>
@endif
