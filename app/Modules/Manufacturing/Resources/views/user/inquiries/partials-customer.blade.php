@php
    $phone = $inquiry->contact?->phone ?? $inquiry->customer?->verified_phone;
    $whatsApp = preg_replace('/\D+/', '', (string) $phone);
    $place = implode(', ', array_filter([$inquiry->contact?->city, $inquiry->contact?->country]));
@endphp
<section class="card space-y-4 p-4 sm:p-5" id="customer">
    <h2 class="heading-5">{{ __('Customer') }}</h2>
    <div class="flex items-center gap-3">
        <span class="avatar">{{ mb_strtoupper(mb_substr($inquiry->contact?->name ?? __('Customer'), 0, 1)) }}</span>
        <div class="min-w-0">
            <p class="truncate font-semibold text-title">{{ $inquiry->contact?->name ?? __('Customer') }}</p>
            @if ($place)<p class="text-xs text-body">{{ $place }}</p>@endif
        </div>
    </div>
    <dl class="space-y-3 text-sm">
        <div class="flex items-start gap-3">
            <i class="ph ph-phone mt-0.5 text-lg text-neutral-400"></i>
            <div class="min-w-0"><dt class="sr-only">{{ __('Phone') }}</dt><dd>@if ($phone)<a href="tel:{{ $phone }}" class="text-title hover:text-primary hover:underline">{{ $phone }}</a>@else<span class="text-neutral-400">{{ __('No phone number') }}</span>@endif</dd></div>
        </div>
        @if ($inquiry->contact?->email)
            <div class="flex items-start gap-3">
                <i class="ph ph-envelope-simple mt-0.5 text-lg text-neutral-400"></i>
                <div class="min-w-0"><dt class="sr-only">{{ __('Email') }}</dt><dd><a href="mailto:{{ $inquiry->contact->email }}" class="break-all text-title hover:text-primary hover:underline">{{ $inquiry->contact->email }}</a></dd></div>
            </div>
        @endif
        <div class="flex items-start gap-3">
            <i class="ph ph-map-pin mt-0.5 text-lg text-neutral-400"></i>
            <div class="min-w-0">
                <dt class="text-xs text-neutral-500">{{ __('Deliver to') }}</dt>
                <dd class="whitespace-pre-line break-words {{ $inquiry->delivery_destination ? 'text-title' : 'text-neutral-400' }}">{{ $inquiry->delivery_destination ?: __('No delivery address given') }}</dd>
            </div>
        </div>
    </dl>
    @if ($whatsApp)
        <x-ui.button size="sm" variant="outline" href="https://wa.me/{{ $whatsApp }}" target="_blank" rel="noopener" class="w-full">
            <i class="ph ph-whatsapp-logo text-base text-primary"></i><span>{{ __('Open WhatsApp chat') }}</span>
        </x-ui.button>
    @endif
</section>
