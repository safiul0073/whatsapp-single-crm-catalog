'use strict';

// Browser push for store alerts. It stores nothing and never touches page requests.
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

self.addEventListener('push', (event) => {
    let alert = {};
    try {
        alert = event.data ? event.data.json() : {};
    } catch {
        // A push that cannot be read still says that something happened.
    }
    event.waitUntil(
        self.clients.matchAll({ type: 'window' }).then((pages) => {
            // The page in front shows its own pop-up.
            if (pages.some((page) => page.focused && page.visibilityState === 'visible')) {
                return undefined;
            }
            const { title, data, ...options } = alert;
            return self.registration.showNotification(title || 'New store alert', { ...options, data, silent: data?.silent === true });
        }),
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const target = new URL(event.notification.data?.url || './', self.registration.scope);
    if (target.origin !== self.location.origin) {
        return;
    }
    event.waitUntil(self.clients.openWindow(target.href));
});
