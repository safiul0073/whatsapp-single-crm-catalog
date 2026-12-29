import Alpine from 'alpinejs';
import ApexCharts from 'apexcharts';
import AirDatepicker from 'air-datepicker';
import 'air-datepicker/air-datepicker.css';
import { getChartTheme } from './charts.js';
import { liveCall, ringTone } from './live-call.js';

const pickerLocale = {
    days: ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'],
    daysShort: ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'],
    daysMin: ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'],
    months: ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
    monthsShort: ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
    today: 'Today',
    clear: 'Clear',
    dateFormat: 'MMM d, yyyy',
    firstDay: 6,
};

const isoDate = (date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
const parseIso = (value) => {
    const [y, m, d] = String(value).split('-').map(Number);
    return new Date(y, m - 1, d);
};

export const jsonHeaders = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };

const readJson = (el, name) => {
    try {
        return JSON.parse(el.dataset[name] || 'null');
    } catch {
        return null;
    }
};

// Minimal Pusher-protocol client for Reverb's public channels (the admin bundle has no Echo).
export function connectChannel(reverb, channelName, onEvent) {
    if (!reverb || !reverb.app_key || typeof WebSocket === 'undefined') {
        return () => {};
    }
    let ws = null;
    let closed = false;
    let retry = null;
    const connect = () => {
        if (closed) {
            return;
        }
        const scheme = reverb.scheme === 'https' ? 'wss' : 'ws';
        const pageHost = window.location.hostname;
        const loopback = (h) => h === '127.0.0.1' || h === 'localhost' || h.endsWith('.localhost');
        const host = reverb.host && !(loopback(reverb.host) && !loopback(pageHost)) ? reverb.host : pageHost;
        const port = reverb.port || (scheme === 'wss' ? 443 : 8080);
        try {
            ws = new WebSocket(`${scheme}://${host}:${port}/app/${reverb.app_key}?protocol=7&client=js&version=8.4.0&flash=false`);
        } catch {
            return;
        }
        ws.onopen = () => ws.send(JSON.stringify({ event: 'pusher:subscribe', data: { auth: '', channel: channelName } }));
        ws.onmessage = (msg) => {
            try {
                const parsed = JSON.parse(String(msg.data));
                if (parsed.event === 'pusher:ping') {
                    ws.send(JSON.stringify({ event: 'pusher:pong', data: {} }));
                    return;
                }
                if (!parsed.event || parsed.event.startsWith('pusher')) {
                    return;
                }
                onEvent(parsed.event, typeof parsed.data === 'string' ? JSON.parse(parsed.data) : parsed.data || {});
            } catch {
                // Ignore malformed frames.
            }
        };
        ws.onclose = () => {
            if (!closed) {
                retry = setTimeout(connect, 4000);
            }
        };
    };
    connect();
    return () => {
        closed = true;
        clearTimeout(retry);
        ws?.close();
    };
}

const emptyOffer = () => ({
    kind: 'cart',
    items: [],
    coupon_code: '',
    discount: '',
    discount_value: '',
    discount_minutes: '60',
    discount_hours: '',
    note: '',
    shipping_address: { name: '', phone: '', address: '', city: '', postal_code: '', country: '' },
});

// Live visitors page: polls the live endpoint, raises sales alerts and runs the agent chat.
export const visitorLive = (liveUrl, journeyUrl, initialCount = 0, labels = {}, productsUrl = '', reverb = null) => ({
    live: { count: initialCount, visitors: [], cities: [] },
    loaded: false,
    timer: null,
    alerts: [],
    known: null,
    statusLabels: labels.status || {},
    refresh() {
        'use strict';
        fetch(liveUrl, { headers: jsonHeaders })
            .then((res) => res.json())
            .then((data) => {
                this.notifyChanges(data.visitors || []);
                this.live = data;
                this.loaded = true;
                this.ringSocket ||= data.ring_channel ? connectChannel(reverb, data.ring_channel, () => {
                    this.refresh();
                    window.dispatchEvent(new CustomEvent('owner-alerts:check'));
                }) : null;
                this.sound(this.live.visitors.some((v) => v.incoming_call));
            })
            .catch(() => {});
    },
    sound(on) {
        'use strict';
        if (on && !this.call && !this.stopTone) {
            this.stopTone = ringTone();
        } else if (!on || this.call) {
            this.stopTone?.();
            this.stopTone = null;
        }
    },
    notifyChanges(visitors) {
        'use strict';
        const next = new Map(visitors.map((v) => [v.id, v]));
        if (this.known !== null) {
            visitors.forEach((v) => {
                const before = this.known.get(v.id);
                const who = v.customer || v.city || labels.guest || 'Guest';
                if (!before) {
                    this.alert(`${labels.newVisitor || 'New visitor'}: ${who}`, v);
                } else {
                    if (v.cart_pieces > before.cart_pieces) {
                        this.alert(`${labels.addedToCart || 'Added to cart'}: ${who}`, v);
                    }
                    if (v.checkout_status === 'checkout' && before.checkout_status !== 'checkout') {
                        this.alert(`${labels.checkoutStarted || 'Checkout started'}: ${who}`, v);
                    }
                    if (v.checkout_status === 'payment_pending' && before.checkout_status !== 'payment_pending') {
                        this.alert(`${labels.paymentPending || 'Payment pending'}: ${who}`, v);
                    }
                    if (v.checkout_status === 'completed' && before.checkout_status !== 'completed') {
                        this.alert(`${labels.orderCompleted || 'Order completed'}: ${who}`, v);
                    }
                    if (v.incoming_call && !before.incoming_call) {
                        this.alert(`${labels.incomingCall || 'Incoming call'}: ${who}`, v);
                    }
                    if (v.unread > before.unread && this.chat?.id !== v.id) {
                        this.alert(`${labels.newMessage || 'New message'}: ${who}`, v);
                    }
                }
            });
        }
        this.known = next;
    },
    alert(text, visitor) {
        'use strict';
        const id = `${Date.now()}-${Math.random()}`;
        this.alerts.push({ id, text, visitor });
        this.alerts = this.alerts.slice(-4);
        setTimeout(() => {
            this.alerts = this.alerts.filter((a) => a.id !== id);
        }, 8000);
    },
    duration(seconds) {
        if (seconds === null || seconds === undefined) {
            return '—';
        }
        const m = Math.floor(seconds / 60);
        return m >= 60 ? `${Math.floor(m / 60)}h ${m % 60}m` : `${m}m ${seconds % 60}s`;
    },
    // Agent chat with one visitor.
    chat: null,
    chatData: { cart: null, thread: { messages: [], typing: false }, proposals: [], payment_methods: [], bot: null, assist: null },
    tab: 'chat',
    offer: emptyOffer(),
    offerError: '',
    offerPrice: null,
    offerTimer: null,
    productSearch: '',
    productResults: [],
    pickProduct: null,
    pickVariant: '',
    pickQty: 1,
    pickMode: 'retail',
    pickPacks: {},
    helpMethod: '',
    helpError: '',
    copied: null,
    draft: '',
    sending: false,
    chatTimer: null,
    lastTypingPing: 0,
    startChat(visitor) {
        'use strict';
        this.chat = visitor;
        this.chatData = { cart: null, thread: { messages: [], typing: false }, proposals: [], payment_methods: [], bot: null, assist: null };
        this.tab = 'chat';
        this.helpError = '';
        this.scrollChat();
        this.resetOffer();
        this.loadChat();
        clearInterval(this.chatTimer);
        this.chatTimer = setInterval(() => this.loadChat(), 3000);
        this.listen();
        this.$nextTick(() => this.$refs.chatInput?.focus());
    },
    listen() {
        'use strict';
        const visitor = this.chat;
        this.unsubscribe?.();
        this.unsubscribe = visitor.visitor_key ? connectChannel(reverb, `sales-visitor.${visitor.visitor_key}`, (event, data) => this.onVisitorEvent(event, data)) : null;
    },
    closeChat() {
        'use strict';
        this.chat = null;
        clearInterval(this.chatTimer);
        this.unsubscribe?.();
        this.unsubscribe = null;
    },
    onVisitorEvent(event, data) {
        'use strict';
        if (event === 'sales.message' || event === 'sales.receipts' || event === 'sales.proposal' || event === 'sales.assist' || event === 'sales.activity') {
            this.loadChat();
        } else if (event === 'sales.typing' && data.by === 'customer') {
            this.chatData.thread.typing = true;
        }
    },
    unsubscribe: null,
    ringSocket: null,
    stopTone: null,
    ...liveCall({ url: journeyUrl, reverb, labels, connect: connectChannel }),
    // Ask the customer to order together, or stop.
    assist(action) {
        'use strict';
        const id = this.chat.id;
        return this.post(this.visitorUrl(`/assist/${action}`), {})
            .then((res) => (res.ok ? res.json() : this.readError(res)))
            .then((data) => {
                if (this.chat?.id === id) {
                    this.chatData.assist = data.data;
                }
            });
    },
    visitorUrl(suffix = '') {
        return `${journeyUrl}/${this.chat.id}${suffix}`;
    },
    chatUrl(suffix = '') {
        return this.visitorUrl(`/chat${suffix}`);
    },
    loadChat() {
        'use strict';
        if (!this.chat) {
            return;
        }
        const id = this.chat.id;
        fetch(this.chatUrl(), { headers: jsonHeaders })
            .then((res) => res.json())
            .then((data) => {
                if (this.chat?.id !== id) {
                    return;
                }
                const grew = data.thread.messages.length !== this.chatData.thread.messages.length;
                this.chatData = data;
                if (grew) {
                    this.scrollChat();
                }
            })
            .catch(() => {});
    },
    scrollChat() {
        this.$nextTick(() => {
            const box = this.$refs.chatMessages;
            if (box) {
                box.scrollTop = box.scrollHeight;
            }
        });
    },
    post(url, body) {
        const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
        return fetch(url, {
            method: 'POST',
            headers: { ...jsonHeaders, 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
            body: JSON.stringify(body),
        });
    },
    typed() {
        'use strict';
        const now = Date.now();
        if (this.chat && now - this.lastTypingPing > 3000) {
            this.lastTypingPing = now;
            this.post(this.chatUrl('/typing'), {}).catch(() => {});
        }
    },
    sendChat() {
        'use strict';
        const body = this.draft.trim();
        if (!body || !this.chat || this.sending) {
            return;
        }
        this.sending = true;
        this.post(this.chatUrl(), { body })
            .then((res) => {
                if (res.ok) {
                    this.draft = '';
                    this.loadChat();
                }
            })
            .catch(() => {})
            .finally(() => {
                this.sending = false;
            });
    },
    // Offer / assisted order builder.
    resetOffer() {
        this.offer = emptyOffer();
        this.offerError = '';
        this.offerPrice = null;
        this.pickProduct = null;
        this.productResults = [];
        this.productSearch = '';
    },
    offerFromCart() {
        'use strict';
        const cart = this.chatData.cart;
        const packs = {};
        (cart?.packs || []).forEach((pack) => {
            // The same product can be in the cart twice; an offer has one line for it.
            const line = (packs[pack.product_id] ||= { ...pack, key: `p${pack.product_id}`, colors: [] });
            pack.colors.forEach((color) => {
                const same = line.colors.find((c) => c.color_id === color.color_id);
                if (same) {
                    same.box_count += color.box_count;
                } else {
                    line.colors.push({ ...color });
                }
            });
        });
        const retail = (cart?.items || []).filter((i) => i.variant_id && i.mode !== 'wholesale');
        this.offer.items = [
            ...retail.map((i) => ({ key: `v${i.variant_id}`, variant_id: i.variant_id, quantity: i.quantity, name: i.name, color: i.color, size: i.size, image: i.image, price: i.price })),
            ...Object.values(packs),
        ];
        this.offerPrice = null;
    },
    searchProducts() {
        'use strict';
        if (!productsUrl) {
            return;
        }
        fetch(`${productsUrl}?search=${encodeURIComponent(this.productSearch)}`, { headers: jsonHeaders })
            .then((res) => res.json())
            .then((data) => {
                this.productResults = data.data || [];
            })
            .catch(() => {});
    },
    choose(product) {
        this.pickProduct = product;
        this.pickMode = product.variants.length ? 'retail' : 'packs';
        this.pickVariant = String(product.variants.find((v) => v.available > 0)?.id || product.variants[0]?.id || '');
        this.pickQty = 1;
        this.pickPacks = {};
    },
    hasPickedPacks() {
        return Object.values(this.pickPacks).some((count) => Number(count) > 0);
    },
    addPacks() {
        'use strict';
        const product = this.pickProduct;
        const colors = (product?.wholesale?.colors || [])
            .map((c) => ({ color_id: c.id, name: c.name, pieces: c.pieces, box_count: Math.floor(Number(this.pickPacks[c.id]) || 0) }))
            .filter((c) => c.box_count > 0);
        if (!colors.length) {
            return;
        }
        const line = { key: `p${product.id}`, product_id: product.id, name: product.name, image: product.image_url, colors };
        this.offer.items = [...this.offer.items.filter((i) => i.key !== line.key), line];
        this.pickProduct = null;
        this.offerPrice = null;
    },
    addLine() {
        'use strict';
        const variant = this.pickProduct?.variants.find((v) => String(v.id) === String(this.pickVariant));
        if (!variant) {
            return;
        }
        const existing = this.offer.items.find((i) => i.variant_id === variant.id);
        const qty = Math.max(1, Number(this.pickQty) || 1);
        if (existing) {
            existing.quantity += qty;
        } else {
            this.offer.items.push({
                key: `v${variant.id}`,
                variant_id: variant.id,
                quantity: qty,
                name: this.pickProduct.name,
                color: variant.color,
                size: variant.size,
                image: variant.image_url || this.pickProduct.image_url,
                price: variant.price,
            });
        }
        this.pickProduct = null;
        this.offerPrice = null;
    },
    // Cart lines grouped by product, then by colour, with the sizes of each colour as chips.
    cartGroups() {
        'use strict';
        const products = [];
        const byProduct = {};
        (this.chatData.cart?.items || []).forEach((item) => {
            const pKey = `${item.name}|${item.mode || ''}`;
            if (!byProduct[pKey]) {
                byProduct[pKey] = { key: pKey, name: item.name, price: item.price, colors: [], byColor: {}, sizes: new Set() };
                products.push(byProduct[pKey]);
            }
            const product = byProduct[pKey];
            if (product.price !== item.price) {
                product.price = null;
            }
            const cKey = item.color || '';
            if (!product.byColor[cKey]) {
                product.byColor[cKey] = { key: `${pKey}|${cKey}`, color: item.color, image: item.image, quantity: 0, cents: 0, sizes: [] };
                product.colors.push(product.byColor[cKey]);
            }
            const color = product.byColor[cKey];
            color.image = color.image || item.image;
            color.quantity += Number(item.quantity) || 0;
            color.cents += Math.round(Number(item.line_total) * 100) || 0;
            color.sizes.push({ size: item.size || '—', quantity: item.quantity });
            product.sizes.add(item.size || '—');
        });
        return products.map((p) => ({
            key: p.key,
            name: p.name,
            image: p.colors.find((c) => c.image)?.image,
            price: p.price,
            colorCount: p.colors.length,
            sizeCount: p.sizes.size,
            colors: p.colors.map((c) => ({ ...c, total: (c.cents / 100).toFixed(2) })),
        }));
    },
    // Display-only preview of a line total; the server prices the offer with "Check total".
    lineTotal(line) {
        'use strict';
        if (line.price === null || line.price === undefined || line.price === '') {
            return '';
        }
        const cents = Math.round(Number(line.price) * 100) * Math.max(0, Number(line.quantity) || 0);
        return (cents / 100).toFixed(2);
    },
    removeLine(index) {
        this.offer.items.splice(index, 1);
        this.offerPrice = null;
    },
    // A choice is 5, 10 or 15 percent, another percentage, or a fixed amount.
    setDiscount(choice) {
        this.offer.discount = this.offer.discount === choice ? '' : choice;
        this.offer.discount_value = '';
        this.offerChanged();
    },
    // Prices the offer again, and fills its message, a moment after the last change.
    offerChanged() {
        'use strict';
        this.offerPrice = null;
        this.offerError = '';
        clearTimeout(this.offerTimer);
        const chat = this.chat;
        this.offerTimer = setTimeout(() => {
            const { items, discount, discount_value: value, discount_minutes: minutes, discount_hours: hours } = this.offer;
            const unfinished = (['percentage', 'fixed'].includes(discount) && !(Number(value) > 0)) || (discount && minutes === 'other' && !(Number(hours) > 0));
            if (this.chat?.id === chat?.id && items.length && !unfinished) {
                this.priceOffer();
            }
        }, 500);
    },
    // Puts a word like {name} where the cursor is in a message box.
    putWord(box, word) {
        'use strict';
        if (box.value.length - (box.selectionEnd - box.selectionStart) + word.length > box.maxLength) {
            return;
        }
        box.setRangeText(word, box.selectionStart, box.selectionEnd, 'end');
        box.dispatchEvent(new Event('input', { bubbles: true }));
        box.focus();
    },
    offerDiscount() {
        'use strict';
        const { discount, discount_value: value, discount_minutes: choice, discount_hours: hours } = this.offer;
        if (!discount) {
            return {};
        }
        // Hours that are not a number become 0, which the server refuses.
        const minutes = choice === 'other' ? Math.round(Number(hours) * 60) || 0 : Number(choice);
        const typed = discount === 'percentage' || discount === 'fixed';
        return { discount_type: discount === 'fixed' ? 'fixed' : 'percentage', discount_value: typed ? value : discount, discount_minutes: minutes };
    },
    offerEnds(proposal) {
        return new Date(proposal.expires_at).toLocaleString([], { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
    },
    // "$625" for whole amounts, "$12.75" when there are cents, as in the offer message.
    offerMoney(amount, currency) {
        'use strict';
        if (!currency) {
            return '';
        }
        const whole = Number.isInteger(Number(amount));
        return new Intl.NumberFormat('en', { style: 'currency', currency, ...(whole ? { minimumFractionDigits: 0, maximumFractionDigits: 0 } : {}) }).format(Number(amount));
    },
    // Names how long a discount lasts; empty for an offer without one.
    offerTitle(minutes, titles) {
        'use strict';
        if (!minutes) {
            return '';
        }
        if (minutes >= 2880 && minutes % 1440 === 0) {
            return titles.days.replace(':count', minutes / 1440);
        }
        return minutes % 60 === 0 ? titles.hours.replace(':count', minutes / 60) : titles.minutes.replace(':count', minutes);
    },
    offerPayload() {
        return {
            kind: this.offer.kind,
            items: this.offer.items.map((i) => (i.product_id
                ? { product_id: i.product_id, colors: i.colors.map((c) => ({ color_id: c.color_id, box_count: Number(c.box_count) })) }
                : { variant_id: i.variant_id, quantity: Number(i.quantity) })),
            coupon_code: this.offer.discount ? null : this.offer.coupon_code || null,
            ...this.offerDiscount(),
            note: this.offer.note || null,
            shipping_address: this.offer.kind === 'order' ? this.offer.shipping_address : null,
        };
    },
    fileSize(bytes) {
        return bytes >= 1048576 ? `${(bytes / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round((bytes || 0) / 1024))} KB`;
    },
    readError(res) {
        return res.json().then((data) => {
            const first = data.errors ? Object.values(data.errors)[0] : null;
            throw new Error((Array.isArray(first) ? first[0] : first) || data.message || 'Error');
        });
    },
    priceOffer() {
        'use strict';
        const id = this.chat.id;
        const payload = this.offerPayload();
        const asked = JSON.stringify(payload);
        const isCurrent = () => this.chat?.id === id && JSON.stringify(this.offerPayload()) === asked;
        this.offerError = '';
        this.post(this.visitorUrl('/proposals/preview'), payload)
            .then((res) => (res.ok ? res.json() : this.readError(res)))
            .then((data) => {
                if (isCurrent()) {
                    this.offerPrice = data.data;
                }
            })
            .catch((e) => {
                if (isCurrent()) {
                    this.offerPrice = null;
                    this.offerError = e.message;
                }
            });
    },
    sendOffer() {
        'use strict';
        if (this.sending || !this.offer.items.length) {
            return;
        }
        const chat = this.chat;
        this.sending = true;
        this.offerError = '';
        this.post(this.visitorUrl('/proposals'), this.offerPayload())
            .then((res) => (res.ok ? res.json() : this.readError(res)))
            .then(() => this.offerSent(chat))
            .catch((e) => {
                if (this.chat?.id === chat.id) {
                    this.offerError = e.message;
                }
            })
            .finally(() => {
                this.sending = false;
            });
    },
    // The agent may have moved to another customer while the offer was being sent.
    offerSent(chat) {
        if (this.chat?.id !== chat.id) {
            return;
        }
        this.resetOffer();
        this.tab = 'chat';
        this.scrollChat();
        this.loadChat();
    },
    sendHelp(type) {
        'use strict';
        const body = type === 'payment' ? { type, method_id: this.helpMethod } : { type };
        if (type === 'payment' && !this.helpMethod) {
            return;
        }
        this.helpError = '';
        this.post(this.visitorUrl('/help'), body)
            .then((res) => (res.ok ? this.loadChat() : this.readError(res)))
            .catch((e) => {
                this.helpError = e instanceof TypeError ? labels.failed || 'It was not sent. Please try again.' : e.message;
            });
    },
    paymentReminder(proposal) {
        this.tab = 'chat';
        this.scrollChat();
        this.draft = (labels.reminder || 'Your order :number is waiting for payment. Need any help paying?').replace(':number', proposal.order?.number || '');
        this.$nextTick(() => this.$refs.chatInput?.focus());
    },
    copyLink(proposal) {
        'use strict';
        navigator.clipboard?.writeText(proposal.link).then(() => {
            this.copied = proposal.id;
            setTimeout(() => {
                this.copied = null;
            }, 2000);
        });
    },
    init() {
        'use strict';
        this.refresh();
        this.timer = setInterval(() => this.refresh(), 5000);
    },
    destroy() {
        clearInterval(this.timer);
        clearInterval(this.chatTimer);
        clearTimeout(this.offerTimer);
        this.cleanupCall();
        this.unsubscribe?.();
        this.ringSocket?.();
        this.stopTone?.();
    },
    ...visitorJourney(journeyUrl),
});

Alpine.data('visitorLive', visitorLive);

// Visitor list page: only the journey modal.
Alpine.data('visitorJourneyModal', (journeyUrl) => visitorJourney(journeyUrl));

function visitorJourney(journeyUrl) {
    return {
        timeline: null,
        timelineVisitor: null,
        openTimeline(id, label) {
            this.timelineVisitor = label;
            this.timeline = [];
            fetch(`${journeyUrl}/${id}`, { headers: jsonHeaders })
                .then((res) => res.json())
                .then((data) => {
                    this.timeline = data.views;
                })
                .catch(() => {});
        },
    };
}

document.addEventListener('DOMContentLoaded', () => {
    'use strict';

    document.querySelectorAll('[data-visitor-bar]').forEach((bar) => {
        bar.style.width = `${Math.min(100, Math.max(0, Number(bar.dataset.width || 0)))}%`;
    });

    document.querySelectorAll('[data-visitor-range-picker]').forEach((input) => {
        const form = input.closest('form');
        const fromField = form.querySelector('[data-range-from]');
        const toField = form.querySelector('[data-range-to]');
        new AirDatepicker(input, {
            locale: pickerLocale,
            range: true,
            toggleSelected: false,
            multipleDatesSeparator: ' – ',
            maxDate: parseIso(input.dataset.max),
            selectedDates: [parseIso(fromField.value), parseIso(toField.value)],
            isRtl: document.documentElement.dir === 'rtl',
            position: 'bottom left',
            buttons: ['clear'],
            onSelect: ({ date }) => {
                if (Array.isArray(date) && date.length === 2) {
                    fromField.value = isoDate(date[0]);
                    toField.value = isoDate(date[1]);
                    form.submit();
                }
            },
        });
    });

    const theme = getChartTheme();
    const base = {
        chart: { fontFamily: 'Inter, sans-serif', toolbar: { show: false }, background: 'transparent', zoom: { enabled: false } },
        dataLabels: { enabled: false },
        grid: { borderColor: theme.grid, strokeDashArray: 4 },
        legend: { labels: { colors: theme.text } },
        tooltip: { theme: document.documentElement.classList.contains('dark') ? 'dark' : 'light' },
    };

    const trend = document.querySelector('[data-visitor-trend]');
    if (trend) {
        const daily = readJson(trend, 'series') || { labels: [], views: [], visitors: [] };
        new ApexCharts(trend, {
            ...base,
            chart: { ...base.chart, type: 'area', height: 260 },
            series: [
                { name: trend.dataset.viewsLabel || 'Page views', data: daily.views },
                { name: trend.dataset.visitorsLabel || 'Visitors', data: daily.visitors },
            ],
            colors: ['#1faa53', '#3b82f6'],
            stroke: { curve: 'smooth', width: 2 },
            fill: { type: 'gradient', gradient: { opacityFrom: 0.35, opacityTo: 0.02 } },
            xaxis: {
                categories: daily.labels,
                axisBorder: { show: false },
                axisTicks: { show: false },
                tickAmount: Math.min(10, daily.labels.length),
                labels: { rotate: 0, hideOverlappingLabels: true, style: { colors: theme.text, fontSize: '11px' } },
            },
            yaxis: { min: 0, forceNiceScale: true, labels: { formatter: (v) => Math.round(v), style: { colors: theme.text } } },
        }).render();
    }

});
