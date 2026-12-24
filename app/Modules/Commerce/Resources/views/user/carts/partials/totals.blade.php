<dl class="space-y-1 border-t border-border-soft px-4 py-3 text-sm">
    @if($couponProblem)
        <p class="text-xs text-error">{{ __('The coupon :code in this cart is not counted: :reason', ['code' => $cart->coupon_code, 'reason' => $couponProblem]) }}</p>
    @endif
    <div class="flex justify-between"><dt class="text-body">{{ __('Subtotal') }}</dt><dd class="tabular-nums">{{ $money($summary['subtotal']) }}</dd></div>
    @if((float) $summary['badge_discount'] > 0)
        <div class="flex justify-between"><dt class="text-body">{{ __('Badge discount') }}</dt><dd class="tabular-nums">− {{ $money($summary['badge_discount']) }}</dd></div>
    @endif
    @if((float) $summary['discount'] > 0)
        <div class="flex justify-between"><dt class="text-body">{{ __('Discount') }}</dt><dd class="tabular-nums">− {{ $money($summary['discount']) }}</dd></div>
    @endif
    <div class="flex justify-between font-semibold text-title"><dt>{{ __('Total') }}</dt><dd class="tabular-nums">{{ $money($summary['total']) }}</dd></div>
</dl>
