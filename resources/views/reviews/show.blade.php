@php
    use App\Services\Review\ReviewLadder;

    $note = $lesson->review_note;
    $evidence = $attempt->evidence ?? [];
    $payload = $activity->payload ?? [];
    $mdOpts = ['html_input' => 'strip', 'allow_unsafe_links' => false];
    $rating = $evidence['rating'] ?? null;
    $newStage = $evidence['stage_change']['to'] ?? $stage;
    $daysLabel = fn (int $days) => $days === 1 ? 'فردا' : fa_num($days).' روز';
    $passed = in_array($attempt->result_status, ['correct', 'correct_with_hint'], true);
    // «یادم نبود» or a wrong 4-option answer opens the full note by itself (DECISIONS.md §77).
    $forgot = ! $open && ($rating === 'forgot' || ($kind === 'mcq' && ! $passed));
    $chip = match ($kind) {
        'check' => ReviewLadder::label($stage),
        'comparison' => 'مقایسه',
        'points' => 'نکته‌های درس',
        default => 'سؤال چهارگزینه‌ای درس',
    };
    $question = match ($kind) {
        'check' => $check['q'] ?? '',
        'comparison' => $comparison ? 'فرق «'.$comparison->a.'» و «'.$comparison->b.'» چیه؟ کِی کدوم رو انتخاب می‌کنی؟' : '',
        'points' => '«'.$lesson->title.'» درباره‌ی چی بود؟ نکته‌های اصلیش رو توی ذهنت بگو.',
        default => null,
    };
    $showReflect = $note && ! empty($note['reflect']) && $stage >= ReviewLadder::REFLECT_FROM_STAGE;
    $doneBefore = $open ? $position - 1 : $position;
@endphp
<x-app-layout title="مرور امروز">
    <x-slot name="nav">
        <nav class="h-14 border-b border-line bg-surface flex items-center px-4 sm:px-6 gap-4">
            <a href="{{ route('home') }}" class="iconbtn" title="خروج از مرور" aria-label="خروج از مرور"><x-icon name="arrow" class="w-4 h-4" /></a>
            <div class="font-bold text-[15px]">مرور امروز</div>
            <div class="ms-auto text-[13px] text-muted">{{ fa_num($position) }} از {{ fa_num($total) }}</div>
        </nav>
    </x-slot>

    <div class="nb px-4 sm:px-8 py-6 max-w-xl mx-auto flex flex-col gap-4"
         x-data="{
             stage: {{ $open && empty($evidence['revealed']) ? "'question'" : "'answer'" }},
             showNote: {{ $forgot ? 'true' : 'false' }},
             sending: false,
         }">
        <div class="levelbar bg-surface2" role="progressbar" aria-valuemin="0" aria-valuemax="{{ $total }}" aria-valuenow="{{ $doneBefore }}" aria-label="پیشرفت مرور امروز">
            <span style="width: {{ round($doneBefore / $total * 100, 1) }}%; background: var(--nb-blue);"></span>
        </div>

        <div class="flex items-center justify-between gap-2 flex-wrap">
            <span class="text-[12.5px] text-muted truncate" dir="auto">{{ $course->title }} · {{ $lesson->section }} · {{ $lesson->title }}</span>
            <span class="nb-chip">{{ $chip }}</span>
        </div>

        @if (session('status'))
            <div class="alert alert-warn">{{ session('status') }}</div>
        @endif

        @if ($kind === 'mcq')
            {{-- An authored 4-option practice of the lesson: answered once, graded by rule (no AI). --}}
            <div class="card rounded-[18px] p-5 flex flex-col gap-4">
                <div class="prose-fa">{!! Str::markdown($payload['prompt'] ?? '', $mdOpts) !!}</div>
                @if (session('error'))
                    <div class="alert alert-bad">{{ session('error') }}</div>
                @endif
                @if ($open)
                    <form method="POST" action="{{ route('session.submit', $attempt) }}" class="flex flex-col gap-3" x-on:submit="sending = true">
                        @csrf
                        @foreach ($payload['options'] as $i => $option)
                            <label class="flex items-center gap-3 rounded-lg border border-line2 bg-surface2 px-4 py-3 cursor-pointer hover:border-faint has-[:checked]:border-accent">
                                <input type="radio" name="response" value="{{ $i }}" class="form-radio text-accent focus:ring-accent bg-surface border-line2" required>
                                <span class="text-[14px]">{!! Str::inlineMarkdown($option, $mdOpts) !!}</span>
                            </label>
                        @endforeach
                        <x-input-error :messages="$errors->get('response')" />
                        <button type="submit" class="btn btn-primary self-start" :disabled="sending"><x-icon name="check" class="w-4 h-4" /> ثبت جواب</button>
                    </form>
                @else
                    @php
                        $chosen = isset($evidence['response']) ? (int) $evidence['response'] : null;
                        $correctOption = (int) ($payload['correct_option'] ?? -1);
                    @endphp
                    <div class="flex flex-col gap-2">
                        @foreach ($payload['options'] as $i => $option)
                            <div @if ($i === $correctOption) style="background: color-mix(in srgb, var(--ok) 10%, transparent);" @endif @class([
                                'flex items-center gap-3 rounded-lg border px-4 py-3 text-[14px]',
                                'border-ok' => $i === $correctOption,
                                'border-bad' => $i === $chosen && $i !== $correctOption,
                                'border-line2 bg-surface2' => $i !== $correctOption && $i !== $chosen,
                            ])>
                                @if ($i === $correctOption)<x-icon name="check" class="w-4 h-4 shrink-0 text-ok" />@elseif ($i === $chosen)<x-icon name="x" class="w-4 h-4 shrink-0 text-bad" />@endif
                                <span>{!! Str::inlineMarkdown($option, $mdOpts) !!}</span>
                            </div>
                        @endforeach
                    </div>
                    <div class="alert {{ $passed ? 'alert-ok' : 'alert-bad' }}">
                        <span class="font-semibold">{{ $passed ? 'درسته. '.$daysLabel(ReviewLadder::intervalDays($newStage)).' دیگه دوباره سراغش میام.' : 'این بار نشد؛ جواب درست علامت خورده. فردا دوباره سراغش میام.' }}</span>
                    </div>
                    @if (! empty($payload['expected_outcome']))
                        <div class="rounded-lg bg-surface2 px-4 py-3">
                            <div class="text-[12.5px] font-semibold text-muted mb-1">توضیح</div>
                            <div class="prose-fa">{!! Str::markdown($payload['expected_outcome'], $mdOpts) !!}</div>
                        </div>
                    @endif
                @endif
            </div>
        @else
            {{-- 1. The question alone: answer it in your head first. --}}
            <div x-show="stage === 'question'" @unless ($open && empty($evidence['revealed'])) x-cloak @endunless class="flex flex-col gap-4">
                <div class="card overflow-hidden rounded-[18px]">
                    <div class="nb-paper" style="font-size:17px;font-weight:700;padding-top:12px;padding-bottom:16px" dir="auto">{{ note_md($question) }}</div>
                </div>
                <div class="text-[13px] text-muted">اول تو ذهنت جواب بده، بعد دکمه رو بزن.</div>
                <button type="button" class="btn btn-primary h-12 text-[15px] rounded-xl" style="background: var(--nb-blue); border-color: var(--nb-blue); color: var(--surface);" @click="stage = 'answer'">جوابو نشون بده</button>
            </div>

            {{-- 2. The answer, the hook and the three buttons. --}}
            <div x-show="stage === 'answer'" @if ($open && empty($evidence['revealed'])) x-cloak @endif class="flex flex-col gap-3">
                <div class="text-[13.5px] text-muted" dir="auto">{{ note_md($question) }}</div>

                @if ($kind === 'check')
                    <div class="text-[16px] font-semibold leading-[1.9] ps-3" style="border-inline-start: 3px solid var(--ok);">{{ note_md($check['a'] ?? '') }}</div>
                @elseif ($kind === 'comparison' && $comparison)
                    <x-comparison-table :comparison="$comparison" />
                @else
                    <div class="card overflow-hidden"><x-review-note :lesson="$lesson" small /></div>
                @endif

                @if (! empty($note['hook']))
                    <div><span class="nb-hook">قلاب: {{ $note['hook'] }}</span></div>
                @endif

                @if ($showReflect && $open)
                    <details class="nb-check text-[14px]">
                        <summary>کار خودت (اختیاری)</summary>
                        <div class="text-muted ps-4">{{ note_md($note['reflect']) }} <span class="text-faint">لازم نیست بنویسی؛ فکر کردن کافیه.</span></div>
                    </details>
                @endif
            </div>
        @endif

        @unless ($open)
            {{-- After a rating: what happens next, «برگرد» for a few seconds, then the next card. --}}
            <div class="flex flex-col gap-3"
                 x-data="{
                     undoLeft: {{ $canUndo ? 8 : 0 }},
                     nextLeft: {{ ! $forgot && $reviewsLeft > 0 ? 6 : 0 }},
                     timer: null,
                     init() {
                         if (this.undoLeft || this.nextLeft) {
                             this.timer = setInterval(() => {
                                 if (this.undoLeft > 0) { this.undoLeft--; }
                                 if (this.nextLeft > 0) { this.nextLeft--; if (this.nextLeft === 0) { this.$refs.next?.submit(); } }
                                 if (! this.undoLeft && ! this.nextLeft) { clearInterval(this.timer); }
                             }, 1000);
                         }
                     },
                     hold() { this.nextLeft = 0; },
                     fa(n) { return String(n).replace(/[0-9]/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]); },
                 }"
                 @note-opened.window="hold()">
                @if ($rating)
                    <div class="alert {{ $rating === 'forgot' ? 'alert-bad' : ($rating === 'hard' ? 'alert-warn' : 'alert-ok') }}">
                        @if ($rating === 'forgot')
                            اشکال نداره؛ فردا دوباره می‌پرسم. تا اون موقع یه نگاه به یادداشت بنداز.
                        @elseif ($rating === 'hard')
                            همین پله می‌مونی؛ {{ $daysLabel(ReviewLadder::intervalDays($newStage)) }} دیگه یه سؤال دیگه از همین سطح.
                        @elseif (($evidence['stage_change']['from'] ?? null) === 4)
                            پله‌ی آخری؛ {{ $daysLabel(ReviewLadder::intervalDays(4)) }} دیگه دوباره سراغش میام.
                        @else
                            رفتی {{ ReviewLadder::label($newStage) }}؛ {{ $daysLabel(ReviewLadder::intervalDays($newStage)) }} دیگه با سؤال سخت‌تر.
                        @endif
                    </div>
                @endif

                <div class="flex items-center gap-3 flex-wrap">
                    @if ($reviewsLeft > 0)
                        <form method="POST" action="{{ route('reviews.start') }}" x-ref="next">
                            @csrf
                            <x-primary-button>
                                <x-icon name="refresh" class="w-4 h-4" /> مرور بعدی ({{ fa_num($reviewsLeft) }} مونده)
                                <span x-show="nextLeft > 0" x-cloak class="text-[12px] font-normal">· <span x-text="fa(nextLeft)"></span></span>
                            </x-primary-button>
                        </form>
                        <a href="{{ route('home') }}" class="btn btn-ghost" @click="hold()">بسه برای امروز</a>
                    @else
                        <a href="{{ route('home') }}" class="btn btn-primary">مرور امروز تموم شد — برگرد به خانه</a>
                    @endif
                    @if ($canUndo)
                        <form method="POST" action="{{ route('reviews.undo', $attempt) }}" x-show="undoLeft > 0" class="ms-auto">
                            @csrf
                            <button type="submit" class="btn btn-ghost btn-sm" @click="hold()">برگرد <span class="text-faint" x-text="'(' + fa(undoLeft) + ')'"></span></button>
                        </form>
                    @endif
                </div>
            </div>
        @endunless

        {{-- The full note: a link, opened by itself after «یادم نبود» or a wrong answer. --}}
        @if ($note || $kind !== 'points')
            <div x-show="stage === 'answer'" @if ($open && empty($evidence['revealed']) && $kind !== 'mcq') x-cloak @endif>
                <button type="button" class="text-[13.5px] font-bold nb-ink" @click="showNote = ! showNote; $dispatch('note-opened')" :aria-expanded="showNote.toString()">
                    <span x-text="showNote ? 'بستن یادداشت' : 'یادداشت کامل ←'">{{ $forgot ? 'بستن یادداشت' : 'یادداشت کامل ←' }}</span>
                </button>
                <div x-show="showNote" @unless ($forgot) x-cloak @endunless class="card overflow-hidden mt-2">
                    <div class="px-4 pt-3 flex items-center justify-between gap-2 flex-wrap">
                        <span class="font-bold nb-ink">{{ $lesson->title }}</span>
                        <a href="{{ $lesson->url() }}" class="text-[12.5px] text-muted">برو به خود درس</a>
                    </div>
                    <x-review-note :lesson="$lesson" :links="$links" :done-ids="$doneIds" small />
                </div>
            </div>
        @endif

        @if ($kind !== 'mcq' && $open)
            <form method="POST" action="{{ route('reviews.rate', $attempt) }}" x-show="stage === 'answer'" @if (empty($evidence['revealed'])) x-cloak @endif
                  class="grid grid-cols-3 gap-2 sticky bottom-3" x-on:submit="setTimeout(() => sending = true)">
                @csrf
                <button type="submit" name="rating" value="forgot" :disabled="sending" class="rounded-xl py-2.5 px-1 text-center font-bold text-[14px] leading-[1.4] bg-surface" style="border: 1.5px solid var(--nb-red); color: var(--nb-red);">
                    یادم نبود<small class="block font-normal text-[12px] opacity-90">فردا</small>
                </button>
                <button type="submit" name="rating" value="hard" :disabled="sending" class="rounded-xl py-2.5 px-1 text-center font-bold text-[14px] leading-[1.4] bg-surface" style="border: 1.5px solid var(--nb-amber); color: var(--nb-amber);">
                    با زحمت<small class="block font-normal text-[12px] opacity-90">{{ $daysLabel(ReviewLadder::intervalDays($stage)) }}</small>
                </button>
                <button type="submit" name="rating" value="easy" :disabled="sending" class="rounded-xl py-2.5 px-1 text-center font-bold text-[14px] leading-[1.4] text-white" style="background: var(--ok); border: 1.5px solid var(--ok);">
                    راحت<small class="block font-normal text-[12px] opacity-90">{{ $daysLabel(ReviewLadder::intervalDays(min(4, $stage + 1))) }}</small>
                </button>
            </form>
        @endif

    </div>
</x-app-layout>
