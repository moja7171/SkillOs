@php
    use App\Services\Review\ReviewLadder;
    $note = $lesson->review_note;
@endphp
<x-app-layout :title="'دفترچه · '.$lesson->title">
    <div class="page-narrow max-w-3xl nb flex flex-col gap-4">
        <a href="{{ route('notebook.index') }}" class="text-[13px] text-muted hover:text-ink self-start">→ دفترچه</a>

        <article class="card overflow-hidden">
            <div class="nb-paper" style="padding-top:16px">
                <div class="flex items-center justify-between gap-3 flex-wrap">
                    <h1 class="m-0 text-[22px] leading-[28px] nb-title" dir="auto">{{ $lesson->title }}</h1>
                    @if (! empty($note['hook']))
                        <span class="nb-hook">قلاب: {{ $note['hook'] }}</span>
                    @endif
                </div>
                <div class="text-[13px] text-muted">{{ $course->title }} · {{ $lesson->section }} · درس {{ fa_num($position) }} از {{ fa_num($total) }}</div>
                @if ($record?->next_review_due_at)
                    <div class="text-[13px] text-muted">
                        مرور بعدی: <b class="text-ink">{{ $record->next_review_due_at->lte(now()) ? 'امروز' : fa_date($record->next_review_due_at, 'l j F') }}</b>
                        @if ($record->review_stage) · {{ ReviewLadder::label($record->review_stage) }}@endif
                    </div>
                @endif
            </div>
            <x-review-note :lesson="$lesson" :links="$links" :done-ids="$doneIds" :comparisons="$comparisons" class="!pt-0" />
        </article>

        <div class="flex items-center gap-2 flex-wrap">
            <a href="{{ $lesson->url() }}" class="btn"><x-icon name="video" class="w-4 h-4" /> برو به خود درس</a>
            <a href="{{ route('notebook.index') }}" class="btn btn-ghost">برگرد به دفترچه</a>
        </div>
    </div>
</x-app-layout>
