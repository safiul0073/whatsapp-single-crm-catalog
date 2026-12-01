@php
    $range = ['from' => $from->toDateString(), 'to' => $to->toDateString()];
    $percent = fn (?int $value): string => $value === null ? '—' : $value.'%';
@endphp
<x-layouts.user :title="__('Manufacturing reports')">
    <div class="space-y-6">
        <header class="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
            <div>
                <a href="{{ route('user.manufacturing.dashboard') }}" class="text-sm text-primary hover:underline">← {{ __('Dashboard') }}</a>
                <h1 class="heading-3 text-title font-bold">{{ __('Manufacturing reports') }}</h1>
                <p class="mt-1 text-sm text-body">{{ __(':from to :to', ['from' => $from->format('d M Y'), 'to' => $to->format('d M Y')]) }}</p>
            </div>
            <form method="GET" action="{{ route('user.manufacturing.reports.index') }}" class="flex flex-wrap items-end gap-2">
                <label class="text-sm">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('From') }}</span>
                    <input type="date" name="from" value="{{ $range['from'] }}" class="form-input h-9 text-sm">
                </label>
                <label class="text-sm">
                    <span class="block text-xs font-semibold text-neutral-600">{{ __('To') }}</span>
                    <input type="date" name="to" value="{{ $range['to'] }}" class="form-input h-9 text-sm">
                </label>
                <x-ui.button type="submit" size="sm">{{ __('Apply') }}</x-ui.button>
            </form>
        </header>

        @if ($errors->any())
            <div class="card border-error p-4 text-sm text-error">{{ $errors->first() }}</div>
        @endif

        <section class="space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="heading-5">{{ __('Inquiry funnel') }}</h2>
                <x-ui.button size="sm" variant="outline" href="{{ route('user.manufacturing.reports.export', ['report' => 'inquiries'] + $range) }}">
                    <i class="ph ph-download-simple text-base"></i>
                    <span>{{ __('Inquiries CSV') }}</span>
                </x-ui.button>
            </div>
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
                @foreach ([
                    ['label' => __('Inquiries'), 'value' => $funnel['total']],
                    ['label' => __('Quoted'), 'value' => $funnel['quoted']],
                    ['label' => __('Accepted'), 'value' => $funnel['accepted']],
                    ['label' => __('Conversion'), 'value' => $percent($funnel['conversion'])],
                    ['label' => __('Avg. time to quote'), 'value' => $funnel['avg_hours_to_quote'] === null ? '—' : __(':hours h', ['hours' => $funnel['avg_hours_to_quote']])],
                    ['label' => __('Quote win rate'), 'value' => $percent($quotations['win_rate'])],
                ] as $kpi)
                    <div class="card p-4">
                        <p class="text-xs font-semibold uppercase tracking-wider text-neutral-500">{{ $kpi['label'] }}</p>
                        <p class="mt-2 text-2xl font-bold text-title">{{ $kpi['value'] }}</p>
                    </div>
                @endforeach
            </div>
            <div class="card p-4 sm:p-5">
                <ul class="space-y-2">
                    @foreach ($funnel['by_status'] as $status => $row)
                        <li class="grid grid-cols-[9rem_1fr_3rem] items-center gap-3 text-sm sm:grid-cols-[12rem_1fr_3rem]">
                            <span class="text-body">{{ $row['label'] }}</span>
                            <progress class="h-2 w-full appearance-none overflow-hidden rounded-full bg-neutral-100 [&::-webkit-progress-bar]:bg-neutral-100 [&::-webkit-progress-value]:bg-primary [&::-moz-progress-bar]:bg-primary" max="{{ max(1, $funnel['total']) }}" value="{{ $row['count'] }}" aria-label="{{ $row['label'] }}">{{ $row['count'] }}</progress>
                            <span class="text-right font-semibold text-title">{{ $row['count'] }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        </section>

        <section class="card p-4 sm:p-5 space-y-3">
            <h2 class="heading-5">{{ __('Quotations sent in this period') }}</h2>
            <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-3 lg:grid-cols-6">
                @foreach ([
                    __('Sent') => $quotations['sent'],
                    __('Accepted') => $quotations['accepted'],
                    __('Declined') => $quotations['rejected'],
                    __('Revised') => $quotations['revision_requested'],
                    __('Awaiting customer') => $quotations['open'],
                    __('Accepted value') => $money($quotations['accepted_value']),
                ] as $label => $value)
                    <div>
                        <dt class="text-xs text-neutral-500">{{ $label }}</dt>
                        <dd class="font-semibold text-title">{{ $value }}</dd>
                    </div>
                @endforeach
            </dl>
        </section>

        <section class="card p-4 sm:p-5 space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="heading-5">{{ __('Merchandiser performance') }}</h2>
                <x-ui.button size="sm" variant="outline" href="{{ route('user.manufacturing.reports.export', ['report' => 'merchandisers'] + $range) }}">
                    <i class="ph ph-download-simple text-base"></i>
                    <span>{{ __('CSV') }}</span>
                </x-ui.button>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[40rem] text-sm">
                    <thead class="text-left text-xs uppercase tracking-wider text-neutral-500">
                        <tr>
                            <th class="py-2 pr-3">{{ __('Merchandiser') }}</th>
                            <th class="py-2 pr-3 text-right">{{ __('Inquiries') }}</th>
                            <th class="py-2 pr-3 text-right">{{ __('Open') }}</th>
                            <th class="py-2 pr-3 text-right">{{ __('Quoted') }}</th>
                            <th class="py-2 pr-3 text-right">{{ __('Won') }}</th>
                            <th class="py-2 pr-3 text-right">{{ __('Lost') }}</th>
                            <th class="py-2 pr-3 text-right">{{ __('Win rate') }}</th>
                            <th class="py-2 pr-3 text-right">{{ __('Avg. hours to quote') }}</th>
                            <th class="py-2 text-right">{{ __('Won value') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border-soft">
                        @forelse ($merchandisers as $row)
                            <tr>
                                <td class="py-2 pr-3 font-semibold text-title">{{ $row['name'] }}</td>
                                <td class="py-2 pr-3 text-right">{{ $row['assigned'] }}</td>
                                <td class="py-2 pr-3 text-right">{{ $row['open'] }}</td>
                                <td class="py-2 pr-3 text-right">{{ $row['quoted'] }}</td>
                                <td class="py-2 pr-3 text-right">{{ $row['accepted'] }}</td>
                                <td class="py-2 pr-3 text-right">{{ $row['rejected'] }}</td>
                                <td class="py-2 pr-3 text-right">{{ $percent($row['win_rate']) }}</td>
                                <td class="py-2 pr-3 text-right">{{ $row['avg_hours_to_quote'] ?? '—' }}</td>
                                <td class="py-2 text-right">{{ $money($row['accepted_value']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="9" class="py-6 text-center text-body">{{ __('No inquiries in this period.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        @if ($profitability !== null)
            <section class="card p-4 sm:p-5 space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 class="heading-5">{{ __('Revenue versus cost') }}</h2>
                        <p class="text-xs text-warning"><i class="ph ph-lock-simple"></i> {{ __('Internal: built from confidential costings. Never share with customers.') }}</p>
                    </div>
                    <x-ui.button size="sm" variant="outline" href="{{ route('user.manufacturing.reports.export', ['report' => 'profitability'] + $range) }}">
                        <i class="ph ph-download-simple text-base"></i>
                        <span>{{ __('CSV') }}</span>
                    </x-ui.button>
                </div>
                @foreach ($profitTotals as $currency => $total)
                    <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
                        <div><dt class="text-xs text-neutral-500">{{ __('Order value') }}</dt><dd class="font-semibold text-title">{{ $money($total['revenue'], $currency) }}</dd></div>
                        <div><dt class="text-xs text-neutral-500">{{ __('Production cost') }}</dt><dd class="font-semibold text-title">{{ $money($total['cost'], $currency) }}</dd></div>
                        <div><dt class="text-xs text-neutral-500">{{ __('Gross margin') }}</dt><dd class="font-semibold text-title">{{ $money($total['costed_revenue'] - $total['cost'], $currency) }}@if ($total['costed_revenue'] > 0) · {{ round(($total['costed_revenue'] - $total['cost']) * 100 / $total['costed_revenue'], 1) }}%@endif</dd></div>
                        <div><dt class="text-xs text-neutral-500">{{ __('Collected') }}</dt><dd class="font-semibold text-title">{{ $money($total['paid'], $currency) }}</dd></div>
                    </dl>
                    @if ($total['uncosted'] > 0)
                        <p class="text-xs text-body">{{ trans_choice(':count order has no linked costing and is left out of cost and margin.|:count orders have no linked costing and are left out of cost and margin.', $total['uncosted']) }}</p>
                    @endif
                @endforeach
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[44rem] text-sm">
                        <thead class="text-left text-xs uppercase tracking-wider text-neutral-500">
                            <tr>
                                <th class="py-2 pr-3">{{ __('Order') }}</th>
                                <th class="py-2 pr-3">{{ __('Product') }}</th>
                                <th class="py-2 pr-3">{{ __('Merchandiser') }}</th>
                                <th class="py-2 pr-3 text-right">{{ __('Revenue') }}</th>
                                <th class="py-2 pr-3 text-right">{{ __('Cost') }}</th>
                                <th class="py-2 pr-3 text-right">{{ __('Margin') }}</th>
                                <th class="py-2 text-right">{{ __('Paid') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border-soft">
                            @forelse ($profitability as $row)
                                <tr>
                                    <td class="py-2 pr-3"><span class="font-semibold text-title">{{ $row['order'] }}</span><span class="block text-xs text-body">{{ $row['status'] }}</span></td>
                                    <td class="py-2 pr-3">{{ $row['product'] }} × {{ number_format($row['qty']) }}</td>
                                    <td class="py-2 pr-3">{{ $row['merchandiser'] ?? '—' }}</td>
                                    <td class="py-2 pr-3 text-right">{{ $money($row['revenue_minor'], $row['currency']) }}</td>
                                    <td class="py-2 pr-3 text-right">{{ $money($row['cost_minor'], $row['currency']) }}</td>
                                    <td class="py-2 pr-3 text-right {{ ($row['margin_minor'] ?? 0) < 0 ? 'text-error' : '' }}">{{ $money($row['margin_minor'], $row['currency']) }}@if ($row['margin_percent'] !== null) <span class="block text-xs text-body">{{ $row['margin_percent'] }}%</span>@endif</td>
                                    <td class="py-2 text-right">{{ $money($row['paid_minor'], $row['currency']) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="py-6 text-center text-body">{{ __('No orders confirmed in this period.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        <section class="card p-4 sm:p-5 space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 class="heading-5">{{ __('On-time shipment') }}</h2>
                    <p class="text-xs text-body">{{ __('First shipment against the promised ship date, or the customer\'s required-by date when none was set.') }}</p>
                </div>
                <x-ui.button size="sm" variant="outline" href="{{ route('user.manufacturing.reports.export', ['report' => 'delivery'] + $range) }}">
                    <i class="ph ph-download-simple text-base"></i>
                    <span>{{ __('CSV') }}</span>
                </x-ui.button>
            </div>
            <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
                <div><dt class="text-xs text-neutral-500">{{ __('Shipped') }}</dt><dd class="font-semibold text-title">{{ $delivery['shipped'] }}</dd></div>
                <div><dt class="text-xs text-neutral-500">{{ __('On time') }}</dt><dd class="font-semibold text-title">{{ $delivery['on_time'] }}</dd></div>
                <div><dt class="text-xs text-neutral-500">{{ __('Late') }}</dt><dd class="font-semibold text-title">{{ $delivery['late'] }}</dd></div>
                <div><dt class="text-xs text-neutral-500">{{ __('On-time rate') }}</dt><dd class="font-semibold text-title">{{ $percent($delivery['on_time_rate']) }}</dd></div>
            </dl>
            @if ($delivery['rows']->isNotEmpty())
                <ul class="divide-y divide-border-soft text-sm">
                    @foreach ($delivery['rows'] as $row)
                        <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                            <span class="font-semibold text-title">{{ $row['order'] }}</span>
                            <span class="text-body">{{ __('Promised :promised · shipped :shipped', ['promised' => $row['promised'] ?? '—', 'shipped' => $row['shipped']]) }}</span>
                            <span class="{{ $row['on_time'] === false ? 'text-error' : 'text-success' }}">{{ $row['on_time'] === null ? __('No date promised') : ($row['on_time'] ? __('On time') : trans_choice(':count day late|:count days late', $row['days_late'])) }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>
</x-layouts.user>
