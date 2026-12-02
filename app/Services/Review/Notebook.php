<?php

namespace App\Services\Review;

use App\Models\Activity;
use App\Models\Comparison;
use App\Models\Lesson;
use App\Models\MasteryRecord;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The learner's notebook (DECISIONS.md §77): every lesson whose lesson item is done, with
 * its authored note (or its key points when it has none), and the comparison cards whose
 * lessons are all done.
 */
class Notebook
{
    /**
     * Ids of every lesson whose lesson item this learner has done, across courses.
     *
     * @return Collection<int, int>
     */
    public function doneLessonIds(User $user): Collection
    {
        return Activity::where('type', 'learn')
            ->whereHas('attempts', fn ($q) => $q->where('user_id', $user->id)->where('evidence->source', 'lesson_done'))
            ->pluck('lesson_id')
            ->unique()
            ->values();
    }

    /**
     * Done lessons with their course, in course then lesson order.
     *
     * @return Collection<int, Lesson>
     */
    public function lessons(User $user): Collection
    {
        return Lesson::with('course')
            ->whereIn('id', $this->doneLessonIds($user))
            ->orderBy('course_id')
            ->orderBy('order')
            ->get();
    }

    /**
     * @param  Collection<int, int>  $lessonIds
     * @return Collection<int, MasteryRecord> keyed by lesson id
     */
    public function records(User $user, Collection $lessonIds): Collection
    {
        return MasteryRecord::where('user_id', $user->id)->whereIn('lesson_id', $lessonIds)->get()->keyBy('lesson_id');
    }

    /**
     * Comparison cards of these courses whose related lessons are all among the done ones.
     *
     * @param  Collection<int, Lesson>  $doneLessons
     * @return Collection<int, Comparison>
     */
    public function comparisons(Collection $doneLessons): Collection
    {
        $doneSlugs = $doneLessons->groupBy('course_id')->map(fn (Collection $lessons) => $lessons->pluck('slug'));

        return Comparison::with('course')
            ->whereIn('course_id', $doneSlugs->keys())
            ->orderBy('course_id')
            ->orderBy('order')
            ->get()
            ->filter(fn (Comparison $c) => collect($c->lesson_slugs)->diff($doneSlugs[$c->course_id])->isEmpty())
            ->values();
    }

    public function isDone(User $user, Lesson $lesson): bool
    {
        return $lesson->isMarkedDoneBy($user);
    }

    /**
     * Plain text a search matches against: title, section, and every written part of the note.
     */
    public static function searchText(Lesson $lesson): string
    {
        $note = $lesson->review_note ?? [];
        $parts = [$lesson->title, $lesson->section, $note['gist'] ?? '', $note['hook'] ?? '', $note['mistake'] ?? '',
            implode(' ', $note['points'] ?? []), implode(' ', $note['example'] ?? []), implode(' ', $lesson->key_points ?? [])];

        return Str::lower(str_replace(['==', '**', '`'], '', implode(' ', array_filter($parts))));
    }

    public static function comparisonText(Comparison $comparison): string
    {
        $rows = collect($comparison->rows)->flatMap(fn (array $row) => [$row['label'], $row['a'], $row['b']]);

        return Str::lower(implode(' ', [$comparison->title, $comparison->a, $comparison->b, ...$rows, ...array_values($comparison->when_to_use)]));
    }
}
