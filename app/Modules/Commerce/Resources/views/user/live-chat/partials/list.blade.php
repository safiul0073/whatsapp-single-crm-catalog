<section class="live-chat-list" aria-label="{{ __('Conversations') }}">
    <header class="space-y-3 border-b border-border-soft p-3">
        <div class="flex items-center justify-between gap-2">
            <h1 class="text-lg font-bold text-title">{{ __('Live Chat') }}</h1>
            <a href="{{ route('user.commerce.live-chat.discounts') }}" class="live-sales-link ml-auto"><i class="ph ph-tag"></i> {{ __('Discounts') }}</a>
            <span class="live-chat-online"><span class="size-2 rounded-full bg-success"></span><span x-text="counts.online + ' ' + @js(__('online'))"></span></span>
        </div>
        <div class="live-sales-search">
            <i class="ph ph-magnifying-glass"></i>
            <input type="search" class="form-input" placeholder="{{ __('Search name, phone or email') }}" aria-label="{{ __('Search customers') }}" x-model="query" x-on:input.debounce.350ms="resetList()">
        </div>
        <div class="live-chat-filters" role="group" aria-label="{{ __('Filter conversations') }}">
            <button type="button" :aria-pressed="filter === 'all'" x-on:click="setFilter('all')">{{ __('All') }}</button>
            <button type="button" :aria-pressed="filter === 'unread'" x-on:click="setFilter('unread')">{{ __('Unread') }} <b x-show="counts.unread" x-text="counts.unread"></b></button>
            <button type="button" :aria-pressed="filter === 'online'" x-on:click="setFilter('online')">{{ __('Online') }} <b x-show="counts.online" x-text="counts.online"></b></button>
            @can('crm.view')
                <button type="button" :aria-pressed="filter === 'follow_up'" x-on:click="setFilter('follow_up')">{{ __('Follow-up') }} <b x-show="counts.follow_up" x-text="counts.follow_up"></b></button>
            @endcan
        </div>
        @if ($categoryFilters->isNotEmpty())
            <select class="form-input text-sm" x-model="category" x-on:change="resetList()" aria-label="{{ __('Category') }}">
                <option value="">{{ __('All categories') }}</option>
                @foreach ($categoryFilters as $tag)
                    <option value="{{ $tag->id }}">{{ $tag->name }}</option>
                @endforeach
            </select>
        @endif
    </header>

    <p class="live-sales-error m-3" x-show="listError" x-cloak><i class="ph ph-warning-circle"></i> {{ __('Connection lost. Trying again…') }}</p>
    <ul class="min-h-0 flex-1 overflow-y-auto">
        <template x-for="c in conversations" :key="c.key">
            <li>
                <button type="button" class="live-chat-row" :aria-current="chat?.key === c.key" x-on:click="startChat(c)">
                    <span class="live-chat-avatar" :data-tone="tone(c)" :data-online="c.online"><span x-text="initials(c)"></span></span>
                    <span class="min-w-0 flex-1">
                        <span class="flex items-baseline justify-between gap-2">
                            <span class="truncate text-sm font-semibold text-title" x-text="nameOf(c)"></span>
                            <span class="shrink-0 text-xs text-body" x-text="shortTime(c.last_message?.at)"></span>
                        </span>
                        <span class="mt-0.5 flex items-center justify-between gap-2">
                            <span class="truncate text-sm" :class="c.unread ? 'font-semibold text-title' : 'text-body'">
                                <span x-show="drafts[c.key]" class="text-error">{{ __('Draft:') }}</span>
                                <span x-text="drafts[c.key] || preview(c)"></span>
                            </span>
                            <span class="live-chat-unread" x-show="c.unread" x-text="c.unread"></span>
                        </span>
                        <span class="mt-1 flex flex-wrap items-center gap-1" x-show="c.cart_pieces || c.categories.length || c.checkout_status !== 'browsing'">
                            <span class="live-sales-status" x-show="c.checkout_status !== 'browsing'" :data-status="c.checkout_status" x-text="statusLabels[c.checkout_status] || c.checkout_status"></span>
                            <span class="live-sales-cart-chip" x-show="c.cart_pieces"><i class="ph ph-shopping-cart mr-1"></i><span x-text="c.cart_pieces"></span></span>
                            <template x-for="tag in c.categories.slice(0, 2)" :key="tag.id"><span class="live-sales-cart-chip" x-text="tag.name"></span></template>
                        </span>
                    </span>
                </button>
            </li>
        </template>
        <li x-show="!listLoaded && !listError" class="p-6 text-center text-sm text-body">{{ __('Loading…') }}</li>
        <li x-show="listLoaded && !conversations.length" x-cloak class="p-6 text-center text-sm text-body">
            <span x-show="filter === 'all' && !query">{{ __('No conversations yet. Open Online to message someone who is on your store now.') }}</span>
            <span x-show="filter !== 'all' || query">{{ __('Nobody matches.') }}</span>
        </li>
        <li x-show="hasMore" x-cloak class="p-3 text-center"><button type="button" class="btn btn-sm btn-outline" x-on:click="loadConversations(true)">{{ __('Show more') }}</button></li>
    </ul>

    <nav class="live-chat-nav" aria-label="{{ __('Store') }}">
        <button type="button" :aria-current="filter !== 'online'" x-on:click="setFilter('all')"><i class="ph ph-chats-circle"></i>{{ __('Chats') }}</button>
        <button type="button" :aria-current="filter === 'online'" x-on:click="setFilter('online')"><i class="ph ph-globe-hemisphere-west"></i>{{ __('Visitors') }}</button>
        @can('commerce.orders.view')
            <a href="{{ route('user.commerce.orders.index') }}"><i class="ph ph-receipt"></i>{{ __('Orders') }}</a>
        @endcan
        @can('commerce.products.view')
            <a href="{{ route('user.commerce.products.index') }}"><i class="ph ph-package"></i>{{ __('Products') }}</a>
        @endcan
        @can('commerce.customers.view')
            <a href="{{ route('user.commerce.customers.index') }}"><i class="ph ph-users-three"></i>{{ __('Customers') }}</a>
        @endcan
    </nav>
</section>
