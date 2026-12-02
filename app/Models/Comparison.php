<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * An «X یا Y» card for two concepts learners confuse (content/<slug>/comparisons.json,
 * DECISIONS.md §77). Shown in the notebook and, once every related lesson is done, now
 * and then in place of a review question.
 *
 * @property array<int, array{label: string, a: string, b: string}> $rows
 * @property array{a: string, b: string} $when_to_use
 * @property array<int, string> $lesson_slugs
 */
#[Fillable(['course_id', 'key', 'order', 'title', 'a', 'b', 'rows', 'when_to_use', 'lesson_slugs'])]
class Comparison extends Model
{
    protected function casts(): array
    {
        return [
            'rows' => 'array',
            'when_to_use' => 'array',
            'lesson_slugs' => 'array',
        ];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /**
     * The related lessons, in course order.
     *
     * @return Collection<int, Lesson>
     */
    public function lessons(): Collection
    {
        return Lesson::where('course_id', $this->course_id)->whereIn('slug', $this->lesson_slugs)->orderBy('order')->get();
    }
}
