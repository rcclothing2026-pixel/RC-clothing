@php($channel = $data['channel'] ?? 'telegram')
@php($containerClass = match ($data['container'] ?? 'default') { 'wide' => 'max-w-5xl', 'full' => 'max-w-none', default => 'max-w-3xl' })
@php($padClass = match ($data['padding'] ?? 'md') { 'none' => 'py-0', default => 'section-y section-y-'.($data['padding'] ?? 'md') })
<section class="mx-auto {{ $containerClass }} {{ $padClass }} px-4 sm:px-6">
    <div class="rounded-card bg-brand-900 px-6 py-12 text-center">
        <h2 class="h-section text-white">{{ ($data['heading'] ?? null) ?: __('Join the Club') }}</h2>
        @if (!empty($data['text']))
            <p class="mx-auto mt-3 max-w-md text-sm leading-7 text-white/80">{{ $data['text'] }}</p>
        @endif

        @if ($channel === 'email')
            <form action="{{ route('subscriber.store') }}" method="POST" class="mx-auto mt-6 flex max-w-sm gap-2">
                @csrf
                <input type="hidden" name="name" value="">
                <input type="email" aria-label="{{ __('Your email') }}" name="email" required placeholder="{{ __('Your email') }}"
                       class="min-h-11 min-w-0 flex-1 rounded-card border-0 bg-white px-4 text-base text-brand-900" dir="ltr">
                <button class="btn-primary">{{ __('Subscribe') }}</button>
            </form>
        @elseif ($tg = ($site['site.telegram'] ?? null))
            {{-- channel = telegram OR sms (sms fallback) — both lead to the Telegram channel
                 now that the contact-form endpoint is retired. Customers register via Telegram. --}}
            <a href="https://t.me/{{ ltrim($tg, '@') }}" target="_blank" rel="noopener"
               class="btn-secondary mt-6 !border-white !text-white hover:!bg-white hover:!text-brand-900">{{ __('Join our Telegram channel') }}</a>
        @endif
    </div>
</section>
