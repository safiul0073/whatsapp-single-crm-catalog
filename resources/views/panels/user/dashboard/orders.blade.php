@php
    $series = $orders['series'];
    $salesChart = $can['money'] ? ['type' => 'line', 'labels' => $series['labels'], 'currency' => $currency, 'precision' => $precision, 'series' => [
        ['name' => __('This period'), 'data' => $series['sales']],
        ['name' => __('Previous period'), 'data' => $series['previous']],
    ]] : null;
    $ordersChart = ['type' => 'bar', 'labels' => $series['labels'], 'series' => [['name' => __('Orders'), 'data' => $series['orders']]]];
    $empty = __('No orders in this period.');
@endphp
<section aria-labelledby="analytics-heading">
    <div class="dash-heading">
        <h3 id="analytics-heading" class="dash-heading__title">{{ __('Sales analytics') }}</h3>
    </div>
    <div class="grid gap-4 lg:grid-cols-3">
        @if ($salesChart)
            <div class="dash-card lg:col-span-2">
                <h4 class="dash-card__title">{{ __('Sales compared with the previous period') }}</h4>
                <div class="store-chart" data-store-chart="{{ json_encode($salesChart) }}" role="img" aria-label="{{ __('Sales compared with the previous period') }}"></div>
            </div>
        @endif
        <div class="dash-card {{ $salesChart ? '' : 'lg:col-span-3' }}">
            <h4 class="dash-card__title">{{ $range === 'today' ? __('Orders by hour') : __('Orders by day') }}</h4>
            <div class="store-chart" data-store-chart="{{ json_encode($ordersChart) }}" role="img" aria-label="{{ __('Orders') }}"></div>
        </div>
    </div>
    <div class="mt-4 grid gap-4 sm:grid-cols-2">
        @include('panels.user.dashboard.breakdown', ['heading' => __('Orders by status'), 'rows' => $orders['statuses']])
        @if ($orders['payments'])
            @include('panels.user.dashboard.breakdown', ['heading' => $can['money'] ? __('Sales by payment') : __('Orders by payment'), 'rows' => $orders['payments']])
        @endif
        @include('panels.user.dashboard.breakdown', ['heading' => $can['money'] ? __('Sales by source') : __('Orders by source'), 'rows' => $orders['sources']])
        @include('panels.user.dashboard.breakdown', ['heading' => $can['money'] ? __('Sales by country') : __('Orders by country'), 'note' => __('delivery address'), 'rows' => $orders['countries'], 'empty' => __('No delivery addresses in this period.')])
    </div>
    @if ($range !== 'today')
        <div class="mt-4 grid gap-4 lg:grid-cols-2">
            @foreach ([[__('Busiest days'), $orders['weekdays']], [__('Busiest hours'), $orders['hours']]] as [$heading, $busy])
                <div class="dash-card">
                    <h4 class="dash-card__title">{{ $heading }} <span class="dash-card__note">{{ __('orders') }}</span></h4>
                    <div class="store-chart" data-store-chart="{{ json_encode(['type' => 'bar', 'labels' => $busy['labels'], 'series' => [['name' => __('Orders'), 'data' => $busy['orders']]]]) }}" role="img" aria-label="{{ $heading }}"></div>
                </div>
            @endforeach
        </div>
    @endif
</section>
