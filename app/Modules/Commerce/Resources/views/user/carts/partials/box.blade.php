@php
    $kind = ['custom_pack' => __('Open Deals box'), 'whole_lot' => __('Whole lot')][$group['type']] ?? __('Wholesale pack');
    $boxes = match ($group['type']) {
        'custom_pack' => (int) ($group['selection']['pack_count'] ?? 1),
        'standard_wholesale' => array_sum(array_column($group['selection']['colors'] ?? [], 'box_count')),
        default => 0,
    };
@endphp
<div>
    <span class="rounded-full bg-primary/10 px-2 py-0.5 text-xs font-semibold text-primary">{{ $kind }}</span>
    <span class="ml-1 font-medium text-title">{{ $group['name'] }}</span>
    <span class="block text-xs text-body">@if($boxes > 0){{ trans_choice(':count box|:count boxes', $boxes, ['count' => $boxes]) }} · @endif{{ trans_choice(':count piece|:count pieces', $group['total_pieces'], ['count' => $group['total_pieces']]) }} · {{ $money($group['total']) }}</span>
</div>
@foreach($group['violations'] as $violation)
    <p class="text-xs text-error">{{ $violation }}</p>
@endforeach
@include('commerce::user.carts.partials.lines', ['items' => $group['items']])
