<?php

namespace App\Services\Review;

use App\Services\Mastery\MasteryService;

/**
 * The four review stages (DECISIONS.md §77): each has an interval (MasteryService::
 * STAGE_INTERVAL_DAYS) and asks the note's question of one level.
 */
class ReviewLadder
{
    /** Stage → question level. */
    public const LEVELS = [1 => 'recall', 2 => 'why', 3 => 'apply', 4 => 'scenario'];

    /** Learner-facing names of the levels. */
    public const LEVEL_LABELS = [
        'recall' => 'به خاطر آوردن',
        'why' => 'چرا',
        'apply' => 'به‌کار بردن',
        'scenario' => 'موقعیت واقعی',
    ];

    /** The «کار خودت» question is offered from this stage on. */
    public const REFLECT_FROM_STAGE = 3;

    public static function levelFor(int $stage): string
    {
        return self::LEVELS[max(1, min(4, $stage))];
    }

    public static function stageFor(string $level): int
    {
        return (int) array_search($level, self::LEVELS, true) ?: 1;
    }

    public static function intervalDays(int $stage): int
    {
        return MasteryService::STAGE_INTERVAL_DAYS[max(1, min(4, $stage))];
    }

    /**
     * «پله‌ی ۳ · به‌کار بردن»
     */
    public static function label(int $stage): string
    {
        return 'پله‌ی '.fa_num($stage).' · '.self::LEVEL_LABELS[self::levelFor($stage)];
    }
}
