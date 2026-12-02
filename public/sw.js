// SkillOS service worker (DECISIONS.md §78). Two jobs only: make the app installable on a
// phone home screen, and show the nightly review reminder (Web Push, below). SkillOS is a
// server-rendered app where every page needs the server, so there is deliberately NO offline
// cache: every request goes straight to the network, nothing stale is ever served.

self.addEventListener('install', () => {
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    // Drop any cache an earlier version might have left behind.
    event.waitUntil(
        caches.keys()
            .then((names) => Promise.all(names.map((name) => caches.delete(name))))
            .then(() => self.clients.claim())
    );
});

// Phone alerts (Web Push, DECISIONS.md §78.2). The payload carries title, body and `data.url`
// (where a tap should land); `actions` are the notification's buttons.
self.addEventListener('push', (event) => {
    let payload = {};
    try {
        payload = event.data ? event.data.json() : {};
    } catch (error) {
        payload = { body: event.data ? event.data.text() : '' };
    }

    const options = {
        body: payload.body,
        icon: payload.icon || '/icon-192.png',
        // Without a badge Android shows the browser's own logo in the status bar.
        badge: payload.badge || '/badge-96.png',
        tag: payload.tag,
        renotify: Boolean(payload.tag) && Boolean(payload.renotify),
        dir: 'rtl',
        lang: 'fa',
        actions: payload.actions || [],
        data: payload.data || {},
    };

    event.waitUntil(self.registration.showNotification(payload.title || 'SkillOS', options));
});

// Only ever opens a page of our own origin, whatever the payload says.
function sameOrigin(url) {
    const target = new URL(url || '/', self.location.origin);
    return target.origin === self.location.origin ? target.href : self.location.origin + '/';
}

function openPage(url) {
    return self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((windows) => {
        const open = windows.find((client) => 'focus' in client);
        if (open) {
            return open.focus().then((client) => ('navigate' in client ? client.navigate(url) : client));
        }
        return self.clients.openWindow(url);
    });
}

// The nightly review reminder's buttons (DECISIONS.md §78.3): «یه ساعت دیگه» (action
// `snooze`) asks the server, in the background, to send it again in an hour; «شروع مرور»
// (`start`) or a tap on the alert itself opens the first review card.
self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const data = event.notification.data || {};

    if (event.action === 'snooze' && data.snooze_url) {
        event.waitUntil(
            fetch(sameOrigin(data.snooze_url), { method: 'POST', credentials: 'omit' }).catch(() => {})
        );
        return;
    }

    event.waitUntil(openPage(sameOrigin(data.url)));
});

// A fetch handler keeps older Chrome versions treating the app as installable; it never
// responds itself, so the browser handles every request normally.
self.addEventListener('fetch', () => {});
