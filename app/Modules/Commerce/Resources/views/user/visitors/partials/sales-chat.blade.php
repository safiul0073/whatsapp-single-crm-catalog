{{-- Sales alerts: new visitor, cart, checkout and message events from the live poll. --}}
<div class="live-sales-alerts" aria-live="polite">
    <template x-for="a in alerts" :key="a.id">
        <button type="button" class="live-sales-alert" x-on:click="startChat(a.visitor)">
            <i class="ph ph-bell-ringing text-primary"></i>
            <span x-text="a.text"></span>
        </button>
    </template>
</div>

{{-- Agent drawer: the visitor's cart, the chat, and the offer / assisted order builder. --}}
<div x-show="chat !== null" x-cloak class="live-sales-drawer-backdrop" x-on:keydown.escape.window="closeChat()">
    <aside class="live-sales-drawer" role="dialog" aria-modal="true" x-on:click.outside="closeChat()">
        <header class="flex items-center justify-between gap-3 border-b border-border-soft px-4 py-3">
            <div class="min-w-0">
                <h3 class="truncate text-sm font-semibold text-title" x-text="chat?.customer || @js(__('Guest'))"></h3>
                <p class="truncate text-xs text-body" x-text="[chat?.city, chat?.device, chat?.current_path].filter(Boolean).join(' · ')"></p>
            </div>
            <div class="flex shrink-0 items-center gap-1">
                <button type="button" class="live-sales-call-btn" x-on:click="startCall('audio')" x-bind:disabled="call !== null || callPending" title="{{ __('Voice call') }}" aria-label="{{ __('Voice call') }}"><i class="ph ph-phone"></i></button>
                <button type="button" class="live-sales-call-btn" x-on:click="startCall('video')" x-bind:disabled="call !== null || callPending" title="{{ __('Video call') }}" aria-label="{{ __('Video call') }}"><i class="ph ph-video-camera"></i></button>
                <button type="button" class="text-neutral-400 hover:text-neutral-700 disabled:opacity-40" x-on:click="closeChat()" aria-label="{{ __('Close') }}"><i class="ph ph-x text-lg"></i></button>
            </div>
        </header>
        @include('commerce::user.visitors.partials.chat-call')

        <section class="border-b border-border-soft px-4 py-3">
            @include('commerce::user.visitors.partials.chat-cart')
        </section>

        <nav class="live-sales-tabs" role="tablist">
            <button type="button" role="tab" :aria-selected="tab === 'chat'" x-on:click="tab = 'chat'; scrollChat()">{{ __('Chat') }}</button>
            <button type="button" role="tab" :aria-selected="tab === 'offer'" x-on:click="tab = 'offer'">{{ __('Offer / order') }}</button>
            <button type="button" role="tab" :aria-selected="tab === 'history'" x-on:click="tab = 'history'">{{ __('Sent offers') }} <span class="tabular-nums" x-show="chatData.proposals.length" x-text="'(' + chatData.proposals.length + ')'"></span></button>
        </nav>

        {{-- Chat --}}
        <div x-show="tab === 'chat'" class="flex min-h-0 flex-1 flex-col">
            <div class="flex-1 space-y-2 overflow-y-auto px-4 py-3" x-ref="chatMessages">
                @include('commerce::user.visitors.partials.chat-messages')
            </div>

            @include('commerce::user.visitors.partials.chat-help')
            <form class="flex items-end gap-2 p-3" x-on:submit.prevent="sendChat()">
                <textarea x-ref="chatInput" x-model="draft" x-on:input="typed()" x-on:keydown.enter="if (! $event.shiftKey) { $event.preventDefault(); sendChat(); }" rows="2" maxlength="2000" class="form-input flex-1 resize-none text-sm" placeholder="{{ __('Write a message…') }}"></textarea>
                <button type="submit" class="btn btn-primary" :disabled="sending || !draft.trim()"><i class="ph ph-paper-plane-right"></i><span class="sr-only">{{ __('Send') }}</span></button>
            </form>
        </div>
        @include('commerce::user.visitors.partials.chat-offer')

        @include('commerce::user.visitors.partials.chat-sent')

        <p class="px-3 pb-3 text-[11px] text-body">{{ __('Never ask for card numbers, CVV, PIN or OTP. Customers pay only on the secure checkout page; card numbers typed in chat are masked.') }}</p>
    </aside>
</div>
