<x-layouts.user :title="__('My ads')">
    @php
        $ads = $context['ads'];
        $counts = [
            'all' => $ads->count(),
            'active' => $ads->where('status', 'active')->count(),
            'paused' => $ads->where('status', 'paused')->count(),
            'creating' => $ads->where('status', 'creating')->count(),
            'failed' => $ads->where('status', 'failed')->count(),
        ];
        $activeDailyBudget = $ads->where('status', 'active')
            ->groupBy('currency')
            ->map(fn ($group, $currency) => trim($currency.' '.\App\Modules\Commerce\Services\OrderMoney::decimal((int) $group->sum('daily_budget_minor'))))
            ->implode(' · ');
    @endphp

    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="min-w-0">
            <h2 class="heading-2">{{ __('My ads') }}</h2>
            <p class="m-text mt-1">{{ __('Ads you created here. New ads stay paused until you press Start, so nothing is spent by surprise.') }}</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('user.meta-ads.index') }}" class="btn-sm btn-outline"><i class="ph ph-chart-line-up text-base"></i> {{ __('Ad results') }}</a>
            @if ($context['can_manage'])
                <a href="{{ route('user.meta-ads.ads.create') }}" class="btn-sm btn-primary" data-meta-ads-create><i class="ph ph-plus text-base"></i> {{ __('Create ad') }}</a>
            @endif
        </div>
    </div>

    @if (session('status'))
        <x-ui.alert type="success" class="mt-4">{{ session('status') }}</x-ui.alert>
    @endif
    @if (session('error'))
        <x-ui.alert type="error" class="mt-4">{{ session('error') }}</x-ui.alert>
    @endif

    @include('meta-ads::user.partials.ads-access', ['context' => $context])

    @if ($ads->isNotEmpty())
        <div class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <x-ui.kpi-card :title="__('Total ads')" :value="number_format($counts['all'])" icon="ph-megaphone" />
            <x-ui.kpi-card :title="__('Running')" :value="number_format($counts['active'])" icon="ph-play-circle" color="success" />
            <x-ui.kpi-card :title="__('Paused')" :value="number_format($counts['paused'])" icon="ph-pause-circle" color="warning" />
            <x-ui.kpi-card :title="__('Active daily budget')" :value="$activeDailyBudget ?: '0'" icon="ph-wallet" />
        </div>
    @endif

    <section class="section-card mt-6" x-data="metaAdsList()">
        @if ($ads->isEmpty())
            <div class="flex flex-col items-center justify-center px-6 py-12 text-center" data-meta-ads-none>
                <span class="grid h-12 w-12 place-items-center rounded-md bg-primary/10 text-primary">
                    <i class="ph ph-megaphone text-2xl"></i>
                </span>
                <h3 class="heading-5 mt-4">{{ __('No ads created yet') }}</h3>
                <p class="mt-1 max-w-md text-sm text-body">{{ __('No ads yet. Promote a product, boost a Page post or run a creator\'s post as a partnership ad.') }}</p>
                @if ($context['can_manage'] && $context['ad_accounts'] !== [])
                    <a href="{{ route('user.meta-ads.ads.create') }}" class="btn btn-primary mt-5"><i class="ph ph-plus text-base"></i> {{ __('Create your first ad') }}</a>
                @endif
            </div>
        @else
            <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                <div class="flex flex-wrap items-center gap-1.5">
                    @foreach (['all' => __('All'), 'active' => __('Running'), 'paused' => __('Paused'), 'creating' => __('Creating'), 'failed' => __('Failed')] as $key => $label)
                        @if ($key === 'all' || $counts[$key] > 0)
                            <button
                                type="button"
                                class="meta-ad-chip"
                                :class="statusFilter === '{{ $key }}' ? 'is-active' : ''"
                                @click="statusFilter = '{{ $key }}'"
                            >
                                <span>{{ $label }}</span>
                                <span class="opacity-70">({{ $counts[$key] }})</span>
                            </button>
                        @endif
                    @endforeach
                </div>

                <div class="relative w-full sm:w-64">
                    <i class="ph ph-magnifying-glass pointer-events-none absolute start-3 top-1/2 -translate-y-1/2 text-body"></i>
                    <input
                        type="search"
                        x-model="query"
                        class="form-input form-input-sm ps-9"
                        placeholder="{{ __('Search ads or campaign ID…') }}"
                        aria-label="{{ __('Search ads') }}"
                    >
                </div>
            </div>

            <div class="overflow-x-auto rounded-md border border-border-soft">
                <table class="w-full min-w-[900px] border-collapse text-left text-sm">
                    <thead>
                        <tr class="border-b border-border-soft bg-section">
                            <th class="px-4 py-3 text-xs font-semibold uppercase tracking-wide text-body">{{ __('Ad & Targeting') }}</th>
                            <th class="px-4 py-3 text-xs font-semibold uppercase tracking-wide text-body">{{ __('Type') }}</th>
                            <th class="px-4 py-3 text-xs font-semibold uppercase tracking-wide text-body">{{ __('Daily budget') }}</th>
                            <th class="px-4 py-3 text-xs font-semibold uppercase tracking-wide text-body">{{ __('Status') }}</th>
                            <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-body">{{ __('Spend') }}</th>
                            <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-body">{{ __('Impressions') }}</th>
                            <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-body">{{ __('Clicks / CTR') }}</th>
                            <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-body">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($ads as $ad)
                            @php
                                $result = $results[$ad->id] ?? null;
                                $impressions = (int) ($result['impressions'] ?? 0);
                                $clicks = (int) ($result['clicks'] ?? 0);
                                $ctr = $impressions > 0 ? number_format(($clicks / $impressions) * 100, 2).'%' : null;
                                $targeting = (array) $ad->targeting;
                                $countries = implode(', ', (array) ($targeting['countries'] ?? []));
                                $ageRange = ($targeting['age_min'] ?? 18).'–'.($targeting['age_max'] ?? 65);
                                $searchable = trim($ad->name.' '.$ad->kindLabel().' '.$ad->meta_campaign_id.' '.$ad->meta_ad_id.' '.$countries);
                            @endphp
                            <tr
                                class="border-b border-border-soft align-top last:border-0 hover:bg-bg-soft/60"
                                data-meta-ad="{{ $ad->id }}"
                                x-show="matches(@js($ad->status), @js($searchable))"
                            >
                                <td class="px-4 py-3.5">
                                    <p class="font-semibold text-heading">{{ $ad->name }}</p>
                                    <div class="mt-1 flex flex-wrap items-center gap-1.5 text-[11px] text-body">
                                        @if ($countries)
                                            <span class="rounded bg-section px-1.5 py-0.5 font-medium">{{ $countries }} · {{ $ageRange }}</span>
                                        @endif
                                        @if ($ad->destination)
                                            <span class="rounded bg-section px-1.5 py-0.5 capitalize">{{ $ad->destination }}</span>
                                        @endif
                                        @if ($ad->meta_campaign_id)
                                            <span class="font-mono opacity-80">ID: {{ $ad->meta_campaign_id }}</span>
                                        @endif
                                    </div>
                                    @if ($ad->status === 'failed' && $ad->last_error)
                                        <p class="mt-2 rounded bg-error/10 px-2.5 py-1.5 text-xs text-error">{{ $ad->last_error }}</p>
                                    @endif
                                </td>
                                <td class="px-4 py-3.5 whitespace-nowrap">
                                    <span class="badge badge-light">{{ $ad->kindLabel() }}</span>
                                </td>
                                <td class="px-4 py-3.5 whitespace-nowrap font-medium text-heading">{{ $ad->budgetLabel() }}</td>
                                <td class="px-4 py-3.5 whitespace-nowrap">
                                    <span class="badge {{ $ad->statusBadge() }}">{{ $ad->statusLabel() }}</span>
                                </td>
                                <td class="px-4 py-3.5 text-right whitespace-nowrap">{{ $result ? $ad->currency.' '.$result['spend'] : '—' }}</td>
                                <td class="px-4 py-3.5 text-right whitespace-nowrap">{{ $result ? number_format($impressions) : '—' }}</td>
                                <td class="px-4 py-3.5 text-right whitespace-nowrap">
                                    @if ($result)
                                        <span class="font-medium text-heading">{{ number_format($clicks) }}</span>
                                        @if ($ctr)
                                            <span class="block text-[11px] text-body">{{ $ctr }} CTR</span>
                                        @endif
                                    @else
                                        —
                                    @endif
                                </td>
                                <td class="px-4 py-3.5">
                                    <div class="flex justify-end gap-1.5">
                                        @if ($ad->status === 'paused')
                                            <form method="POST" action="{{ route('user.meta-ads.ads.start', $ad) }}">
                                                @csrf
                                                <button
                                                    type="submit"
                                                    class="btn-sm btn-primary"
                                                    data-confirm
                                                    data-confirm-title="{{ __('Start this ad?') }}"
                                                    data-confirm-message="{{ __('Meta will start spending up to :amount per day from your ad account.', ['amount' => $ad->budgetLabel()]) }}"
                                                    data-confirm-button="{{ __('Start ad') }}"
                                                    data-confirm-icon="ph-play"
                                                >{{ __('Start') }}</button>
                                            </form>
                                        @elseif ($ad->status === 'active')
                                            <form method="POST" action="{{ route('user.meta-ads.ads.pause', $ad) }}">
                                                @csrf
                                                <button type="submit" class="btn-sm btn-outline">{{ __('Pause') }}</button>
                                            </form>
                                        @endif

                                        @if ($context['can_manage'])
                                            <a href="{{ route('user.meta-ads.ads.create', ['duplicate' => $ad->id]) }}" class="btn-sm btn-outline" title="{{ __('Duplicate & edit inputs') }}">
                                                <i class="ph ph-copy text-sm"></i>
                                            </a>
                                        @endif

                                        @if ($ad->status !== 'creating')
                                            <form method="POST" action="{{ route('user.meta-ads.ads.destroy', $ad) }}">
                                                @csrf
                                                @method('DELETE')
                                                <button
                                                    type="submit"
                                                    class="btn-sm btn-outline text-error hover:border-error hover:text-error"
                                                    data-confirm
                                                    data-confirm-title="{{ __('Delete this ad?') }}"
                                                    data-confirm-message="{{ __('The campaign is deleted in Meta too.') }}"
                                                    data-confirm-button="{{ __('Delete') }}"
                                                    data-confirm-variant="danger"
                                                    data-confirm-icon="ph-trash"
                                                >{{ __('Delete') }}</button>
                                            </form>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</x-layouts.user>
