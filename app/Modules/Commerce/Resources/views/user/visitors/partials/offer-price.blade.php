{{-- What the customer sees on top of an offer. $offer is the Alpine expression holding its prices, $kind the one holding its kind. --}}
<div class="live-sales-offer-price">
    <p class="font-semibold" x-text="offerTitle({{ $offer }}?.offer_minutes, { days: @js(__('Exclusive :count-Day Offer')), hours: @js(__('Exclusive :count-Hour Offer')), minutes: @js(__('Exclusive :count-Minute Offer')) }) || ({{ $kind }} === 'order' ? @js(__('Order summary')) : @js(__('Cart offer')))"></p>
    <p class="live-sales-offer-amounts">
        <b x-text="offerMoney({{ $offer }}?.total, {{ $offer }}?.currency)"></b>
        <s x-show="Number({{ $offer }}?.discount) > 0" x-text="offerMoney({{ $offer }}?.original_total, {{ $offer }}?.currency)"></s>
        <span x-show="Number({{ $offer }}?.discount) > 0" x-text="@js(__('Save :amount')).replace(':amount', () => offerMoney({{ $offer }}?.discount, {{ $offer }}?.currency))"></span>
    </p>
    <p class="text-xs text-body">{{ __('Before shipping') }}</p>
</div>
