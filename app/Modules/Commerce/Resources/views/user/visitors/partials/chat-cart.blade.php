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
