<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushServiceProvider;
use Tests\TestCase;

/**
 * Phone push subscriptions (DECISIONS.md §78.2).
 */
class WebPushTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = 'https://fcm.googleapis.com/fcm/send/abc123';

    public function test_the_push_channel_builds_and_its_provider_does_not_rely_on_discovery(): void
    {
        $this->assertInstanceOf(WebPushChannel::class, app(WebPushChannel::class));
        $this->assertContains(WebPushServiceProvider::class, require base_path('bootstrap/providers.php'));
    }

    public function test_a_subscription_is_saved_for_the_signed_in_user_and_moves_between_users(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $body = ['endpoint' => self::ENDPOINT, 'key' => 'p256dh-key', 'token' => 'auth-token', 'encoding' => 'aes128gcm'];

        $this->actingAs($first)->postJson(route('push-subscriptions.store'), $body)->assertOk()->assertJson(['subscribed' => true]);
        $this->assertSame(1, $first->pushSubscriptions()->count());

        // Same phone, someone else signs in: the endpoint follows the new user.
        $this->actingAs($second)->postJson(route('push-subscriptions.store'), ['key' => 'new-key'] + $body)->assertOk();
        $this->assertSame(0, $first->pushSubscriptions()->count());
        $this->assertSame('new-key', $second->pushSubscriptions()->sole()->public_key);

        $this->actingAs($second)->deleteJson(route('push-subscriptions.destroy'), ['endpoint' => self::ENDPOINT])->assertOk();
        $this->assertSame(0, $second->pushSubscriptions()->count());
    }

    public function test_a_non_https_endpoint_or_a_guest_is_rejected(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('push-subscriptions.store'), ['endpoint' => 'http://evil.test/x', 'key' => 'k', 'token' => 't'])
            ->assertUnprocessable();
        auth()->logout();
        $this->postJson(route('push-subscriptions.store'), ['endpoint' => self::ENDPOINT, 'key' => 'k', 'token' => 't'])->assertUnauthorized();
    }

    public function test_the_profile_shows_the_switch_only_when_the_server_has_a_vapid_key(): void
    {
        $user = User::factory()->create();

        config(['webpush.vapid.public_key' => null]);
        $this->actingAs($user)->get(route('profile.edit'))->assertOk()
            ->assertSee('یادآوری مرور')->assertDontSee('اعلان روی همین گوشی')->assertSee('کلیدهای VAPID');

        config(['webpush.vapid.public_key' => 'BPublicKeyForTests']);
        $this->actingAs($user)->get(route('profile.edit'))->assertOk()
            ->assertSee('اعلان روی همین گوشی')->assertSee('BPublicKeyForTests');
    }
}
