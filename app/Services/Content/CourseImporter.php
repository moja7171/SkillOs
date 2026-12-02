<?php

namespace App\Services\Content;

use App\Models\Activity;
use App\Models\Comparison;
use App\Models\Course;
use App\Models\Lesson;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Loads content/<slug>/ into the catalog (DESIGN.md §4.1). Everything is upserted by
 * stable identifiers (course slug, lesson slug, practice key) so attempts and mastery
 * that point at existing rows survive a re-import.
 */
class CourseImporter
{
    public const FORMS = ['mcq', 'short_answer', 'coding', 'explanation', 'scenario'];

    public const DIFFICULTIES = ['intro', 'core', 'stretch'];

    /** Review-note question levels, one per review stage (DECISIONS.md §77). */
    public const CHECK_LEVELS = ['recall', 'why', 'apply', 'scenario'];

    /** What an authored diagram may never contain — it is printed into the page as is. */
    public const SVG_FORBIDDEN = '/<\s*(script|foreignObject|iframe|image|use)\b|\son\w+\s*=|javascript:|href\s*=/i';

    /**
     * @return array{course: Course, lessons: int, practices: int, pruned: int, notes: int, comparisons: int}
     */
    public function import(string $slug, bool $prune = false, ?string $root = null): array
    {
        $dir = rtrim($root ?? base_path('content'), '/').'/'.$slug;
        $courseFile = "$dir/course.json";

        if (! File::exists($courseFile)) {
            throw new ImportException("Course file not found: $courseFile");
        }

        $data = $this->readJson($courseFile);
        $this->requireKeys($data, ['title', 'lessons'], 'course.json');

        $lessonsData = $this->validateLessons($data['lessons'], $dir);
        $comparisons = $this->readComparisons($dir, array_column($lessonsData, 'slug'));

        return DB::transaction(function () use ($slug, $dir, $data, $lessonsData, $comparisons, $prune) {
            $course = Course::updateOrCreate(['slug' => $slug], [
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'outcome_statement' => $data['outcome_statement'] ?? null,
                'source_note' => $data['source_note'] ?? null,
                'category' => $data['category'] ?? null,
                'category_order' => $data['category_order'] ?? null,
            ]);

            $lessonsBySlug = [];
            $practiceCount = 0;

            foreach ($lessonsData as $order => $ld) {
                $lesson = Lesson::updateOrCreate(['course_id' => $course->id, 'slug' => $ld['slug']], [
                    'order' => $order,
                    'title' => $ld['title'],
                    'section' => $ld['section'] ?? null,
                    'summary' => $ld['summary'] ?? null,
                    'content' => $ld['content'],
                    'content_en' => $ld['content_en'],
                    'key_points' => $ld['key_points'] ?? [],
                    'common_mistakes' => $ld['common_mistakes'] ?? [],
                    'attachments' => $this->attachments($data, $ld),
                    'estimated_minutes' => (int) ($ld['estimated_minutes'] ?? 10),
                    'review_note' => $ld['review_note'],
                ]);
                $lessonsBySlug[$ld['slug']] = $lesson;

                // Videos carry no learner state: replace wholesale.
                $lesson->videos()->delete();
                foreach ($ld['videos'] ?? [] as $i => $video) {
                    $glossary = $this->glossaryFor($dir, $video);
                    $created = $lesson->videos()->create([
                        'order' => $i,
                        'title' => $video['title'] ?? null,
                        'url' => $this->mediaUrl($data, $video, 'url', 'file'),
                        'subtitles' => $this->subtitleTracks($data, $video),
                        'interactive_subtitles' => $glossary !== null || ! empty($data['interactive_subtitles']),
                    ]);
                    if ($glossary !== null) {
                        $created->glossary()->create(['data' => $glossary]);
                    }
                }

                Activity::updateOrCreate(['lesson_id' => $lesson->id, 'key' => 'learn'], [
                    'type' => 'learn',
                    'title' => $ld['title'],
                    'estimated_minutes' => (int) ($ld['estimated_minutes'] ?? 10),
                    'payload' => [],
                ]);

                $keys = ['learn'];
                foreach ($ld['practices'] as $p) {
                    $keys[] = $p['key'];
                    $payload = [
                        'form' => $p['form'],
                        'prompt' => $p['prompt'],
                        'expected_outcome' => $p['expected_outcome'],
                        'hints' => $p['hints'],
                        'rubric' => $p['rubric'],
                        'difficulty' => $p['difficulty'],
                    ];
                    if ($p['form'] === 'mcq') {
                        $payload['options'] = $p['options'];
                        $payload['correct_option'] = (int) $p['correct_option'];
                    }
                    if (! empty($p['attachments'])) {
                        $payload['attachments'] = $this->attachments($data, $p);
                    }
                    Activity::updateOrCreate(['lesson_id' => $lesson->id, 'key' => $p['key']], [
                        'type' => 'practice',
                        'title' => $p['title'],
                        'estimated_minutes' => (int) ($p['estimated_minutes'] ?? 10),
                        'payload' => $payload,
                    ]);
                    $practiceCount++;
                }

                if ($prune) {
                    // AI-generated review practices (DECISIONS.md §18) aren't in the content
                    // files and must survive a prune.
                    $lesson->activities()->whereNotIn('key', $keys)->where('generated', false)->delete();
                }
            }

            // Prerequisites: replace edges; default is the previous lesson in order.
            $previous = null;
            foreach ($lessonsData as $ld) {
                $lesson = $lessonsBySlug[$ld['slug']];
                $prereqSlugs = array_key_exists('prerequisites', $ld)
                    ? $ld['prerequisites']
                    : ($previous ? [$previous->slug] : []);
                $lesson->prerequisites()->sync(collect($prereqSlugs)->map(fn ($s) => $lessonsBySlug[$s]->id)->all());
                $previous = $lesson;
            }

            $pruned = 0;
            if ($prune) {
                $pruned = $course->lessons()->whereNotIn('slug', array_keys($lessonsBySlug))->delete();
            }

            // Comparison cards carry no learner state: replace wholesale.
            $course->comparisons()->delete();
            foreach ($comparisons as $order => $c) {
                $course->comparisons()->create([
                    'key' => $c['key'],
                    'order' => $order,
                    'title' => $c['title'],
                    'a' => $c['a'],
                    'b' => $c['b'],
                    'rows' => $c['rows'],
                    'when_to_use' => $c['when'],
                    'lesson_slugs' => $c['lessons'],
                ]);
            }

            return [
                'course' => $course,
                'lessons' => count($lessonsData),
                'practices' => $practiceCount,
                'pruned' => $pruned,
                'notes' => count(array_filter(array_column($lessonsData, 'review_note'))),
                'comparisons' => count($comparisons),
            ];
        });
    }

    /**
     * Reads lesson text + practices from disk and validates everything before any write.
     *
     * @param  array<int, array<string, mixed>>  $lessons
     * @return array<int, array<string, mixed>>
     */
    protected function validateLessons(array $lessons, string $dir): array
    {
        if ($lessons === []) {
            throw new ImportException('course.json: "lessons" must not be empty.');
        }

        $slugs = array_column($lessons, 'slug');
        if (count($slugs) !== count(array_unique($slugs))) {
            throw new ImportException('course.json: duplicate lesson slugs.');
        }

        $out = [];
        foreach ($lessons as $i => $ld) {
            $where = "course.json lessons[$i]";
            $this->requireKeys($ld, ['slug', 'title'], $where);

            if (! preg_match('/^[a-z0-9][a-z0-9-]*$/', $ld['slug'])) {
                throw new ImportException("$where: slug \"{$ld['slug']}\" must be lowercase letters, digits and dashes.");
            }

            $mdFile = "$dir/lessons/{$ld['slug']}.md";
            if (! File::exists($mdFile)) {
                throw new ImportException("$where: missing lesson text $mdFile");
            }
            $ld['content'] = trim(File::get($mdFile));

            // Optional English text alongside the Persian one, same slug + ".en.md" — mirrors
            // the video subtitle convention (<slug>.en.vtt / <slug>.fa.vtt). Not every course
            // has this; the lesson page only shows a language toggle when it's present.
            $mdFileEn = "$dir/lessons/{$ld['slug']}.en.md";
            $ld['content_en'] = File::exists($mdFileEn) ? trim(File::get($mdFileEn)) : null;

            foreach ($ld['prerequisites'] ?? [] as $pre) {
                if (! in_array($pre, $slugs, true)) {
                    throw new ImportException("$where: unknown prerequisite \"$pre\".");
                }
                if ($pre === $ld['slug']) {
                    throw new ImportException("$where: a lesson cannot require itself.");
                }
            }

            foreach ($ld['videos'] ?? [] as $v => $video) {
                if (empty($video['url']) && empty($video['file'])) {
                    throw new ImportException("$where videos[$v]: url or file is required.");
                }
            }

            $practicesFile = "$dir/lessons/{$ld['slug']}.practices.json";
            $ld['practices'] = File::exists($practicesFile) ? $this->validatePractices($this->readJson($practicesFile), $practicesFile) : [];

            $noteFile = "$dir/lessons/{$ld['slug']}.review.json";
            $ld['review_note'] = File::exists($noteFile) ? $this->validateReviewNote($this->readJson($noteFile), $noteFile, $slugs) : null;

            $out[] = $ld;
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, mixed>>  $practices
     * @return array<int, array<string, mixed>>
     */
    protected function validatePractices(array $practices, string $file): array
    {
        $keys = [];
        foreach ($practices as $i => $p) {
            $where = basename($file)." [$i]";
            $this->requireKeys($p, ['key', 'title', 'form', 'prompt', 'expected_outcome', 'hints', 'rubric', 'difficulty'], $where);

            if ($p['key'] === 'learn' || in_array($p['key'], $keys, true)) {
                throw new ImportException("$where: key \"{$p['key']}\" is reserved or duplicated.");
            }
            $keys[] = $p['key'];

            if (! in_array($p['form'], self::FORMS, true)) {
                throw new ImportException("$where: form must be one of ".implode(', ', self::FORMS).'.');
            }
            if (! in_array($p['difficulty'], self::DIFFICULTIES, true)) {
                throw new ImportException("$where: difficulty must be one of ".implode(', ', self::DIFFICULTIES).'.');
            }
            if (! is_array($p['hints']) || count($p['hints']) !== 2) {
                throw new ImportException("$where: exactly two hints are required.");
            }
            if ($p['form'] === 'mcq') {
                $options = $p['options'] ?? null;
                $correct = $p['correct_option'] ?? null;
                if (! is_array($options) || count($options) !== 4) {
                    throw new ImportException("$where: mcq needs exactly 4 options.");
                }
                if (! is_int($correct) || $correct < 0 || $correct > 3) {
                    throw new ImportException("$where: mcq correct_option must be an index 0-3.");
                }
            }
        }

        return $practices;
    }

    /**
     * The shape the notebook and the review rely on (AUTHORING §10). `validate.py` checks the
     * same rules plus the advisory ones (word budget, analogy present).
     *
     * @param  array<string, mixed>  $note
     * @param  array<int, string>  $slugs
     * @return array<string, mixed>
     */
    protected function validateReviewNote(array $note, string $file, array $slugs): array
    {
        $where = basename($file);
        $this->requireKeys($note, ['gist', 'hook', 'points', 'example', 'mistake', 'checks', 'reflect'], $where);

        if (! is_array($note['points']) || count($note['points']) !== 3) {
            throw new ImportException("$where: exactly 3 points are required.");
        }
        if (! is_array($note['example']) || (empty($note['example']['video']) && empty($note['example']['analogy']))) {
            throw new ImportException("$where: example must be {video, analogy}.");
        }

        $levels = array_map(fn ($check) => is_array($check) && ! empty($check['q']) && ! empty($check['a']) ? ($check['level'] ?? null) : null, (array) $note['checks']);
        if (array_slice($levels, 0, 4) !== self::CHECK_LEVELS || count($levels) > 8 || array_diff($levels, self::CHECK_LEVELS) !== []) {
            throw new ImportException("$where: checks must start with recall, why, apply, scenario (each with q and a), at most 8.");
        }

        foreach ($note['connects_to'] ?? [] as $link) {
            if (! in_array($link['lesson'] ?? null, $slugs, true) || empty($link['why'])) {
                throw new ImportException("$where: connects_to needs a lesson of this course and a why.");
            }
        }

        if (isset($note['diagram'])) {
            $svg = trim((string) $note['diagram']);
            if (! str_starts_with($svg, '<svg') || ! str_ends_with($svg, '</svg>') || preg_match(self::SVG_FORBIDDEN, $svg)) {
                throw new ImportException("$where: diagram must be a plain <svg> without scripts, handlers or links.");
            }
        }

        return array_intersect_key($note, array_flip(['gist', 'hook', 'points', 'example', 'diagram', 'mistake', 'connects_to', 'checks', 'reflect']));
    }

    /**
     * content/<slug>/comparisons.json (optional).
     *
     * @param  array<int, string>  $slugs
     * @return array<int, array<string, mixed>>
     */
    protected function readComparisons(string $dir, array $slugs): array
    {
        $file = "$dir/comparisons.json";
        if (! File::exists($file)) {
            return [];
        }

        $keys = [];
        $comparisons = array_values($this->readJson($file));
        foreach ($comparisons as $i => $c) {
            $where = "comparisons.json [$i]";
            $this->requireKeys($c, ['key', 'title', 'a', 'b', 'rows', 'when', 'lessons'], $where);
            if (in_array($c['key'], $keys, true)) {
                throw new ImportException("$where: duplicate key \"{$c['key']}\".");
            }
            $keys[] = $c['key'];
            if (! is_array($c['rows']) || count($c['rows']) < 2 || empty($c['when']['a']) || empty($c['when']['b'])) {
                throw new ImportException("$where: needs at least 2 rows and when.a / when.b.");
            }
            if (! is_array($c['lessons']) || array_diff($c['lessons'], $slugs) !== []) {
                throw new ImportException("$where: lessons must be slugs of this course.");
            }
        }

        return $comparisons;
    }

    /**
     * A video may give a full "url", or a "file" relative to the course's video_base_url
     * (same for "subtitle_url" / "subtitle"). Moving the media elsewhere later means
     * changing one line in course.json.
     *
     * @param  array<string, mixed>  $course
     * @param  array<string, mixed>  $video
     */
    protected function mediaUrl(array $course, array $video, string $urlKey, string $fileKey): ?string
    {
        if (! empty($video[$urlKey])) {
            return $video[$urlKey];
        }

        if (empty($video[$fileKey])) {
            return null;
        }

        $base = rtrim((string) ($course['video_base_url'] ?? '/media/'), '/');

        return $base.'/'.implode('/', array_map('rawurlencode', explode('/', $video[$fileKey])));
    }

    /**
     * The interactive-subtitle glossary of a video (content/<slug>/glossary/<video file stem>.json,
     * made by `subtitles:glossary`), re-encoded compactly; null when the video has none.
     *
     * @param  array<string, mixed>  $video
     */
    protected function glossaryFor(string $dir, array $video): ?string
    {
        if (empty($video['file'])) {
            return null;
        }

        $path = "$dir/glossary/".pathinfo($video['file'], PATHINFO_FILENAME).'.json';
        if (! File::exists($path)) {
            return null;
        }

        $glossary = $this->readJson($path);
        if (! is_array($glossary['cues'] ?? null) || $glossary['cues'] === []) {
            throw new ImportException("$path: \"cues\" must be a non-empty object.");
        }

        return json_encode($glossary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Subtitle tracks: "subtitles": [{file|url, lang, label}] — or the shorthand
     * "subtitle": "<file>" for a single Persian track.
     *
     * @param  array<string, mixed>  $course
     * @param  array<string, mixed>  $video
     * @return array<int, array{url: string, lang: string, label: string}>
     */
    protected function subtitleTracks(array $course, array $video): array
    {
        // Explicit "subtitles" come first (the first track is the player's default);
        // the Persian shorthand is appended after them.
        $tracks = $video['subtitles'] ?? [];
        if (! empty($video['subtitle'])) {
            $tracks[] = ['file' => $video['subtitle'], 'lang' => 'fa'];
        }

        $labels = ['fa' => 'زیرنویس فارسی', 'en' => 'English subtitles'];

        return array_values(array_filter(array_map(function (array $t) use ($course, $labels) {
            $url = $this->mediaUrl($course, $t, 'url', 'file');
            $lang = $t['lang'] ?? 'fa';

            return $url ? ['url' => $url, 'lang' => $lang, 'label' => $t['label'] ?? ($labels[$lang] ?? $lang)] : null;
        }, $tracks)));
    }

    /**
     * Downloadable files: "attachments": [{title, file|url}] resolved like videos. Used by
     * both lessons (course.json) and individual practices (a lesson's *.practices.json).
     *
     * @param  array<string, mixed>  $course
     * @param  array<string, mixed>  $owner  a lesson or a practice — anything with an "attachments" key
     * @return array<int, array{title: string, url: string}>
     */
    protected function attachments(array $course, array $owner): array
    {
        return array_values(array_filter(array_map(function (array $a) use ($course) {
            $url = $this->mediaUrl($course, $a, 'url', 'file');

            return $url ? ['title' => $a['title'] ?? basename($url), 'url' => $url] : null;
        }, $owner['attachments'] ?? [])));
    }

    /**
     * @return array<string, mixed>
     */
    protected function readJson(string $file): array
    {
        $data = json_decode(File::get($file), true);

        if (! is_array($data)) {
            throw new ImportException("Invalid JSON in $file: ".json_last_error_msg());
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $keys
     */
    protected function requireKeys(array $data, array $keys, string $where): void
    {
        foreach ($keys as $key) {
            if (! array_key_exists($key, $data) || $data[$key] === '' || $data[$key] === null) {
                throw new ImportException("$where: \"$key\" is required.");
            }
        }
    }
}
