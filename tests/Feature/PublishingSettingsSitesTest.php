<?php

namespace Tests\Feature;

use App\Filament\Pages\PublishingSettings;
use App\Models\GscSite;
use App\Models\PublishingSetting;
use App\Models\SitePublishingConnection;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PublishingSettingsSitesTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_reopen_with_enabled_mono_connections_within_the_form_limit(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $active = GscSite::create(['user_id' => $user->id, 'site_url' => 'https://enabled.example.com']);
        SitePublishingConnection::create([
            'user_id' => $user->id,
            'site_id' => $active->id,
            'provider' => 'mono',
            'is_enabled' => true,
            'credentials' => ['username' => 'enabled-legacy'],
        ]);

        for ($index = 0; $index < 7; $index++) {
            $site = $index === 0 ? $active : GscSite::create([
                'user_id' => $user->id,
                'site_url' => "https://disabled-{$index}.example.com",
            ]);
            SitePublishingConnection::create([
                'user_id' => $user->id,
                'site_id' => $site->id,
                'provider' => 'mono_blog',
                'is_enabled' => false,
                'credentials' => ['username' => 'disabled'],
            ]);
        }

        $component = Livewire::test(PublishingSettings::class)->assertSuccessful();
        $connections = array_values($component->get('data.mono_blog_connections'));

        $this->assertCount(5, $connections);
        $this->assertSame($active->id, (int) $connections[0]['site_id']);
        $this->assertSame('enabled-legacy', $connections[0]['username']);
        $this->assertSame(1, count(array_filter($connections, fn (array $entry) => (int) $entry['site_id'] === $active->id)));
    }

    /**
     * The core regression: two managed sites connected to the same provider
     * (Mono Blog) must persist as two independent rows instead of the second
     * overwriting the first.
     */
    public function test_two_mono_blog_sites_persist_independently(): void
    {
        $user = User::factory()->create();
        $siteA = GscSite::create(['user_id' => $user->id, 'site_url' => 'https://a.example.com']);
        $siteB = GscSite::create(['user_id' => $user->id, 'site_url' => 'https://b.example.com']);
        $this->actingAs($user);

        $this->page()->persistForTest([
            'content_api_key' => '',
            'mono_blog_connections' => [
                [
                    'site_id' => $siteA->id,
                    'is_enabled' => true,
                    'priority' => 50,
                    'username' => 'user-a',
                    'password' => 'pass-a',
                    'site_url' => 'https://blog.a.monosolutions.com/',
                    'author_name' => 'Author A',
                    'post_status' => 'publish',
                ],
                [
                    'site_id' => $siteB->id,
                    'is_enabled' => true,
                    'priority' => 51,
                    'username' => 'user-b',
                    'password' => 'pass-b',
                    'site_url' => 'https://blog.b.monosolutions.com',
                    'author_name' => 'Author B',
                    'post_status' => 'draft',
                ],
            ],
        ]);

        $this->assertSame(2, SitePublishingConnection::where('user_id', $user->id)->count());

        $connA = SitePublishingConnection::query()
            ->where('site_id', $siteA->id)
            ->where('provider', 'mono_blog')
            ->sole();
        $connB = SitePublishingConnection::query()
            ->where('site_id', $siteB->id)
            ->where('provider', 'mono_blog')
            ->sole();

        $this->assertTrue($connA->is_enabled);
        $this->assertTrue($connB->is_enabled);
        $this->assertSame(50, $connA->priority);
        $this->assertSame(51, $connB->priority);
        $this->assertSame(['username' => 'user-a', 'password' => 'pass-a'], $connA->credentials);
        $this->assertSame(['username' => 'user-b', 'password' => 'pass-b'], $connB->credentials);
        $this->assertSame('https://blog.a.monosolutions.com', $connA->settings['site_url']);
        $this->assertSame('https://blog.b.monosolutions.com', $connB->settings['site_url']);
        $this->assertSame('publish', $connA->settings['post_status']);
        $this->assertSame('draft', $connB->settings['post_status']);
    }

    /**
     * Saving several providers at once (Wix + Mono Quick Creator) must persist
     * each connection against its own site without one provider clobbering
     * another.
     */
    public function test_cross_provider_sites_persist_together(): void
    {
        $user = User::factory()->create();
        $siteA = GscSite::create(['user_id' => $user->id, 'site_url' => 'https://wix.example.com']);
        $siteB = GscSite::create(['user_id' => $user->id, 'site_url' => 'https://quick.example.com']);
        $this->actingAs($user);

        $this->page()->persistForTest([
            'content_api_key' => '',
            'wix_connections' => [
                [
                    'site_id' => $siteA->id,
                    'is_enabled' => true,
                    'priority' => 40,
                    'api_key' => 'wix-key',
                    'wix_site_id' => 'wix-site-123',
                    'member_id' => 'member-1',
                    'post_status' => 'draft',
                ],
            ],
            'mono_site_connections' => [
                [
                    'site_id' => $siteB->id,
                    'is_enabled' => true,
                    'priority' => 60,
                    'api_token' => 'token-b',
                    'base_url' => 'https://qc.example.com/api/v1/',
                    'template_id' => '1378062',
                    'business_type' => 'dentist',
                    'tone_of_voice' => 'Friendly',
                    'target_audience' => 'Families',
                ],
            ],
        ]);

        $this->assertSame(2, SitePublishingConnection::where('user_id', $user->id)->count());

        $wix = SitePublishingConnection::where('user_id', $user->id)->where('provider', 'wix')->sole();
        $quick = SitePublishingConnection::where('user_id', $user->id)->where('provider', 'mono_site')->sole();

        $this->assertSame($siteA->id, $wix->site_id);
        $this->assertSame($siteB->id, $quick->site_id);
        $this->assertTrue($wix->is_enabled);
        $this->assertTrue($quick->is_enabled);
        $this->assertSame(['api_key' => 'wix-key'], $wix->credentials);
        $this->assertSame(['api_token' => 'token-b'], $quick->credentials);
        $this->assertSame('wix-site-123', $wix->settings['wix_site_id']);
        $this->assertSame('dentist', $quick->settings['business_type']);
        $this->assertSame('https://qc.example.com/api/v1', $quick->settings['base_url']);
    }

    /**
     * A Wix connection that belongs to an inactive site must not be overwritten
     * when the account connects a different (active) site.
     */
    public function test_changing_wix_site_does_not_overwrite_inactive_destination(): void
    {
        $user = User::factory()->create();
        $inactive = GscSite::create(['user_id' => $user->id, 'site_url' => 'https://inactive.example.com', 'is_active' => false]);
        $active = GscSite::create(['user_id' => $user->id, 'site_url' => 'https://active.example.com']);
        $this->actingAs($user);

        $legacy = SitePublishingConnection::create([
            'user_id' => $user->id,
            'site_id' => $inactive->id,
            'provider' => 'wix',
            'is_enabled' => false,
            'priority' => 40,
            'credentials' => ['api_key' => 'old-key'],
            'settings' => ['wix_site_id' => 'old-wix-site'],
        ]);

        $this->page()->persistForTest([
            'content_api_key' => '',
            'wix_connections' => [
                [
                    'site_id' => $active->id,
                    'is_enabled' => true,
                    'priority' => 40,
                    'api_key' => 'new-key',
                    'wix_site_id' => 'new-wix-site',
                ],
            ],
        ]);

        $legacy->refresh();
        $this->assertSame($inactive->id, $legacy->site_id);
        $this->assertSame('old-key', $legacy->credentials['api_key']);
        $this->assertSame('old-wix-site', $legacy->settings['wix_site_id']);

        $new = SitePublishingConnection::query()
            ->where('site_id', $active->id)
            ->where('provider', 'wix')
            ->sole();
        $this->assertTrue($new->is_enabled);
        $this->assertSame('new-key', $new->credentials['api_key']);

        $this->assertSame(2, SitePublishingConnection::where('user_id', $user->id)->count());
    }

    /**
     * A failure while writing a connection must roll back the earlier settings
     * write and any already-written connection.
     */
    public function test_failed_connection_write_rolls_back_settings_and_connections(): void
    {
        $user = User::factory()->create();
        $site = GscSite::create(['user_id' => $user->id, 'site_url' => 'https://ok.example.com']);
        PublishingSetting::updateOrCreate(['user_id' => $user->id], ['content_api_enabled' => false]);
        $this->actingAs($user);

        try {
            $this->page()->persistForTest([
                'content_api_key' => '',
                'content_api_enabled' => true,
                'mono_blog_connections' => [
                    ['site_id' => $site->id, 'is_enabled' => true, 'priority' => 50],
                    ['site_id' => 999999, 'is_enabled' => true, 'priority' => 51],
                ],
            ]);
            $this->fail('Expected ModelNotFoundException was not thrown.');
        } catch (ModelNotFoundException) {
            // expected
        }

        $this->assertSame(
            0,
            (int) PublishingSetting::where('user_id', $user->id)->value('content_api_enabled'),
        );
        $this->assertSame(0, SitePublishingConnection::where('user_id', $user->id)->count());
    }

    /**
     * Duplicate repeater entries for the same site are collapsed to a single
     * connection (the last entry wins) rather than failing or duplicating.
     */
    public function test_duplicate_repeater_sites_are_collapsed(): void
    {
        $user = User::factory()->create();
        $site = GscSite::create(['user_id' => $user->id, 'site_url' => 'https://dup.example.com']);
        $this->actingAs($user);

        $this->page()->persistForTest([
            'content_api_key' => '',
            'mono_blog_connections' => [
                [
                    'site_id' => $site->id,
                    'is_enabled' => true,
                    'priority' => 50,
                    'username' => 'first',
                    'password' => 'first-pass',
                    'site_url' => 'https://first.monosolutions.com',
                ],
                [
                    'site_id' => $site->id,
                    'is_enabled' => true,
                    'priority' => 55,
                    'username' => 'last',
                    'password' => 'last-pass',
                    'site_url' => 'https://last.monosolutions.com',
                ],
            ],
        ]);

        $this->assertSame(1, SitePublishingConnection::where('user_id', $user->id)->count());
        $connection = SitePublishingConnection::query()->where('site_id', $site->id)->sole();
        $this->assertSame(55, $connection->priority);
        $this->assertSame('last', $connection->credentials['username']);
        $this->assertSame('https://last.monosolutions.com', $connection->settings['site_url']);
    }

    private function page(): PublishingSettings
    {
        return new class extends PublishingSettings
        {
            public function persistForTest(array $data): void
            {
                $this->persist($data);
            }
        };
    }
}
