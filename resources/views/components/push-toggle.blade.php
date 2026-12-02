{{-- Phone notifications on/off for this device (DECISIONS.md §78.2). Hidden when the server has no VAPID key. --}}
@if ($publicKey = config('webpush.vapid.public_key'))
    <div x-data="pushAlerts(@js($publicKey), @js(route('push-subscriptions.store')))" {{ $attributes->class(['flex flex-col gap-2']) }}>
        <div class="flex items-center justify-between gap-3">
            <div class="min-w-0">
                <div class="font-semibold text-[14px]">اعلان روی همین گوشی</div>
                <div class="text-[12.5px] text-muted" x-show="supported && ! denied">
                    <span x-show="subscribed">روشنه؛ یادآوری مرور به همین دستگاه می‌رسه.</span>
                    <span x-show="! subscribed">خاموشه.</span>
                </div>
                <div class="text-[12.5px] text-muted" x-show="! supported" x-cloak>این مرورگر اعلان پشتیبانی نمی‌کنه. روی اندروید، SkillOS رو با Chrome باز کن و «Add to Home screen» بزن.</div>
                <div class="text-[12.5px] text-bad" x-show="denied" x-cloak>اجازه‌ی اعلان رو قبلاً رد کردی؛ از تنظیمات سایت توی مرورگر دوباره بازش کن.</div>
            </div>
            <button type="button" role="switch" :aria-checked="subscribed.toString()" aria-label="اعلان روی همین گوشی"
                    x-on:click="toggle()" :disabled="busy || ! supported || denied"
                    class="relative w-12 h-7 rounded-full shrink-0 transition disabled:opacity-50"
                    :style="subscribed ? 'background: var(--ok)' : 'background: var(--line2)'">
                <span class="absolute top-1 w-5 h-5 rounded-full bg-white shadow transition-all" :style="subscribed ? 'inset-inline-start: 1.5rem' : 'inset-inline-start: 0.25rem'"></span>
            </button>
        </div>
        <div class="alert alert-warn text-[12.5px]" x-show="error" x-text="error" x-cloak></div>
    </div>
@endif
