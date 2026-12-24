{{-- Customer calls ring on every page. Live Chat and Live visitors show them in the page itself. --}}
@if (Route::has('user.commerce.live-chat.ringing') && ! request()->routeIs('user.commerce.live-chat.index', 'user.commerce.visitors.live-page') && auth()->user()?->can('commerce.live-sales.manage'))
    <div class="call-ring" aria-live="assertive" x-data="callRing(@js(['ringing' => route('user.commerce.live-chat.ringing'), 'chat' => route('user.commerce.live-chat.index'), 'visitors' => route('user.commerce.visitors.index')]))">
        <template x-for="call in calls" :key="call.id">
            <div class="call-ring-card">
                <i class="ph text-xl text-success" :class="call.media === 'video' ? 'ph-video-camera' : 'ph-phone-incoming'"></i>
                <span class="min-w-0 flex-1">
                    <b class="block truncate text-sm font-semibold text-title" x-text="call.name"></b>
                    <span class="block text-xs text-body" x-text="call.media === 'video' ? @js(__('Incoming video call')) : @js(__('Incoming voice call'))"></span>
                </span>
                <button type="button" class="btn btn-sm btn-soft-error" x-on:click="end(call.visitor_id, call.id, 'decline')">{{ __('Decline') }}</button>
                <a class="btn btn-sm btn-primary" :href="answerUrl(call)">{{ __('Answer') }}</a>
            </div>
        </template>
        <template x-if="left">
            <div class="call-ring-card">
                <i class="ph ph-phone-call text-xl text-success"></i>
                <span class="min-w-0 flex-1 truncate text-sm text-title" x-text="@js(__('On a call with')) + ' ' + left.visitor.name"></span>
                <button type="button" class="btn btn-sm btn-soft-error" x-on:click="endLeft()">{{ __('Hang up') }}</button>
                <a class="btn btn-sm btn-primary" :href="returnUrl()">{{ __('Return') }}</a>
            </div>
        </template>
    </div>
@endif
