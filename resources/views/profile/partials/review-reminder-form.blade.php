@php $user = auth()->user(); @endphp
<section class="flex flex-col gap-4">
    <header>
        <h2 class="m-0 text-[16px] font-semibold">یادآوری مرور</h2>
        <p class="mt-1 mb-0 text-[13px] text-muted">هر شب سر ساعتی که می‌گی، اگه مرور مونده و امروز هنوز مرور نکردی، یه اعلان روی گوشیت. اول SkillOS رو روی گوشی نصب کن، بعد اعلان رو همین‌جا روشن کن.</p>
    </header>

    <form method="POST" action="{{ route('profile.reminders') }}" class="flex flex-wrap items-end gap-4">
        @csrf
        @method('PATCH')
        <label class="flex items-center gap-2 text-[14px] cursor-pointer">
            <input type="hidden" name="review_reminder_enabled" value="0">
            <input type="checkbox" name="review_reminder_enabled" value="1" class="rounded border-line2 text-accent focus:ring-accent" @checked(old('review_reminder_enabled', $user->review_reminder_enabled))>
            یادآوری شبانه روشن باشه
        </label>
        <div>
            <label for="review_reminder_time" class="label">ساعت</label>
            <input id="review_reminder_time" type="time" name="review_reminder_time" dir="ltr" class="input w-32" value="{{ old('review_reminder_time', $user->review_reminder_time) }}" required>
            <x-input-error :messages="$errors->get('review_reminder_time')" />
        </div>
        <button type="submit" class="btn btn-primary">ذخیره</button>
        @if (session('status') === 'reminders-updated')
            <span class="text-[13px] text-ok">ذخیره شد.</span>
        @endif
    </form>

    <x-push-toggle />
    @unless (config('webpush.vapid.public_key'))
        <div class="text-[12.5px] text-faint">اعلان روی این سرور هنوز تنظیم نشده (کلیدهای VAPID).</div>
    @endunless
</section>
