{{-- Wholesale packs and Open Deals, each with its own shipping. Needs $sections (OrderSectionTotals) and $money. --}}
@if($sections['wholesale'])
    <div class="flex justify-between"><dt class="font-medium">{{ __('Wholesale packs') }} <span class="text-xs text-body">({{ __(':count pcs', ['count' => $sections['wholesale']['pieces']]) }})</span></dt><dd class="font-medium tabular-nums">{{ $money($sections['wholesale']['total']) }}</dd></div>
    <div class="flex justify-between ps-3 text-body"><dt>{{ __('Shipping') }}</dt><dd>{{ __('Included') }}</dd></div>
@endif
@if($sections['open_deals'])
    <div class="flex justify-between"><dt class="font-medium">{{ __('Open Deals') }} <span class="text-xs text-body">({{ __(':count pcs', ['count' => $sections['open_deals']['pieces']]) }})</span></dt><dd class="font-medium tabular-nums">{{ $money($sections['open_deals']['subtotal']) }}</dd></div>
    <div class="flex justify-between ps-3 text-body"><dt>{{ __('Shipping') }}@if($sections['open_deals']['weight_kg'] !== null) ({{ $sections['open_deals']['weight_kg'] }} kg)@endif</dt><dd class="tabular-nums">{{ $sections['open_deals']['shipping'] === null ? __('Awaiting quote') : $money($sections['open_deals']['shipping']) }}@if($sections['open_deals']['free_shipping']) <span class="text-xs text-success">({{ __('free with badge') }})</span>@endif</dd></div>
    @if($sections['open_deals']['total'] !== null)
        <div class="flex justify-between ps-3"><dt>{{ __('Open Deals total') }}</dt><dd class="tabular-nums">{{ $money($sections['open_deals']['total']) }}</dd></div>
    @endif
@endif
