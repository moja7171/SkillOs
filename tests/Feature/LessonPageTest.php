<?php

namespace Tests\Feature;

use App\Models\Attempt;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LessonPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_review_retention_row_only_shows_up_once_a_review_has_happened(): void
    {
        $user = User::factory()->create();
        $lesson = Lesson::factory()->withActivities()->create();
        $practice = $lesson->practices()->first();

        $this->actingAs($user)->get($lesson->url())->assertOk()->assertDontSee('نتیجه‌ی مرورها');

        Attempt::create(['activity_id' => $practice->id, 'user_id' => $user->id, 'result_status' => 'correct', 'evidence' => ['source' => 'review']]);
        Attempt::create(['activity_id' => $practice->id, 'user_id' => $user->id, 'result_status' => 'incorrect', 'evidence' => ['source' => 'review']]);
        Attempt::create(['activity_id' => $practice->id, 'user_id' => $user->id, 'result_status' => 'correct', 'evidence' => ['source' => 'free']]); // not a review, shouldn't count
        Attempt::create(['activity_id' => $practice->id, 'user_id' => $user->id, 'result_status' => 'started', 'evidence' => ['source' => 'review']]); // still open, shouldn't count

        $this->actingAs($user)->get($lesson->url())->assertOk()
            ->assertSee('نتیجه‌ی مرورها')
            ->assertSee('۱ از ۲ بار بلد بودی');
    }

    public function test_practice_list_shows_each_practices_own_latest_status(): void
    {
        $user = User::factory()->create();
        $lesson = Lesson::factory()->withActivities()->create();
        $practice = $lesson->practices()->first();

        $this->actingAs($user)->get($lesson->url())->assertOk()
            ->assertDontSee('حل‌شده')->assertDontSee('تلاش ناموفق')->assertDontSee('در حال انجام');

        $open = Attempt::create(['activity_id' => $practice->id, 'user_id' => $user->id, 'result_status' => 'started', 'evidence' => ['source' => 'free']]);
        $this->actingAs($user)->get($lesson->url())->assertOk()->assertSee('در حال انجام');

        $open->update(['result_status' => 'incorrect']);
        $this->actingAs($user)->get($lesson->url())->assertOk()->assertSee('تلاش ناموفق');

        Attempt::create(['activity_id' => $practice->id, 'user_id' => $user->id, 'result_status' => 'correct', 'evidence' => ['source' => 'free']]);
        $this->actingAs($user)->get($lesson->url())->assertOk()->assertSee('حل‌شده');
    }

    public function test_english_language_toggle_only_shows_up_when_english_text_exists(): void
    {
        $user = User::factory()->create();

        $withoutEnglish = Lesson::factory()->withActivities()->create();
        $this->actingAs($user)->get($withoutEnglish->url())->assertOk()->assertDontSee('English');

        $withEnglish = Lesson::factory()->withActivities()->create(['content_en' => 'English lesson text.']);
        $this->actingAs($user)->get($withEnglish->url())->assertOk()
            ->assertSee('English')
            ->assertSee('English lesson text.');
    }

    public function test_video_source_prefers_the_download_host_with_the_local_media_server_as_a_fallback(): void
    {
        config(['media.base_url' => 'http://localhost:8765', 'media.download_base_url' => 'https://downloads.example.com']);

        $user = User::factory()->create();
        $lesson = Lesson::factory()->withActivities()->create();
        $lesson->videos()->create(['order' => 0, 'title' => null, 'url' => '/media/course-slug/lesson-slug/video.mp4', 'subtitles' => []]);

        $html = $this->actingAs($user)->get($lesson->url())->assertOk()->getContent();

        $this->assertStringContainsString('src="https://downloads.example.com/course-slug/lesson-slug/video.mp4"', $html);
        $this->assertStringContainsString('data-fallback-src="http://localhost:8765/course-slug/lesson-slug/video.mp4"', $html);
    }

    public function test_video_source_has_no_fallback_markup_when_no_download_host_is_configured(): void
    {
        config(['media.base_url' => 'http://localhost:8765', 'media.download_base_url' => null]);

        $user = User::factory()->create();
        $lesson = Lesson::factory()->withActivities()->create();
        $lesson->videos()->create(['order' => 0, 'title' => null, 'url' => '/media/course-slug/lesson-slug/video.mp4', 'subtitles' => []]);

        $html = $this->actingAs($user)->get($lesson->url())->assertOk()->getContent();

        $this->assertStringContainsString('src="http://localhost:8765/course-slug/lesson-slug/video.mp4"', $html);
        $this->assertStringNotContainsString('data-fallback-src', $html);
    }

    public function test_attachment_link_prefers_the_download_host_with_the_local_media_server_as_a_fallback(): void
    {
        config(['media.base_url' => 'http://localhost:8765', 'media.download_base_url' => 'https://downloads.example.com']);

        $user = User::factory()->create();
        $lesson = Lesson::factory()->withActivities()->create([
            'attachments' => [['title' => 'کد نمونه', 'url' => '/media/course-slug/lesson-slug/starter.zip']],
        ]);

        $html = $this->actingAs($user)->get($lesson->url())->assertOk()->getContent();

        $this->assertStringContainsString('href="https://downloads.example.com/course-slug/lesson-slug/starter.zip"', $html);
        $this->assertStringContainsString('data-fallback-src="http://localhost:8765/course-slug/lesson-slug/starter.zip"', $html);
    }

    public function test_after_the_last_video_the_page_counts_down_to_unsolved_practices_first(): void
    {
        $user = User::factory()->create();
        $lesson = Lesson::factory()->withActivities()->create(['order' => 0]);
        $next = Lesson::factory()->withActivities()->create(['course_id' => $lesson->course_id, 'order' => 1]);

        $this->actingAs($user)->get($lesson->url())->assertOk()
            ->assertSee('data-auto-advance="practices"', false)
            ->assertSee('می‌ریم سراغ تمرین‌های این درس');

        Attempt::create(['activity_id' => $lesson->practices()->first()->id, 'user_id' => $user->id, 'result_status' => 'correct', 'evidence' => ['source' => 'free']]);

        $this->actingAs($user)->get($lesson->url())->assertOk()
            ->assertSee('data-auto-advance="next"', false)
            ->assertSee($next->title);
    }

    public function test_no_countdown_on_the_last_lesson_without_pending_practices(): void
    {
        $user = User::factory()->create();
        $lesson = Lesson::factory()->create();

        $this->actingAs($user)->get($lesson->url())->assertOk()->assertDontSee('data-auto-advance', false);
    }
}
