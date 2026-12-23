import Alpine from 'alpinejs';
import ApexCharts from 'apexcharts';
import AirDatepicker from 'air-datepicker';
import 'air-datepicker/air-datepicker.css';
import { getChartTheme } from './charts.js';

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

const jsonHeaders = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };

const readJson = (el, name) => {
    try {
        return JSON.parse(el.dataset[name] || 'null');
    } catch {
        return null;
    }
};

// Minimal Pusher-protocol client for Reverb's public channels (the admin bundle has no Echo).
function connectChannel(reverb, channelName, onEvent) {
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

// Live visitors page: polls the live endpoint, raises sales alerts and runs the agent chat.
Alpine.data('visitorLive', (liveUrl, journeyUrl, initialCount = 0, labels = {}, productsUrl = '', reverb = null) => ({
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
            })
            .catch(() => {});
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
    chatData: { cart: null, thread: { messages: [], typing: false }, proposals: [], payment_methods: [], bot: null },
    tab: 'chat',
    offer: { kind: 'cart', items: [], coupon_code: '', note: '', shipping_address: { name: '', phone: '', address: '', city: '', postal_code: '', country: '' } },
    offerError: '',
    offerPrice: null,
    productSearch: '',
    productResults: [],
    pickProduct: null,
    pickVariant: '',
    pickQty: 1,
    helpMethod: '',
    copied: null,
    draft: '',
    sending: false,
    chatTimer: null,
    lastTypingPing: 0,
    startChat(visitor) {
        'use strict';
        this.chat = visitor;
        this.chatData = { cart: null, thread: { messages: [], typing: false }, proposals: [], payment_methods: [], bot: null };
        this.tab = 'chat';
        this.scrollChat();
        this.resetOffer();
        this.loadChat();
        clearInterval(this.chatTimer);
        this.chatTimer = setInterval(() => this.loadChat(), 3000);
        this.unsubscribe?.();
        this.unsubscribe = visitor.visitor_key ? connectChannel(reverb, `sales-visitor.${visitor.visitor_key}`, (event, data) => this.onVisitorEvent(event, data)) : null;
        this.$nextTick(() => this.$refs.chatInput?.focus());
    },
    closeChat() {
        'use strict';
        if (this.call) {
            return;
        }
        this.chat = null;
        clearInterval(this.chatTimer);
        this.unsubscribe?.();
        this.unsubscribe = null;
    },
    onVisitorEvent(event, data) {
        'use strict';
        if (event === 'sales.message' || event === 'sales.receipts' || event === 'sales.proposal') {
            this.loadChat();
        } else if (event === 'sales.typing' && data.by === 'customer') {
            this.chatData.thread.typing = true;
        } else if (event === 'sales.call' && data.call && this.call && data.call.id === this.call.id) {
            this.onCallState(data.call);
        } else if (event === 'sales.signal' && data.from === 'customer' && this.call && data.call_id === this.call.id) {
            this.onSignal(data.type, data.payload || {});
        }
    },
    // In-browser voice / video call with the visitor (WebRTC; the agent always sends the offer).
    call: null,
    callNote: '',
    callSeconds: 0,
    callTimer: null,
    muted: false,
    cameraOff: false,
    unsubscribe: null,
    pc: null,
    localStream: null,
    pendingCandidates: [],
    async startCall(media) {
        'use strict';
        if (!this.chat || this.call) {
            return;
        }
        this.callNote = '';
        try {
            // Microphone first: the customer is only rung once the agent can actually talk.
            await this.openMedia(media);
        } catch (e) {
            this.callNote = this.mediaError(e);
            this.cleanupCall();
            return;
        }
        try {
            const res = await this.post(this.visitorUrl('/calls'), { media });
            if (!res.ok) {
                await this.readError(res);
            }
            const { data } = await res.json();
            this.call = { ...data, outgoing: true };
            this.$nextTick(() => {
                if (this.$refs.localVideo) {
                    this.$refs.localVideo.srcObject = this.localStream;
                }
            });
            const callId = data.id;
            setTimeout(() => {
                if (this.call?.id === callId && this.call.status === 'ringing') {
                    this.callNote = labels.call_missed || 'No answer.';
                    this.hangUp();
                }
            }, (data.ring_seconds || 45) * 1000);
        } catch (e) {
            this.callNote = e.message || String(e);
            this.cleanupCall();
        }
    },
    async acceptIncoming(visitor) {
        'use strict';
        if (!this.chat || this.chat.id !== visitor.id) {
            this.startChat(visitor);
        }
        const incoming = visitor.incoming_call;
        if (!incoming || this.call) {
            return;
        }
        this.callNote = '';
        try {
            await this.openMedia(incoming.media);
        } catch (e) {
            this.callNote = this.mediaError(e);
            this.cleanupCall();
            return;
        }
        try {
            this.call = { ...incoming, outgoing: false };
            this.$nextTick(() => {
                if (this.$refs.localVideo) {
                    this.$refs.localVideo.srcObject = this.localStream;
                }
            });
            const res = await this.post(this.visitorUrl(`/calls/${incoming.id}/accept`), {});
            if (!res.ok) {
                await this.readError(res);
            }
            const { data } = await res.json();
            this.call = { ...this.call, ...data };
            await this.connectPeer();
        } catch (e) {
            this.callNote = e.message || String(e);
            this.cleanupCall();
        }
    },
    mediaError(e) {
        if (e?.name === 'NotAllowedError' || e?.name === 'SecurityError') {
            return labels.mediaDenied || 'Allow microphone access in the browser to call.';
        }
        if (e?.name === 'NotFoundError') {
            return labels.mediaMissing || 'No microphone or camera was found.';
        }
        return e?.message || String(e);
    },
    async openMedia(media) {
        if (!navigator.mediaDevices?.getUserMedia) {
            throw new Error(labels.noMedia || 'This browser cannot make calls.');
        }
        this.localStream = await navigator.mediaDevices.getUserMedia({ audio: true, video: media === 'video' });
        this.$nextTick(() => {
            if (this.$refs.localVideo) {
                this.$refs.localVideo.srcObject = this.localStream;
            }
        });
    },
    async connectPeer() {
        'use strict';
        const pc = new RTCPeerConnection({ iceServers: this.call.ice_servers || [] });
        this.pc = pc;
        this.localStream?.getTracks().forEach((track) => pc.addTrack(track, this.localStream));
        pc.ontrack = (event) => {
            const el = this.$refs.remoteVideo;
            if (el && el.srcObject !== event.streams[0]) {
                el.srcObject = event.streams[0];
                el.play?.().catch(() => {});
            }
        };
        pc.onicecandidate = (event) => {
            if (event.candidate && this.call) {
                this.post(this.visitorUrl(`/calls/${this.call.id}/signal`), { type: 'candidate', payload: event.candidate.toJSON() }).catch(() => {});
            }
        };
        pc.onconnectionstatechange = () => {
            if (pc.connectionState === 'connected' && !this.callTimer) {
                this.callSeconds = 0;
                this.callTimer = setInterval(() => {
                    this.callSeconds += 1;
                }, 1000);
            }
            if (pc.connectionState === 'failed') {
                this.callNote = labels.callFailed || 'The connection failed.';
            }
        };
        const offer = await pc.createOffer();
        await pc.setLocalDescription(offer);
        await this.post(this.visitorUrl(`/calls/${this.call.id}/signal`), { type: 'offer', payload: { type: offer.type, sdp: offer.sdp } });
    },
    async onCallState(state) {
        'use strict';
        const wasRinging = this.call?.status === 'ringing';
        this.call = { ...this.call, ...state };
        if (state.status === 'accepted' && wasRinging && this.call.outgoing && !this.pc) {
            try {
                await this.connectPeer();
            } catch (e) {
                this.callNote = e.message || String(e);
            }
        } else if (['declined', 'missed', 'ended'].includes(state.status)) {
            this.callNote = labels[`call_${state.status}`] || state.status;
            this.cleanupCall();
            this.loadChat();
        }
    },
    async onSignal(type, payload) {
        'use strict';
        if (!this.pc) {
            return;
        }
        try {
            if (type === 'answer') {
                await this.pc.setRemoteDescription(payload);
                for (const c of this.pendingCandidates.splice(0)) {
                    await this.pc.addIceCandidate(c);
                }
            } else if (type === 'candidate') {
                if (this.pc.remoteDescription) {
                    await this.pc.addIceCandidate(payload);
                } else {
                    this.pendingCandidates.push(payload);
                }
            }
        } catch {
            // A bad candidate must not end the call.
        }
    },
    hangUp() {
        'use strict';
        if (this.call) {
            this.post(this.visitorUrl(`/calls/${this.call.id}/end`), {}).catch(() => {});
        }
        this.cleanupCall();
    },
    toggleMute() {
        this.muted = !this.muted;
        this.localStream?.getAudioTracks().forEach((t) => {
            t.enabled = !this.muted;
        });
    },
    toggleCamera() {
        this.cameraOff = !this.cameraOff;
        this.localStream?.getVideoTracks().forEach((t) => {
            t.enabled = !this.cameraOff;
        });
    },
    cleanupCall() {
        this.pc?.close();
        this.pc = null;
        this.localStream?.getTracks().forEach((t) => t.stop());
        this.localStream = null;
        this.pendingCandidates = [];
        clearInterval(this.callTimer);
        this.callTimer = null;
        this.call = null;
        this.muted = false;
        this.cameraOff = false;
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
                // Polling backs up the socket: catch an answer, decline or hang-up we did not hear.
                if (this.call && data.call && data.call.id === this.call.id && data.call.status !== this.call.status) {
                    this.onCallState(data.call);
                }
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
        this.offer = { kind: 'cart', items: [], coupon_code: '', note: '', shipping_address: { name: '', phone: '', address: '', city: '', postal_code: '', country: '' } };
        this.offerError = '';
        this.offerPrice = null;
        this.pickProduct = null;
        this.productResults = [];
        this.productSearch = '';
    },
    offerFromCart() {
        'use strict';
        const items = (this.chatData.cart?.items || []).filter((i) => i.variant_id && i.mode !== 'wholesale');
        this.offer.items = items.map((i) => ({ variant_id: i.variant_id, quantity: i.quantity, name: i.name, color: i.color, size: i.size, image: i.image, price: i.price, label: [i.name, i.color, i.size].filter(Boolean).join(' · ') }));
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
        this.pickVariant = String(product.variants.find((v) => v.available > 0)?.id || product.variants[0]?.id || '');
        this.pickQty = 1;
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
                variant_id: variant.id,
                quantity: qty,
                name: this.pickProduct.name,
                color: variant.color,
                size: variant.size,
                image: variant.image_url || this.pickProduct.image_url,
                price: variant.price,
                label: `${this.pickProduct.name} · ${variant.label}`,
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
    offerPayload() {
        return {
            kind: this.offer.kind,
            items: this.offer.items.map((i) => ({ variant_id: i.variant_id, quantity: Number(i.quantity) })),
            coupon_code: this.offer.coupon_code || null,
            note: this.offer.note || null,
            shipping_address: this.offer.kind === 'order' ? this.offer.shipping_address : null,
        };
    },
    readError(res) {
        return res.json().then((data) => {
            const first = data.errors ? Object.values(data.errors)[0] : null;
            throw new Error((Array.isArray(first) ? first[0] : first) || data.message || 'Error');
        });
    },
    priceOffer() {
        'use strict';
        this.offerError = '';
        this.post(this.visitorUrl('/proposals/preview'), this.offerPayload())
            .then((res) => (res.ok ? res.json() : this.readError(res)))
            .then((data) => {
                this.offerPrice = data.data;
            })
            .catch((e) => {
                this.offerPrice = null;
                this.offerError = e.message;
            });
    },
    sendOffer() {
        'use strict';
        if (this.sending || !this.offer.items.length) {
            return;
        }
        this.sending = true;
        this.offerError = '';
        this.post(this.visitorUrl('/proposals'), this.offerPayload())
            .then((res) => (res.ok ? res.json() : this.readError(res)))
            .then(() => {
                this.resetOffer();
                this.tab = 'chat';
                this.scrollChat();
                this.loadChat();
            })
            .catch((e) => {
                this.offerError = e.message;
            })
            .finally(() => {
                this.sending = false;
            });
    },
    sendHelp(type) {
        'use strict';
        const body = type === 'payment' ? { type, method_id: this.helpMethod } : { type };
        if (type === 'payment' && !this.helpMethod) {
            return;
        }
        this.post(this.visitorUrl('/help'), body)
            .then(() => this.loadChat())
            .catch(() => {});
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
        this.cleanupCall();
        this.unsubscribe?.();
    },
    ...visitorJourney(journeyUrl),
}));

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
