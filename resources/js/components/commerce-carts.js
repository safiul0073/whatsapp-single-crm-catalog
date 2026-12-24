import Alpine from 'alpinejs';

// Owner cart page: search retail products and pick a size to add to a shopper's cart.
Alpine.data('cartProductPicker', (productsUrl) => ({
    search: '',
    products: [],
    selected: null,
    variantId: '',
    loading: false,
    loaded: false,
    controller: null,
    async load() {
        'use strict';
        this.controller?.abort();
        this.controller = new AbortController();
        this.loading = true;
        try {
            const url = new URL(productsUrl, window.location.origin);
            url.searchParams.set('search', this.search.trim());
            const response = await fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, signal: this.controller.signal });
            const payload = await response.json();
            this.products = payload.data ?? [];
            this.loaded = true;
        } catch (error) {
            if (error.name !== 'AbortError') {
                this.products = [];
            }
        } finally {
            this.loading = false;
        }
    },
    choose(product) {
        'use strict';
        this.selected = product;
        const first = product.variants.find((variant) => variant.available > 0) ?? product.variants[0];
        this.variantId = first ? String(first.id) : '';
    },
    init() {
        'use strict';
        this.load();
    },
}));

// Staff ordering from a shopper's cart: the server prices the order again on every change.
Alpine.data('cartOrder', (config) => ({
    addressId: config.addressId,
    shippingMethodId: config.shippingMethodId,
    preview: null,
    error: '',
    loading: false,
    submitting: false,
    controller: null,
    init() {
        'use strict';
        this.$nextTick(() => this.refresh());
        // Coming back with the browser's Back button must not leave the button switched off.
        window.addEventListener('pageshow', () => { this.submitting = false; });
    },
    changed(event) {
        'use strict';
        if (event.target.name === 'payment_method_id') {
            return;
        }
        if (event.target.name !== 'shipping_method_id') {
            this.shippingMethodId = '';
        }
        this.$nextTick(() => this.refresh());
    },
    async refresh() {
        'use strict';
        this.controller?.abort();
        this.error = '';
        const form = this.$root;
        if (!form.checkValidity()) {
            this.preview = null;
            this.loading = false;
            return;
        }
        const controller = new AbortController();
        this.controller = controller;
        this.loading = true;
        const body = new FormData(form);
        body.set('shipping_method_id', this.shippingMethodId);
        body.delete('expected_total');
        try {
            const response = await fetch(config.previewUrl, { method: 'POST', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, body, signal: controller.signal });
            const payload = await response.json();
            if (!response.ok) {
                throw new Error(Object.values(payload.errors ?? {}).flat()[0] || payload.message || 'Error');
            }
            this.preview = payload.data;
            this.$nextTick(() => { this.shippingMethodId = String(payload.data.shipping_method_id ?? ''); });
        } catch (error) {
            if (error.name !== 'AbortError') {
                this.preview = null;
                this.error = error.message;
            }
        } finally {
            if (this.controller === controller) {
                this.loading = false;
            }
        }
    },
    ready() {
        'use strict';
        return Boolean(this.preview && this.preview.total !== null && !this.preview.shipping_quote_required && !this.loading && !this.submitting);
    },
    money(amount) {
        'use strict';
        return amount === null || amount === undefined ? '—' : `${this.preview.currency} ${amount}`;
    },
}));
