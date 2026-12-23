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
                <button type="button" class="live-sales-call-btn" x-on:click="startCall('audio')" x-bind:disabled="call !== null" title="{{ __('Voice call') }}" aria-label="{{ __('Voice call') }}"><i class="ph ph-phone"></i></button>
                <button type="button" class="live-sales-call-btn" x-on:click="startCall('video')" x-bind:disabled="call !== null" title="{{ __('Video call') }}" aria-label="{{ __('Video call') }}"><i class="ph ph-video-camera"></i></button>
                <button type="button" class="text-neutral-400 hover:text-neutral-700 disabled:opacity-40" x-on:click="closeChat()" x-bind:disabled="call !== null" aria-label="{{ __('Close') }}"><i class="ph ph-x text-lg"></i></button>
            </div>
        </header>
        <div x-show="!call && chatData.call && chatData.call.status === 'ringing' && chatData.call.direction === 'inbound'" class="live-sales-call-ring">
            <span><i class="ph ph-phone-incoming"></i> <span x-text="chatData.call?.media === 'video' ? @js(__('Customer wants a video call')) : @js(__('Customer wants a voice call'))"></span></span>
            <button type="button" class="btn btn-primary btn-sm" x-on:click="acceptIncoming({ ...chat, incoming_call: chatData.call })">{{ __('Answer') }}</button>
        </div>
        <section x-show="call !== null" x-cloak class="live-sales-call">
            <video x-ref="remoteVideo" class="live-sales-call-remote" autoplay playsinline x-show="call?.media === 'video'"></video>
            <video x-ref="localVideo" class="live-sales-call-local" autoplay playsinline muted x-show="call?.media === 'video' && !cameraOff"></video>
            <div class="live-sales-call-bar">
                <span class="text-xs" x-text="call?.status === 'ringing' ? @js(__('Ringing…')) : duration(callSeconds)"></span>
                <div class="flex items-center gap-2">
                    <button type="button" class="live-sales-call-btn" x-on:click="toggleMute()" x-bind:aria-pressed="muted" aria-label="{{ __('Mute') }}"><i class="ph" :class="muted ? 'ph-microphone-slash' : 'ph-microphone'"></i></button>
                    <button type="button" class="live-sales-call-btn" x-show="call?.media === 'video'" x-on:click="toggleCamera()" x-bind:aria-pressed="cameraOff" aria-label="{{ __('Camera') }}"><i class="ph" :class="cameraOff ? 'ph-video-camera-slash' : 'ph-video-camera'"></i></button>
                    <button type="button" class="live-sales-call-hangup" x-on:click="hangUp()" aria-label="{{ __('Hang up') }}"><i class="ph ph-phone-x"></i></button>
                </div>
            </div>
        </section>
        <p x-show="callNote" x-text="callNote" class="border-b border-border-soft bg-warning/10 px-4 py-2 text-xs text-title"></p>

        <section class="border-b border-border-soft px-4 py-3">
            <div class="live-sales-cart">
                <header class="live-sales-cart-head">
                    <span class="flex items-center gap-2">
                        <i class="ph ph-shopping-cart text-base text-primary" aria-hidden="true"></i>
                        <span class="font-semibold text-title">{{ __('Shopping cart') }}</span>
                        <span class="live-sales-cart-count" x-show="chatData.cart && chatData.cart.items.length" x-text="chatData.cart ? chatData.cart.items.reduce((n, item) => n + Number(item.quantity), 0) : 0"></span>
                    </span>
                    <span class="live-sales-status" :data-status="chat?.checkout_status" x-text="statusLabels[chat?.checkout_status] || ''"></span>
                </header>
                <template x-if="chatData.cart && chatData.cart.items.length">
                    <div>
                        <ul class="live-sales-cart-items">
                            <template x-for="product in cartGroups()" :key="product.key">
                                <li class="live-sales-product">
                                    <div class="live-sales-product-head">
                                        <span class="live-sales-cart-thumb !size-9">
                                            <img x-show="product.image" :src="product.image" alt="" class="size-full object-cover">
                                            <i x-show="!product.image" class="ph ph-image text-neutral-400" aria-hidden="true"></i>
                                        </span>
                                        <span class="min-w-0 flex-1">
                                            <span class="block truncate text-sm font-semibold text-title" :title="product.name" x-text="product.name"></span>
                                            <span class="block truncate text-xs text-body">
                                                <span x-text="product.colorCount + ' ' + (product.colorCount === 1 ? @js(__('color')) : @js(__('colors'))) + ' · ' + product.sizeCount + ' ' + (product.sizeCount === 1 ? @js(__('size')) : @js(__('sizes')))"></span>
                                                <b class="font-semibold text-title" x-show="product.price" x-text="' · ' + chatData.cart.currency + ' ' + product.price + ' ' + @js(__('per piece'))"></b>
                                            </span>
                                        </span>
                                    </div>
                                    <ul class="live-sales-colors">
                                        <template x-for="c in product.colors" :key="c.key">
                                            <li class="live-sales-color">
                                                <span class="live-sales-cart-thumb">
                                                    <img x-show="c.image" :src="c.image" alt="" class="size-full object-cover">
                                                    <i x-show="!c.image" class="ph ph-image text-lg text-neutral-400" aria-hidden="true"></i>
                                                </span>
                                                <span class="min-w-0 flex-1">
                                                    <span class="flex items-baseline justify-between gap-2">
                                                        <span class="truncate text-sm font-semibold text-title" x-text="c.color || @js(__('Default'))"></span>
                                                        <span class="shrink-0 text-sm font-semibold tabular-nums text-title" x-text="c.total"></span>
                                                    </span>
                                                    <span class="mt-1.5 flex flex-wrap gap-1">
                                                        <template x-for="s in c.sizes" :key="s.size">
                                                            <span class="live-sales-size"><span x-text="s.size"></span><b x-text="s.quantity"></b></span>
                                                        </template>
                                                    </span>
                                                    <span class="mt-1 block text-right text-xs tabular-nums text-neutral-400" x-text="c.quantity + ' ' + @js(__('pcs'))"></span>
                                                </span>
                                            </li>
                                        </template>
                                    </ul>
                                </li>
                            </template>
                        </ul>
                        <dl class="live-sales-cart-totals">
                            <div x-show="Number(chatData.cart.discount) > 0" class="flex justify-between text-xs text-body">
                                <dt>{{ __('Subtotal') }}</dt>
                                <dd class="tabular-nums" x-text="chatData.cart.subtotal"></dd>
                            </div>
                            <div x-show="Number(chatData.cart.discount) > 0" class="flex justify-between text-xs text-success">
                                <dt>{{ __('Discount') }}</dt>
                                <dd class="tabular-nums" x-text="'− ' + chatData.cart.discount"></dd>
                            </div>
                            <div class="flex items-baseline justify-between">
                                <dt class="text-sm font-medium text-title">{{ __('Cart value') }}</dt>
                                <dd class="text-base font-bold tabular-nums text-primary" x-text="chatData.cart.currency + ' ' + chatData.cart.total"></dd>
                            </div>
                        </dl>
                    </div>
                </template>
                <p x-show="!chatData.cart || !chatData.cart.items.length" class="live-sales-cart-empty">{{ __('The cart is empty.') }}</p>
            </div>
        </section>

        <nav class="live-sales-tabs" role="tablist">
            <button type="button" role="tab" :aria-selected="tab === 'chat'" x-on:click="tab = 'chat'; scrollChat()">{{ __('Chat') }}</button>
            <button type="button" role="tab" :aria-selected="tab === 'offer'" x-on:click="tab = 'offer'">{{ __('Offer / order') }}</button>
            <button type="button" role="tab" :aria-selected="tab === 'history'" x-on:click="tab = 'history'">{{ __('Sent offers') }} <span class="tabular-nums" x-show="chatData.proposals.length" x-text="'(' + chatData.proposals.length + ')'"></span></button>
        </nav>

        {{-- Chat --}}
        <div x-show="tab === 'chat'" class="flex min-h-0 flex-1 flex-col">
            <div class="flex-1 space-y-2 overflow-y-auto px-4 py-3" x-ref="chatMessages">
                <details x-show="chatData.bot && chatData.bot.messages.length" class="live-sales-bot-log">
                    <summary>
                        <i class="ph ph-robot"></i>
                        <span>{{ __('Chatbot conversation') }}</span>
                        <span class="text-body" x-text="'(' + (chatData.bot?.messages.length || 0) + ')'"></span>
                        <span x-show="chatData.bot?.state === 'bot'" class="text-xs text-body">· {{ __('your first message pauses the bot') }}</span>
                    </summary>
                    <template x-for="(b, i) in chatData.bot?.messages || []" :key="i">
                        <p class="text-xs"><span class="font-semibold" x-text="b.from === 'customer' ? @js(__('Visitor')) : @js(__('Bot'))"></span> <span class="text-body" x-text="b.at"></span><br><span class="whitespace-pre-line break-words" x-text="b.body"></span></p>
                    </template>
                </details>
                <template x-for="m in chatData.thread.messages" :key="m.id">
                    <div class="flex" :class="m.sender === 'agent' ? 'justify-end' : 'justify-start'">
                        <div class="live-sales-bubble" :data-sender="m.sender">
                            <template x-if="m.kind === 'proposal' && m.proposal">
                                <div class="mb-1">
                                    <p class="font-semibold" x-text="(m.proposal.kind === 'order' ? @js(__('Order summary')) : @js(__('Cart offer'))) + ' · ' + m.proposal.currency + ' ' + m.proposal.total"></p>
                                    <p class="text-xs opacity-80" x-text="m.proposal.items.length + ' ' + @js(__('items')) + ' · ' + (statusLabels[m.proposal.status] || m.proposal.status)"></p>
                                </div>
                            </template>
                            <template x-if="m.kind === 'help' && m.meta">
                                <p class="mb-1 font-semibold" x-text="m.meta.title"></p>
                            </template>
                            <p class="whitespace-pre-line break-words" x-show="m.kind !== 'proposal'" x-text="m.body"></p>
                            <p class="mt-0.5 text-right text-[10px] opacity-70" x-show="m.sender === 'agent'">
                                <span x-text="m.status === 'seen' ? @js(__('Seen')) : (m.status === 'delivered' ? @js(__('Delivered')) : @js(__('Sent')))"></span>
                            </p>
                        </div>
                    </div>
                </template>
                <p x-show="chatData.thread.messages.length === 0" class="py-6 text-center text-xs text-body">{{ __('Say hello — the visitor gets your message as a popup on their screen.') }}</p>
                <p x-show="chatData.thread.typing" class="text-xs italic text-body">{{ __('Visitor is typing…') }}</p>
            </div>

            <div class="flex flex-wrap items-center gap-2 border-t border-border-soft px-3 pt-2">
                <button type="button" class="btn btn-sm btn-soft-primary" x-on:click="sendHelp('how_to_order')"><i class="ph ph-video"></i> {{ __('How to order') }}</button>
                <select class="visitor-select flex-1 text-xs" x-model="helpMethod" aria-label="{{ __('Payment method') }}">
                    <option value="">{{ __('How to pay with…') }}</option>
                    <template x-for="method in chatData.payment_methods" :key="method.id">
                        <option :value="method.id" x-text="method.name"></option>
                    </template>
                </select>
                <button type="button" class="btn btn-sm btn-soft-primary" :disabled="!helpMethod" x-on:click="sendHelp('payment')">{{ __('Send') }}</button>
            </div>
            <form class="flex items-end gap-2 p-3" x-on:submit.prevent="sendChat()">
                <textarea x-ref="chatInput" x-model="draft" x-on:input="typed()" x-on:keydown.enter="if (! $event.shiftKey) { $event.preventDefault(); sendChat(); }" rows="2" maxlength="2000" class="form-input flex-1 resize-none text-sm" placeholder="{{ __('Write a message…') }}"></textarea>
                <button type="submit" class="btn btn-primary" :disabled="sending || !draft.trim()"><i class="ph ph-paper-plane-right"></i><span class="sr-only">{{ __('Send') }}</span></button>
            </form>
        </div>
        {{-- Offer / assisted order builder --}}
        <div x-show="tab === 'offer'" class="flex min-h-0 flex-1 flex-col text-sm">
            <div class="flex-1 space-y-4 overflow-y-auto px-4 py-4">
                <div class="live-sales-segment" role="radiogroup" aria-label="{{ __('Offer type') }}">
                    <label class="live-sales-segment-option">
                        <input type="radio" class="sr-only" value="cart" x-model="offer.kind">
                        <i class="ph ph-tag"></i>
                        <span><span class="live-sales-segment-title">{{ __('Cart offer') }}</span><span class="live-sales-segment-hint">{{ __('Replaces their cart') }}</span></span>
                    </label>
                    <label class="live-sales-segment-option">
                        <input type="radio" class="sr-only" value="order" x-model="offer.kind">
                        <i class="ph ph-receipt"></i>
                        <span><span class="live-sales-segment-title">{{ __('Order summary') }}</span><span class="live-sales-segment-hint">{{ __('Confirm, then pay') }}</span></span>
                    </label>
                </div>
                <p class="live-sales-info"><i class="ph ph-info"></i>
                    <span x-show="offer.kind === 'cart'">{{ __('The customer approves the change and it replaces the retail items in their cart.') }}</span>
                    <span x-show="offer.kind === 'order'">{{ __('The customer confirms the summary, then pays on the secure checkout page.') }}</span>
                </p>

                {{-- Products --}}
                <section class="live-sales-section">
                    <div class="live-sales-section-head">
                        <h4><i class="ph ph-package"></i> {{ __('Products') }} <span class="live-sales-cart-count" x-show="offer.items.length" x-text="offer.items.length"></span></h4>
                        <button type="button" class="live-sales-link" x-on:click="offerFromCart()" x-show="chatData.cart && chatData.cart.items.length"><i class="ph ph-arrow-down"></i> {{ __('Use current cart') }}</button>
                    </div>

                    <ul class="live-sales-lines" x-show="offer.items.length">
                        <template x-for="(line, i) in offer.items" :key="line.variant_id">
                            <li class="live-sales-cart-item">
                                <span class="live-sales-cart-thumb">
                                    <img x-show="line.image" :src="line.image" alt="" class="size-full object-cover">
                                    <i x-show="!line.image" class="ph ph-image text-lg text-neutral-400" aria-hidden="true"></i>
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-sm font-medium text-title" :title="line.name || line.label" x-text="line.name || line.label"></span>
                                    <span class="mt-1 flex flex-wrap items-center gap-1">
                                        <span x-show="line.color" class="live-sales-cart-chip" x-text="line.color"></span>
                                        <span x-show="line.size" class="live-sales-cart-chip" x-text="line.size"></span>
                                        <span class="text-xs tabular-nums text-body" x-show="line.price" x-text="'× ' + line.price"></span>
                                    </span>
                                    <span class="mt-1.5 flex items-center gap-1.5">
                                        <input type="number" min="1" max="999" class="form-input live-sales-qty" x-model.number="line.quantity" x-on:change="offerPrice = null" aria-label="{{ __('Quantity') }}">
                                        <button type="button" class="live-sales-icon-btn" x-on:click="removeLine(i)" aria-label="{{ __('Remove') }}"><i class="ph ph-trash"></i></button>
                                    </span>
                                </span>
                                <span class="shrink-0 self-start text-sm font-semibold tabular-nums text-title" x-text="lineTotal(line)"></span>
                            </li>
                        </template>
                    </ul>
                    <p class="live-sales-cart-empty" x-show="!offer.items.length">{{ __('No products yet. Search below to add one.') }}</p>

                    <div class="live-sales-search">
                        <i class="ph ph-magnifying-glass"></i>
                        <input type="search" class="form-input" placeholder="{{ __('Search by product name or SKU') }}" x-model="productSearch" x-on:input.debounce.300ms="searchProducts()">
                    </div>
                    <ul class="live-sales-results" x-show="!pickProduct && productResults.length">
                        <template x-for="p in productResults" :key="p.id">
                            <li><button type="button" class="live-sales-result" x-on:click="choose(p)">
                                <span class="live-sales-cart-thumb !size-8">
                                    <img x-show="p.image_url" :src="p.image_url" alt="" class="size-full object-cover">
                                    <i x-show="!p.image_url" class="ph ph-image"></i>
                                </span>
                                <span class="min-w-0 flex-1 truncate" x-text="p.name"></span>
                                <i class="ph ph-plus text-primary"></i>
                            </button></li>
                        </template>
                    </ul>
                    <div class="live-sales-pick" x-show="pickProduct">
                        <p class="truncate text-xs font-semibold text-title" x-text="pickProduct?.name"></p>
                        <div class="flex items-center gap-2">
                            <select class="form-input min-w-0 flex-1 text-sm" x-model="pickVariant" aria-label="{{ __('Color / size') }}">
                                <template x-for="v in pickProduct?.variants ?? []" :key="v.id">
                                    <option :value="v.id" :disabled="v.available < 1" x-text="v.label + ' — ' + (v.available > 0 ? v.available + ' ' + @js(__('available')) : @js(__('out of stock')))"></option>
                                </template>
                            </select>
                            <input type="number" min="1" max="999" class="form-input live-sales-qty" x-model.number="pickQty" aria-label="{{ __('Quantity') }}">
                            <button type="button" class="btn btn-sm btn-primary shrink-0" x-on:click="addLine()"><i class="ph ph-plus"></i> {{ __('Add') }}</button>
                        </div>
                    </div>
                </section>

                {{-- Discount and note --}}
                <section class="live-sales-section">
                    <label class="live-sales-field">
                        <span>{{ __('Coupon code') }} <em>{{ __('Optional') }}</em></span>
                        <input type="text" maxlength="50" class="form-input uppercase" placeholder="{{ __('e.g. SAVE10') }}" x-model="offer.coupon_code" x-on:change="offerPrice = null">
                    </label>
                    <label class="live-sales-field">
                        <span>{{ __('Note to the customer') }} <em>{{ __('Optional') }}</em></span>
                        <textarea rows="2" maxlength="1000" class="form-input resize-none" placeholder="{{ __('A short message shown with the offer') }}" x-model="offer.note"></textarea>
                    </label>
                </section>

                {{-- Delivery (order only) --}}
                <section class="live-sales-section" x-show="offer.kind === 'order'">
                    <div class="live-sales-section-head"><h4><i class="ph ph-truck"></i> {{ __('Delivery') }}</h4></div>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="live-sales-field"><span>{{ __('Receiver name') }}</span><input type="text" maxlength="120" class="form-input" x-model="offer.shipping_address.name"></label>
                        <label class="live-sales-field"><span>{{ __('Phone') }}</span><input type="tel" maxlength="30" class="form-input" x-model="offer.shipping_address.phone"></label>
                        <label class="live-sales-field sm:col-span-2"><span>{{ __('Shipping address') }}</span><input type="text" maxlength="500" class="form-input" x-model="offer.shipping_address.address"></label>
                        <label class="live-sales-field"><span>{{ __('City') }}</span><input type="text" maxlength="120" class="form-input" x-model="offer.shipping_address.city"></label>
                        <label class="live-sales-field"><span>{{ __('Postal code') }} <em>{{ __('Optional') }}</em></span><input type="text" maxlength="30" class="form-input" x-model="offer.shipping_address.postal_code"></label>
                        <label class="live-sales-field sm:col-span-2"><span>{{ __('Country') }}</span>
                            <select class="form-input" x-model="offer.shipping_address.country">
                                <option value="">{{ __('Select a country') }}</option>
                                @foreach ($countries as $code => $name)
                                    <option value="{{ $code }}">{{ $name }}</option>
                                @endforeach
                            </select>
                        </label>
                    </div>
                </section>
            </div>

            {{-- Sticky footer: totals and actions --}}
            <div class="live-sales-offer-foot">
                <div class="live-sales-cart-totals !border-0 !bg-transparent !p-0" x-show="offerPrice">
                    <p><span>{{ __('Subtotal') }}</span><span class="tabular-nums" x-text="offerPrice?.currency + ' ' + offerPrice?.subtotal"></span></p>
                    <p x-show="Number(offerPrice?.discount) > 0" class="text-success"><span>{{ __('Discount') }}</span><span class="tabular-nums" x-text="'− ' + offerPrice?.discount"></span></p>
                    <p class="text-base font-semibold text-title"><span>{{ __('Total (before shipping)') }}</span><span class="tabular-nums text-primary" x-text="offerPrice?.currency + ' ' + offerPrice?.total"></span></p>
                </div>
                <p class="live-sales-error" x-show="offerError"><i class="ph ph-warning-circle"></i> <span x-text="offerError"></span></p>
                <div class="flex gap-2">
                    <button type="button" class="btn btn-sm btn-outline flex-1" :disabled="!offer.items.length" x-on:click="priceOffer()"><i class="ph ph-calculator"></i> {{ __('Check total') }}</button>
                    <button type="button" class="btn btn-sm btn-primary flex-1" :disabled="!offer.items.length || sending" x-on:click="sendOffer()"><i class="ph ph-paper-plane-right"></i> {{ __('Send to customer') }}</button>
                </div>
            </div>
        </div>

        {{-- Sent offers, with order and payment status --}}
        <div x-show="tab === 'history'" class="flex-1 space-y-2 overflow-y-auto px-4 py-3 text-sm">
            <template x-for="p in chatData.proposals" :key="p.id">
                <div class="rounded-md border border-border-soft p-3">
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-semibold text-title" x-text="(p.kind === 'order' ? @js(__('Order summary')) : @js(__('Cart offer'))) + ' · ' + p.currency + ' ' + p.total"></span>
                        <span class="live-sales-status" :data-status="p.status" x-text="statusLabels[p.status] || p.status"></span>
                    </div>
                    <p class="mt-1 text-xs text-body" x-text="p.items.map((i) => i.name + ' × ' + i.quantity).join(', ')"></p>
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

        <p class="px-3 pb-3 text-[11px] text-body">{{ __('Never ask for card numbers, CVV, PIN or OTP. Customers pay only on the secure checkout page; card numbers typed in chat are masked.') }}</p>
    </aside>
</div>
