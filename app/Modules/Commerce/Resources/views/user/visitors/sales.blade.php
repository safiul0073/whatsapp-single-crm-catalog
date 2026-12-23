<x-layouts.user :title="__('Live sales')">
    @php
        $totals = $report['totals'];
        $usd = fn (string $amount): string => '$'.number_format((float) $amount, 2);
        $cards = [
            ['label' => __('Visitors reached'), 'value' => number_format($totals['contacted']), 'hint' => __('By message or call')],
            ['label' => __('Visitors messaged'), 'value' => number_format($totals['messaged']), 'hint' => null],
            ['label' => __('Replied'), 'value' => number_format($totals['replied']), 'hint' => __(':rate% reply rate', ['rate' => $totals['reply_rate']])],
            ['label' => __('Calls'), 'value' => number_format($totals['calls']), 'hint' => __(':answered answered · :minutes min', ['answered' => $totals['calls_answered'], 'minutes' => $totals['call_minutes']])],
            ['label' => __('Offers sent'), 'value' => number_format($totals['offers']), 'hint' => __(':count accepted', ['count' => $totals['offers_accepted']])],
            ['label' => __('Assisted orders'), 'value' => number_format($totals['orders']), 'hint' => __(':count paid', ['count' => $totals['orders_paid']])],
            ['label' => __('Sales (USD)'), 'value' => $usd($totals['revenue']), 'hint' => null],
            ['label' => __('Conversion'), 'value' => $totals['conversion'].'%', 'hint' => __('Reached visitors who ordered')],
        ];
    @endphp
    <div class="space-y-5">
        @include('commerce::user.visitors.partials.header')

        @if(! $report['usd_ready'])
            <p class="rounded-lg border border-warning/40 bg-warning/10 px-4 py-3 text-sm text-title">
                {{ __('Add USD in Currencies and sync exchange rates to see sales in USD.') }}
            </p>
        @elseif($report['unconverted'] > 0)
            <p class="rounded-lg border border-warning/40 bg-warning/10 px-4 py-3 text-sm text-title">
                {{ trans_choice(':count order has a currency with no exchange rate and is left out of the USD total.|:count orders have a currency with no exchange rate and are left out of the USD total.', $report['unconverted'], ['count' => $report['unconverted']]) }}
            </p>
        @endif

        <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
            @foreach($cards as $card)
                <div class="visitor-stat">
                    <p class="visitor-stat-label">{{ $card['label'] }}</p>
                    <p class="visitor-stat-value">{{ $card['value'] }}</p>
                    @if($card['hint'])
                        <p class="mt-1 text-xs text-body">{{ $card['hint'] }}</p>
                    @endif
                </div>
            @endforeach
        </div>

        <section class="card overflow-hidden p-0" aria-labelledby="agent-performance-heading">
            <div class="border-b border-border-soft bg-neutral-50/50 px-4 py-3">
                <h2 id="agent-performance-heading" class="text-sm font-semibold text-title">{{ __('Agent performance') }}</h2>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[880px] text-left text-sm">
                    <thead>
                        <tr class="border-b border-border-soft text-xs font-semibold uppercase text-neutral-600">
                            <th class="px-4 py-2.5">{{ __('Agent') }}</th>
                            <th class="px-4 py-2.5 text-right">{{ __('Reached') }}</th>
                            <th class="px-4 py-2.5 text-right">{{ __('Messaged') }}</th>
                            <th class="px-4 py-2.5 text-right">{{ __('Replied') }}</th>
                            <th class="px-4 py-2.5 text-right">{{ __('Calls') }}</th>
                            <th class="px-4 py-2.5 text-right">{{ __('Offers') }}</th>
                            <th class="px-4 py-2.5 text-right">{{ __('Orders') }}</th>
                            <th class="px-4 py-2.5 text-right">{{ __('Sales (USD)') }}</th>
                            <th class="px-4 py-2.5 text-right">{{ __('Conversion') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border-soft">
                        @forelse($report['agents'] as $agent)
                            <tr>
                                <td class="px-4 py-2.5 font-medium text-title">{{ $agent['name'] }}</td>
                                <td class="px-4 py-2.5 text-right">{{ number_format($agent['contacted']) }}</td>
                                <td class="px-4 py-2.5 text-right">{{ number_format($agent['messaged']) }}</td>
                                <td class="px-4 py-2.5 text-right">{{ number_format($agent['replied']) }} <span class="text-xs text-body">({{ $agent['reply_rate'] }}%)</span></td>
                                <td class="px-4 py-2.5 text-right">{{ number_format($agent['calls_answered']) }} / {{ number_format($agent['calls']) }}</td>
                                <td class="px-4 py-2.5 text-right">{{ number_format($agent['offers_accepted']) }} / {{ number_format($agent['offers']) }}</td>
                                <td class="px-4 py-2.5 text-right">{{ number_format($agent['orders']) }}</td>
                                <td class="px-4 py-2.5 text-right font-semibold text-title">{{ $usd($agent['revenue']) }}</td>
                                <td class="px-4 py-2.5 text-right">{{ $agent['conversion'] }}%</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="px-4 py-8 text-center text-body">{{ __('No live sales activity in this period yet. Start a chat from the Live tab.') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</x-layouts.user>
