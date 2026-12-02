<?php

namespace Tests\Feature;

use App\Models\Attempt;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\MasteryRecord;
use App\Models\User;
use App\Notifications\ReviewReminder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use NotificationChannels\WebPush\WebPushChannel;
use Tests\TestCase;

/**
 * The nightly review reminder (DECISIONS.md §78.3).
 */
class ReviewReminderTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    /** @var list<ReviewReminder> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-02 20:35'));

        $this->user = User::factory()->create(['review_reminder_time' => '20:30']);
        $this->user->updatePushSubscription('https://fcm.googleapis.com/fcm/send/x', 'key', 'token', 'aes128gcm');
        foreach (range(1, 3) as $i) {
            $lesson = Lesson::factory()->withActivities()->create();
            Enrollment::factory()->for($this->user)->for($lesson->course)->create();
            MasteryRecord::create(['user_id' => $this->user->id, 'lesson_id' => $lesson->id, 'numeric_mastery' => 300, 'level' => 'familiar', 'review_stage' => 2, 'next_review_due_at' => now()->subDay()]);
        }

        $this->mock(WebPushChannel::class)->shouldReceive('send')->andReturnUsing(function ($user, $notification) {
            $this->sent[] = $notification;

            return [];
        });
    }

    public function test_it_sends_once_at_the_chosen_time_with_the_count_and_minutes(): void
    {
        $this->artisan('review:send-reminders')->assertSuccessful();
        $this->artisan('review:send-reminders')->assertSuccessful();

        $this->assertCount(1, $this->sent);
        $this->assertSame('۳ درس منتظر مرورن؛ حدود ۵ دقیقه.', $this->sent[0]->body());
        $this->assertTrue($this->user->fresh()->last_review_reminder_on->isToday());

        $payload = $this->sent[0]->toWebPush($this->user, $this->sent[0])->toArray();
        $this->assertSame(['start', 'snooze'], array_column($payload['actions'], 'action'));
        $this->assertSame(['شروع مرور', 'یه ساعت دیگه'], array_column($payload['actions'], 'title'));
        $this->assertSame(route('reviews.go'), $payload['data']['url']);
        $this->assertStringContainsString('signature=', $payload['data']['snooze_url']);
    }

    public function test_nothing_is_sent_before_the_time_after_the_grace_window_or_when_switched_off(): void
    {
        $this->travelTo(Carbon::parse('2026-12-02 20:00'));
        $this->artisan('review:send-reminders');
        $this->travelTo(Carbon::parse('2026-12-02 21:45'));
        $this->artisan('review:send-reminders');
        $this->assertCount(0, $this->sent);

        $this->travelTo(Carbon::parse('2026-12-02 20:40'));
        $this->user->update(['review_reminder_enabled' => false]);
        $this->artisan('review:send-reminders');
        $this->assertCount(0, $this->sent);
    }

    public function test_nothing_is_sent_once_today_was_reviewed_or_when_nothing_is_due(): void
    {
        $learn = Lesson::first()->learnActivity;
        Attempt::create(['activity_id' => $learn->id, 'user_id' => $this->user->id, 'result_status' => 'correct', 'completed_at' => now(), 'evidence' => ['source' => 'review', 'kind' => 'check']]);
        $this->artisan('review:send-reminders');
        $this->assertCount(0, $this->sent);

        Attempt::query()->delete();
        MasteryRecord::query()->update(['next_review_due_at' => now()->addDay()]);
        $this->artisan('review:send-reminders');
        $this->assertCount(0, $this->sent);
    }

    public function test_one_hour_later_sends_it_again_through_the_signed_snooze_link(): void
    {
        $this->artisan('review:send-reminders');
        $snoozeUrl = $this->sent[0]->toWebPush($this->user, $this->sent[0])->toArray()['data']['snooze_url'];

        $this->post(route('reminders.snooze', $this->user))->assertForbidden();
        $this->post($snoozeUrl)->assertOk();
        $this->assertTrue($this->user->fresh()->review_reminder_snoozed_until->equalTo(now()->addHour()));

        $this->travel(30)->minutes();
        $this->artisan('review:send-reminders');
        $this->assertCount(1, $this->sent);

        $this->travel(31)->minutes();
        $this->artisan('review:send-reminders');
        $this->assertCount(2, $this->sent);
        $this->assertNull($this->user->fresh()->review_reminder_snoozed_until);
    }

    public function test_settings_are_saved_and_a_time_already_past_today_starts_tomorrow(): void
    {
        $this->actingAs($this->user)->patch(route('profile.reminders'), ['review_reminder_enabled' => '1', 'review_reminder_time' => '19:00'])
            ->assertRedirect(route('profile.edit').'#reminders');
        $this->user->refresh();
        $this->assertSame('19:00', $this->user->review_reminder_time);
        $this->assertTrue($this->user->last_review_reminder_on->isToday());

        $this->actingAs($this->user)->patch(route('profile.reminders'), ['review_reminder_enabled' => '0', 'review_reminder_time' => '22:15']);
        $this->user->refresh();
        $this->assertFalse($this->user->review_reminder_enabled);
        $this->assertNull($this->user->last_review_reminder_on);

        $this->actingAs($this->user)->get(route('profile.edit'))->assertOk()->assertSee('یادآوری شبانه روشن باشه')->assertSee('value="22:15"', false);
        $this->actingAs($this->user)->patch(route('profile.reminders'), ['review_reminder_time' => '25:00'])->assertSessionHasErrors('review_reminder_time');
    }

    public function test_the_reminder_runs_every_minute_in_process(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === 'review:send-reminders');

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
    }

    public function test_a_new_user_has_the_reminder_on_at_twenty_thirty(): void
    {
        $user = User::factory()->create()->fresh();

        $this->assertTrue($user->review_reminder_enabled);
        $this->assertSame('20:30', $user->review_reminder_time);
        $this->assertNotNull(URL::temporarySignedRoute('reminders.snooze', now()->addHour(), ['user' => $user->id]));
    }
}
