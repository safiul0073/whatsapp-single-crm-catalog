@php
    $statuses = ['pending' => __('Waiting'), 'accepted' => __('Accepted'), 'declined' => __('Declined'), 'ordered' => __('Ordered'), 'expired' => __('Expired')];
    $money = fn ($amount): string => \App\Modules\Commerce\Services\OrderMoney::decimal(\App\Modules\Commerce\Services\OrderMoney::minor($amount, $precision), $precision);
@endphp
<x-layouts.user :title="__('Discounts given in Live Chat')">
    <div class="space-y-5">
        <header class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <a href="{{ route('user.commerce.live-chat.index') }}" class="text-xs font-semibold text-primary hover:underline"><i class="ph ph-arrow-left"></i> {{ __('Live Chat') }}</a>
                <h1 class="heading-3 font-bold text-title">{{ __('Discounts given') }}</h1>
                <p class="mt-1 text-sm text-body">{{ __('Every discount your team gave in a chat offer, and whether it became an order.') }}</p>
            </div>
            @if ($agents->isNotEmpty())
                <form method="GET" class="flex items-end gap-2">
                    <label class="visitor-filter-label">
                        {{ __('Team member') }}
                        <select name="agent" class="visitor-select">
                            <option value="">{{ __('Everyone') }}</option>
                            @foreach ($agents as $agent)
                                <option value="{{ $agent->id }}" @selected($agentId === $agent->id)>{{ $agent->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <button type="submit" class="btn btn-primary btn-sm">{{ __('Filter') }}</button>
                </form>
            @endif
        </header>

        <section class="card overflow-hidden p-0">
            <div class="overflow-x-auto">
                <table class="w-full min-w-[820px] text-left text-sm">
                    <thead>
                        <tr class="border-b border-border-soft text-xs font-semibold uppercase text-body">
                            <th class="px-4 py-2.5">{{ __('Given') }}</th>
                            <th class="px-4 py-2.5">{{ __('Team member') }}</th>
                            <th class="px-4 py-2.5">{{ __('Customer') }}</th>
                            <th class="px-4 py-2.5">{{ __('Discount') }}</th>
                            <th class="px-4 py-2.5 text-right">{{ __('Offer total') }}</th>
                            <th class="px-4 py-2.5">{{ __('Ends') }}</th>
                            <th class="px-4 py-2.5">{{ __('Result') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border-soft">
                        @forelse ($offers as $offer)
                            @php($status = $offer->status === 'pending' && $offer->expires_at->isPast() ? 'expired' : $offer->status)
                            <tr>
                                <td class="whitespace-nowrap px-4 py-2.5">{{ $offer->created_at->timezone($timezone)->format('M j, Y H:i') }}</td>
                                <td class="px-4 py-2.5 font-medium text-title">{{ $offer->agent?->name ?? '—' }}</td>
                                <td class="px-4 py-2.5"><a class="text-primary hover:underline" href="{{ route('user.commerce.live-chat.index', ['visitor' => $offer->visitor_id]) }}">{{ $offer->visitor?->customer?->contact?->name ?: __('Guest').' #'.$offer->visitor_id }}</a></td>
                                <td class="px-4 py-2.5">
                                    <span class="font-semibold text-title">{{ $offer->discount_type === 'percentage' ? (float) $offer->discount_value.'%' : ($offer->discount_type === 'fixed' ? __('Fixed amount') : __('Coupon :code', ['code' => $offer->coupon_code])) }}</span>
                                    <span class="block text-xs tabular-nums text-body">− {{ $offer->currency }} {{ $money($offer->discount) }}</span>
                                </td>
                                <td class="px-4 py-2.5 text-right tabular-nums">{{ $offer->currency }} {{ $money($offer->total) }}</td>
                                <td class="whitespace-nowrap px-4 py-2.5">{{ $offer->expires_at->timezone($timezone)->format('M j, H:i') }}</td>
                                <td class="px-4 py-2.5">
                                    <span class="live-sales-status" data-status="{{ $status }}">{{ $statuses[$status] ?? $status }}</span>
                                    @if ($offer->order)
                                        @can('commerce.orders.view')
                                            <a class="block text-xs text-primary hover:underline" href="{{ route('user.commerce.orders.show', $offer->order) }}">{{ $offer->order->number }}</a>
                                        @endcan
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="px-4 py-10 text-center text-sm text-body">{{ __('No discounts given yet. Add one when you send an offer in Live Chat.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
        {{ $offers->links() }}
    </div>
</x-layouts.user>
