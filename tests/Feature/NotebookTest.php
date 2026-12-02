<?php

namespace Tests\Feature;

use App\Models\Comparison;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use App\Services\Evaluation\AttemptSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotebookTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->course = Course::factory()->create(['title' => 'معماری']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function lesson(string $slug, int $order, array $attributes = []): Lesson
    {
        return Lesson::factory()->withActivities()->create(array_merge([
            'course_id' => $this->course->id, 'slug' => $slug, 'order' => $order, 'section' => 'ایلیتی‌ها', 'title' => "درس $slug",
        ], $attributes));
    }

    private function finish(Lesson $lesson): void
    {
        app(AttemptSession::class)->markLessonDone($this->user, $lesson->learnActivity);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function note(array $overrides = []): array
    {
        return array_merge([
            'gist' => 'بار زیاد شد؟ ==سرور اضافه کن==.',
            'hook' => 'تنور دوم',
            'points' => ['نکته‌ی اول', 'نکته‌ی دوم', 'نکته‌ی سوم'],
            'example' => ['video' => 'جمعه‌ی سیاه', 'analogy' => 'نونوایی شب عید'],
            'diagram' => '<svg viewBox="0 0 10 10" role="img" aria-label="شکل نمونه"><rect class="box" x="1" y="1" width="8" height="8"/></svg>',
            'mistake' => 'یه سرور گنده بخریم.',
            'connects_to' => [['lesson' => 'stateless', 'why' => 'بدونش Scale out نمی‌شه']],
            'checks' => [
                ['level' => 'recall', 'q' => 'فرق دو تا چیه؟', 'a' => 'جواب یادآوری'],
                ['level' => 'why', 'q' => 'چرا این؟', 'a' => 'جواب چرا'],
                ['level' => 'apply', 'q' => 'قدم بعدی؟', 'a' => 'جواب کاربرد'],
                ['level' => 'scenario', 'q' => 'مدیر چی می‌گه؟', 'a' => 'جواب موقعیت'],
            ],
            'reflect' => 'توی پروژه‌ی خودت چی؟',
        ], $overrides);
    }

    public function test_the_notebook_lists_only_finished_lessons_with_their_next_review(): void
    {
        $done = $this->lesson('scalability', 0, ['review_note' => self::note()]);
        $this->lesson('stateless', 1);
        $this->finish($done);

        $this->actingAs($this->user)->get(route('notebook.index'))->assertOk()
            ->assertSee('دفترچه')
            ->assertSee('درس scalability')
            ->assertDontSee('درس stateless')
            ->assertSee('۱ از ۲')
            ->assertSee('تنور دوم')
            ->assertSee('فردا');
    }

    public function test_search_matches_the_note_text_not_only_the_title(): void
    {
        $a = $this->lesson('scalability', 0, ['review_note' => self::note()]);
        $b = $this->lesson('caching', 1, ['review_note' => self::note(['gist' => 'داده‌ی پرتکرار رو نزدیک نگه دار.', 'hook' => 'یخچال', 'connects_to' => []])]);
        $this->finish($a);
        $this->finish($b);

        $this->actingAs($this->user)->get(route('notebook.index', ['q' => 'نونوایی']))->assertOk()
            ->assertSee('درس scalability')->assertSee('درس caching');
        $this->actingAs($this->user)->get(route('notebook.index', ['q' => 'یخچال']))->assertOk()
            ->assertSee('درس caching')->assertDontSee('درس scalability');
        $this->actingAs($this->user)->get(route('notebook.index', ['q' => 'هیچ‌چیز']))->assertOk()
            ->assertSee('پیدا نشد');
    }

    public function test_a_note_page_shows_every_part_and_links_to_related_lessons(): void
    {
        $lesson = $this->lesson('scalability', 0, ['review_note' => self::note()]);
        $stateless = $this->lesson('stateless', 1);
        $this->finish($lesson);

        $html = $this->actingAs($this->user)->get(route('notebook.show', [$this->course, $lesson]))->assertOk()
            ->assertSee('قلاب: تنور دوم')
            ->assertSee('<mark>سرور اضافه کن</mark>', false)
            ->assertSee('نونوایی شب عید')
            ->assertSee('aria-label="شکل نمونه"', false)
            ->assertSee('یه سرور گنده بخریم.')
            ->assertSee('پله‌ی ۴ · موقعیت واقعی')
            ->assertSee('جواب موقعیت')
            ->assertSee('توی پروژه‌ی خودت چی؟')
            ->getContent();

        // Not finished yet: the link goes to the lesson itself, not to its note.
        $this->assertStringContainsString('href="'.$stateless->url().'"', $html);
    }

    public function test_an_unfinished_lesson_redirects_to_the_lesson_and_a_lesson_without_a_note_shows_its_key_points(): void
    {
        $unfinished = $this->lesson('scalability', 0, ['review_note' => self::note()]);
        $this->actingAs($this->user)->get(route('notebook.show', [$this->course, $unfinished]))->assertRedirect($unfinished->url());

        $plain = $this->lesson('plain', 1, ['key_points' => ['نکته‌ی خود درس'], 'common_mistakes' => ['اشتباه خود درس']]);
        $this->finish($plain);
        $this->actingAs($this->user)->get(route('notebook.show', [$this->course, $plain]))->assertOk()
            ->assertSee('نکته‌ی خود درس')->assertSee('اشتباه خود درس')->assertSee('هنوز یادداشت دفترچه نداره');
    }

    public function test_a_comparison_appears_once_all_its_lessons_are_done(): void
    {
        $a = $this->lesson('scalability', 0, ['review_note' => self::note()]);
        $b = $this->lesson('stateless', 1);
        $comparison = Comparison::create([
            'course_id' => $this->course->id, 'key' => 'up-vs-out', 'title' => 'Scale up یا Scale out', 'a' => 'Scale up', 'b' => 'Scale out',
            'rows' => [['label' => 'سقف', 'a' => 'داره', 'b' => 'نداره'], ['label' => 'LB', 'a' => 'نه', 'b' => 'آره']],
            'when_to_use' => ['a' => 'موقت', 'b' => 'همیشه'], 'lesson_slugs' => ['scalability', 'stateless'],
        ]);
        $this->finish($a);

        $this->actingAs($this->user)->get(route('notebook.index'))->assertOk()->assertDontSee('Scale up یا Scale out');

        $this->finish($b);
        $this->actingAs($this->user)->get(route('notebook.index'))->assertOk()->assertSee('مقایسه‌ها')->assertSee('Scale up یا Scale out');
        $this->actingAs($this->user)->get(route('notebook.comparison', [$this->course, $comparison]))->assertOk()
            ->assertSee('کِی کدوم')->assertSee('همیشه')->assertSee('درس stateless');
        $this->actingAs($this->user)->get(route('notebook.show', [$this->course, $a]))->assertOk()->assertSee('۷ · مقایسه');
    }

    public function test_the_main_menu_links_to_the_notebook_and_an_empty_notebook_says_so(): void
    {
        $this->actingAs($this->user)->get(route('home'))->assertOk()->assertSee(route('notebook.index'));
        $this->actingAs($this->user)->get(route('notebook.index'))->assertOk()->assertSee('دفترچه‌ت هنوز خالیه');
    }
}
