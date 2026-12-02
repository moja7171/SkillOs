<?php

namespace App\Services\Mastery;

use App\Models\Attempt;
use App\Models\MasteryRecord;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of mastery_records.numeric_mastery (DESIGN.md §1, §5).
 * Numbers come from DECISIONS.md §3 and are expected to be tuned after real use.
 */
class MasteryService
{
    public const MAX = 1000;

    /** Delta per evidence type: [practice, review]. */
    public const DELTAS = [
        'correct' => [150, 120],
        'correct_with_hint' => [70, 50],
        'partial' => [30, 30],
        'incorrect' => [-100, -150],
        'completed' => [0, 0],
        'abandoned' => [0, 0],
    ];

    /** Lower bound of each level on the 0–1000 scale, highest first. */
    public const THRESHOLDS = [
        'mastered' => 800,
        'proficient' => 500,
        'familiar' => 250,
        'learning' => 0,
    ];

    /** Days until the next spaced review, by level. */
    public const REVIEW_INTERVAL_DAYS = [
        'learning' => 1,
        'familiar' => 3,
        'proficient' => 7,
        'mastered' => 21,
    ];

    /**
     * The review ladder (DECISIONS.md §77): stage → days until the next review. The stage
     * also picks the question level (recall, why, apply, scenario).
     */
    public const STAGE_INTERVAL_DAYS = [1 => 1, 2 => 3, 3 => 7, 4 => 21];

    /** Where a record without a stage enters the ladder: the stage whose interval its level used. */
    public const LEVEL_STAGE = [
        'not_started' => 1,
        'learning' => 1,
        'familiar' => 2,
        'proficient' => 3,
        'mastered' => 4,
    ];

    /**
     * Apply one finalized attempt to the learner's record for the attempt's lesson.
     *
     * Numbers and level move as in §3 for every attempt. The review date follows the review
     * stage (§77): a review moves the stage (forgot → 1, hard → same, easy → +1; an MCQ
     * answered in a review counts as easy when right, forgot when wrong) and sets the next
     * date from it. Any other attempt only places a record that has no stage yet on the
     * ladder (from its level, same dates as before); once a lesson is on it, only reviews
     * move its date.
     *
     * @return array{old_level: string, new_level: string, delta: int, old_stage: ?int, new_stage: int, before: array<string, mixed>}
     */
    public function applyAttempt(Attempt $attempt): array
    {
        if ($attempt->result_status === 'started') {
            throw new \LogicException('Only finalized attempts carry evidence.');
        }

        return DB::transaction(function () use ($attempt) {
            $record = MasteryRecord::firstOrCreate(
                ['user_id' => $attempt->user_id, 'lesson_id' => $attempt->activity->lesson_id],
                ['numeric_mastery' => 0, 'level' => 'not_started'],
            );

            $before = $this->snapshot($record);
            $oldLevel = $record->level;
            $oldStage = $record->review_stage;
            $delta = $this->deltaFor($attempt);
            $numeric = max(0, min(self::MAX, $record->numeric_mastery + $delta));
            $level = self::levelFor($numeric);

            $isReview = ($attempt->evidence['source'] ?? null) === 'review';
            if ($isReview) {
                $stage = self::nextStage($oldStage ?? self::LEVEL_STAGE[$oldLevel], $attempt->result_status);
            } else {
                $stage = $oldStage ?? self::LEVEL_STAGE[$level];
            }
            $due = ($isReview || $oldStage === null || $record->next_review_due_at === null)
                ? now()->addDays(self::STAGE_INTERVAL_DAYS[$stage])->startOfDay()
                : $record->next_review_due_at;

            $record->fill([
                'numeric_mastery' => $numeric,
                'level' => $level,
                'review_stage' => $stage,
                'last_evaluated_at' => now(),
                'next_review_due_at' => $due,
            ])->save();

            return ['old_level' => $oldLevel, 'new_level' => $level, 'delta' => $delta, 'old_stage' => $oldStage, 'new_stage' => $stage, 'before' => $before];
        });
    }

    /**
     * Takes one attempt's effect back out (a reported review question, DECISIONS.md §70)
     * and makes the lesson due again so its next review gets a different question.
     */
    public function revertAttempt(Attempt $attempt): void
    {
        $record = MasteryRecord::where('user_id', $attempt->user_id)
            ->where('lesson_id', $attempt->activity->lesson_id)
            ->first();
        if ($record === null) {
            return;
        }

        $numeric = max(0, min(self::MAX, $record->numeric_mastery - $this->deltaFor($attempt)));
        $record->fill([
            'numeric_mastery' => $numeric,
            'level' => self::levelFor($numeric),
            'next_review_due_at' => today(),
        ])->save();
    }

    /**
     * Puts a record back exactly as a snapshot from applyAttempt() left it — the review's
     * «برگرد» after a mis-tapped rating (§77). A record that did not exist is deleted.
     *
     * @param  array<string, mixed>|null  $before
     */
    public function restore(int $userId, int $lessonId, ?array $before): void
    {
        $record = MasteryRecord::where('user_id', $userId)->where('lesson_id', $lessonId)->first();
        if ($record === null) {
            return;
        }
        if ($before === null) {
            $record->delete();

            return;
        }

        $record->fill($before)->save();
    }

    /**
     * forgot (incorrect) → stage 1; hard (correct_with_hint) → same stage; easy (correct) → next, capped at 4.
     */
    public static function nextStage(int $stage, string $resultStatus): int
    {
        return match ($resultStatus) {
            'correct' => min(4, $stage + 1),
            'correct_with_hint', 'partial' => max(1, min(4, $stage)),
            default => 1,
        };
    }

    public static function levelFor(int $numeric): string
    {
        foreach (self::THRESHOLDS as $level => $min) {
            if ($numeric >= $min) {
                return $level;
            }
        }

        return 'learning';
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function snapshot(MasteryRecord $record): ?array
    {
        if ($record->wasRecentlyCreated) {
            return null;
        }

        return [
            'numeric_mastery' => $record->numeric_mastery,
            'level' => $record->level,
            'review_stage' => $record->review_stage,
            'last_evaluated_at' => $record->last_evaluated_at?->toDateTimeString(),
            'next_review_due_at' => $record->next_review_due_at?->toDateTimeString(),
        ];
    }

    protected function deltaFor(Attempt $attempt): int
    {
        $evidence = $attempt->evidence ?? [];
        $isReview = ($evidence['source'] ?? 'free') === 'review';

        // A learner who gave up after a partial verdict still showed partial understanding.
        $kind = $attempt->result_status === 'incorrect' && ($evidence['verdict'] ?? null) === 'partial'
            ? 'partial'
            : $attempt->result_status;

        return self::DELTAS[$kind][$isReview ? 1 : 0] ?? 0;
    }
}
