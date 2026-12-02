<?php

namespace Tests\Feature;

use App\Console\Commands\ImportSearchConsoleKeywords;
use App\Jobs\GenerateScheduledContentJob;
use App\Jobs\ImportGscKeywordsJob;
use App\Models\GoogleOauthToken;
use App\Models\GscKeywordMetric;
use App\Models\GscSite;
use App\Models\PublishingSetting;
use App\Models\SeoKeyword;
use App\Models\User;
use App\Services\BackgroundTaskManager;
use App\Services\GoogleSearchConsoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class AutomationRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_missed_scheduler_minute_queues_content_once_without_marking_it_running(): void
    {
        Queue::fake();
        config(['app.timezone' => 'UTC']);
        $this->travelTo(now('UTC')->setTime(11, 29));
        $site = $this->site();
        PublishingSetting::updateOrCreate(['user_id' => $site->user_id], ['automation_publish_time' => '11:23']);
        $keyword = SeoKeyword::create([
            'site_id' => $site->id,
            'query_text' => 'one useful keyword',
            'total_impressions' => 100,
            'content_generation_status' => SeoKeyword::CONTENT_READY,
        ]);

        $this->artisan('seo:auto-generate-content --scheduled --skip-auto-publish')->assertSuccessful();
        $this->artisan('seo:auto-generate-content --scheduled')->assertSuccessful();

        Queue::assertPushed(GenerateScheduledContentJob::class, 1);
        Queue::assertPushedOn('scheduled-content', GenerateScheduledContentJob::class, fn ($job) => $job->keywordId === $keyword->id && $job->skipAutoPublish);
        $this->assertSame(SeoKeyword::CONTENT_READY, $keyword->refresh()->content_generation_status);
    }

    public function test_an_import_command_failure_reaches_the_queue_retry_handler(): void
    {
        $site = $this->site();
        Artisan::shouldReceive('call')->once()
            ->with('seo:import-gsc', ['site_id' => $site->id, '--date' => '2026-11-10'])
            ->andReturn(1);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Search Console import failed');

        (new ImportGscKeywordsJob($site->id, '2026-11-10'))->handle();
    }

    public function test_import_waits_for_google_access_and_ignores_a_disconnected_site(): void
    {
        $site = $this->site();
        Artisan::shouldReceive('call')->once()->with('seo:import-gsc', ['site_id' => $site->id])
            ->andReturn(ImportSearchConsoleKeywords::ACCESS_REQUIRED);

        $job = new ImportGscKeywordsJob($site->id);
        $job->handle();
        $site->googleOauthToken->delete();
        $job->handle();
    }

    public function test_daily_import_keeps_running_after_initial_import_even_with_onboarding_steps_left(): void
    {
        $site = $this->site();
        $site->googleOauthToken->update(['is_onboarding' => true]);
        Artisan::shouldReceive('call')->once()->with('seo:import-gsc', ['site_id' => $site->id])->andReturn(0);

        $job = new ImportGscKeywordsJob($site->id);
        $job->handle();
        $site->googleOauthToken->update(['onboarding_keywords_imported_at' => now()]);
        $job->handle();
    }

    public function test_daily_import_does_not_replace_a_stored_day_until_all_pages_succeed(): void
    {
        $site = $this->site();
        $date = '2026-11-10';
        config(['seo_agent.import_row_limit' => 1]);
        $old = GscKeywordMetric::create(['site_id' => $site->id, 'report_date' => $date, 'query_text' => 'existing', 'impressions' => 10]);
        $row = ['query' => 'new', 'page' => 'https://example.com/article', 'country' => 'usa', 'device' => 'DESKTOP', 'clicks' => 1, 'impressions' => 20, 'ctr' => 0.05, 'position' => 3];
        $google = $this->mock(GoogleSearchConsoleService::class);
        $google->shouldReceive('fetchSearchAnalyticsRows')->once()->withArgs(fn ($url, $day, $offset) => $day === $date && $offset === 0)->andReturn([$row]);
        $google->shouldReceive('fetchSearchAnalyticsRows')->once()->withArgs(fn ($url, $day, $offset) => $day === $date && $offset === 1)->andThrow(new RuntimeException('upstream temporarily unavailable'));

        $this->artisan('seo:import-gsc', ['site_id' => $site->id, '--date' => $date])->assertFailed();
        $this->assertSame($old->id, GscKeywordMetric::sole()->id);

        $google->shouldReceive('fetchSearchAnalyticsRows')->once()->withArgs(fn ($url, $day, $offset) => $day === $date && $offset === 0)->andReturn([$row]);
        $google->shouldReceive('fetchSearchAnalyticsRows')->once()->withArgs(fn ($url, $day, $offset) => $day === $date && $offset === 1)->andReturn([]);
        $this->artisan('seo:import-gsc', ['site_id' => $site->id, '--date' => $date])->assertSuccessful();

        $this->assertSame('new', GscKeywordMetric::sole()->query_text);
    }

    public function test_a_legacy_crashed_import_marker_can_expire(): void
    {
        Cache::forever('test-import-live', ['start_time' => now()->subHour()->timestamp]);
        Cache::forever('test-import-crashed', ['start_time' => now()->subDays(2)->timestamp]);

        $this->assertNotNull(BackgroundTaskManager::getLock('test-import-live'));
        $this->assertNull(BackgroundTaskManager::getLock('test-import-crashed'));
        $this->assertFalse(Cache::has('test-import-crashed'));
    }

    public function test_google_callback_rejects_missing_state_before_contacting_google(): void
    {
        $this->get('/google/connect')->assertRedirect('/users/login');
        $this->actingAs(User::factory()->create())
            ->get('/google/callback?code=unverified')
            ->assertRedirect('/admin')
            ->assertSessionHas('error', 'Google connection could not be verified. Start Connect Google Account again.');
    }

    private function site(): GscSite
    {
        $user = User::factory()->create();
        $token = GoogleOauthToken::create([
            'user_id' => $user->id,
            'provider' => 'google',
            'email' => 'test@example.com',
            'access_token' => 'test',
            'is_onboarding' => false,
        ]);

        return GscSite::create([
            'user_id' => $user->id,
            'site_url' => 'https://example.com/',
            'google_oauth_token_id' => $token->id,
            'is_active' => true,
            'auto_content_enabled' => true,
        ]);
    }
}
