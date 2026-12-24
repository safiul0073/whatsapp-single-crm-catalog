{{-- Store alerts pop up on every page. Live Chat and Live visitors already show messages and visitors themselves. --}}
@php
    $showsVisitors = request()->routeIs('user.commerce.live-chat.index', 'user.commerce.visitors.live-page');
@endphp
<div class="owner-alerts" role="status" aria-live="polite" x-data="ownerAlerts(@js(['url' => route('user.system-notifications.alerts'), 'now' => now()->getTimestamp(), 'quiet' => $showsVisitors ? ['message', 'cart', 'visitor_new', 'customer_back'] : []]))">
    <template x-for="alert in items" :key="alert.id">
        <div class="owner-alert">
            <a class="owner-alert-link" :href="alert.url || @js(route('user.system-notifications.index'))">
                <i class="ph text-xl text-primary" :class="alert.icon"></i>
                <span class="min-w-0 flex-1">
                    <b class="block truncate text-sm font-semibold text-title" x-text="alert.title"></b>
                    <span class="line-clamp-2 text-xs text-body" x-text="alert.body"></span>
                </span>
            </a>
            <button type="button" class="owner-alert-close" x-on:click="close(alert.id)" aria-label="{{ __('Dismiss') }}"><i class="ph ph-x"></i></button>
        </div>
    </template>
</div>
