{{-- Offer / assisted order builder --}}
<div x-show="tab === 'offer'" class="flex min-h-0 flex-1 flex-col text-sm">
    <div class="flex-1 space-y-4 overflow-y-auto px-4 py-4">
        <div class="live-sales-segment" role="radiogroup" aria-label="{{ __('Offer type') }}">
            <label class="live-sales-segment-option">
                <input type="radio" class="sr-only" value="cart" x-model="offer.kind">
                <i class="ph ph-tag"></i>
                <span><span class="live-sales-segment-title">{{ __('Cart offer') }}</span><span class="live-sales-segment-hint">{{ __('Updates their cart') }}</span></span>
            </label>
            <label class="live-sales-segment-option">
                <input type="radio" class="sr-only" value="order" x-model="offer.kind">
                <i class="ph ph-receipt"></i>
                <span><span class="live-sales-segment-title">{{ __('Order summary') }}</span><span class="live-sales-segment-hint">{{ __('Confirm, then pay') }}</span></span>
            </label>
        </div>
        <p class="live-sales-info"><i class="ph ph-info"></i>
            <span x-show="offer.kind === 'cart'">{{ __('The customer approves the change. Single pieces replace the single pieces in their cart, and packs replace that product\'s packs.') }}</span>
            <span x-show="offer.kind === 'order'">{{ __('The customer confirms the summary, then pays on the secure checkout page.') }}</span>
        </p>

        {{-- Products --}}
        <section class="live-sales-section">
            <div class="live-sales-section-head">
                <h4><i class="ph ph-package"></i> {{ __('Products') }} <span class="live-sales-cart-count" x-show="offer.items.length" x-text="offer.items.length"></span></h4>
                <button type="button" class="live-sales-link" x-on:click="offerFromCart()" x-show="chatData.cart && chatData.cart.items.length"><i class="ph ph-arrow-down"></i> {{ __('Use current cart') }}</button>
            </div>

            <ul class="live-sales-lines" x-show="offer.items.length">
                <template x-for="(line, i) in offer.items" :key="line.key">
                    <li class="live-sales-cart-item">
                        <span class="live-sales-cart-thumb">
                            <img x-show="line.image" :src="line.image" alt="" class="size-full object-cover">
                            <i x-show="!line.image" class="ph ph-image text-lg text-neutral-400" aria-hidden="true"></i>
                        </span>
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-sm font-medium text-title" :title="line.name" x-text="line.name"></span>
                            <template x-if="!line.product_id">
                                <span class="block">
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
                            </template>
                            <template x-if="line.product_id">
                                <span class="block space-y-1.5 pt-1">
                                    <template x-for="c in line.colors" :key="c.color_id">
                                        <span class="flex items-center gap-1.5 text-xs text-body">
                                            <span class="live-sales-cart-chip min-w-0 truncate" x-text="c.name"></span>
                                            <input type="number" min="1" max="500" class="form-input live-sales-qty" x-model.number="c.box_count" x-on:change="offerPrice = null" :aria-label="@js(__('Packs of')) + ' ' + c.name">
                                            <span class="whitespace-nowrap" x-text="@js(__('packs')) + ' · ' + (c.pieces * (Number(c.box_count) || 0)) + ' ' + @js(__('pcs'))"></span>
                                        </span>
                                    </template>
                                    <button type="button" class="live-sales-link" x-on:click="removeLine(i)"><i class="ph ph-trash"></i> {{ __('Remove') }}</button>
                                </span>
                            </template>
                        </span>
                        <span class="shrink-0 self-start text-sm font-semibold tabular-nums text-title" x-show="!line.product_id" x-text="lineTotal(line)"></span>
                    </li>
                </template>
            </ul>
            <p class="live-sales-cart-empty" x-show="!offer.items.length">{{ __('No products yet. Search below to add one.') }}</p>

            <div class="live-sales-search">
                <i class="ph ph-magnifying-glass"></i>
                <input type="search" class="form-input" placeholder="{{ __('Search by product name or SKU') }}" x-model="productSearch" x-on:focus="productResults.length || searchProducts()" x-on:input.debounce.300ms="pickProduct = null; searchProducts()">
            </div>
            <ul class="live-sales-results" x-show="!pickProduct && productResults.length">
                <template x-for="p in productResults" :key="p.id">
                    <li><button type="button" class="live-sales-result" x-on:click="choose(p)">
                        <span class="live-sales-cart-thumb !size-8">
                            <img x-show="p.image_url" :src="p.image_url" alt="" class="size-full object-cover">
                            <i x-show="!p.image_url" class="ph ph-image"></i>
                        </span>
                        <span class="min-w-0 flex-1"><span class="block truncate" x-text="p.name"></span><span class="block text-xs text-body" x-text="p.price_label"></span></span>
                        <i class="ph ph-plus text-primary"></i>
                    </button></li>
                </template>
            </ul>
            <div class="live-sales-pick" x-show="pickProduct">
                <p class="truncate text-xs font-semibold text-title" x-text="pickProduct?.name"></p>
                <div class="live-chat-filters" role="group" aria-label="{{ __('Sell as') }}" x-show="pickProduct?.variants.length && pickProduct?.wholesale">
                    <button type="button" :aria-pressed="pickMode === 'retail'" x-on:click="pickMode = 'retail'">{{ __('Single pieces') }}</button>
                    <button type="button" :aria-pressed="pickMode === 'packs'" x-on:click="pickMode = 'packs'">{{ __('Wholesale packs') }}</button>
                </div>
                <div class="space-y-2" x-show="pickMode === 'packs' && pickProduct?.wholesale">
                    <p class="text-xs text-body" x-text="pickProduct?.wholesale?.minimum"></p>
                    <template x-for="c in pickProduct?.wholesale?.colors ?? []" :key="c.id">
                        <label class="flex items-center gap-2 text-xs">
                            <span class="min-w-0 flex-1"><b class="block truncate text-sm font-medium text-title" x-text="c.name"></b><span class="block text-body" x-text="c.pieces + ' ' + @js(__('pcs per pack')) + ' (' + c.sizes + ')'"></span><span class="block" :class="c.available ? 'text-body' : 'text-error'" x-text="c.available ? c.available + ' ' + @js(__('packs in stock')) : @js(__('out of stock'))"></span></span>
                            <input type="number" min="0" :max="c.available" class="form-input live-sales-qty" placeholder="0" :disabled="!c.available" x-model="pickPacks[c.id]" :aria-label="@js(__('Packs of')) + ' ' + c.name">
                        </label>
                    </template>
                    <button type="button" class="btn btn-sm btn-primary w-full" :disabled="!hasPickedPacks()" x-on:click="addPacks()"><i class="ph ph-plus"></i> {{ __('Add packs') }}</button>
                </div>
                <div class="flex items-center gap-2" x-show="pickMode === 'retail'">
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
            <div class="live-sales-section-head">
                <h4><i class="ph ph-percent"></i> {{ __('Discount') }}</h4>
                <a class="live-sales-link" href="{{ route('user.commerce.live-chat.discounts') }}" target="_blank" rel="noopener">{{ __('Discount log') }}</a>
            </div>
            <div class="flex flex-wrap gap-1.5" role="group" aria-label="{{ __('Discount') }}">
                @foreach (['5' => '5%', '10' => '10%', '15' => '15%', 'percentage' => __('Other %'), 'fixed' => __('Fixed amount')] as $choice => $label)
                    <button type="button" class="live-chat-tag" :aria-pressed="offer.discount === '{{ $choice }}'" x-on:click="setDiscount('{{ $choice }}')">{{ $label }}</button>
                @endforeach
            </div>
            <div class="grid grid-cols-2 gap-2" x-show="offer.discount">
                <label class="live-sales-field" x-show="offer.discount === 'percentage' || offer.discount === 'fixed'">
                    <span x-text="offer.discount === 'fixed' ? @js(__('Amount off')) : @js(__('Percent off'))"></span>
                    <input type="number" x-ref="offerAmount" min="0" step="any" class="form-input" x-model="offer.discount_value" x-on:input="offerChanged()">
                </label>
                <label class="live-sales-field">
                    <span>{{ __('Ends after') }}</span>
                    <select class="form-input" x-model="offer.discount_minutes" x-on:change="offerChanged()">
                        @foreach ([15 => __('15 minutes'), 30 => __('30 minutes'), 60 => __('1 hour'), 180 => __('3 hours'), 1440 => __('24 hours'), 2880 => __('2 days'), 4320 => __('3 days'), 10080 => __('7 days'), 'other' => __('Other')] as $minutes => $label)
                            <option value="{{ $minutes }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="live-sales-field" x-show="offer.discount_minutes === 'other'">
                    <span>{{ __('Hours') }}</span>
                    <input type="number" min="1" max="168" step="1" class="form-input" x-model="offer.discount_hours" x-on:input="offerChanged()">
                </label>
            </div>
            <p class="text-xs text-body" x-show="offer.discount">{{ __('The customer sees a countdown. It works once, and your name is saved in the discount log.') }}</p>
            <label class="live-sales-field" x-show="!offer.discount">
                <span>{{ __('Coupon code') }} <em>{{ __('Optional') }}</em></span>
                <input type="text" maxlength="50" class="form-input uppercase" placeholder="{{ __('e.g. SAVE10') }}" x-model="offer.coupon_code" x-on:change="offerPrice = null">
            </label>
            <label class="live-sales-field">
                <span>{{ __('Note to the customer') }} <em>{{ __('Optional') }}</em></span>
                <textarea x-ref="offerNote" maxlength="1000" class="form-input resize-y" :rows="offer.note.length > 80 ? 8 : 2" placeholder="{{ __('A short message shown with the offer') }}" x-model="offer.note" x-on:input="offerChanged()"></textarea>
            </label>
            @include('commerce::user.visitors.partials.offer-words', ['box' => 'offerNote'])
            <div class="rounded-lg border border-border-soft bg-section p-3 text-sm" x-show="offerPrice" aria-live="polite">
                <p class="mb-1 text-xs text-body">{{ __('The customer reads') }}</p>
                @include('commerce::user.visitors.partials.offer-price', ['offer' => 'offerPrice', 'kind' => 'offer.kind'])
                <p x-show="offerPrice?.note" class="mt-2 whitespace-pre-line break-words text-title" x-text="offerPrice?.note"></p>
            </div>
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
