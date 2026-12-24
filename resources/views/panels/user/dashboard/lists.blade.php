<section class="grid gap-4 md:grid-cols-2" aria-label="{{ __('Orders and products') }}">
    @if ($orders)
        <div class="dash-card md:col-span-2">
            <h4 class="dash-card__title">{{ __('Recent orders') }}
                <a href="{{ route('user.commerce.orders.index') }}" class="dash-card__link">{{ __('View all') }}</a>
            </h4>
            <div class="dash-rows">
                @forelse ($orders['recent'] as $order)
                    <a href="{{ route('user.commerce.orders.show', $order['id']) }}" class="store-row">
                        <span class="flex min-w-0 flex-1 flex-col sm:flex-row sm:items-baseline sm:gap-3">
                            <span class="truncate font-semibold text-title sm:w-36 sm:shrink-0">{{ $order['number'] }}</span>
                            <span class="truncate text-xs text-body">{{ collect([$order['customer'], $order['at']?->diffForHumans()])->filter()->implode(' · ') }}</span>
                        </span>
                        @if ($order['total'])
                            <span class="shrink-0 font-semibold tabular-nums text-title">{{ $order['total'] }}</span>
                        @endif
                        <span class="hidden w-40 shrink-0 text-xs text-body md:inline">{{ __('Payment:') }} {{ $order['payment'] }}</span>
                        <span class="flex shrink-0 justify-end sm:w-32"><span class="badge {{ $order['status_tone'] }}">{{ $order['status'] }}</span></span>
                    </a>
                @empty
                    <p class="dash-empty">{{ __('No orders yet.') }}</p>
                @endforelse
            </div>
        </div>
    @endif

    @if ($products)
        @if ($products['top'] !== null)
            <div class="dash-card">
                <h4 class="dash-card__title">{{ __('Top products') }} <span class="dash-card__note" title="{{ __('Item prices before order discounts and shipping.') }}">{{ __('by pieces sold') }}</span></h4>
                <div class="space-y-2">
                    @forelse ($products['top'] as $product)
                        <div class="text-[13px]">
                            <div class="flex items-baseline justify-between gap-3">
                                <span class="min-w-0 truncate text-title" title="{{ $product['name'] }}">@if ($product['kind'])<span class="text-body">{{ $product['kind'] }} ·</span> @endif{{ $product['name'] }}</span>
                                <span class="shrink-0 tabular-nums"><strong class="text-title">{{ number_format($product['pieces']) }}</strong> <span class="text-xs text-body">{{ __('pcs') }}@if ($product['sales']) · {{ $product['sales'] }}@endif</span></span>
                            </div>
                            <div class="visitor-bar-track mt-1"><div class="visitor-bar" data-visitor-bar data-width="{{ $product['share'] }}"></div></div>
                        </div>
                    @empty
                        <p class="dash-empty">{{ __('No products sold in this period.') }}</p>
                    @endforelse
                </div>
            </div>
        @endif
        <div class="dash-card">
            <h4 class="dash-card__title">{{ __('Low and out of stock') }} <span class="dash-card__note">{{ __('sizes / colors') }}</span>
                <a href="{{ route('user.commerce.inventory.index') }}" class="dash-card__link">{{ __('Inventory') }}</a>
            </h4>
            <div class="dash-rows">
                @forelse ($products['low'] as $product)
                    <a href="{{ $product['url'] }}" class="store-row">
                        <span class="min-w-0 flex-1 truncate text-title" title="{{ $product['name'] }}">@if ($product['kind'])<span class="text-body">{{ $product['kind'] }} ·</span> @endif{{ $product['name'] }}</span>
                        <span class="flex shrink-0 gap-1.5">
                            @if ($product['out'])
                                <span class="badge badge-error">{{ __(':count out', ['count' => $product['out']]) }}</span>
                            @endif
                            @if ($product['low'])
                                <span class="badge badge-warning">{{ __(':count low', ['count' => $product['low']]) }}</span>
                            @endif
                        </span>
                    </a>
                @empty
                    <p class="dash-empty">{{ __('Stock levels look good.') }}</p>
                @endforelse
            </div>
        </div>
        @isset($products['categories'])
            @php($noSales = __('No products sold in this period.'))
            @include('panels.user.dashboard.breakdown', ['heading' => $can['money'] ? __('Sales by category') : __('Pieces by category'), 'rows' => $products['categories'], 'empty' => $noSales])
            @include('panels.user.dashboard.breakdown', ['heading' => __('Retail and wholesale'), 'rows' => $products['modes'], 'empty' => $noSales])
            @include('panels.user.dashboard.breakdown', ['heading' => __('Best-selling sizes'), 'note' => __('pieces'), 'rows' => $products['sizes'], 'empty' => $noSales])
            @include('panels.user.dashboard.breakdown', ['heading' => __('Best-selling colors'), 'note' => __('pieces'), 'rows' => $products['colors'], 'empty' => $noSales])
        @endisset
    @endif
</section>
