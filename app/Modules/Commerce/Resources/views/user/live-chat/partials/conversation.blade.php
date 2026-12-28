<section class="live-chat-main" aria-label="{{ __('Conversation') }}">
    <div class="m-auto p-6 text-center text-sm text-body" x-show="chat === null">
        <i class="ph ph-chats-circle text-4xl text-neutral-400"></i>
        <p class="mt-2">{{ __('Choose a customer to see their chat, cart and history.') }}</p>
    </div>

    <div class="flex min-h-0 flex-1 flex-col" x-show="chat !== null" x-cloak>
        <header class="live-chat-head">
            <button type="button" class="live-chat-icon lg:hidden!" x-on:click="closeChat()" aria-label="{{ __('Back to conversations') }}"><i class="ph ph-arrow-left"></i></button>
            <button type="button" class="flex min-w-0 flex-1 items-center gap-2.5 text-left" x-on:click="pane = 'profile'" title="{{ __('View profile') }}">
                <span class="live-chat-avatar" :data-tone="tone(chat)" :data-online="chat?.online"><span x-text="initials(chat)"></span></span>
                <span class="min-w-0">
                    <span class="block truncate text-sm font-semibold text-title" x-text="nameOf(chat)"></span>
                    <span class="block truncate text-xs" :class="chat?.online ? 'text-success' : 'text-body'" x-text="chatData.thread.typing ? @js(__('Typing…')) : (chat?.online ? @js(__('Online')) : @js(__('Last seen')) + ' ' + (chat?.last_seen || ''))"></span>
                </span>
            </button>
            @if ($canManage)
                <button type="button" class="live-chat-icon" x-on:click="startCall('audio')" :disabled="call !== null || callPending || !chat?.online" aria-label="{{ __('Voice call') }}" title="{{ __('Voice call') }}"><i class="ph ph-phone"></i></button>
                <button type="button" class="live-chat-icon" x-on:click="startCall('video')" :disabled="call !== null || callPending || !chat?.online" aria-label="{{ __('Video call') }}" title="{{ __('Video call') }}"><i class="ph ph-video-camera"></i></button>
            @endif
            <button type="button" class="live-chat-icon xl:hidden!" x-on:click="pane = 'profile'" aria-label="{{ __('View profile') }}" title="{{ __('View profile') }}"><i class="ph ph-user-circle"></i></button>
        </header>

        {{-- One tap to another customer without going back to the list --}}
        <div class="live-chat-switch" x-show="switchList().length">
            <template x-for="c in switchList()" :key="c.key">
                <button type="button" class="relative shrink-0" x-on:click="startChat(c)" :title="nameOf(c)" :aria-label="nameOf(c)">
                    <span class="live-chat-avatar" :data-tone="tone(c)" :data-online="c.online"><span x-text="initials(c)"></span></span>
                    <span class="live-sales-badge" x-show="c.unread" x-text="c.unread"></span>
                </button>
            </template>
            <button type="button" class="live-chat-more" x-show="conversations.length > 7" x-on:click="closeChat()" x-text="'+' + (conversations.length - 7)" aria-label="{{ __('All conversations') }}"></button>
        </div>

        @if ($canManage)
            @include('commerce::user.visitors.partials.chat-call')
        @endif

        <div class="live-chat-viewing" x-show="chat?.current_path">
            <i class="ph ph-eye text-base text-primary"></i>
            <span class="min-w-0 flex-1 truncate"><span x-text="chat?.online ? @js(__('Viewing')) : @js(__('Last viewed'))"></span> <b class="font-semibold text-title" x-text="pageName(chat?.current_path)"></b></span>
            @if ($canManage)
                <button type="button" class="btn btn-sm btn-soft-primary shrink-0" x-on:click="createOrder()"><i class="ph" :class="assisting() ? 'ph-eye' : 'ph-plus'"></i> <span x-text="assisting() ? @js(__('View live order')) : @js(__('Create order'))"></span></button>
            @endif
        </div>

        <p class="live-chat-oncall" x-show="call && call.visitor.id !== chat?.id"><i class="ph ph-lock-simple"></i> <span x-text="call ? @js(__('You are on a call with :name. This customer cannot see or hear it.')).replace(':name', callName()) : ''"></span></p>

        <nav class="live-sales-tabs overflow-x-auto" role="tablist">
            <button type="button" role="tab" :aria-selected="tab === 'chat'" x-on:click="tab = 'chat'; scrollChat()">{{ __('Chat') }}</button>
            <button type="button" role="tab" class="whitespace-nowrap" :aria-selected="tab === 'cart'" x-on:click="tab = 'cart'"><span class="live-order-dot mr-1" x-show="chatData.assist?.status === 'active'"></span>{{ __('Cart') }} <span x-show="chat?.cart_pieces" x-text="'(' + chat?.cart_pieces + ')'"></span></button>
            @if ($canManage)
                <button type="button" role="tab" class="whitespace-nowrap" :aria-selected="tab === 'offer'" x-on:click="tab = 'offer'">{{ __('Offer / order') }}</button>
            @endif
            <button type="button" role="tab" class="whitespace-nowrap" :aria-selected="tab === 'history'" x-on:click="tab = 'history'">{{ __('Sent offers') }} <span x-show="chatData.proposals.length" x-text="'(' + chatData.proposals.length + ')'"></span></button>
        </nav>

        <div x-show="tab === 'chat'" class="relative flex min-h-0 flex-1 flex-col">
            <div class="live-chat-messages" x-ref="chatMessages">
                @include('commerce::user.visitors.partials.chat-messages')
            </div>
            @if ($canManage)
                @include('commerce::user.live-chat.partials.tools')
            @endif
            <p class="live-sales-error mx-3 mt-2" x-show="chatError"><i class="ph ph-warning-circle"></i> <span x-text="chatError"></span></p>
            @if ($canManage)
                @include('commerce::user.visitors.partials.chat-help', ['showTemplates' => true])
                @include('commerce::user.live-chat.partials.composer')
            @endif
        </div>
        <div x-show="tab === 'cart'" class="min-h-0 flex-1 overflow-y-auto p-4">
            <p class="live-sales-error mb-3" x-show="chatError"><i class="ph ph-warning-circle"></i> <span x-text="chatError"></span></p>
            @include('commerce::user.live-chat.partials.live-order')
            @include('commerce::user.visitors.partials.chat-cart')
        </div>
        @if ($canManage)
            @include('commerce::user.visitors.partials.chat-offer')
        @endif
        @include('commerce::user.visitors.partials.chat-sent')
    </div>
</section>
