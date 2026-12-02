{{-- Video/text tabs + key points for a lesson. Used by the lesson page and the session pane. --}}
@props(['lesson', 'compact' => false])
@php
    $hasVideo = $lesson->videos->isNotEmpty();
    $hasEnglish = filled($lesson->content_en);
    $tabKey = 'skillos.lesson.tab.'.$lesson->id;
    $tabDefault = $hasVideo ? 'video' : 'text';
    $multiVideo = $lesson->videos->count() > 1;
    $watchedVideoIds = $hasVideo ? $lesson->watchedVideoIdsBy(auth()->user()) : collect();
@endphp
<div x-data="{
    tab: (() => {
        if (! {{ $hasVideo ? 'true' : 'false' }}) return 'text';
        try { const t = localStorage.getItem('{{ $tabKey }}'); return t === 'video' || t === 'text' ? t : '{{ $tabDefault }}'; }
        catch { return '{{ $tabDefault }}'; }
    })(),
    textLang: 'fa',
    setTab(t) { this.tab = t; try { localStorage.setItem('{{ $tabKey }}', t); } catch {} }
}" {{ $attributes }}>
    <div class="flex items-center gap-1.5 px-4 py-2.5 border-b border-line">
        @if ($hasVideo)
            <button type="button" class="btn btn-sm" :class="tab === 'video' ? '' : 'btn-ghost'" @click="setTab('video')">
                <x-icon name="video" class="w-3.5 h-3.5" /> ویدیو
                @if ($multiVideo)<span class="badge badge-ghost ms-1">{{ fa_num($lesson->videos->count()) }} قسمت</span>@endif
                <span class="badge badge-warn ms-1">پیشنهادی</span>
            </button>
        @endif
        <button type="button" class="btn btn-sm" :class="tab === 'text' ? '' : 'btn-ghost'" @click="setTab('text')">
            <x-icon name="text" class="w-3.5 h-3.5" /> متن
            @unless ($hasVideo)<span class="badge badge-warn ms-1">پیشنهادی</span>@endunless
        </button>
        @if ($hasEnglish)
            <div x-show="tab === 'text'" x-cloak class="flex items-center gap-1 bg-surface2 rounded-lg p-0.5 text-[12px]">
                <button type="button" class="px-2 py-1 rounded-md" :class="textLang === 'fa' ? 'bg-surface text-ink' : 'text-muted'" @click="textLang = 'fa'">فارسی</button>
                <button type="button" class="px-2 py-1 rounded-md" :class="textLang === 'en' ? 'bg-surface text-ink' : 'text-muted'" @click="textLang = 'en'">English</button>
            </div>
        @endif
        <span class="ms-auto text-[12.5px] text-faint flex items-center gap-1.5"><x-icon name="clock" class="w-3.5 h-3.5" /> حدود {{ fa_num($lesson->estimated_minutes) }} دقیقه</span>
    </div>

    @if ($hasVideo)
        {{-- One player at a time, capped in width so the page stays scannable; fullscreen is still available from the player.
             The picker is small numbered buttons (never wraps to a second line, unlike full-label chips) plus a label for the
             active one; every video past the first starts with `display:none` inline so nothing stacks before Alpine boots. --}}
        <div x-show="tab === 'video'" data-video-group
             x-data="{
                 video: 0,
                 labels: {{ Js::from($lesson->videos->map(fn ($v, $i) => $v->title ?? 'قسمت '.fa_num($i + 1))->values()) }},
                 watchedIds: {{ Js::from($watchedVideoIds->values()) }},
                 pick(i) { this.video = i; $el.querySelectorAll('video').forEach(v => v.pause()); window.setActiveVideo && window.setActiveVideo($el, i); },
                 {{-- Auto-advance (DECISIONS.md §77): the next video of this lesson plays by itself; after the last one the
                      lesson page decides (practices or next lesson) via the window event. --}}
                 onEnded() {
                     if (this.video < this.labels.length - 1) {
                         this.pick(this.video + 1);
                         this.$nextTick(() => window.playVideoAt && window.playVideoAt($el, this.video));
                     } else {
                         window.dispatchEvent(new CustomEvent('lesson-videos-ended'));
                     }
                 }
             }"
             @video-watched.window="if (! watchedIds.includes($event.detail.videoId)) watchedIds.push($event.detail.videoId)"
             @video-ended="onEnded()"
             class="p-4 flex flex-col gap-3">
            @if ($multiVideo)
                <div class="text-[12.5px] text-muted">این درس {{ fa_num($lesson->videos->count()) }} ویدیو داره — بعد از هرکدوم برو سراغ بعدی.</div>
                <div class="flex items-center gap-2 min-w-0">
                    <div class="flex items-center gap-1.5 shrink-0">
                        @foreach ($lesson->videos as $video)
                            <button type="button" class="w-7 h-7 rounded-md text-[12px] font-semibold grid place-items-center transition shrink-0"
                                    :class="video === {{ $loop->index }} ? 'bg-accent text-accent-ink' : (watchedIds.includes({{ $video->id }}) ? 'bg-surface2 text-ok' : 'bg-surface2 text-muted hover:text-ink')"
                                    @click="pick({{ $loop->index }})" title="{{ $video->title ?? 'قسمت '.fa_num($loop->iteration) }}">
                                <template x-if="watchedIds.includes({{ $video->id }})"><x-icon name="check" class="w-3.5 h-3.5" /></template>
                                <template x-if="! watchedIds.includes({{ $video->id }})"><span>{{ fa_num($loop->iteration) }}</span></template>
                            </button>
                        @endforeach
                    </div>
                    <span class="text-[12.5px] text-muted truncate" x-text="labels[video]"></span>
                </div>
            @endif
            @foreach ($lesson->videos as $video)
                @php $embed = $video->embed(); @endphp
                <div x-show="video === {{ $loop->index }}" @if (! $loop->first) style="display:none" @endif class="w-full max-w-[720px] mx-auto">
                    @if ($embed['kind'] === 'file')
                        <div class="player-shell rounded-lg overflow-hidden bg-black" dir="ltr">
                            <video class="js-player" playsinline preload="metadata" crossorigin="anonymous"
                                   data-video-id="{{ $video->id }}" data-captions-default="{{ $video->subtitles[0]['lang'] ?? 'en' }}"
                                   @if ($video->interactive_subtitles) data-glossary-url="{{ route('lesson-videos.glossary', $video) }}" data-lookup-url="{{ route('lesson-videos.lookup', $video) }}" @endif>
                                @php $downloadSrc = media_download_url($embed['src']); @endphp
                                <source src="{{ $downloadSrc ?? media_url($embed['src']) }}" type="video/mp4"
                                        @if ($downloadSrc) data-fallback-src="{{ media_url($embed['src']) }}" @endif>
                                @foreach ($video->subtitles ?? [] as $track)
                                    @php $downloadTrackSrc = media_download_url($track['url']); @endphp
                                    <track kind="captions" src="{{ $downloadTrackSrc ?? media_url($track['url']) }}" srclang="{{ $track['lang'] }}" label="{{ $track['label'] }}"
                                           @if ($loop->first) default @endif
                                           @if ($downloadTrackSrc) data-fallback-src="{{ media_url($track['url']) }}" @endif>
                                @endforeach
                            </video>
                        </div>
                    @elseif ($embed['kind'] === 'youtube')
                        <div class="player-shell rounded-lg overflow-hidden bg-black" dir="ltr">
                            <div class="js-player" data-plyr-provider="youtube" data-plyr-embed-id="{{ basename($embed['src']) }}" data-video-id="{{ $video->id }}"></div>
                        </div>
                    @elseif ($embed['kind'] === 'link')
                        <a href="{{ $embed['src'] }}" target="_blank" rel="noopener" class="btn">باز کردن ویدیو در تب جدید</a>
                    @else
                        <iframe class="w-full rounded-lg aspect-video bg-black" src="{{ $embed['src'] }}" allow="accelerometer; autoplay; encrypted-media; gyroscope; picture-in-picture; fullscreen" allowfullscreen referrerpolicy="strict-origin-when-cross-origin"></iframe>
                    @endif
                </div>
            @endforeach
        </div>
    @endif

    <div x-show="tab === 'text' && textLang === 'fa'" x-cloak class="{{ $compact ? 'px-5 py-3' : 'px-6 py-4' }} prose-fa">
        {!! Str::markdown($lesson->content ?? '', ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}
    </div>
    @if ($hasEnglish)
        <div x-show="tab === 'text' && textLang === 'en'" x-cloak dir="ltr" class="{{ $compact ? 'px-5 py-3' : 'px-6 py-4' }} prose-fa">
            {!! Str::markdown($lesson->content_en, ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}
        </div>
    @endif

    @if (! empty($lesson->key_points) || ! empty($lesson->common_mistakes))
        <div class="mx-4 mb-4 rounded-lg bg-surface2 px-4 py-3">
            @if (! empty($lesson->key_points))
                <div class="text-[12.5px] font-semibold mb-1.5">نکته‌های کلیدی</div>
                <ul class="m-0 ps-5 list-disc text-[13px] text-muted">
                    @foreach ($lesson->key_points as $point)<li>{!! Str::inlineMarkdown($point, ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}</li>@endforeach
                </ul>
            @endif
            @if (! empty($lesson->common_mistakes))
                <div class="text-[12.5px] font-semibold mt-3 mb-1.5 text-bad">اشتباهات رایج</div>
                <ul class="m-0 ps-5 list-disc text-[13px] text-muted">
                    @foreach ($lesson->common_mistakes as $mistake)<li>{!! Str::inlineMarkdown($mistake, ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}</li>@endforeach
                </ul>
            @endif
        </div>
    @endif
</div>
