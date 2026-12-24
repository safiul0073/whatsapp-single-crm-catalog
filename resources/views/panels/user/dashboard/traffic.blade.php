@php
    $visitorChart = ['type' => 'line', 'labels' => $traffic['series']['labels'], 'series' => [
        ['name' => __('This period'), 'data' => $traffic['series']['visitors']],
        ['name' => __('Previous period'), 'data' => $traffic['series']['previous']],
    ]];
    $noVisits = __('No visitors in this period.');
@endphp
<section aria-labelledby="traffic-heading">
    <div class="dash-heading">
        <h3 id="traffic-heading" class="dash-heading__title">{{ __('Store visitors') }}</h3>
        <a href="{{ route('user.commerce.visitors.index') }}" class="dash-card__link">{{ __('All visitors') }}</a>
    </div>
    <div class="grid gap-4 lg:grid-cols-3">
        <div class="dash-card lg:col-span-2">
            <h4 class="dash-card__title">{{ __('Visitors compared with the previous period') }}</h4>
            <div class="store-chart" data-store-chart="{{ json_encode($visitorChart) }}" role="img" aria-label="{{ __('Visitors compared with the previous period') }}"></div>
        </div>
        @include('panels.user.dashboard.breakdown', ['heading' => __('From visit to checkout'), 'note' => __('visitors'), 'rows' => $traffic['funnel'], 'empty' => $noVisits])
    </div>
    <div class="mt-4 grid gap-4 sm:grid-cols-2">
        @if ($traffic['viewed'])
            @include('panels.user.dashboard.breakdown', ['heading' => __('Most viewed products'), 'note' => __('views'), 'rows' => $traffic['viewed'], 'empty' => __('No product views in this period.'), 'hideShare' => true])
        @endif
        @include('panels.user.dashboard.breakdown', ['heading' => __('Visitor countries'), 'rows' => $traffic['countries'], 'empty' => __('No visitor locations in this period.')])
        @include('panels.user.dashboard.breakdown', ['heading' => __('Devices'), 'rows' => $traffic['devices'], 'empty' => $noVisits])
        @include('panels.user.dashboard.breakdown', ['heading' => __('Where visitors come from'), 'note' => __('page views from other sites'), 'rows' => $traffic['referrers'], 'empty' => __('No visits from other sites in this period.')])
    </div>
</section>
