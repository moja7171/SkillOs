<?php

namespace App\Http\Controllers;

use App\Models\Attempt;
use App\Models\Comparison;
use App\Models\Lesson;
use App\Services\Evaluation\AttemptSession;
use App\Services\Review\Notebook;
use App\Services\Review\ReviewQueue;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The daily review (DECISIONS.md §77): question first, then the answer and three buttons.
 */
class ReviewController extends Controller
{
    public function __construct(protected ReviewQueue $queue, protected AttemptSession $sessions) {}

    /**
     * «شروع مرور» (also the nightly notification's button): the open card or the next one.
     */
    public function start(Request $request): RedirectResponse
    {
        $attempt = $this->queue->start($request->user());

        if ($attempt === null) {
            return redirect()->route('home')->with('status', 'الان مروری برای نشون دادن نیست.');
        }

        return redirect()->route('reviews.show', $attempt);
    }

    /**
     * GET twin of start() for links that can't POST (the notification's «شروع مرور»).
     */
    public function go(Request $request): RedirectResponse
    {
        return $this->start($request);
    }

    public function show(Request $request, Attempt $attempt, Notebook $notebook): View|RedirectResponse
    {
        $this->authorizeReview($attempt);
        $user = $request->user();
        $attempt->load('activity.lesson.course');
        $lesson = $attempt->activity->lesson;
        $evidence = $attempt->evidence;
        $kind = $evidence['kind'] ?? 'mcq';
        $open = $this->sessions->isOpen($attempt);

        $doneToday = $this->queue->doneToday($user);
        $left = $this->queue->due($user)->count();
        // The open card's lesson is still due, so it is part of `$left`.
        $total = $doneToday + $left;
        $position = $open ? $doneToday + 1 : $doneToday;
        $reviewsLeft = $open ? $left - 1 : $left;

        $links = Lesson::where('course_id', $lesson->course_id)
            ->whereIn('slug', collect($lesson->review_note['connects_to'] ?? [])->pluck('lesson'))
            ->get()
            ->keyBy('slug');

        return view('reviews.show', [
            'attempt' => $attempt,
            'activity' => $attempt->activity,
            'lesson' => $lesson,
            'course' => $lesson->course,
            'kind' => $kind,
            'open' => $open,
            'stage' => (int) ($evidence['stage'] ?? 1),
            'check' => $kind === 'check' ? ($lesson->review_note['checks'][$evidence['check'] ?? 0] ?? null) : null,
            'comparison' => $kind === 'comparison' ? Comparison::find($evidence['comparison_id'] ?? null) : null,
            'position' => max(1, $position),
            'total' => max(1, $total),
            'reviewsLeft' => max(0, $reviewsLeft),
            'canUndo' => ! $open && $this->sessions->isSelfRated($attempt) && $attempt->completed_at?->gt(now()->subSeconds(AttemptSession::UNDO_SECONDS)),
            'links' => $links,
            'doneIds' => $notebook->doneLessonIds($user),
        ]);
    }

    public function rate(Request $request, Attempt $attempt): RedirectResponse
    {
        $this->authorizeReview($attempt);
        abort_unless($this->sessions->isSelfRated($attempt) && $this->sessions->isOpen($attempt), 422);

        $validated = $request->validate(['rating' => ['required', Rule::in(array_keys(AttemptSession::RATINGS))]]);
        $this->sessions->rate($attempt, $validated['rating']);

        return redirect()->route('reviews.show', $attempt);
    }

    public function undo(Attempt $attempt): RedirectResponse
    {
        $this->authorizeReview($attempt);

        if (! $this->sessions->undoRating($attempt)) {
            return redirect()->route('reviews.show', $attempt)->with('status', 'دیگه نمی‌شه این امتیاز رو برگردوند.');
        }

        return redirect()->route('reviews.show', $attempt);
    }

    protected function authorizeReview(Attempt $attempt): void
    {
        abort_unless($attempt->user_id === auth()->id(), 403);
        abort_unless(($attempt->evidence['source'] ?? null) === 'review', 404);
    }
}
