<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;

#[Fillable(['course_id', 'slug', 'order', 'title', 'section', 'summary', 'content', 'content_en', 'key_points', 'common_mistakes', 'attachments', 'estimated_minutes', 'review_note'])]
class Lesson extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return [
            'key_points' => 'array',
            'common_mistakes' => 'array',
            'attachments' => 'array',
            'review_note' => 'array',
        ];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function videos(): HasMany
    {
        return $this->hasMany(LessonVideo::class)->orderBy('order');
    }

    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class);
    }

    public function learnActivity(): HasOne
    {
        return $this->hasOne(Activity::class)->where('type', 'learn');
    }

    public function practices(): HasMany
    {
        // AI-made review questions (generated) are not part of the lesson's practice item (§65).
        return $this->hasMany(Activity::class)->where('type', 'practice')->where('generated', false)->orderBy('id');
    }

    public function masteryRecords(): HasMany
    {
        return $this->hasMany(MasteryRecord::class);
    }

    public function prerequisites(): BelongsToMany
    {
        return $this->belongsToMany(Lesson::class, 'lesson_prerequisites', 'lesson_id', 'prerequisite_lesson_id')->orderBy('order');
    }

    public function dependents(): BelongsToMany
    {
        return $this->belongsToMany(Lesson::class, 'lesson_prerequisites', 'prerequisite_lesson_id', 'lesson_id');
    }

    /**
     * Lesson pages live under their course: /courses/{course}/lessons/{lesson}.
     */
    public function url(): string
    {
        return route('lessons.show', [$this->course, $this]);
    }

    /**
     * The learner-facing level for one user. Loads mastery lazily if not eager-loaded.
     */
    public function levelFor(User $user): string
    {
        $record = $this->relationLoaded('masteryRecords')
            ? $this->masteryRecords->firstWhere('user_id', $user->id)
            : $this->masteryRecords()->where('user_id', $user->id)->first();

        return $record?->level ?? 'not_started';
    }

    /**
     * How many of this lesson's practices the learner has answered correctly (or
     * correct-with-hint) at least once. The practice item is independent of the lesson
     * item (DECISIONS.md §65): finishing the lesson never waits on it, and vice versa.
     *
     * @return array{passed: int, total: int}
     */
    public function practiceProgressFor(User $user): array
    {
        $practices = $this->relationLoaded('practices') ? $this->practices : $this->practices()->get();
        if ($practices->isEmpty()) {
            return ['passed' => 0, 'total' => 0];
        }

        $passedActivityIds = Attempt::where('user_id', $user->id)
            ->whereIn('activity_id', $practices->pluck('id'))
            ->whereIn('result_status', ['correct', 'correct_with_hint'])
            ->pluck('activity_id')
            ->unique();

        return ['passed' => $practices->pluck('id')->intersect($passedActivityIds)->count(), 'total' => $practices->count()];
    }

    /**
     * Practice item done: every practice answered correctly at least once. A lesson with
     * no practices has no practice item, so this is false for it.
     */
    public function allPracticesPassedBy(User $user): bool
    {
        $progress = $this->practiceProgressFor($user);

        return $progress['total'] > 0 && $progress['passed'] === $progress['total'];
    }

    /**
     * lesson_video ids this user has watched to the end (VideoView, written by
     * player.js's `ended` handler). Empty when the lesson has no videos.
     */
    public function watchedVideoIdsBy(User $user): Collection
    {
        $videos = $this->relationLoaded('videos') ? $this->videos : $this->videos()->get();
        if ($videos->isEmpty()) {
            return collect();
        }

        return VideoView::where('user_id', $user->id)
            ->whereIn('lesson_video_id', $videos->pluck('id'))
            ->pluck('lesson_video_id');
    }

    /**
     * Gate for the "انجام دادم" button, video half: every video watched to the end.
     * A lesson with no videos has nothing to gate on.
     */
    public function allVideosWatchedBy(User $user): bool
    {
        $videos = $this->relationLoaded('videos') ? $this->videos : $this->videos()->get();
        if ($videos->isEmpty()) {
            return true;
        }

        return $videos->pluck('id')->diff($this->watchedVideoIdsBy($user))->isEmpty();
    }

    /**
     * Lesson item done (watched every video, or the explicit "انجام دادم" for a lesson
     * without videos) — sticky, independent of practices and of any later dip in numeric
     * mastery from a failed review.
     */
    public function isMarkedDoneBy(User $user): bool
    {
        $learnActivityId = $this->relationLoaded('learnActivity') ? $this->learnActivity?->id : $this->learnActivity()->value('id');
        if (! $learnActivityId) {
            return false;
        }

        return Attempt::where('user_id', $user->id)
            ->where('activity_id', $learnActivityId)
            ->where('evidence->source', 'lesson_done')
            ->exists();
    }
}
