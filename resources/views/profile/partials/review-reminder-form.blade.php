<section class="flex flex-col gap-4">
    <header>
        <h2 class="m-0 text-[16px] font-semibold">یادآوری مرور</h2>
        <p class="mt-1 mb-0 text-[13px] text-muted">هر شب، اگه مرور مونده باشه، یه اعلان روی گوشیت. اول SkillOS رو روی گوشی نصب کن، بعد اعلان رو همین‌جا روشن کن.</p>
    </header>

    <x-push-toggle />
    @unless (config('webpush.vapid.public_key'))
        <div class="text-[12.5px] text-faint">اعلان روی این سرور هنوز تنظیم نشده (کلیدهای VAPID).</div>
    @endunless
</section>
