<x-layouts.user :title="__('Product performance')">
    @php
        $totals = $report['totals'];
        $since = $report['tracked_since'];
        $cards = [
            ['label' => __('Shown'), 'value' => number_format($totals['shown']), 'hint' => __('Seen in lists, once per person a day')],
            ['label' => __('Viewers'), 'value' => number_format($totals['viewers']), 'hint' => __('People who opened a product')],
            ['label' => __('Added to cart'), 'value' => number_format($totals['carts']), 'hint' => __('People')],
            ['label' => __('Started checkout'), 'value' => number_format($totals['checkouts']), 'hint' => __('People')],
            ['label' => __('Online orders'), 'value' => number_format($totals['orders']), 'hint' => null],
            ['label' => __('Viewer to order'), 'value' => $totals['conversion'].'%', 'hint' => __('Orders ÷ viewers. Repeat orders can pass 100%.')],
        ];
        $filters = ['all' => __('All'), 'not_selling' => __('Viewed, not selling'), 'low' => __('Stock running out'), 'new' => __('New in 30 days')];
        $most = max(1, (int) $report['colors']->max('pieces'));
        $canEdit = auth()->user()?->can('commerce.products.manage');
    @endphp
    <div class="space-y-5">
        @include('commerce::user.visitors.partials.header')

        @if(! $since || $since->gt($from))
            <p class="rounded-lg border border-warning/40 bg-warning/10 px-4 py-3 text-sm text-title">
                {{ $since
                    ? __('Shown, cart and checkout counts start on :date. Views and orders cover the whole period.', ['date' => $since->format('M j, Y')])
                    : __('Shown, cart and checkout counts start with your next visitors. Views and orders cover the whole period.') }}
            </p>
        @endif

        <div class="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-6">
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

        <nav class="flex flex-wrap gap-2" aria-label="{{ __('Filter products') }}">
            @foreach($filters as $key => $label)
                <a href="{{ request()->fullUrlWithQuery(['show' => $key === 'all' ? null : $key, 'page' => null]) }}" class="visitor-range-option {{ $show === $key ? 'visitor-range-active' : '' }}" @if($show === $key) aria-current="true" @endif>
                    {{ $label }} ({{ number_format($key === 'all' ? $report['rows']->count() : $report['rows']->where($key, true)->count()) }})
                </a>
            @endforeach
        </nav>

        <section class="card overflow-hidden p-0" aria-label="{{ __('Products') }}">
            <ul class="divide-y divide-border-soft">
                @forelse($rows as $row)
                    <li class="product-funnel">
                        <div class="flex min-w-0 items-center gap-3">
                            @if($row['image'])
                                <img src="{{ $row['image'] }}" alt="" loading="lazy" class="h-14 w-12 shrink-0 rounded-md object-cover">
                            @else
                                <span class="grid h-14 w-12 shrink-0 place-items-center rounded-md bg-neutral-100 text-body"><i class="ph ph-t-shirt text-xl"></i></span>
                            @endif
                            <div class="min-w-0">
                                <h2 class="line-clamp-2 text-sm font-semibold text-title">
                                    @if($canEdit)
                                        <a href="{{ route('user.commerce.products.edit', $row['id']) }}" class="hover:underline">{{ $row['name'] }}</a>
                                    @else
                                        {{ $row['name'] }}
                                    @endif
                                </h2>
                                <p class="mt-0.5 flex flex-wrap gap-x-2 text-xs text-body">
                                    @if($row['color'])<span>{{ __('Top color: :color', ['color' => $row['color']]) }}</span>@endif
                                    @if($row['new'])<span class="font-medium text-info">{{ __('New') }}</span>@endif
                                    @if($row['not_selling'])<span class="font-medium text-warning">{{ __('Viewed, not selling') }}</span>@endif
                                    @if($row['stock'] === 0)
                                        <span class="font-medium text-error">{{ __('Out of stock') }}</span>
                                    @elseif($row['low'])
                                        <span class="font-medium text-warning">{{ __('Some sizes or colors running out') }}</span>
                                    @endif
                                </p>
                            </div>
                        </div>
                        <dl class="product-funnel-steps">
                            @foreach([__('Shown') => $row['shown'], __('Views') => $row['views'], __('Viewers') => $row['viewers'], __('Cart') => $row['carts'], __('Checkout') => $row['checkouts'], __('Orders') => $row['orders']] as $label => $value)
                                <div>
                                    <dt>{{ $label }}</dt>
                                    <dd>{{ number_format($value) }}</dd>
                                </div>
                            @endforeach
                            <div>
                                <dt>{{ __('Conversion') }}</dt>
                                <dd>{{ $row['viewers'] > 0 ? $row['conversion'].'%' : '–' }}</dd>
                            </div>
                        </dl>
                    </li>
                @empty
                    <li class="px-4 py-8 text-center text-sm text-body">{{ __('No products match this filter.') }}</li>
                @endforelse
            </ul>
        </section>
        {{ $rows->links() }}

        <section class="card p-4" aria-labelledby="color-demand-heading">
            <h2 id="color-demand-heading" class="text-sm font-semibold text-title">{{ __('Colors customers order most') }}</h2>
            <ul class="mt-3 space-y-2">
                @forelse($report['colors'] as $color)
                    <li class="flex items-center gap-3 text-sm">
                        <span class="w-28 shrink-0 truncate text-title">{{ $color['color'] }}</span>
                        <progress class="color-demand" max="{{ $most }}" value="{{ $color['pieces'] }}" aria-label="{{ $color['color'] }}"></progress>
                        <span class="w-24 shrink-0 text-right tabular-nums text-body">{{ trans_choice(':count piece|:count pieces', $color['pieces'], ['count' => number_format($color['pieces'])]) }}</span>
                    </li>
                @empty
                    <li class="text-sm text-body">{{ __('No online orders in this period yet.') }}</li>
                @endforelse
            </ul>
        </section>
    </div>
</x-layouts.user>
