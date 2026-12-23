@php
    $items = $data['items'] ?? [];
    if (! is_array($items) || ! $items) {
        $items = ['Considered Delivery :: Every order packed with care and dispatched swiftly, wherever you play.', 'Secure Checkout :: Confident, protected payment through a trusted gateway.', 'Made to Last :: Fabric and finish held to a standard, with easy returns if it is not right.'];
    }
    $containerClass = match ($data['container'] ?? 'default') { 'wide' => 'max-w-screen-2xl', 'full' => 'max-w-none', default => 'max-w-7xl' };
    $padClass = ($data['padding'] ?? 'md') === 'none' ? 'py-0' : 'section-y section-y-'.($data['padding'] ?? 'md');
@endphp
<section class="mx-auto {{ $containerClass }} {{ $padClass }} px-4 sm:px-6">
    @if (!empty($data['heading']))
        <h2 class="h-section mb-4 text-brand-900 md:mb-6">{{ $data['heading'] }}</h2>
    @endif
    <ul class="grid grid-cols-2 gap-px border-y border-brand-200 bg-brand-200 md:auto-cols-fr md:grid-flow-col md:grid-cols-none">
        @foreach ($items as $line)
            @php([$t, $desc] = array_pad(array_map('trim', explode('::', $line, 2)), 2, ''))
            <li class="bg-paper px-3 py-4 text-center max-md:last:odd:col-span-2 md:px-5">
                <h3 class="text-[0.9375rem] font-semibold text-brand-900">{{ $t }}</h3>
                @if ($desc !== '')<p class="mt-1 text-meta text-brand-600">{{ $desc }}</p>@endif
            </li>
        @endforeach
    </ul>
</section>
