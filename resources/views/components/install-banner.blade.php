{{-- «نصب روی گوشی» (DECISIONS.md §78). Chrome on Android no longer shows its own install banner;
     the page keeps the beforeinstallprompt event (layouts/head) and offers it here. «الان نه» hides it
     for a week, an accepted install for a month (never forever: uninstalling keeps localStorage). --}}
<div x-data="{
        deferred: window.skillosInstallPrompt ?? null,
        hidden: false,
        init() {
            try { this.hidden = Number(localStorage.getItem('skillos.install.hiddenUntil')) > Date.now(); } catch (e) {}
        },
        async install() {
            const prompt = this.deferred;
            if (! prompt) { return; }
            this.deferred = window.skillosInstallPrompt = null;
            prompt.prompt();
            const choice = await prompt.userChoice;
            if (choice.outcome === 'accepted') { this.hideFor(30); }
        },
        hideFor(days) {
            this.hidden = true;
            try { localStorage.setItem('skillos.install.hiddenUntil', Date.now() + days * 864e5); } catch (e) {}
        },
     }"
     x-on:skillos-install-ready.window="deferred = window.skillosInstallPrompt"
     x-on:skillos-install.window="install()"
     x-on:appinstalled.window="deferred = window.skillosInstallPrompt = null; hideFor(30)"
     x-show="deferred && ! hidden" x-cloak x-transition
     class="fixed inset-x-3 bottom-3 z-30 mx-auto max-w-xl card px-4 py-3 flex items-center gap-3 shadow-lg"
     role="dialog" aria-label="نصب SkillOS">
    <img src="/icon-192.png" alt="" class="w-9 h-9 rounded-lg shrink-0">
    <div class="flex-1 min-w-0 text-[13px] leading-[1.7]">
        <div class="font-semibold">SkillOS رو روی گوشیت نصب کن</div>
        <div class="text-muted">مثل یه اپ باز می‌شه و یادآوری مرور شبانه رو هم می‌گیری.</div>
    </div>
    <button type="button" class="btn btn-ghost btn-sm shrink-0" x-on:click="hideFor(7)">الان نه</button>
    <button type="button" class="btn btn-primary btn-sm shrink-0" x-on:click="install()">نصب</button>
</div>
