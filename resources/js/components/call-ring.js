import Alpine from 'alpinejs';
import { connectChannel, jsonHeaders } from './commerce-visitors.js';
import { ringTone, saveCall, savedCall } from './live-call.js';

// On every owner page: rings when a customer calls, and offers the way back to a call left on Live Chat.
Alpine.data('callRing', (urls) => ({
    calls: [],
    left: savedCall(),
    timer: null,
    unsubscribe: null,
    stopTone: null,
    init() {
        'use strict';
        this.check();
        this.timer = setInterval(() => this.check(), 15000);
        this.$watch('calls', (calls) => {
            if (calls.length && !this.stopTone) {
                this.stopTone = ringTone();
            } else if (!calls.length) {
                this.stopTone?.();
                this.stopTone = null;
            }
        });
    },
    destroy() {
        clearInterval(this.timer);
        this.unsubscribe?.();
        this.stopTone?.();
    },
    check() {
        'use strict';
        return fetch(urls.ringing, { headers: jsonHeaders })
            .then((res) => (res.ok ? res.json() : Promise.reject(new Error(String(res.status)))))
            .then((body) => {
                this.calls = body.data;
                this.unsubscribe ||= connectChannel(body.reverb, body.channel, () => {
                    this.check();
                    window.dispatchEvent(new CustomEvent('owner-alerts:check'));
                });
                clearTimeout(this.again);
                if (this.calls.length) {
                    // A ring that times out sends no message.
                    this.again = setTimeout(() => this.check(), 5000);
                }
            })
            .catch(() => {});
    },
    answerUrl(call) {
        return `${urls.chat}?visitor=${call.visitor_id}&answer=${call.id}`;
    },
    returnUrl() {
        return `${urls.chat}?visitor=${this.left?.visitor.id}`;
    },
    end(visitorId, callId, action) {
        'use strict';
        const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
        return fetch(`${urls.visitors}/${visitorId}/calls/${callId}/${action}`, { method: 'POST', headers: { ...jsonHeaders, 'X-CSRF-TOKEN': token } })
            .then(() => this.check())
            .catch(() => {});
    },
    endLeft() {
        this.end(this.left.visitor.id, this.left.id, 'end');
        saveCall(null);
        this.left = null;
    },
}));
