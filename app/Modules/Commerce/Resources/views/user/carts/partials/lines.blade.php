{{-- Cart items without edit controls: one row per product and color, with the pieces of each size. --}}
<ul class="live-sales-colors">
    @foreach(collect($items)->groupBy(fn (array $item): string => $item['product_id'].'|'.$item['color_id']) as $rows)
        @php
            $first = $rows->first();
            $low = $rows->min(fn (array $item): float => (float) $item['price']);
            $high = $rows->max(fn (array $item): float => (float) $item['price']);
        @endphp
        <li class="live-sales-color">
            <span class="live-sales-cart-thumb">
                @if($first['image'])
                    <img src="{{ $first['image'] }}" alt="" loading="lazy" class="size-full object-cover">
                @else
                    <i class="ph ph-image text-lg text-neutral-400" aria-hidden="true"></i>
                @endif
            </span>
            <span class="min-w-0 flex-1">
                <span class="flex items-baseline justify-between gap-2">
                    <span class="truncate text-sm font-semibold text-title" title="{{ $first['name'] }}">{{ $first['name'] }}</span>
                    <span class="shrink-0 text-sm font-semibold tabular-nums text-title">{{ $money(\App\Modules\Commerce\Services\OrderMoney::decimal($rows->sum('minor_total'), $summary['precision'])) }}</span>
                </span>
                <span class="mt-1.5 flex flex-wrap gap-1">
                    @foreach($rows as $item)
                        <span class="live-sales-size"><span>{{ $item['size'] ?: '—' }}</span><b>{{ $item['quantity'] }}</b></span>
                    @endforeach
                </span>
                <span class="mt-1 block text-xs text-body">@if($first['color_name'])<b class="font-semibold text-title">{{ $first['color_name'] }}</b> · @endif{{ trans_choice(':count piece|:count pieces', $rows->sum('quantity'), ['count' => $rows->sum('quantity')]) }} · {{ $low === $high ? $money($low) : $money($low).' – '.$money($high) }} {{ __('each') }}</span>
                @foreach($rows->flatMap(fn (array $item) => $warningsByItem->get((string) $item['id'], []))->pluck('message')->unique() as $message)
                    <span class="block text-xs text-error">{{ $message }}</span>
                @endforeach
            </span>
        </li>
    @endforeach
</ul>
