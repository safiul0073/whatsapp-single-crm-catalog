import Alpine from 'alpinejs';
import { jsonHeaders } from './commerce-visitors.js';

const CHECK_MS = 20000;
const SHOW_MS = 12000;
const CURSOR = 'owner-alerts-since';
const SOUNDED = 'owner-alerts-sounded';

const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';
const send = (url, method, body) =>
    fetch(url, { method, headers: { ...jsonHeaders, 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() }, body: body ? JSON.stringify(body) : undefined }).then(
        (res) => (res.ok ? res : res.json().catch(() => ({})).then((data) => Promise.reject(new Error(data.message || String(res.status))))),
    );

function chime() {
    const Audio = window.AudioContext || window.webkitAudioContext;
    if (!Audio) {
        return;
    }
    const context = new Audio();
    [660, 880].forEach((pitch, i) => {
        const tone = context.createOscillator();
        const volume = context.createGain();
        const at = context.currentTime + i * 0.16;
        tone.frequency.value = pitch;
        volume.gain.setValueAtTime(0.1, at);
        volume.gain.exponentialRampToValueAtTime(0.001, at + 0.3);
        tone.connect(volume).connect(context.destination);
        tone.start(at);
        tone.stop(at + 0.3);
    });
    setTimeout(() => context.close().catch(() => {}), 1000);
}

// With several tabs open, only the first one to see an alert makes a sound.
function firstToSound(id) {
    try {
        const ids = JSON.parse(localStorage.getItem(SOUNDED) || '[]');
        if (ids.includes(id)) {
            return false;
        }
        localStorage.setItem(SOUNDED, JSON.stringify([...ids, id].slice(-50)));
    } catch {
        // Storage can be blocked; then every tab sounds.
    }
    return true;
}

// Pop-ups for store alerts on every owner page.
Alpine.data('ownerAlerts', (config) => ({
    items: [],
    seen: new Set(),
    timer: null,
    init() {
        'use strict';
        this.check();
        this.timer = setInterval(() => this.check(), CHECK_MS);
        this.nudge = () => this.check();
        window.addEventListener('owner-alerts:check', this.nudge);
    },
    destroy() {
        clearInterval(this.timer);
        window.removeEventListener('owner-alerts:check', this.nudge);
    },
    // Carries on from the last page this tab showed, so an alert between two pages is not lost.
    since() {
        const saved = Number(sessionStorage.getItem(CURSOR));
        return saved > 0 ? saved : config.now;
    },
    check() {
        'use strict';
        return fetch(`${config.url}?after=${this.since()}`, { headers: jsonHeaders })
            .then((res) => (res.ok ? res.json() : Promise.reject(new Error(String(res.status)))))
            .then(({ data, now }) => {
                const shown = (sessionStorage.getItem(`${CURSOR}-ids`) || '').split(',');
                const fresh = data.filter((alert) => !this.seen.has(alert.id) && !shown.includes(alert.id));
                fresh.forEach((alert) => this.seen.add(alert.id));
                sessionStorage.setItem(CURSOR, String(now - 2));
                sessionStorage.setItem(`${CURSOR}-ids`, [...shown, ...fresh.map((alert) => alert.id)].slice(-30).join(','));
                fresh.forEach((alert) => this.show(alert));
                if (fresh.length) {
                    window.dispatchEvent(new CustomEvent('owner-alerts:new'));
                }
            })
            .catch(() => {});
    },
    show(alert) {
        'use strict';
        // Calls ring by themselves.
        if (alert.alert === 'call') {
            return;
        }
        // Some pages already show what happened, but without a sound.
        if (!config.quiet.includes(alert.alert)) {
            this.items = [...this.items, alert].slice(-3);
            setTimeout(() => this.close(alert.id), SHOW_MS);
        }
        if ((alert.sound || alert.vibrate) && firstToSound(alert.id)) {
            if (alert.sound) {
                chime();
            }
            if (alert.vibrate) {
                navigator.vibrate?.([200, 100, 200]);
            }
        }
    },
    close(id) {
        this.items = this.items.filter((alert) => alert.id !== id);
    },
}));

const keyBytes = (key) => {
    const base64 = key.replace(/-/g, '+').replace(/_/g, '/');
    return Uint8Array.from(atob(base64.padEnd(Math.ceil(base64.length / 4) * 4, '=')), (c) => c.charCodeAt(0));
};

// Alert settings: turns push on or off for this browser, and tries the sound.
Alpine.data('alertSettings', (config) => ({
    state: 'checking',
    busy: false,
    note: '',
    init() {
        'use strict';
        if (!config.key) {
            this.state = 'unset';
        } else if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
            this.state = 'unsupported';
        } else if (Notification.permission === 'denied') {
            this.state = 'blocked';
        } else {
            this.subscription()
                .then((subscription) => {
                    this.state = subscription ? 'on' : 'off';
                    // The account may have changed since this browser was turned on.
                    return subscription ? this.save(subscription) : null;
                })
                .catch(() => {
                    this.state = 'off';
                });
        }
    },
    subscription() {
        return navigator.serviceWorker.getRegistration(config.scope).then((worker) => worker?.pushManager.getSubscription() ?? null);
    },
    save(subscription) {
        const { endpoint, keys } = subscription.toJSON();
        const encoding = (PushManager.supportedContentEncodings || ['aes128gcm'])[0];
        return send(config.push, 'POST', { endpoint, keys, encoding });
    },
    run(task) {
        'use strict';
        this.busy = true;
        this.note = '';
        return task()
            .catch(() => {
                this.note = config.labels.failed;
            })
            .finally(() => {
                this.busy = false;
            });
    },
    turnOn() {
        'use strict';
        return this.run(async () => {
            const permission = await Notification.requestPermission();
            if (permission !== 'granted') {
                this.state = permission === 'denied' ? 'blocked' : 'off';
                return;
            }
            await navigator.serviceWorker.register(config.worker, { scope: config.scope });
            const worker = await navigator.serviceWorker.ready;
            const subscription = await worker.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(config.key) });
            await this.save(subscription);
            this.state = 'on';
        });
    },
    turnOff() {
        'use strict';
        return this.run(async () => {
            const subscription = await this.subscription();
            if (subscription) {
                await send(config.push, 'DELETE', { endpoint: subscription.endpoint });
                await subscription.unsubscribe();
            }
            this.state = 'off';
        });
    },
    test() {
        'use strict';
        return this.run(async () => {
            await send(config.test, 'POST');
            this.note = config.labels.tested;
        });
    },
    tryHere() {
        chime();
        navigator.vibrate?.([200, 100, 200]);
    },
}));
