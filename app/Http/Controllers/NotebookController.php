<?php

namespace App\Http\Controllers;

use App\Models\Comparison;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\MasteryRecord;
use App\Services\Review\Notebook;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * «دفترچه» (DECISIONS.md §77): the notes of every finished lesson, by course and section,
 * with their next review date, the comparison cards, and a search.
 */
class NotebookController extends Controller
{
    public function index(Request $request, Notebook $notebook): View
    {
        $user = $request->user();
        $query = Str::lower(trim((string) $request->query('q', '')));

        $lessons = $notebook->lessons($user);
        $records = $notebook->records($user, $lessons->pluck('id'));
        $comparisons = $notebook->comparisons($lessons);

        if ($query !== '') {
            $lessons = $lessons->filter(fn (Lesson $lesson) => str_contains(Notebook::searchText($lesson), $query))->values();
            $comparisons = $comparisons->filter(fn (Comparison $c) => str_contains(Notebook::comparisonText($c), $query))->values();
        }

        // «۵ از ۷»: done lessons out of every lesson of the section.
        $sectionTotals = Lesson::whereIn('course_id', $lessons->pluck('course_id')->unique())
            ->selectRaw('course_id, section, count(*) as total')
            ->groupBy('course_id', 'section')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->course_id.'|'.$row->section => (int) $row->total]);

        $courses = $lessons->groupBy('course_id')->map(fn ($courseLessons) => [
            'course' => $courseLessons->first()->course,
            'sections' => $courseLessons->groupBy(fn (Lesson $l) => $l->section ?? ''),
            'comparisons' => $comparisons->where('course_id', $courseLessons->first()->course_id)->values(),
        ])->values();

        $dueToday = $records->filter(fn (MasteryRecord $r) => $r->next_review_due_at && $r->next_review_due_at->lte(now()))->count();

        return view('notebook.index', [
            'courses' => $courses,
            'records' => $records,
            'sectionTotals' => $sectionTotals,
            'comparisons' => $comparisons,
            'query' => $query,
            'total' => $notebook->doneLessonIds($user)->count(),
            'dueToday' => $dueToday,
        ]);
    }

    public function show(Request $request, Course $course, Lesson $lesson, Notebook $notebook): View|RedirectResponse
    {
        $user = $request->user();
        $lesson->setRelation('course', $course);

        // Notes are for finished lessons; an unfinished one goes to its lesson page.
        if (! $notebook->isDone($user, $lesson)) {
            return redirect($lesson->url())->with('status', 'یادداشت این درس بعد از تموم کردنش توی دفترچه‌ت میاد.');
        }

        $record = MasteryRecord::where('user_id', $user->id)->where('lesson_id', $lesson->id)->first();
        $doneIds = $notebook->doneLessonIds($user);
        $links = Lesson::where('course_id', $course->id)
            ->whereIn('slug', collect($lesson->review_note['connects_to'] ?? [])->pluck('lesson'))
            ->get()
            ->keyBy('slug');
        $comparisons = $course->comparisons()->get()->filter(fn (Comparison $c) => in_array($lesson->slug, $c->lesson_slugs, true))->values();
        $position = Lesson::where('course_id', $course->id)->where('order', '<', $lesson->order)->count() + 1;
        $total = Lesson::where('course_id', $course->id)->count();

        return view('notebook.show', compact('course', 'lesson', 'record', 'doneIds', 'links', 'comparisons', 'position', 'total'));
    }

    public function comparison(Request $request, Course $course, Comparison $comparison): View
    {
        $comparison->setRelation('course', $course);

        return view('notebook.comparison', [
            'course' => $course,
            'comparison' => $comparison,
            'lessons' => $comparison->lessons(),
            'doneIds' => app(Notebook::class)->doneLessonIds($request->user()),
        ]);
    }
}
