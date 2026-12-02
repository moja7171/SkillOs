<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Attempt;
use App\Models\Comparison;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\MasteryRecord;
use App\Models\User;
use App\Services\Ai\GeminiClient;
use App\Services\Evaluation\AttemptSession;
use App\Services\Review\ReviewQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The daily review without AI (DECISIONS.md §77).
 */
class ReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Lesson $lesson;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mock(GeminiClient::class)->shouldNotReceive('generateJson');
        $this->user = User::factory()->create();
        $this->lesson = Lesson::factory()->withActivities()->create([
            'title' => 'درس مرور', 'slug' => 'scalability', 'section' => 'ایلیتی‌ها',
            'key_points' => ['نکته‌ی کلیدی اول', 'نکته‌ی کلیدی دوم'], 'common_mistakes' => ['اشتباه رایج'],
        ]);
        Enrollment::factory()->for($this->user)->for($this->lesson->course)->create();
        $this->due($this->lesson);
    }

    private function due(Lesson $lesson, int $stage = 2): MasteryRecord
    {
        $level = array_search($stage, ['learning' => 1, 'familiar' => 2, 'proficient' => 3, 'mastered' => 4], true);
        $numeric = ['learning' => 100, 'familiar' => 300, 'proficient' => 600, 'mastered' => 850][$level];

        return MasteryRecord::updateOrCreate(['user_id' => $this->user->id, 'lesson_id' => $lesson->id], [
            'numeric_mastery' => $numeric, 'level' => $level, 'review_stage' => $stage, 'next_review_due_at' => now()->subDay(),
        ]);
    }

    private function withNote(Lesson $lesson, array $extraChecks = []): void
    {
        $lesson->update(['review_note' => NotebookTest::note(['checks' => array_merge(NotebookTest::note()['checks'], $extraChecks)])]);
    }

    private function authoredMcq(?Lesson $lesson = null): Activity
    {
        return ($lesson ?? $this->lesson)->activities()->create(['key' => 'q1', 'type' => 'practice', 'title' => 'چندگزینه‌ای', 'estimated_minutes' => 2, 'payload' => [
            'form' => 'mcq', 'prompt' => 'کدام درست است؟', 'options' => ['الف', 'ب', 'ج', 'د'], 'correct_option' => 2,
            'expected_outcome' => 'گزینه‌ی ج درست است.', 'hints' => ['۱', '۲'], 'rubric' => 'r', 'difficulty' => 'core',
        ]]);
    }

    private function start(): Attempt
    {
        $response = $this->actingAs($this->user)->post(route('reviews.start'));
        $attempt = Attempt::where('result_status', 'started')->where('evidence->source', 'review')->latest('id')->firstOrFail();
        $response->assertRedirect(route('reviews.show', $attempt));

        return $attempt;
    }

    private function finishLesson(Lesson $lesson): void
    {
        Attempt::create(['activity_id' => $lesson->learnActivity->id, 'user_id' => $this->user->id, 'result_status' => 'completed', 'completed_at' => now()->subWeek(), 'evidence' => ['source' => 'lesson_done']]);
    }

    public function test_an_unanswered_authored_mcq_comes_first_and_is_graded_without_ai(): void
    {
        $this->withNote($this->lesson);
        $mcq = $this->authoredMcq();

        $attempt = $this->start();

        $this->assertSame($mcq->id, $attempt->activity_id);
        $this->assertSame('mcq', $attempt->evidence['kind']);
        $this->actingAs($this->user)->get(route('reviews.show', $attempt))->assertOk()->assertSee('کدام درست است؟')->assertSee('ثبت جواب');

        $this->actingAs($this->user)->post(route('session.submit', $attempt), ['response' => '2'])->assertRedirect();
        $this->assertSame('correct', $attempt->fresh()->result_status);
        $this->assertSame(3, MasteryRecord::sole()->review_stage);
        $this->assertTrue(today()->addDays(7)->equalTo(MasteryRecord::sole()->next_review_due_at));
    }

    public function test_a_wrong_mcq_goes_back_to_stage_one_and_opens_the_full_note(): void
    {
        $this->withNote($this->lesson);
        $this->authoredMcq();
        $attempt = $this->start();

        $this->actingAs($this->user)->post(route('session.submit', $attempt), ['response' => '0']);

        $this->assertSame(1, MasteryRecord::sole()->review_stage);
        $this->actingAs($this->user)->get(route('session.show', $attempt))->assertRedirect(route('reviews.show', $attempt));
        $this->actingAs($this->user)->get(route('reviews.show', $attempt))->assertOk()
            ->assertSee('این بار نشد')->assertSee('گزینه‌ی ج درست است.')->assertSee('بستن یادداشت')->assertSee('نونوایی شب عید');
        $this->actingAs($this->user)->post(route('session.submit', $attempt), ['response' => '2'])->assertStatus(422);
    }

    public function test_with_a_note_the_question_matches_the_stage_and_comes_before_its_answer(): void
    {
        $this->withNote($this->lesson);
        $this->due($this->lesson, stage: 3);

        $attempt = $this->start();

        $this->assertSame('check', $attempt->evidence['kind']);
        $this->assertSame(2, $attempt->evidence['check']); // the «apply» question
        $html = $this->actingAs($this->user)->get(route('reviews.show', $attempt))->assertOk()
            ->assertSee('پله‌ی ۳ · به‌کار بردن')
            ->assertSee('قدم بعدی؟')
            ->assertSee('جوابو نشون بده')
            ->assertSee('جواب کاربرد')
            ->assertSee('قلاب: تنور دوم')
            ->assertSee('یادداشت کامل')
            ->assertSee('کار خودت (اختیاری)')
            ->assertSee('یادم نبود')->assertSee('با زحمت')->assertSee('راحت')
            ->assertSee('۲۱ روز')
            ->getContent();
        $this->assertLessThan(strpos($html, 'جواب کاربرد'), strpos($html, 'جوابو نشون بده'));
    }

    public function test_reflect_is_offered_only_from_stage_three(): void
    {
        $this->withNote($this->lesson);
        $attempt = $this->start(); // stage 2

        $this->actingAs($this->user)->get(route('reviews.show', $attempt))->assertOk()
            ->assertSee('پله‌ی ۲ · چرا')->assertDontSee('کار خودت (اختیاری)');
    }

    public function test_forgot_goes_back_to_stage_one_tomorrow_and_opens_the_note(): void
    {
        $this->withNote($this->lesson);
        $this->due($this->lesson, stage: 3);
        $attempt = $this->start();

        $this->actingAs($this->user)->post(route('reviews.rate', $attempt), ['rating' => 'forgot'])->assertRedirect(route('reviews.show', $attempt));

        $record = MasteryRecord::sole();
        $this->assertSame(1, $record->review_stage);
        $this->assertTrue(today()->addDay()->equalTo($record->next_review_due_at));
        $this->assertSame(450, $record->numeric_mastery); // 600 − 150
        $this->assertSame('incorrect', $attempt->fresh()->result_status);
        $this->actingAs($this->user)->get(route('reviews.show', $attempt))->assertOk()
            ->assertSee('فردا دوباره می‌پرسم')->assertSee('بستن یادداشت')->assertSee('برگرد');
    }

    public function test_easy_climbs_one_stage_and_hard_stays_with_another_question_of_the_level(): void
    {
        $this->withNote($this->lesson, [['level' => 'why', 'q' => 'یه چرای دیگه؟', 'a' => 'جواب چرای دوم']]);
        $attempt = $this->start(); // stage 2: «why», first question

        $this->actingAs($this->user)->post(route('reviews.rate', $attempt), ['rating' => 'hard']);
        $record = MasteryRecord::sole();
        $this->assertSame(2, $record->review_stage);
        $this->assertTrue(today()->addDays(3)->equalTo($record->next_review_due_at));
        $this->assertSame(1, $attempt->fresh()->evidence['check']);

        $record->update(['next_review_due_at' => now()->subMinute()]);
        $this->travel(1)->days();
        $next = $this->start();
        $this->assertSame(4, $next->evidence['check']); // the other «why» question

        $this->actingAs($this->user)->post(route('reviews.rate', $next), ['rating' => 'easy']);
        $record->refresh();
        $this->assertSame(3, $record->review_stage);
        $this->assertTrue(today()->addDays(7)->equalTo($record->next_review_due_at));
        $this->actingAs($this->user)->get(route('reviews.show', $next))->assertSee('رفتی پله‌ی ۳ · به‌کار بردن');
    }

    public function test_undo_puts_the_record_back_and_reopens_the_card_but_only_briefly(): void
    {
        $this->withNote($this->lesson);
        $attempt = $this->start();
        $before = MasteryRecord::sole()->only(['numeric_mastery', 'level', 'review_stage']);

        $this->actingAs($this->user)->post(route('reviews.rate', $attempt), ['rating' => 'easy']);
        $this->assertSame(3, MasteryRecord::sole()->review_stage);

        $this->actingAs($this->user)->post(route('reviews.undo', $attempt))->assertRedirect(route('reviews.show', $attempt));
        $this->assertSame($before, MasteryRecord::sole()->only(['numeric_mastery', 'level', 'review_stage']));
        $this->assertTrue(MasteryRecord::sole()->next_review_due_at->isPast());
        $this->assertSame('started', $attempt->fresh()->result_status);
        $this->assertSame($attempt->id, $this->start()->id, 'the same card is resumed');

        $this->actingAs($this->user)->post(route('reviews.rate', $attempt), ['rating' => 'hard']);
        $this->travel(AttemptSession::UNDO_SECONDS + 1)->seconds();
        $this->actingAs($this->user)->post(route('reviews.undo', $attempt))->assertSessionHas('status');
        $this->assertSame('correct_with_hint', $attempt->fresh()->result_status);
    }

    public function test_a_lesson_without_a_note_reviews_its_key_points_with_the_same_buttons(): void
    {
        $attempt = $this->start();

        $this->assertSame('points', $attempt->evidence['kind']);
        $this->actingAs($this->user)->get(route('reviews.show', $attempt))->assertOk()
            ->assertSee('«درس مرور» درباره‌ی چی بود؟')
            ->assertSee('نکته‌ی کلیدی اول')->assertSee('اشتباه رایج')
            ->assertSee('راحت');

        $this->actingAs($this->user)->post(route('reviews.rate', $attempt), ['rating' => 'easy'])->assertRedirect();
        $this->assertSame(3, MasteryRecord::sole()->review_stage);
    }

    public function test_lessons_of_one_session_alternate_between_sections(): void
    {
        $course = $this->lesson->course;
        $sameSection = Lesson::factory()->for($course)->withActivities()->create(['order' => 1, 'section' => 'ایلیتی‌ها', 'title' => 'هم‌فصل']);
        $otherSection = Lesson::factory()->for($course)->withActivities()->create(['order' => 2, 'section' => 'معماری سیستم', 'title' => 'فصل دیگه']);
        $this->due($sameSection)->update(['next_review_due_at' => now()->subHours(20)]);
        $this->due($otherSection)->update(['next_review_due_at' => now()->subHours(10)]);

        $this->assertSame([$this->lesson->id, $otherSection->id, $sameSection->id], app(ReviewQueue::class)->due($this->user)->pluck('lesson_id')->all());

        $first = $this->start();
        $this->actingAs($this->user)->post(route('reviews.rate', $first), ['rating' => 'easy']);

        $this->assertSame($otherSection->id, $this->start()->activity->lesson_id);
    }

    public function test_a_comparison_card_sometimes_replaces_the_question_once_both_lessons_are_done(): void
    {
        $this->withNote($this->lesson);
        $other = Lesson::factory()->for($this->lesson->course)->withActivities()->create(['slug' => 'stateless', 'order' => 1]);
        $comparison = Comparison::create([
            'course_id' => $this->lesson->course_id, 'key' => 'up-vs-out', 'title' => 'Scale up یا Scale out', 'a' => 'Scale up', 'b' => 'Scale out',
            'rows' => [['label' => 'سقف', 'a' => 'داره', 'b' => 'نداره'], ['label' => 'LB', 'a' => 'نه', 'b' => 'آره']],
            'when_to_use' => ['a' => 'موقت', 'b' => 'همیشه'], 'lesson_slugs' => ['scalability', 'stateless'],
        ]);
        $this->finishLesson($this->lesson);

        $queue = app(ReviewQueue::class);
        $this->assertNull($queue->comparisonFor($this->user, $this->lesson, 2), 'the pair is not finished yet');

        $this->finishLesson($other);
        $this->assertNull($queue->comparisonFor($this->user, $this->lesson, 1), 'not at the recall stage');

        $attempt = $this->start();
        $this->assertSame('comparison', $attempt->evidence['kind']);
        $this->assertSame($comparison->id, $attempt->evidence['comparison_id']);
        $this->actingAs($this->user)->get(route('reviews.show', $attempt))->assertOk()
            ->assertSee('فرق «Scale up» و «Scale out» چیه؟')->assertSee('کِی کدوم');

        $this->actingAs($this->user)->post(route('reviews.rate', $attempt), ['rating' => 'easy']);
        $this->assertNull($queue->comparisonFor($this->user, $this->lesson->fresh(), 3), 'one comparison a day, the same one not again for two weeks');
    }

    public function test_after_a_card_only_the_next_review_is_offered_and_the_day_ends_cleanly(): void
    {
        $second = Lesson::factory()->for($this->lesson->course)->withActivities()->create(['order' => 1, 'section' => 'فصل دوم']);
        $this->due($second);

        $attempt = $this->start();
        $this->actingAs($this->user)->post(route('reviews.rate', $attempt), ['rating' => 'easy']);
        $this->actingAs($this->user)->get(route('reviews.show', $attempt))->assertOk()
            ->assertSee('مرور بعدی (۱ مونده)')->assertSee('۱ از ۲', false);

        $last = $this->start();
        $this->actingAs($this->user)->post(route('reviews.rate', $last), ['rating' => 'hard']);
        $this->actingAs($this->user)->get(route('reviews.show', $last))->assertOk()->assertSee('مرور امروز تموم شد');
        $this->actingAs($this->user)->post(route('reviews.start'))->assertRedirect(route('home'));
    }

    public function test_the_get_entry_point_used_by_the_notification_opens_the_first_card(): void
    {
        $this->actingAs($this->user)->get(route('reviews.go'))->assertRedirect();

        $this->assertSame(1, Attempt::where('evidence->source', 'review')->count());
    }

    public function test_the_daily_limit_caps_the_queue(): void
    {
        foreach (range(1, ReviewQueue::DAILY_LIMIT) as $i) {
            Attempt::create(['activity_id' => $this->lesson->learnActivity->id, 'user_id' => $this->user->id, 'result_status' => 'correct', 'completed_at' => now(), 'evidence' => ['source' => 'review', 'kind' => 'check']]);
        }

        $this->assertCount(0, app(ReviewQueue::class)->due($this->user));
    }

    public function test_only_lessons_of_active_enrollments_are_due(): void
    {
        $this->assertCount(1, app(ReviewQueue::class)->due($this->user));

        Enrollment::where('user_id', $this->user->id)->update(['status' => 'paused']);

        $this->assertCount(0, app(ReviewQueue::class)->due($this->user));
    }

    public function test_someone_elses_card_cannot_be_seen_or_rated(): void
    {
        $attempt = $this->start();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->get(route('reviews.show', $attempt))->assertForbidden();
        $this->actingAs($stranger)->post(route('reviews.rate', $attempt), ['rating' => 'easy'])->assertForbidden();
    }
}
