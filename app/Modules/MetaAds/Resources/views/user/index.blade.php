<x-layouts.user :title="__('Meta Ads')">
    @php
        $attribution = $report['attribution'];
        $formatRevenue = fn (array $revenue): string => $revenue === []
            ? '0'
            : collect($revenue)->map(fn (string $amount, string $currency): string => trim($currency.' '.number_format((float) $amount, 2)))->implode(' · ');
        $periodLabels = ['7d' => __('Last 7 days'), '30d' => __('Last 30 days'), '90d' => __('Last 90 days')];
    @endphp

    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="min-w-0">
            <h2 class="heading-2">{{ __('Meta Ads') }}</h2>
            <p class="m-text mt-1">
                {{ __('Ad results from Meta next to the chats and orders those ads brought in.') }}
                <span class="font-medium text-heading">{{ $report['since']->toFormattedDateString() }} – {{ $report['until']->toFormattedDateString() }}</span>
            </p>
        </div>
        <nav class="flex flex-wrap items-center gap-2" data-meta-ads-periods>
            @can('meta-ads.manage')
                <a href="{{ route('user.meta-ads.ads.index') }}" class="btn-sm btn-outline" data-meta-ads-manage><i class="ph ph-megaphone text-base"></i> {{ __('My ads') }}</a>
                <a href="{{ route('user.meta-ads.ads.create') }}" class="btn-sm btn-primary"><i class="ph ph-plus text-base"></i> {{ __('Create ad') }}</a>
            @endcan
            <div class="inline-flex rounded-md border border-border-default bg-bg-elevated p-0.5">
                @foreach ($periods as $period)
                    <a
                        href="{{ route('user.meta-ads.index', ['period' => $period]) }}"
                        class="rounded px-2.5 py-1 text-xs font-semibold transition-colors {{ $report['period'] === $period ? 'bg-primary text-white' : 'text-body hover:text-heading' }}"
                    >{{ $periodLabels[$period] ?? $period }}</a>
                @endforeach
            </div>
        </nav>
    </div>

    <div class="mt-6 grid gap-4 sm:grid-cols-3">
        <x-ui.kpi-card :title="__('Chats from ads')" :value="number_format($attribution['conversations'])" icon="ph-chats-circle" />
        <x-ui.kpi-card :title="__('Orders from those chats')" :value="number_format($attribution['orders'])" icon="ph-shopping-bag" color="success" />
        <x-ui.kpi-card :title="__('Revenue from those chats')" :value="$formatRevenue($attribution['revenue'])" icon="ph-currency-circle-dollar" color="warning" />
    </div>

    @if (! $report['connected'])
        <section class="section-card mt-6 flex flex-wrap items-center justify-between gap-4" data-meta-ads-empty>
            <div class="flex items-start gap-3.5">
                <span class="grid h-11 w-11 shrink-0 place-items-center rounded-md bg-primary/10 text-primary">
                    <i class="ph ph-link text-xl"></i>
                </span>
                <div>
                    <h3 class="heading-5">{{ __('Connect your Meta Business to see ad spend') }}</h3>
                    <p class="mt-1 text-sm text-body">{{ __('Chats from click-to-message ads are tracked automatically. To see spend, results and ROAS, connect your Meta Business and choose your ad accounts.') }}</p>
                </div>
            </div>
            <a href="{{ route('user.channels.index') }}" class="btn btn-primary">{{ __('Go to Channels') }}</a>
        </section>
    @elseif ($report['accounts'] === [])
        <section class="section-card mt-6 flex flex-wrap items-center justify-between gap-4" data-meta-ads-empty>
            <div class="flex items-start gap-3.5">
                <span class="grid h-11 w-11 shrink-0 place-items-center rounded-md bg-warning/15 text-warning">
                    <i class="ph ph-wallet text-xl"></i>
                </span>
                <div>
                    <h3 class="heading-5">{{ __('No ad accounts selected') }}</h3>
                    <p class="mt-1 text-sm text-body">{{ __('Choose which ad accounts to report on from your Meta Business assets.') }}</p>
                </div>
            </div>
            <a href="{{ route('user.meta-social.business.show') }}" class="btn btn-primary">{{ __('Manage assets') }}</a>
        </section>
    @endif

    @foreach ($report['accounts'] as $account)
        <section class="section-card mt-6" data-meta-ads-account="{{ $account['id'] }}">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-border-soft pb-3.5">
                <div class="flex items-center gap-2.5">
                    <span class="grid h-9 w-9 place-items-center rounded-md bg-primary/10 text-primary">
                        <i class="ph ph-chart-bar text-lg"></i>
                    </span>
                    <div>
                        <h3 class="heading-5">{{ $account['name'] }}</h3>
                        <span class="font-mono text-xs text-body">{{ $account['id'] }}</span>
                    </div>
                </div>
                @if ($account['currency'])
                    <span class="badge badge-light">{{ $account['currency'] }}</span>
                @endif
            </div>

            @if ($account['error'])
                <x-ui.alert type="error" class="mt-4">{{ $account['error'] }}</x-ui.alert>
            @elseif ($account['summary'])
                @php $summary = $account['summary']; @endphp
                <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
                    <x-ui.kpi-card :title="__('Spend')" :value="trim($account['currency'].' '.number_format((float) $summary['spend'], 2))" icon="ph-wallet" />
                    <x-ui.kpi-card :title="__('Clicks')" :value="number_format($summary['clicks'])" icon="ph-cursor-click" />
                    <x-ui.kpi-card :title="__('Messaging chats (Meta)')" :value="number_format($summary['conversations'])" icon="ph-chat-teardrop-text" />
                    <x-ui.kpi-card :title="__('Purchases (Meta)')" :value="number_format($summary['purchases'])" icon="ph-shopping-cart" color="success" />
                    <x-ui.kpi-card :title="__('ROAS (Meta)')" :value="$summary['roas'] !== null ? number_format((float) $summary['roas'], 2).'×' : '—'" icon="ph-trend-up" color="warning" />
                </div>

                @if ($account['campaigns'] !== [])
                    <div class="mt-5 overflow-x-auto rounded-md border border-border-soft">
                        <table class="w-full min-w-[820px] text-left text-sm">
                            <thead>
                                <tr class="border-b border-border-soft bg-section">
                                    <th class="px-4 py-3 text-xs font-semibold uppercase tracking-wide text-body">{{ __('Campaign') }}</th>
                                    <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-body">{{ __('Spend') }}</th>
                                    <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-body">{{ __('Impressions') }}</th>
                                    <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-body">{{ __('Clicks / CTR') }}</th>
                                    <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-body">{{ __('Chats') }}</th>
                                    <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-body">{{ __('Purchases') }}</th>
                                    <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-body">{{ __('ROAS') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($account['campaigns'] as $campaign)
                                    @php
                                        $impressions = (int) ($campaign['impressions'] ?? 0);
                                        $clicks = (int) ($campaign['clicks'] ?? 0);
                                        $ctr = $impressions > 0 ? number_format(($clicks / $impressions) * 100, 2).'%' : null;
                                    @endphp
                                    <tr class="border-b border-border-soft last:border-0 hover:bg-bg-soft/60">
                                        <td class="px-4 py-3">
                                            <span class="block font-medium text-heading">{{ $campaign['name'] ?: $campaign['id'] }}</span>
                                            @if ($campaign['id'])
                                                <span class="font-mono text-[11px] text-body">{{ $campaign['id'] }}</span>
                                            @endif
                                        </td>
                                        <td class="px-4 py-3 text-right font-medium text-heading">{{ number_format((float) $campaign['spend'], 2) }}</td>
                                        <td class="px-4 py-3 text-right">{{ number_format($impressions) }}</td>
                                        <td class="px-4 py-3 text-right">
                                            <span>{{ number_format($clicks) }}</span>
                                            @if ($ctr)
                                                <span class="block text-[11px] text-body">{{ $ctr }}</span>
                                            @endif
                                        </td>
                                        <td class="px-4 py-3 text-right">{{ number_format($campaign['conversations']) }}</td>
                                        <td class="px-4 py-3 text-right">{{ number_format($campaign['purchases']) }}</td>
                                        <td class="px-4 py-3 text-right">
                                            @if ($campaign['roas'] !== null)
                                                <span class="badge {{ (float) $campaign['roas'] >= 2 ? 'badge-success' : 'badge-light' }}">{{ number_format((float) $campaign['roas'], 2).'×' }}</span>
                                            @else
                                                —
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            @else
                <p class="mt-4 text-sm text-body">{{ __('No ad activity in this period.') }}</p>
            @endif
        </section>
    @endforeach

    <section class="section-card mt-6" data-meta-ads-attribution>
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h3 class="heading-5">{{ __('Chats started from ads') }}</h3>
                <p class="mt-0.5 text-xs text-body">{{ __('Recorded from the first message of click-to-WhatsApp, Messenger and Instagram ads. Orders count when the same contact orders after the ad chat.') }}</p>
            </div>
        </div>

        @if ($attribution['ads'] === [])
            <div class="mt-4 rounded-md border border-dashed border-border-default bg-bg-soft px-5 py-8 text-center">
                <i class="ph ph-chats-circle text-2xl text-body/60"></i>
                <p class="mt-2 text-sm text-body">{{ __('No chats from ads in this period yet.') }}</p>
            </div>
        @else
            <div class="mt-4 overflow-x-auto rounded-md border border-border-soft">
                <table class="w-full min-w-[700px] text-left text-sm">
                    <thead>
                        <tr class="border-b border-border-soft bg-section">
                            <th class="px-4 py-3 text-xs font-semibold uppercase tracking-wide text-body">{{ __('Ad') }}</th>
                            <th class="px-4 py-3 text-xs font-semibold uppercase tracking-wide text-body">{{ __('Channel') }}</th>
                            <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-body">{{ __('Chats') }}</th>
                            <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-body">{{ __('Orders') }}</th>
                            <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-body">{{ __('Conv. rate') }}</th>
                            <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-body">{{ __('Revenue') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($attribution['ads'] as $ad)
                            @php
                                $convRate = $ad['conversations'] > 0 ? number_format(($ad['orders'] / $ad['conversations']) * 100, 1).'%' : '0%';
                                $providerIcon = match ($ad['provider']) {
                                    'whatsapp' => 'ph-whatsapp-logo',
                                    'messenger' => 'ph-messenger-logo',
                                    'instagram' => 'ph-instagram-logo',
                                    default => 'ph-chat-circle',
                                };
                            @endphp
                            <tr class="border-b border-border-soft last:border-0 hover:bg-bg-soft/60">
                                <td class="px-4 py-3">
                                    <span class="block font-medium text-heading">{{ $ad['headline'] ?: __('Untitled ad') }}</span>
                                    @if ($ad['ad_id'])
                                        <span class="block font-mono text-xs text-body">{{ __('Ad ID: :id', ['id' => $ad['ad_id']]) }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3">
                                    <span class="badge badge-light inline-flex items-center gap-1 capitalize">
                                        <i class="ph {{ $providerIcon }} text-sm"></i> {{ $ad['provider'] }}
                                    </span>
                                </td>
                                <td class="px-4 py-3 text-right">{{ number_format($ad['conversations']) }}</td>
                                <td class="px-4 py-3 text-right font-medium text-heading">{{ number_format($ad['orders']) }}</td>
                                <td class="px-4 py-3 text-right text-body">{{ $convRate }}</td>
                                <td class="px-4 py-3 text-right font-semibold text-heading">{{ $formatRevenue($ad['revenue']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</x-layouts.user>
