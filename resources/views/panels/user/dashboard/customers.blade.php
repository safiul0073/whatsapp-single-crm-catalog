@php
    $growthChart = ['type' => 'bar', 'labels' => $customers['growth']['labels'], 'series' => [['name' => __('New customers'), 'data' => $customers['growth']['customers']]]];
@endphp
<section aria-labelledby="customers-heading">
    <div class="dash-heading">
        <h3 id="customers-heading" class="dash-heading__title">{{ __('Customer overview') }}</h3>
        <a href="{{ route('user.commerce.customers.index') }}" class="dash-card__link">{{ __('All customers') }}</a>
    </div>
    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <div class="dash-card sm:col-span-2">
            <h4 class="dash-card__title">{{ __('New customer registrations') }}</h4>
            <div class="store-chart" data-store-chart="{{ json_encode($growthChart) }}" role="img" aria-label="{{ __('New customer registrations') }}"></div>
        </div>
        @include('panels.user.dashboard.breakdown', ['heading' => __('First-time vs returning'), 'rows' => $customers['buyer_split'], 'empty' => __('No buyers in this period.')])
        @include('panels.user.dashboard.breakdown', ['heading' => __('Where they signed up'), 'rows' => $customers['channels'], 'empty' => __('No customers yet.')])

        <div class="dash-card sm:col-span-2">
            <h4 class="dash-card__title">{{ __('Top customers') }}</h4>
            <div class="dash-rows">
                @forelse ($customers['top'] as $customer)
                    <a @if ($customer['url']) href="{{ $customer['url'] }}" @endif class="store-row">
                        <span class="min-w-0 flex-1 truncate font-semibold text-title">{{ $customer['name'] }}</span>
                        <span class="shrink-0 text-xs text-body">{{ trans_choice(':count order|:count orders', $customer['orders'], ['count' => $customer['orders']]) }}</span>
                        @if ($customer['sales'])
                            <span class="shrink-0 font-semibold tabular-nums text-title">{{ $customer['sales'] }}</span>
                        @endif
                    </a>
                @empty
                    <p class="dash-empty">{{ __('No buyers in this period.') }}</p>
                @endforelse
            </div>
        </div>
        <div class="dash-card sm:col-span-2">
            <h4 class="dash-card__title">{{ __('Newest customers') }}</h4>
            <div class="dash-rows">
                @forelse ($customers['newest'] as $customer)
                    <a href="{{ $customer['url'] }}" class="store-row">
                        <span class="min-w-0 flex-1 truncate font-semibold text-title">{{ $customer['name'] }}</span>
                        <span class="shrink-0 text-xs text-body"><i class="ph {{ $customer['icon'] }}" title="{{ $customer['channel'] }}"></i> {{ $customer['at']?->diffForHumans() }}</span>
                        <span class="shrink-0 text-xs text-body">{{ trans_choice(':count order|:count orders', $customer['orders'], ['count' => $customer['orders']]) }}</span>
                    </a>
                @empty
                    <p class="dash-empty">{{ __('No customers yet.') }}</p>
                @endforelse
            </div>
        </div>
    </div>
</section>
