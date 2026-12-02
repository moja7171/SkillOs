<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Installable on a phone (DECISIONS.md §78).
 */
class PwaTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_manifest_is_valid_and_every_icon_it_names_exists(): void
    {
        $manifest = json_decode(file_get_contents(public_path('manifest.webmanifest')), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('standalone', $manifest['display']);
        $this->assertSame('/', $manifest['start_url']);
        $this->assertContains('maskable', array_column($manifest['icons'], 'purpose'));
        foreach ($manifest['icons'] as $icon) {
            $this->assertFileExists(public_path(ltrim($icon['src'], '/')));
            [$width] = getimagesize(public_path(ltrim($icon['src'], '/')));
            $this->assertSame(explode('x', $icon['sizes'])[0], (string) $width);
        }
        $this->assertFileExists(public_path('badge-96.png'));
        $this->assertFileExists(public_path('apple-touch-icon.png'));
    }

    public function test_pages_link_the_manifest_and_offer_installing(): void
    {
        $this->actingAs(User::factory()->create())->get(route('home'))->assertOk()
            ->assertSee('rel="manifest" href="/manifest.webmanifest"', false)
            ->assertSee('beforeinstallprompt', false)
            ->assertSee('SkillOS رو روی گوشیت نصب کن');
    }

    public function test_the_service_worker_keeps_no_offline_cache(): void
    {
        $sw = file_get_contents(public_path('sw.js'));

        $this->assertStringNotContainsString('cache.put', $sw);
        $this->assertStringNotContainsString('addAll', $sw);
        $this->assertStringNotContainsString('respondWith', $sw);
    }
}
