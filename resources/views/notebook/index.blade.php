@php
    use App\Services\Review\ReviewLadder;

    // «امروز» (yellow marker) when the review is due, else «N روز دیگه».
    $dueLabel = function ($record) {
        $due = $record?->next_review_due_at;
        if (! $due) {
            return null;
        }
        $days = (int) round(today()->diffInDays($due->copy()->startOfDay(), false));

        return $days <= 0 ? ['امروز', true] : [($days === 1 ? 'فردا' : fa_num($days).' روز دیگه'), false];
    };
@endphp
<x-app-layout title="دفترچه">
    <div class="page-narrow max-w-3xl nb flex flex-col gap-5">
        <div class="flex items-end justify-between gap-3 flex-wrap">
            <div>
                <h1 class="m-0 text-[26px] nb-title">دفترچه</h1>
                <div class="text-[13.5px] text-muted">یادداشت کوتاه هر درسی که تموم کردی؛ برای وقتی که یه چیزی یادت رفته.</div>
            </div>
            <div class="flex items-center gap-2">
                <span class="nb-chip">{{ fa_num($total) }} یادداشت</span>
                @if ($dueToday > 0)
                    <span class="nb-due">{{ fa_num($dueToday) }} مرور امروز</span>
                @endif
            </div>
        </div>

        <form method="GET" action="{{ route('notebook.index') }}" class="flex items-center gap-2">
            <div class="relative flex-1">
                <label for="q" class="sr-only">جست‌وجو در دفترچه</label>
                <x-icon name="search" class="w-4 h-4 absolute top-1/2 -translate-y-1/2 start-3.5 text-faint" />
                <input id="q" type="search" name="q" value="{{ $query }}" placeholder="جست‌وجو: load balancer، cache، …" dir="auto" class="input ps-10">
            </div>
            <button type="submit" class="btn">جست‌وجو</button>
            @if ($query !== '')
                <a href="{{ route('notebook.index') }}" class="btn btn-ghost">همه</a>
            @endif
        </form>

        @if ($total === 0)
            <div class="card p-8 text-center flex flex-col items-center gap-3">
                <x-icon name="book" class="w-8 h-8 text-faint" />
                <div class="font-semibold">دفترچه‌ت هنوز خالیه.</div>
                <div class="text-[13.5px] text-muted">هر درسی رو که تموم کنی، یادداشتش اینجا میاد.</div>
                <a href="{{ route('home') }}" class="btn btn-primary">برو سراغ دوره‌هات</a>
            </div>
        @elseif ($courses->isEmpty())
            <div class="text-muted text-[13.5px]">چیزی برای «{{ $query }}» توی دفترچه‌ت پیدا نشد.</div>
        @endif

        @foreach ($courses as $entry)
            @php $course = $entry['course']; @endphp
            <section class="card overflow-hidden">
                <div class="card-h"><h2 class="m-0 text-[16px] font-extrabold text-ink">{{ $course->title }}</h2></div>
                @foreach ($entry['sections'] as $section => $sectionLessons)
                    <div x-data="{ open: {{ $query !== '' || $loop->parent->first && $loop->first ? 'true' : 'false' }} }" class="border-b border-line last:border-b-0">
                        <button type="button" @click="open = ! open" class="w-full flex items-center justify-between gap-3 px-[18px] py-2.5 text-start hover:bg-hover" :class="open ? 'nb-ink font-bold' : ''" :aria-expanded="open.toString()">
                            <span class="min-w-0 truncate">{{ $section !== '' ? $section : 'درس‌ها' }}</span>
                            <span class="text-[12.5px] text-muted shrink-0">{{ fa_num($sectionLessons->count()) }} از {{ fa_num($sectionTotals[$course->id.'|'.$section] ?? $sectionLessons->count()) }}</span>
                        </button>
                        <div x-show="open" @unless ($query !== '' || ($loop->parent->first && $loop->first)) x-cloak @endunless>
                            @foreach ($sectionLessons as $lesson)
                                @php
                                    $record = $records[$lesson->id] ?? null;
                                    $due = $dueLabel($record);
                                @endphp
                                <a href="{{ route('notebook.show', [$course, $lesson]) }}" class="flex items-center justify-between gap-3 ps-8 pe-[18px] py-2 text-ink hover:bg-hover">
                                    <span class="min-w-0">
                                        <span class="block truncate">{{ $lesson->title }}</span>
                                        @if ($query !== '' && ! empty($lesson->review_note['gist']))
                                            <span class="block text-[12.5px] text-muted truncate">{{ note_md($lesson->review_note['gist']) }}</span>
                                        @endif
                                    </span>
                                    <span class="flex items-center gap-1.5 shrink-0">
                                        @if (! empty($lesson->review_note['hook']))
                                            <span class="nb-hook hidden sm:inline-flex">{{ $lesson->review_note['hook'] }}</span>
                                        @endif
                                        @if ($due)
                                            <span class="{{ $due[1] ? 'nb-due' : 'text-[12px] text-muted' }}" title="{{ $record->review_stage ? ReviewLadder::label($record->review_stage) : '' }}">{{ $due[0] }}</span>
                                        @endif
                                    </span>
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endforeach
                @if ($entry['comparisons']->isNotEmpty())
                    <div x-data="{ open: {{ $query !== '' ? 'true' : 'false' }} }" class="border-t border-line">
                        <button type="button" @click="open = ! open" class="w-full flex items-center justify-between gap-3 px-[18px] py-2.5 text-start hover:bg-hover" :class="open ? 'nb-ink font-bold' : ''" :aria-expanded="open.toString()">
                            <span>مقایسه‌ها</span>
                            <span class="text-[12.5px] text-muted">{{ fa_num($entry['comparisons']->count()) }}</span>
                        </button>
                        <div x-show="open" @if ($query === '') x-cloak @endif>
                            @foreach ($entry['comparisons'] as $comparison)
                                <a href="{{ route('notebook.comparison', [$course, $comparison]) }}" class="flex items-center justify-between gap-3 ps-8 pe-[18px] py-2 text-ink hover:bg-hover">
                                    <span class="truncate" dir="auto">{{ $comparison->title }}</span>
                                    <span class="nb-chip shrink-0">{{ fa_num(count($comparison->rows)) }} ردیف</span>
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endif
            </section>
        @endforeach
    </div>
</x-app-layout>
