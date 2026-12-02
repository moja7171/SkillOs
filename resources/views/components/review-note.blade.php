{{-- One lesson's note on ruled paper (DECISIONS.md §77): the eight parts in their fixed order, or — for a
     lesson without an authored note — its key points and common mistakes. Used by the notebook page and
     the review's «یادداشت کامل». --}}
@props(['lesson', 'links' => collect(), 'doneIds' => collect(), 'comparisons' => collect(), 'small' => false])
@php
    use App\Services\Review\ReviewLadder;

    $note = $lesson->review_note;
    $course = $lesson->course;
    $linkUrl = fn ($target) => $doneIds->contains($target->id) ? route('notebook.show', [$course, $target]) : $target->url();
@endphp
<div {{ $attributes->class(['nb nb-paper', 'nb-small' => $small]) }}>
    @if ($note)
        <span class="nb-part" style="margin-top:0">۱ · یه خطی</span>
        <div>{{ note_md($note['gist']) }}</div>

        <span class="nb-part">۲ · نکته‌های اصلی</span>
        <ul>
            @foreach ($note['points'] as $point)<li>{{ note_md($point) }}</li>@endforeach
        </ul>

        <span class="nb-part">۳ · مثال{{ ! empty($note['diagram']) ? ' و شکل' : '' }}</span>
        @if (! empty($note['example']['video']))
            <div><b class="nb-ink">خود ویدیو:</b> {{ note_md($note['example']['video']) }}</div>
        @endif
        @if (! empty($note['example']['analogy']))
            <div><b class="nb-ink">تشبیه:</b> {{ note_md($note['example']['analogy']) }}</div>
        @endif
        @if (! empty($note['diagram']))
            {{-- Authored SVG, validated on import (no scripts, handlers or links). --}}
            <div class="nb-diagram">{!! $note['diagram'] !!}</div>
        @endif

        <span class="nb-part">۴ · اشتباه رایج</span>
        <div>{{ note_md($note['mistake']) }}</div>

        @if (! empty($note['connects_to']))
            <span class="nb-part">۵ · ربطش به</span>
            @foreach ($note['connects_to'] as $link)
                @php $target = $links[$link['lesson']] ?? null; @endphp
                <div>
                    @if ($target)
                        <a href="{{ $linkUrl($target) }}" class="font-bold nb-ink">{{ $target->title }} ←</a>
                    @endif
                    {{ note_md($link['why']) }}
                </div>
            @endforeach
        @endif

        <span class="nb-part">۶ · سؤال‌های پله‌ای <span class="font-normal text-muted">(بزن تا جواب باز شه)</span></span>
        @foreach ($note['checks'] as $check)
            <details class="nb-check">
                <summary><span class="nb-chip">{{ ReviewLadder::label(ReviewLadder::stageFor($check['level'])) }}</span> {{ note_md($check['q']) }}</summary>
                <div class="nb-answer">{{ note_md($check['a']) }}</div>
            </details>
        @endforeach

        @foreach ($comparisons as $comparison)
            <span class="nb-part">۷ · مقایسه: {{ $comparison->title }}</span>
            <x-comparison-table :comparison="$comparison" />
        @endforeach

        <span class="nb-part">۸ · کار خودت <span class="font-normal text-muted">(از پله‌ی ۳، اختیاری)</span></span>
        <div>{{ note_md($note['reflect']) }}</div>
    @else
        <span class="nb-part" style="margin-top:0">نکته‌های اصلی</span>
        @if (! empty($lesson->key_points))
            <ul>
                @foreach ($lesson->key_points as $point)<li>{{ note_md($point) }}</li>@endforeach
            </ul>
        @else
            <div>{{ $lesson->summary }}</div>
        @endif
        @if (! empty($lesson->common_mistakes))
            <span class="nb-part">اشتباه رایج</span>
            <ul>
                @foreach ($lesson->common_mistakes as $mistake)<li>{{ note_md($mistake) }}</li>@endforeach
            </ul>
        @endif
        <div class="text-[12.5px] text-muted mt-2">این درس هنوز یادداشت دفترچه نداره؛ این‌ها نکته‌های خود درسن.</div>
    @endif
</div>
