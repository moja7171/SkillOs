<x-app-layout title="خانه">
    <div class="px-4 sm:px-8 lg:px-12 py-8 sm:py-9">
        @if (session('status'))
            <div class="alert alert-ok mb-6">{{ session('status') }}</div>
        @endif

        <header class="flex items-baseline gap-3.5 mb-7">
            <h1 class="m-0 text-[30px] font-extrabold leading-tight">امروز</h1>
            <span class="text-[14px] text-muted">{{ fa_date(now(), 'l j F') }}</span>
        </header>

        <div class="flex flex-wrap gap-8 items-start">

            <div class="flex-[999_1_560px] min-w-0 flex flex-col gap-9">

                {{-- «دوره‌های من»: the course with the latest progress comes first (DECISIONS.md §70). --}}
                <section aria-label="دوره‌های من" class="flex flex-col gap-4">
                    <h2 class="m-0 text-[16px] font-bold">دوره‌های من</h2>

                    @if ($mine->isEmpty())
                        <div class="card p-6 text-[13.5px] text-muted">هنوز دوره‌ای برنداشتی. از پایین یکی رو انتخاب کن.</div>
                    @else
                        <div class="grid grid-cols-[repeat(auto-fill,minmax(240px,1fr))] gap-3.5">
                            @foreach ($mine as $row)
                                <x-course-card :course="$row['course']" :href="route('courses.learn', $row['course'])" :enrolled="true" :progress="$row" />
                            @endforeach
                        </div>
                    @endif
                </section>

                @if ($others->isNotEmpty())
                    <section aria-label="بقیه‌ی دوره‌ها" class="flex flex-col gap-4">
                        <h2 class="m-0 text-[16px] font-bold">{{ $mine->isEmpty() ? 'دوره‌ها' : 'بقیه‌ی دوره‌ها' }} <span class="font-normal text-faint text-[13px]">· {{ fa_num($others->count()) }} دوره</span></h2>
                        <div class="grid grid-cols-[repeat(auto-fill,minmax(240px,1fr))] gap-3.5">
                            @foreach ($others as $course)
                                <x-course-card :course="$course" :href="route('courses.show', $course)" :can-enroll="true" />
                            @endforeach
                        </div>
                    </section>
                @endif
            </div>

            <aside class="flex-[1_1_320px] max-w-[380px] w-full max-lg:max-w-none max-lg:order-first flex flex-col gap-4">

                {{-- Reviews are their own queue (DECISIONS.md §70, §77): one card per lesson, question first. --}}
                <section aria-label="مرور امروز" class="card rounded-[22px] p-6 flex flex-col gap-[18px] shadow-sm">
                    @if ($dueCount > 0)
                        <div class="flex items-center gap-2 text-[14px] font-semibold text-muted">
                            <x-icon name="refresh" class="w-[18px] h-[18px] text-accent-text" /> مرور امروز
                        </div>
                        <div class="flex items-baseline gap-2.5">
                            <span class="text-[72px] font-extrabold leading-none text-accent-text">{{ fa_num($dueCount) }}</span>
                            <span class="text-[16px] font-semibold">درس منتظر مرورن</span>
                        </div>
                        <div class="text-[13px] text-muted -mt-2">حدود {{ fa_num($dueMinutes) }} دقیقه · هر درس یه سؤال، اول از ذهنت</div>
                        <div class="flex flex-col gap-2 text-[13.5px]">
                            @foreach ($dueByCourse as $row)
                                <div class="flex items-center gap-2">
                                    <span class="w-2 h-2 rounded-full shrink-0" style="background: {{ course_color($row['course']->id) }};"></span>
                                    <span class="flex-1 min-w-0 truncate" dir="auto">{{ $row['course']->title }}</span>
                                    <span class="text-muted">{{ fa_num($row['count']) }}</span>
                                </div>
                            @endforeach
                        </div>
                        <form method="POST" action="{{ route('reviews.start') }}">
                            @csrf
                            <x-primary-button class="w-full h-12 text-[15px] rounded-xl">شروع مرور</x-primary-button>
                        </form>
                        <a href="{{ route('notebook.index') }}" class="text-[13px] text-muted hover:text-ink self-center">یا یه نگاه به دفترچه</a>
                    @else
                        <span class="w-12 h-12 rounded-[14px] grid place-items-center bg-ok text-white"><x-icon name="check" class="w-6 h-6" /></span>
                        <div>
                            <div class="text-[20px] font-extrabold">{{ $reviewsDoneToday > 0 ? 'مرور امروز تموم شد' : 'مروری سررسید نشده' }}</div>
                            <div class="text-[13.5px] text-muted">{{ $dueTomorrow > 0 ? 'فردا '.fa_num($dueTomorrow).' مرور منتظرته.' : 'هر درسی که تموم کنی، مرورش خودش میاد.' }}</div>
                        </div>
                    @endif
                </section>

                <section aria-label="استریک" class="card rounded-[22px] px-6 py-5 flex flex-col gap-4 shadow-sm">
                    <div class="flex items-center gap-3">
                        <span class="w-[42px] h-[42px] rounded-xl grid place-items-center text-accent-text" style="background: color-mix(in srgb, var(--accent) 15%, transparent);"><x-icon name="flame" class="w-[22px] h-[22px]" /></span>
                        <div>
                            @if ($streakCount > 0)
                                <div class="font-extrabold text-[20px] leading-tight">{{ fa_num($streakCount) }} روز</div>
                                <div class="text-[12.5px] text-muted">پشت‌سرهم درس خوندی</div>
                            @else
                                <div class="font-bold text-[16px] leading-tight">استریک</div>
                                <div class="text-[12.5px] text-muted">امروز یه درس یا مرور بزن تا شروع بشه</div>
                            @endif
                        </div>
                    </div>
                    <div class="flex justify-between gap-1.5">
                        @foreach ($week as $day)
                            <div class="flex flex-col items-center gap-1.5 text-[12px] {{ $day['state'] === 'today' ? 'text-ink font-bold' : 'text-faint' }}">
                                <span @class([
                                    'w-7 h-7 rounded-full box-border',
                                    'bg-accent' => $day['state'] === 'done',
                                    'border-2 border-dashed border-accent' => $day['state'] === 'today',
                                    'bg-surface2' => in_array($day['state'], ['missed', 'future'], true),
                                ])></span>
                                {{ $day['label'] }}
                            </div>
                        @endforeach
                    </div>
                </section>

                @if ($weakSpotCount > 0)
                    <a href="{{ route('weak-spots') }}" class="text-[13px] text-muted px-1">{{ fa_num($weakSpotCount) }} نقطه‌ی ضعف ←</a>
                @endif
            </aside>
        </div>
    </div>
</x-app-layout>
