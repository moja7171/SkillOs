<?php

namespace App\Services\Evaluation;

use App\Models\Activity;
use App\Models\Attempt;
use App\Models\User;
use App\Services\Mastery\MasteryService;
use Illuminate\Support\Facades\DB;

/**
 * State machine for one attempt (DESIGN.md §2.2). Everything the session page needs is
 * kept in attempts.evidence:
 *   response        last submitted answer
 *   verdict         last verdict (correct|partial|incorrect)
 *   feedback        last feedback text
 *   hints_shown     number of hints revealed so far (== hint_level)
 *   partial_retry   true once a partial verdict granted a retry
 *   revealed        true when the expected outcome was shown (only via giveUp())
 *   source          free|review|lesson_done — where the attempt was launched from
 *   history         [{response, verdict, feedback}]
 *   level_change    {from, to} when the lesson's level moved on finalize
 *   kind            review only: mcq|check|comparison|points (DECISIONS.md §77)
 *   stage           review only: the lesson's review stage when the card was opened
 *   check           review only: index of the note's check asked
 *   comparison_id   review only: the comparison card shown
 *   rating          review only: forgot|hard|easy (the learner's own rating)
 *   stage_change    review only: {from, to}
 *   before          review only: the mastery record before this attempt, for «برگرد»
 */
class AttemptSession
{
    public const MAX_HINTS = 2;

    /** A self-rated review card stores its button as the result (DECISIONS.md §77.3). */
    public const RATINGS = ['forgot' => 'incorrect', 'hard' => 'correct_with_hint', 'easy' => 'correct'];

    /** How long after a rating «برگرد» is still accepted (the page offers it for a few seconds). */
    public const UNDO_SECONDS = 120;

    public function __construct(protected Evaluator $evaluator, protected MasteryService $mastery) {}

    /**
     * @param  array<string, mixed>  $extra  more evidence (a review card's kind, stage, …)
     */
    public function start(User $user, Activity $activity, string $source = 'free', array $extra = []): Attempt
    {
        return $user->attempts()->create([
            'activity_id' => $activity->id,
            'started_at' => now(),
            'result_status' => 'started',
            'hint_level' => 0,
            'evidence' => ['source' => $source, 'hints_shown' => 0, 'history' => []] + $extra,
        ]);
    }

    /**
     * The learner's own rating of a review card (note question, comparison, key points):
     * «یادم نبود» / «با زحمت» / «راحت» (DECISIONS.md §77).
     */
    public function rate(Attempt $attempt, string $rating): void
    {
        if (! $this->isSelfRated($attempt) || ! $this->isOpen($attempt) || ! isset(self::RATINGS[$rating])) {
            throw new \LogicException('Only an open, self-rated review card can be rated.');
        }

        $evidence = $attempt->evidence;
        $evidence['rating'] = $rating;
        $evidence['revealed'] = true;
        $attempt->evidence = $evidence;
        $this->finalize($attempt, self::RATINGS[$rating]);
    }

    /**
     * «برگرد» right after a rating: the lesson's record goes back exactly as it was and the
     * card is open again on its answer, ready to be rated anew.
     */
    public function undoRating(Attempt $attempt): bool
    {
        $evidence = $attempt->evidence ?? [];
        if (! $this->isSelfRated($attempt) || empty($evidence['rating']) || $attempt->completed_at === null
            || $attempt->completed_at->lt(now()->subSeconds(self::UNDO_SECONDS))) {
            return false;
        }

        DB::transaction(function () use ($attempt, $evidence) {
            $this->mastery->restore($attempt->user_id, $attempt->activity->lesson_id, $evidence['before'] ?? null);

            unset($evidence['rating'], $evidence['before'], $evidence['stage_change'], $evidence['level_change']);
            $attempt->evidence = $evidence;
            $attempt->result_status = 'started';
            $attempt->completed_at = null;
            $attempt->save();
        });

        return true;
    }

    public function isSelfRated(Attempt $attempt): bool
    {
        $evidence = $attempt->evidence ?? [];

        return ($evidence['source'] ?? null) === 'review' && in_array($evidence['kind'] ?? null, ['check', 'comparison', 'points'], true);
    }

    /**
     * The lesson item is done (DECISIONS.md §65): every video watched, or the learner's own
     * «قبلاً دیدمش» / «انجام دادم» on the lesson page. Recorded as its own attempt
     * (evidence.source = 'lesson_done') so it stays a permanent record even if a later
     * review knocks the numeric mastery back down.
     */
    public function markLessonDone(User $user, Activity $learnActivity): Attempt
    {
        $attempt = $this->start($user, $learnActivity, 'lesson_done');
        $this->finalize($attempt, 'completed');

        return $attempt;
    }

    /**
     * Evaluate a practice response and move the attempt to its next state.
     */
    public function submit(Attempt $attempt, string $response): Verdict
    {
        $verdict = $this->evaluator->evaluate($attempt->activity, $response, $attempt->hint_level);

        $evidence = $attempt->evidence;
        $evidence['response'] = $response;
        $evidence['verdict'] = $verdict->verdict;
        $evidence['feedback'] = $verdict->feedback;
        $evidence['history'][] = ['response' => $response, 'verdict' => $verdict->verdict, 'feedback' => $verdict->feedback];

        if ($verdict->isCorrect()) {
            $assisted = $attempt->hint_level > 0 || ! empty($evidence['partial_retry']);
            $attempt->evidence = $evidence;
            $this->finalize($attempt, $assisted ? 'correct_with_hint' : 'correct');

            return $verdict;
        }

        // A review question is answered once: a wrong answer shows the answer and the
        // explanation instead of hints and retries (DECISIONS.md §70).
        if (($evidence['source'] ?? null) === 'review') {
            $evidence['revealed'] = true;
            $attempt->evidence = $evidence;
            $this->finalize($attempt, 'incorrect');

            return $verdict;
        }

        if ($verdict->isPartial() && empty($evidence['partial_retry'])) {
            // One free retry after a partial answer; a later success counts as assisted.
            $evidence['partial_retry'] = true;
            $attempt->update(['evidence' => $evidence]);

            return $verdict;
        }

        if ($attempt->hint_level < self::MAX_HINTS) {
            $attempt->hint_level++;
            $evidence['hints_shown'] = $attempt->hint_level;
        }

        // Both hints exhausted: the learner keeps retrying (or explicitly gives up via
        // giveUp()) — the answer is never auto-revealed without that click.
        $attempt->evidence = $evidence;
        $attempt->save();

        return $verdict;
    }

    public function giveUp(Attempt $attempt): void
    {
        $evidence = $attempt->evidence;
        $evidence['revealed'] = true;
        $attempt->evidence = $evidence;
        $this->finalize($attempt, 'incorrect');
    }

    public function isOpen(Attempt $attempt): bool
    {
        return $attempt->result_status === 'started';
    }

    protected function finalize(Attempt $attempt, string $resultStatus): void
    {
        DB::transaction(function () use ($attempt, $resultStatus) {
            $attempt->result_status = $resultStatus;
            $attempt->completed_at = now();
            $attempt->save();

            $change = $this->mastery->applyAttempt($attempt);
            $evidence = $attempt->evidence;
            if ($change['old_level'] !== $change['new_level']) {
                $evidence['level_change'] = ['from' => $change['old_level'], 'to' => $change['new_level']];
            }
            if (($evidence['source'] ?? null) === 'review') {
                $evidence['stage_change'] = ['from' => $change['old_stage'], 'to' => $change['new_stage']];
                $evidence['before'] = $change['before'];
            }
            if ($evidence !== $attempt->evidence) {
                $attempt->evidence = $evidence;
                $attempt->save();
            }

            $attempt->activity->lesson->course->enrollments()
                ->where('user_id', $attempt->user_id)
                ->update(['last_activity_at' => now()]);

            $attempt->user->recordActivityToday();
        });
    }
}
