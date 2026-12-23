<x-layouts.user :title="__('Meta channels connected')">
    @php
        $ready = $channels->filter(fn (array $row): bool => ($row['report']['status'] ?? null) === 'ready')->count();
        $needsAction = $channels->count() - $ready;
    @endphp

    <div class="space-y-6">
        <a href="{{ route('user.meta-social.business.show') }}" class="inline-flex items-center gap-1.5 text-sm font-medium text-body hover:text-primary">
            <i class="ph ph-arrow-left text-base"></i>
            {{ __('Back to Meta Business Assets') }}
        </a>

        <section class="meta-hub-hero">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div class="flex min-w-0 items-start gap-4">
                    <span class="meta-hub-brand">
                        <i class="ph-fill ph-check-circle"></i>
                    </span>
                    <div class="min-w-0">
                        <h2 class="heading-2">{{ __('Here is where each channel stands') }}</h2>
                        <p class="m-text mt-1">
                            {{ trans_choice(':count channel was connected.|:count channels were connected.', $channels->count(), ['count' => $channels->count()]) }}
                            @if ($ready === $channels->count() && $channels->isNotEmpty())
                                {{ __('All of them are ready to use.') }}
                            @else
                                {{ __('Some still need a few steps in Meta before messages can flow. Each step below says why and how.') }}
                            @endif
                        </p>
                    </div>
                </div>
                <div class="flex flex-wrap gap-2">
                    <a href="{{ route('user.inbox.index') }}" class="btn-sm btn-primary"><i class="ph ph-chats-circle text-base"></i> {{ __('Open Inbox') }}</a>
                    <a href="{{ route('user.meta-social.business.show') }}" class="btn-sm btn-outline"><i class="ph ph-sliders-horizontal text-base"></i> {{ __('Change selection') }}</a>
                </div>
            </div>
        </section>

        <div class="grid gap-4 sm:grid-cols-3">
            <x-ui.kpi-card :title="__('Channels updated')" :value="number_format($channels->count())" icon="ph-plugs-connected" />
            <x-ui.kpi-card :title="__('Ready to use')" :value="number_format($ready)" icon="ph-check-circle" color="success" />
            <x-ui.kpi-card :title="__('Action needed')" :value="number_format($needsAction)" icon="ph-warning-circle" color="warning" />
        </div>

        <x-marketing-channels::status-banner />

        @foreach ($activationErrors as $activationError)
            <x-ui.alert type="error" data-activation-error>{{ $activationError }}</x-ui.alert>
        @endforeach

        <div class="space-y-4">
            @foreach ($channels as $row)
                @php
                    $channel = $row['channel'];
                @endphp
                <section class="section-card space-y-4" data-activation-channel="{{ $channel->provider }}">
                    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-border-soft pb-3.5">
                        <div class="flex min-w-0 items-center gap-3">
                            <span class="grid h-10 w-10 shrink-0 place-items-center rounded-md bg-primary/10 text-primary">
                                <i class="ph {{ config('marketing-channels.providers.'.$channel->provider.'.icon', 'ph-plugs') }} text-xl"></i>
                            </span>
                            <div class="min-w-0">
                                <p class="text-base font-semibold text-title">{{ $channel->name }}</p>
                                <p class="text-xs text-body">{{ __(config('marketing-channels.providers.'.$channel->provider.'.label', $channel->provider)) }} @if ($channel->provider_display_id) · {{ $channel->provider_display_id }} @endif</p>
                            </div>
                            <x-marketing-channels::status-badge :channel="$channel" />
                        </div>
                        <a href="{{ $row['manage_url'] }}" class="btn-sm btn-outline">
                            <i class="ph ph-gear-six text-base"></i>
                            {{ __('Manage') }}
                        </a>
                    </div>

                    @if ($channel->status?->value === 'error' && filled(data_get($channel->settings, 'last_error')))
                        <x-ui.alert type="error">{{ data_get($channel->settings, 'last_error') }}</x-ui.alert>
                    @endif

                    <x-marketing-channels::readiness-checklist :report="$row['report']" :channel="$channel" />
                </section>
            @endforeach
        </div>

        <div class="flex flex-wrap gap-2 pt-2">
            <a href="{{ route('user.channels.index') }}" class="btn btn-primary">{{ __('Go to Channels') }}</a>
            <a href="{{ route('user.meta-social.business.show') }}" class="btn btn-outline">{{ __('Change selection') }}</a>
        </div>
    </div>
</x-layouts.user>
