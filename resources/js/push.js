// The phone-notification switch (DECISIONS.md §78.2): asks permission, subscribes through the
// service worker with the server's VAPID key and saves the subscription; or removes it.
// English OS does the same in a Livewire component; SkillOS has no Livewire, so it is plain
// Alpine talking to /push-subscriptions.

function csrf() {
    return document.querySelector('meta[name="csrf-token"]')?.content ?? '';
}

function toBytes(base64Url) {
    const padded = (base64Url + '='.repeat((4 - (base64Url.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/');
    return Uint8Array.from(atob(padded), (c) => c.charCodeAt(0));
}

async function send(method, url, body) {
    const response = await fetch(url, {
        method,
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
        body: JSON.stringify(body),
    });
    if (!response.ok) throw new Error(`push subscription ${method} failed: ${response.status}`);
}

export function pushAlerts(publicKey, url) {
    return {
        supported: false,
        denied: false,
        subscribed: false,
        busy: false,
        error: '',

        async init() {
            this.supported = window.isSecureContext && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
            if (!this.supported) return;
            this.denied = Notification.permission === 'denied';
            try {
                const registration = await navigator.serviceWorker.ready;
                const subscription = await registration.pushManager.getSubscription();
                this.subscribed = subscription !== null && Notification.permission === 'granted';
                // Save again once per page load, so a subscription the server lost heals itself.
                if (this.subscribed && !window.skillosPushSynced) {
                    window.skillosPushSynced = true;
                    await this.save(subscription);
                }
            } catch (e) { /* no service worker yet: the switch stays usable */ }
        },

        async toggle() {
            return this.subscribed ? this.disable() : this.enable();
        },

        async enable() {
            if (this.busy) return;
            this.busy = true;
            this.error = '';
            try {
                const permission = await Notification.requestPermission();
                this.denied = permission === 'denied';
                if (permission !== 'granted') return;
                const registration = await navigator.serviceWorker.ready;
                const subscription = await registration.pushManager.getSubscription()
                    || await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: toBytes(publicKey) });
                await this.save(subscription);
                this.subscribed = true;
            } catch (e) {
                this.error = 'مرورگر نتونست به سرویس اعلان وصل شه. بعضی شبکه‌ها جلوش رو می‌گیرن؛ یه بار با VPN یا شبکه‌ی دیگه امتحان کن.';
            } finally {
                this.busy = false;
            }
        },

        async disable() {
            if (this.busy) return;
            this.busy = true;
            this.error = '';
            try {
                const registration = await navigator.serviceWorker.ready;
                const subscription = await registration.pushManager.getSubscription();
                if (subscription) {
                    await send('DELETE', url, { endpoint: subscription.endpoint });
                    await subscription.unsubscribe();
                }
                this.subscribed = false;
            } catch (e) {
                this.error = 'خاموش نشد؛ دوباره امتحان کن.';
            } finally {
                this.busy = false;
            }
        },

        save(subscription) {
            const json = subscription.toJSON();
            const encoding = (window.PushManager.supportedContentEncodings || ['aes128gcm'])[0];
            return send('POST', url, { endpoint: json.endpoint, key: json.keys.p256dh, token: json.keys.auth, encoding });
        },
    };
}
