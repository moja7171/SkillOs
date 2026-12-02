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

// A fetch handler keeps older Chrome versions treating the app as installable; it never
// responds itself, so the browser handles every request normally.
self.addEventListener('fetch', () => {});
