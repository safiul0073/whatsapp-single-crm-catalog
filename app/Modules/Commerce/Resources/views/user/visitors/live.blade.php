<x-layouts.user :title="__('Live visitors')">
    <div class="space-y-5" x-data="visitorLive('{{ route('user.commerce.visitors.live') }}', '{{ route('user.commerce.visitors.index') }}', {{ (int) $liveCount }}, @js(['guest' => __('Guest'), 'newVisitor' => __('New visitor'), 'addedToCart' => __('Added to cart'), 'checkoutStarted' => __('Checkout started'), 'orderCompleted' => __('Order completed'), 'paymentPending' => __('Payment pending'), 'newMessage' => __('New message'), 'status' => ['browsing' => __('Browsing'), 'cart' => __('Has cart'), 'checkout' => __('In checkout'), 'completed' => __('Ordered'), 'payment_pending' => __('Payment pending'), 'abandoned' => __('Left the cart'), 'pending' => __('Waiting'), 'accepted' => __('Accepted'), 'declined' => __('Declined'), 'ordered' => __('Ordered'), 'expired' => __('Expired')], 'reminder' => __('Your order :number is waiting for payment. Can I help you complete it?'), 'incomingCall' => __('Incoming call'), 'noMedia' => __('This browser cannot make calls. Use Chrome, Safari or Edge over HTTPS.'), 'mediaDenied' => __('Allow microphone (and camera) access for this site in the browser, then try again.'), 'mediaMissing' => __('No microphone or camera was found on this device.'), 'callFailed' => __('The call could not connect. Check the TURN server settings.'), 'call_declined' => __('The customer declined the call.'), 'call_missed' => __('No answer.'), 'call_ended' => __('Call ended.')]), '{{ route('user.commerce.live-chat.products') }}', @js($reverb))">
        @include('commerce::user.visitors.partials.header')

        <div class="grid gap-3 sm:grid-cols-3">
            <div class="visitor-stat">
                <p class="visitor-stat-label">{{ __('Online now') }}</p>
                <p class="visitor-stat-value flex items-center gap-2"><span class="inline-block size-2.5 animate-pulse rounded-full bg-success"></span><span x-text="live.count">{{ $liveCount }}</span></p>
                <p class="mt-1 text-xs text-body">{{ __('Active in the last :m minutes', ['m' => \App\Modules\Commerce\Storefront\Services\VisitorAnalyticsService::LIVE_MINUTES]) }}</p>
            </div>
            <div class="visitor-stat sm:col-span-2">
                <p class="visitor-stat-label">{{ __('Active cities right now') }}</p>
                <div class="mt-2 flex flex-wrap gap-1.5">
                    <template x-for="place in live.cities" :key="place.city">
                        <span class="inline-flex items-center gap-1.5 rounded-full border border-border-soft bg-section px-2.5 py-1 text-xs">
                            <i class="ph ph-map-pin text-primary"></i>
                            <span class="font-medium text-title" x-text="place.city"></span>
                            <span class="font-semibold tabular-nums text-primary" x-text="place.count"></span>
                        </span>
                    </template>
                    <span x-show="loaded && live.cities.length === 0" class="text-xs text-body">{{ __('Nobody is on the store right now.') }}</span>
                </div>
            </div>
        </div>

        <section class="card overflow-hidden p-0">
            <div class="flex items-center justify-between border-b border-border-soft bg-neutral-50/50 px-4 py-3">
                <h2 class="text-sm font-semibold text-title">{{ __('Visitors on the store') }}</h2>
                <span class="text-xs text-body">{{ __('Auto-refreshes every 5 seconds') }}</span>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[980px] text-left text-sm">
                    <thead>
                        <tr class="border-b border-border-soft text-xs font-semibold uppercase text-neutral-600">
                            <th class="px-4 py-2.5">{{ __('Visitor') }}</th>
                            <th class="px-4 py-2.5">{{ __('City') }}</th>
                            <th class="px-4 py-2.5">{{ __('Country') }}</th>
                            <th class="px-4 py-2.5">{{ __('Device') }}</th>
                            <th class="px-4 py-2.5">{{ __('Current page') }}</th>
                            <th class="px-4 py-2.5">{{ __('On site') }}</th>
                            <th class="px-4 py-2.5">{{ __('Cart') }}</th>
                            <th class="px-4 py-2.5">{{ __('Status') }}</th>
                            <th class="px-4 py-2.5">{{ __('Last seen') }}</th>
                            <th class="px-4 py-2.5"><span class="sr-only">{{ __('Chat') }}</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border-soft">
                        <template x-for="v in live.visitors" :key="v.id">
                            <tr class="cursor-pointer hover:bg-neutral-50" x-on:click="openTimeline(v.id, v.customer || v.ip)">
                                <td class="px-4 py-2.5 font-medium text-title" x-text="v.customer || @js(__('Guest'))"></td>
                                <td class="px-4 py-2.5">
                                    <span class="font-medium text-title" x-text="v.city || '—'"></span>
                                    <span class="block text-xs text-body" x-show="v.region" x-text="v.region"></span>
                                </td>
                                <td class="px-4 py-2.5" x-text="v.country || '—'"></td>
                                <td class="px-4 py-2.5">
                                    <span class="capitalize text-title" x-text="v.device || '—'"></span>
                                    <span class="block text-xs text-body" x-text="[v.os, v.browser].filter(Boolean).join(' · ')"></span>
                                </td>
                                <td class="max-w-xs truncate px-4 py-2.5" x-text="v.current_path || v.path || '—'"></td>
                                <td class="px-4 py-2.5 text-xs tabular-nums" x-text="duration(v.on_site_seconds)"></td>
                                <td class="px-4 py-2.5 text-xs">
                                    <span x-show="v.cart_pieces > 0" class="inline-flex items-center gap-1 font-medium text-title"><i class="ph ph-shopping-cart"></i><span x-text="v.cart_pieces"></span></span>
                                    <span x-show="!v.cart_pieces" class="text-body">—</span>
                                </td>
                                <td class="px-4 py-2.5">
                                    <span class="live-sales-status" :data-status="v.checkout_status" x-text="statusLabels[v.checkout_status] || v.checkout_status"></span>
                                    <span x-show="v.bot === 'human'" class="live-sales-bot" data-state="human" title="{{ __('The chatbot handed this visitor to a person') }}"><i class="ph ph-hand-waving"></i> {{ __('Wants a person') }}</span>
                                    <span x-show="v.bot === 'bot'" class="live-sales-bot" title="{{ __('Chatting with the chatbot') }}"><i class="ph ph-robot"></i> {{ __('Bot chat') }}</span>
                                </td>
                                <td class="px-4 py-2.5 text-xs text-body" x-text="v.last_seen"></td>
                                <td class="px-4 py-2.5 text-right">
                                    @can('commerce.live-sales.manage')
                                        <button type="button" x-show="v.incoming_call" class="btn btn-success btn-sm mr-1 whitespace-nowrap" x-on:click.stop="acceptIncoming(v)">
                                            <i class="ph ph-phone-incoming"></i> {{ __('Answer call') }}
                                        </button>
                                        <button type="button" class="btn btn-primary btn-sm relative whitespace-nowrap" x-on:click.stop="startChat(v)">
                                            <i class="ph ph-chat-circle-dots"></i> {{ __('Start chat') }}
                                            <span x-show="v.unread > 0" class="live-sales-badge" x-text="v.unread"></span>
                                        </button>
                                    @endcan
                                </td>
                            </tr>
                        </template>
                        <tr x-show="loaded && live.visitors.length === 0">
                            <td colspan="10" class="py-6 text-center text-sm text-body">{{ __('Nobody is on the store right now.') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        @include('commerce::user.visitors.partials.journey')
        @include('commerce::user.visitors.partials.sales-chat')
        @include('commerce::user.visitors.partials.call-window')
    </div>
</x-layouts.user>
