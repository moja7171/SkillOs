<x-app-layout :title="'مقایسه · '.$comparison->title">
    <div class="page-narrow max-w-3xl nb flex flex-col gap-4">
        <a href="{{ route('notebook.index') }}" class="text-[13px] text-muted hover:text-ink self-start">→ دفترچه</a>
        <article class="card overflow-hidden">
            <div class="nb-paper" style="padding-top:16px">
                <h1 class="m-0 text-[22px] leading-[28px] nb-title" dir="auto">{{ $comparison->title }}</h1>
                <div class="text-[13px] text-muted">{{ $course->title }} · مقایسه</div>
                <span class="nb-part">کنار هم</span>
                <x-comparison-table :comparison="$comparison" class="my-1" />
                <span class="nb-part">درس‌های مربوط</span>
                @foreach ($lessons as $lesson)
                    <div><a href="{{ $doneIds->contains($lesson->id) ? route('notebook.show', [$course, $lesson]) : $lesson->url() }}" class="font-bold nb-ink">{{ $lesson->title }} ←</a></div>
                @endforeach
            </div>
        </article>
    </div>
</x-app-layout>
