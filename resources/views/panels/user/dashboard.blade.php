@php
    $firstName = explode(' ', trim(auth()->user()->name ?? ''))[0];
    $ranges = ['today' => __('Today'), '7d' => __('7d'), '30d' => __('30d'), '90d' => __('90d')];
    $comparedWith = ['today' => __('Compared with yesterday, same time'), '7d' => __('Compared with the previous 7 days'), '30d' => __('Compared with the previous 30 days'), '90d' => __('Compared with the previous 90 days')][$range];
    $hasReports = in_array(true, $can, true);
    $quickActions = array_filter([
        auth()->user()->can('commerce.products.manage') ? [__('Add product'), route('user.commerce.products.create'), 'ph-plus'] : null,
        auth()->user()->can('commerce.pos.use') ? [__('New POS sale'), route('user.commerce.pos.index'), 'ph-cash-register'] : null,
        $can['orders'] ? [__('View orders'), route('user.commerce.orders.index'), 'ph-receipt'] : null,
        $can['customers'] ? [__('Open carts'), route('user.commerce.carts.index'), 'ph-shopping-cart'] : null,
    ]);
@endphp

<x-layouts.user :title="__('Dashboard')">
    <div class="store-dashboard">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="font-title text-xl font-bold text-title">{{ __('Welcome back') }}, {{ $firstName }}</h2>
            <div class="flex flex-wrap items-center gap-2">
                @foreach ($quickActions as [$label, $href, $icon])
                    <a href="{{ $href }}" class="dash-action" title="{{ $label }}"><i class="ph {{ $icon }}"></i><span>{{ $label }}</span></a>
                @endforeach
            </div>
        </header>

        @if ($hasReports)
            @include('panels.user.dashboard.attention')
            @include('panels.user.dashboard.stats')
            @includeWhen($cities, 'panels.user.dashboard.cities')
            @includeWhen($orders, 'panels.user.dashboard.orders')
            @includeWhen($orders || $products, 'panels.user.dashboard.lists')
            @includeWhen($traffic, 'panels.user.dashboard.traffic')
            @includeWhen($customers, 'panels.user.dashboard.customers')
        @else
            <div class="dash-card py-6 text-center text-sm text-body">{{ __('Your role does not include store reports. Use the menu to open the pages you work with.') }}</div>
        @endif
    </div>
</x-layouts.user>
