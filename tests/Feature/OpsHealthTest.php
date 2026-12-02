<?php

namespace Tests\Feature;

use App\Http\Controllers\OpsController;
use App\Models\User;
use App\Notifications\HealthCheckPush;
use GuzzleHttp\Psr7\Request as Psr7Request;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Minishlink\WebPush\MessageSentReport;
use NotificationChannels\WebPush\WebPushChannel;
use Tests\TestCase;

/**
 * /_ops/health (DECISIONS.md §78.4).
 */
class OpsHealthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.ops_token' => 'secret']);
    }

    public function test_it_needs_the_token(): void
    {
        $this->get('/_ops/health')->assertNotFound();
        $this->get('/_ops/health?token=wrong')->assertNotFound();
    }

    public function test_it_reports_a_missing_cron_and_missing_keys_then_a_live_heartbeat_and_valid_keys(): void
    {
        config(['webpush.vapid' => ['subject' => null, 'public_key' => null, 'private_key' => 'short']]);

        $this->get('/_ops/health?token=secret')->assertOk()
            ->assertSee('cron: NEVER RAN')
            ->assertSee('vapid subject: MISSING')
            ->assertSee('vapid public key: MISSING')
            ->assertSee('vapid private key: INVALID')
            ->assertSee('push proxy: (direct');

        Cache::forever(OpsController::HEARTBEAT_KEY, now()->subSeconds(30)->getTimestamp());
        config(['webpush.vapid' => ['subject' => 'mailto:a@b.c', 'public_key' => str_repeat('A', 87), 'private_key' => str_repeat('b', 43)], 'webpush.client_options.proxy' => 'http://proxy:8080']);

        $this->get('/_ops/health?token=secret')->assertOk()
            ->assertSee('cron: ok — last run 30s ago')
            ->assertSee('vapid public key: set (AAAAAA…)')
            ->assertSee('vapid private key: set')
            ->assertSee('push proxy: http://proxy:8080');

        Cache::forever(OpsController::HEARTBEAT_KEY, now()->subMinutes(10)->getTimestamp());
        $this->get('/_ops/health?token=secret')->assertSee('cron: STALE');
    }

    public function test_the_scheduler_heartbeat_runs_every_minute(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === 'scheduler:heartbeat');

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $event->run($this->app);
        $this->assertEqualsWithDelta(now()->getTimestamp(), Cache::get(OpsController::HEARTBEAT_KEY), 2);
    }

    public function test_a_test_push_reports_each_push_service_answer(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $user->updatePushSubscription('https://fcm.googleapis.com/fcm/send/abc', 'k', 't', 'aes128gcm');
        $request = new Psr7Request('POST', 'https://fcm.googleapis.com/fcm/send/abc');
        $this->mock(WebPushChannel::class)->shouldReceive('send')->once()
            ->withArgs(fn ($notifiable, $notification) => $notifiable->is($user) && $notification instanceof HealthCheckPush)
            ->andReturn([new MessageSentReport($request, null, false, 'connect timeout')]);

        $this->get('/_ops/health?token=secret&push=owner@example.com')->assertOk()
            ->assertSee('test push to owner@example.com via fcm.googleapis.com: FAILED — connect timeout');
        $this->get('/_ops/health?token=secret&push=nobody@example.com')->assertSee('no user for');
    }
}
