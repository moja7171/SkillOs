<?php

namespace App\Services\Review;

use App\Models\Activity;
use App\Models\Attempt;
use App\Models\Comparison;
use App\Models\Lesson;
use App\Models\MasteryRecord;
use App\Models\User;
use App\Services\Evaluation\AttemptSession;
use App\Services\Mastery\MasteryService;
use Illuminate\Support\Collection;

/**
 * Today's reviews (DECISIONS.md §77): lessons whose review is due, at most DAILY_LIMIT a day,
 * mixed across sections. Each review is one card, chosen without any AI call:
 *   1. an authored 4-option practice of the lesson the learner never answered (auto-graded);
 *   2. now and then a comparison card, once every lesson of the pair is done;
 *   3. the note's question for the lesson's stage (recall, why, apply, scenario);
 *   4. for a lesson without a note, its key points.
 * Cards 2–4 are rated by the learner: «یادم نبود» / «با زحمت» / «راحت».
 */
class ReviewQueue
{
    public const DAILY_LIMIT = 10;

    /** Rough time per card, for «حدود N دقیقه». */
    public const MINUTES_PER_REVIEW = 1.5;

    /** A comparison card is shown at most once a day, and the same one at most every this many days. */
    public const COMPARISON_GAP_DAYS = 14;

    /** Comparisons start once the learner has passed the recall stage of the lesson. */
    public const COMPARISON_FROM_STAGE = 2;

    public function __construct(protected AttemptSession $sessions) {}

    /**
     * Due lessons still within today's allowance: the oldest first, then interleaved so that
     * consecutive lessons come from different sections.
     *
     * @return Collection<int, MasteryRecord>
     */
    public function due(User $user): Collection
    {
        $remaining = max(0, self::DAILY_LIMIT - $this->doneToday($user));
        if ($remaining === 0) {
            return collect();
        }

        $oldest = MasteryRecord::with('lesson.course')
            ->where('user_id', $user->id)
            ->whereHas('lesson', fn ($q) => $q->whereIn('course_id', $this->activeCourseIds($user)))
            ->where('next_review_due_at', '<=', now())
            ->orderBy('next_review_due_at')
            ->orderBy('id')
            ->limit($remaining)
            ->get();

        return $this->interleave($oldest);
    }

    public function doneToday(User $user): int
    {
        return $user->attempts()
            ->where('evidence->source', 'review')
            ->whereNotIn('result_status', ['started', 'abandoned'])
            ->whereDate('completed_at', today())
            ->count();
    }

    public function dueTomorrow(User $user): int
    {
        return MasteryRecord::where('user_id', $user->id)
            ->whereHas('lesson', fn ($q) => $q->whereIn('course_id', $this->activeCourseIds($user)))
            ->whereDate('next_review_due_at', today()->addDay())
            ->count();
    }

    public static function estimatedMinutes(int $count): int
    {
        return $count > 0 ? max(1, (int) ceil($count * self::MINUTES_PER_REVIEW)) : 0;
    }

    /**
     * The open review, if any; else a new card for the next due lesson (not from the section
     * just reviewed when another section is due). Null only when nothing is due.
     */
    public function start(User $user): ?Attempt
    {
        $open = $user->attempts()
            ->where('result_status', 'started')
            ->where('evidence->source', 'review')
            ->latest('id')
            ->first();
        if ($open) {
            return $open;
        }

        $due = $this->due($user);
        if ($due->isEmpty()) {
            return null;
        }

        $lastGroup = $this->lastReviewedGroup($user);
        $record = $due->first(fn (MasteryRecord $r) => $this->group($r->lesson) !== $lastGroup) ?? $due->first();

        return $this->openCard($user, $record);
    }

    /**
     * Opens the card for one due lesson (see the class comment for the order).
     */
    public function openCard(User $user, MasteryRecord $record): Attempt
    {
        $lesson = $record->lesson;
        $stage = $record->review_stage ?? MasteryService::LEVEL_STAGE[$record->level];

        if ($mcq = $this->unansweredMcq($user, $lesson)) {
            return $this->sessions->start($user, $mcq, 'review', ['kind' => 'mcq', 'stage' => $stage]);
        }

        $learn = $lesson->learnActivity()->firstOrFail();

        if ($comparison = $this->comparisonFor($user, $lesson, $stage)) {
            return $this->sessions->start($user, $learn, 'review', ['kind' => 'comparison', 'stage' => $stage, 'comparison_id' => $comparison->id]);
        }

        if (! empty($lesson->review_note['checks'])) {
            return $this->sessions->start($user, $learn, 'review', ['kind' => 'check', 'stage' => $stage, 'check' => $this->checkFor($user, $lesson, $stage)]);
        }

        return $this->sessions->start($user, $learn, 'review', ['kind' => 'points', 'stage' => $stage]);
    }

    /**
     * An authored 4-option practice of this lesson the learner has never finished. AI-made
     * questions from before §77 are not used any more.
     */
    public function unansweredMcq(User $user, Lesson $lesson): ?Activity
    {
        $questions = $lesson->practices()->where('payload->form', 'mcq')->get();
        if ($questions->isEmpty()) {
            return null;
        }

        $answered = Attempt::where('user_id', $user->id)
            ->whereIn('activity_id', $questions->pluck('id'))
            ->whereNotIn('result_status', ['started', 'abandoned'])
            ->pluck('activity_id');

        return $questions->first(fn (Activity $a) => ! $answered->contains($a->id));
    }

    /**
     * Index of the note's check to ask at this stage: the stage's level; after the same
     * level was asked last time (e.g. «با زحمت»), the next question of that level if the
     * note has more than one.
     */
    public function checkFor(User $user, Lesson $lesson, int $stage): int
    {
        $checks = $lesson->review_note['checks'];
        $level = ReviewLadder::levelFor($stage);
        $candidates = collect($checks)->filter(fn (array $c) => $c['level'] === $level)->keys()->values();
        if ($candidates->isEmpty()) {
            return 0;
        }

        $last = $this->reviewAttempts($user, $lesson)->first(fn (Attempt $a) => ($a->evidence['kind'] ?? null) === 'check');
        $lastIndex = $last?->evidence['check'] ?? null;
        $position = $candidates->search($lastIndex, true);

        return $position === false ? $candidates->first() : $candidates[($position + 1) % $candidates->count()];
    }

    /**
     * A comparison card including this lesson, when every lesson of the pair is done, the
     * lesson is past the recall stage, no comparison was shown today and this one not in
     * the last COMPARISON_GAP_DAYS days.
     */
    public function comparisonFor(User $user, Lesson $lesson, int $stage): ?Comparison
    {
        if ($stage < self::COMPARISON_FROM_STAGE) {
            return null;
        }

        $comparisons = Comparison::where('course_id', $lesson->course_id)->orderBy('order')->get()
            ->filter(fn (Comparison $c) => in_array($lesson->slug, $c->lesson_slugs, true));
        if ($comparisons->isEmpty()) {
            return null;
        }

        $shown = $user->attempts()
            ->where('evidence->source', 'review')
            ->where('evidence->kind', 'comparison')
            ->where('created_at', '>=', now()->subDays(self::COMPARISON_GAP_DAYS))
            ->get();
        if ($shown->contains(fn (Attempt $a) => $a->created_at->isToday())) {
            return null;
        }

        $done = app(Notebook::class)->doneLessonIds($user);
        $doneSlugs = Lesson::whereIn('id', $done)->where('course_id', $lesson->course_id)->pluck('slug');

        return $comparisons->first(fn (Comparison $c) => collect($c->lesson_slugs)->diff($doneSlugs)->isEmpty()
            && ! $shown->contains(fn (Attempt $a) => ($a->evidence['comparison_id'] ?? null) === $c->id));
    }

    /**
     * This learner's finished review cards for a lesson, newest first.
     *
     * @return Collection<int, Attempt>
     */
    protected function reviewAttempts(User $user, Lesson $lesson): Collection
    {
        return Attempt::where('user_id', $user->id)
            ->whereIn('activity_id', $lesson->activities()->pluck('id'))
            ->where('evidence->source', 'review')
            ->whereNotIn('result_status', ['started', 'abandoned'])
            ->latest('id')
            ->get();
    }

    /**
     * Round-robin over sections, each section keeping its oldest-first order.
     *
     * @param  Collection<int, MasteryRecord>  $records
     * @return Collection<int, MasteryRecord>
     */
    protected function interleave(Collection $records): Collection
    {
        $groups = $records->groupBy(fn (MasteryRecord $r) => $this->group($r->lesson))->map->values()->values();
        $out = collect();
        for ($round = 0; $out->count() < $records->count(); $round++) {
            foreach ($groups as $group) {
                if (isset($group[$round])) {
                    $out->push($group[$round]);
                }
            }
        }

        return $out;
    }

    protected function group(Lesson $lesson): string
    {
        return $lesson->course_id.'|'.($lesson->section ?? '');
    }

    protected function lastReviewedGroup(User $user): ?string
    {
        $last = $user->attempts()
            ->with('activity.lesson')
            ->where('evidence->source', 'review')
            ->whereNotIn('result_status', ['started', 'abandoned'])
            ->whereDate('completed_at', today())
            ->latest('completed_at')
            ->latest('id')
            ->first();

        return $last ? $this->group($last->activity->lesson) : null;
    }

    /**
     * @return Collection<int, int>
     */
    protected function activeCourseIds(User $user): Collection
    {
        return $user->enrollments()->whereIn('status', ['active', 'maintenance'])->pluck('course_id');
    }
}
