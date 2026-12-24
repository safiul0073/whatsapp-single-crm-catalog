{{-- Ordering together: what the customer agreed to share while they shop --}}
<section class="live-order" x-show="chatData.assist || chat?.online">
    <div class="flex items-center justify-between gap-2">
        <h4 class="flex items-center gap-2 text-sm font-semibold text-title">
            <span class="live-order-dot" x-show="chatData.assist?.status === 'active'"></span>
            {{ __('Order together') }}
        </h4>
        @if ($canManage)
            <button type="button" class="btn btn-sm btn-soft-primary" x-show="!assisting() && chat?.online" :disabled="assistBusy" x-on:click="runAssist('invite')" x-text="chatData.assist ? @js(__('Ask again')) : @js(__('Ask customer'))"></button>
            <button type="button" class="btn btn-sm btn-soft-error" x-show="assisting()" :disabled="assistBusy" x-on:click="runAssist('stop')" x-text="chatData.assist?.status === 'invited' ? @js(__('Cancel')) : @js(__('Stop'))"></button>
        @endif
    </div>
    <p class="mt-1 text-sm text-body" x-show="!chatData.assist">{{ __('Ask the customer to order together. If they agree, you see the product, colors, packs and cart as they choose.') }}</p>
    <p class="mt-1 text-sm text-body" x-show="chatData.assist?.status === 'invited'">{{ __('Waiting for the customer to press Start Order…') }}</p>
    <p class="mt-1 text-sm text-body" x-show="chatData.assist?.status === 'declined'">{{ __('The customer chose “Maybe later”.') }}</p>
    <p class="mt-1 text-sm text-body" x-show="chatData.assist?.status === 'ended'" x-text="chatData.assist?.ended_by === 'customer' ? @js(__('The customer stopped sharing.')) : @js(__('This session has ended.'))"></p>

    <template x-if="chatData.assist?.selection">
        <div class="live-order-choice">
            <p class="text-xs text-body">{{ __('Choosing now, not in the cart yet') }}</p>
            <p class="font-semibold text-title" x-text="chatData.assist.selection.product"></p>
            <ul class="mt-1.5 flex flex-wrap gap-1.5">
                <template x-for="(line, i) in chatData.assist.selection.lines" :key="i">
                    <li class="live-order-line">
                        <span x-text="[line.color, line.size].filter(Boolean).join(' · ') || @js(__('No color yet'))"></span>
                        <b class="tabular-nums" x-show="line.quantity > 0" x-text="line.quantity + ' ' + (chatData.assist.selection.mode === 'wholesale' ? (line.quantity === 1 ? @js(__('pack')) : @js(__('packs'))) : (line.quantity === 1 ? @js(__('piece')) : @js(__('pieces'))))"></b>
                    </li>
                </template>
            </ul>
        </div>
    </template>
    <ol class="live-order-events" x-show="chatData.assist?.status === 'active' || chatData.assist?.events?.length">
        <template x-for="(event, i) in chatData.assist?.events || []" :key="event.at + i">
            <li>
                <i class="ph" :class="'ph-' + event.icon"></i>
                <span class="min-w-0 flex-1" x-text="event.text"></span>
                <time class="shrink-0 text-xs tabular-nums text-body" x-text="new Date(event.at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })"></time>
            </li>
        </template>
        <li class="text-body" x-show="!chatData.assist?.events?.length">{{ __('The customer has started. Their choices show here.') }}</li>
    </ol>
</section>
