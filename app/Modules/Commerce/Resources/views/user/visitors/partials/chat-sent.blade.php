{{-- Sent offers, with order and payment status --}}
<div x-show="tab === 'history'" class="flex-1 space-y-2 overflow-y-auto px-4 py-3 text-sm">
    <template x-for="p in chatData.proposals" :key="p.id">
        <div class="rounded-md border border-border-soft p-3">
            <div class="flex items-center justify-between gap-2">
                <span class="font-semibold text-title" x-text="(p.kind === 'order' ? @js(__('Order summary')) : @js(__('Cart offer'))) + ' · ' + p.currency + ' ' + p.total"></span>
                <span class="live-sales-status" :data-status="p.status" x-text="statusLabels[p.status] || p.status"></span>
            </div>
            <p class="mt-1 text-xs text-body" x-text="p.items.map((i) => [i.name, i.color].filter(Boolean).join(' · ') + ' × ' + (i.packs ? i.packs + ' ' + @js(__('packs')) : i.quantity)).join(', ')"></p>
            <p class="mt-1 text-xs text-success" x-show="Number(p.discount) > 0"><i class="ph ph-tag"></i> <span x-text="(p.discount_type === 'percentage' ? p.discount_value + '% ' : '') + '− ' + p.discount"></span><span x-show="p.discount_type && p.status !== 'ordered'" x-text="' · ' + @js(__('ends')) + ' ' + offerEnds(p)"></span></p>
            <template x-if="p.order">
                <p class="mt-1 text-xs">
                    <span class="font-medium text-title" x-text="p.order.number"></span> ·
                    <span x-text="@js(__('Payment')) + ': ' + (p.order.payment_state || @js(__('pending')))"></span>
                </p>
            </template>
            <div class="mt-2 flex flex-wrap gap-2">
                <button type="button" class="btn btn-sm btn-outline" x-on:click="copyLink(p)" x-show="p.status === 'pending' || p.status === 'accepted'">
                    <i class="ph ph-link"></i> <span x-text="copied === p.id ? @js(__('Copied')) : @js(__('Copy payment link'))"></span>
                </button>
                <button type="button" class="btn btn-sm btn-soft-primary" x-on:click="paymentReminder(p)" x-show="p.order && p.order.payment_state !== 'paid'">
                    <i class="ph ph-bell"></i> {{ __('Payment reminder') }}
                </button>
            </div>
        </div>
    </template>
    <p x-show="!chatData.proposals.length" class="py-6 text-center text-xs text-body">{{ __('No offers sent yet.') }}</p>
</div>
