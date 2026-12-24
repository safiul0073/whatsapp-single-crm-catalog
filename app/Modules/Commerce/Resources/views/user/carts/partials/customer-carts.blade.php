<div id="cart" class="card scroll-mt-24 overflow-hidden p-0">
    <div class="flex items-center justify-between gap-3 border-b border-border-soft bg-neutral-50/50 px-5 py-4">
        <div>
            <h2 class="text-sm font-semibold text-title">{{ __('Current cart') }}</h2>
            <p class="text-xs text-body">{{ __('Added but not ordered yet. Shown even when the customer is offline.') }}</p>
        </div>
        @if($openCarts->count() > 1)
            <span class="text-xs text-body">{{ $openCarts->count() < \App\Modules\Commerce\Storefront\Services\OpenCartService::CUSTOMER_LIMIT ? __(':count carts, one per browser or phone', ['count' => $openCarts->count()]) : __('The :count newest carts', ['count' => $openCarts->count()]) }}</span>
        @endif
    </div>
    @forelse($openCarts as $open)
        @php
            ['cart' => $cart, 'summary' => $summary, 'presence' => $presence, 'couponProblem' => $couponProblem] = $open;
            $warningsByItem = collect($summary['warnings'])->groupBy(fn (array $w): string => (string) $w['item_id']);
            $money = fn ($amount): string => $summary['currency'].' '.number_format((float) $amount, $summary['precision']);
            $boxes = collect($summary['groups'])->filter(fn (array $g): bool => $g['type'] !== 'retail' && $g['items'] !== []);
            $singles = collect($summary['items'])->whereNotIn('group_id', $boxes->pluck('id'));
        @endphp
        <div class="border-b border-border-soft last:border-b-0">
            <div class="flex flex-wrap items-center justify-between gap-2 px-4 pt-3">
                <div>
                    <p class="text-xs text-body">{{ __('Last changed') }}: {{ $open['lastChanged']?->diffForHumans() ?? '—' }}</p>
                    @include('commerce::user.carts.partials.presence')
                </div>
                <div class="flex flex-wrap gap-2">
                    @can('commerce.orders.create')
                        <a href="{{ route('user.commerce.carts.order', $cart) }}" class="btn btn-sm btn-primary">{{ __('Place order') }}</a>
                    @endcan
                    <a href="{{ route('user.commerce.carts.show', $cart) }}" class="btn btn-sm btn-outline">{{ auth()->user()->can('commerce.customers.manage') ? __('View & edit') : __('View') }}</a>
                </div>
            </div>
            <div class="space-y-3 px-4 py-3">
                @foreach($boxes as $group)
                    @include('commerce::user.carts.partials.box')
                @endforeach
                @if($singles->isNotEmpty())
                    @include('commerce::user.carts.partials.lines', ['items' => $singles])
                @endif
            </div>
            @include('commerce::user.carts.partials.totals')
        </div>
    @empty
        <p class="px-5 py-8 text-center text-sm text-body">{{ __('This customer\'s cart is empty.') }}</p>
    @endforelse
</div>
