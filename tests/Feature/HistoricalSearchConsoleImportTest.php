<?php

namespace Tests\Feature;

use App\Models\GoogleOauthToken;
use App\Models\GscKeywordMetric;
use App\Models\GscSite;
use App\Models\User;
use App\Services\GoogleSearchConsoleService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class HistoricalSearchConsoleImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.timezone' => 'UTC']);
        $this->travelTo(CarbonImmutable::parse('2026-11-19 00:00:00', 'UTC'));

        // Production MySQL carries a unique key on the upsert conflict columns
        // (site_id, report_date, query_text, page_url, country, device).
        // SQLite — used here — needs an equivalent so the command's upsert
        // resolves a conflict target.
        if (! Schema::hasIndex('gsc_keyword_metrics', 'uniq_gsc_metric')) {
            Schema::table('gsc_keyword_metrics', function (Blueprint $table) {
                $table->unique(['site_id', 'report_date', 'query_text', 'page_url', 'country', 'device'], 'uniq_gsc_metric');
            });
        }
    }

    public function test_range_import_persists_each_row_on_its_own_report_date(): void
    {
        [$site] = $this->fixture();
        GscKeywordMetric::create([
            'site_id' => $site->id, 'report_date' => '2026-11-01', 'query_text' => 'kw-legacy',
            'page_url' => 'https://customer.example/legacy', 'country' => 'usa', 'device' => 'DESKTOP',
            'clicks' => 9, 'impressions' => 90, 'imported_at' => now(),
        ]);
        GscKeywordMetric::create([
            'site_id' => $site->id, 'report_date' => '2026-11-15', 'query_text' => 'kw-stale',
            'page_url' => 'https://customer.example/stale', 'country' => 'usa', 'device' => 'DESKTOP',
            'clicks' => 7, 'impressions' => 70, 'imported_at' => now(),
        ]);

        $fake = $this->fakeService([
            '2026-11-14' => [
                $this->gscRow('2026-11-14', 'kw-a', 1, 10),
                $this->gscRow('2026-11-14', 'kw-b', 2, 20),
            ],
            '2026-11-15' => [$this->gscRow('2026-11-15', 'kw-a', 3, 30)],
            '2026-11-16' => [$this->gscRow('2026-11-16', 'kw-c', 4, 40)],
        ]);

        $this->artisan('seo:import-all-gsc', ['--site-id' => $site->id, '--days' => 3])->assertSuccessful();

        // Each fetched row keeps its own date; the same keyword on two days is
        // two rows, not one inflated row.
        $this->assertDatabaseHas('gsc_keyword_metrics', ['site_id' => $site->id, 'report_date' => '2026-11-14', 'query_text' => 'kw-a', 'clicks' => 1]);
        $this->assertDatabaseHas('gsc_keyword_metrics', ['site_id' => $site->id, 'report_date' => '2026-11-15', 'query_text' => 'kw-a', 'clicks' => 3]);
        $this->assertDatabaseHas('gsc_keyword_metrics', ['site_id' => $site->id, 'report_date' => '2026-11-14', 'query_text' => 'kw-b', 'clicks' => 2]);
        $this->assertDatabaseHas('gsc_keyword_metrics', ['site_id' => $site->id, 'report_date' => '2026-11-16', 'query_text' => 'kw-c', 'clicks' => 4]);

        // The stale in-range row was replaced; the out-of-range row survived.
        $this->assertDatabaseMissing('gsc_keyword_metrics', ['site_id' => $site->id, 'query_text' => 'kw-stale']);
        $this->assertDatabaseHas('gsc_keyword_metrics', ['site_id' => $site->id, 'report_date' => '2026-11-01', 'query_text' => 'kw-legacy']);
        $this->assertDatabaseCount('gsc_keyword_metrics', 5);

        // The range was fetched day-by-day, not as one large window.
        $this->assertSame(['2026-11-14', '2026-11-15', '2026-11-16'], array_column($fake->calls, 'startDate'));
        foreach ($fake->calls as $call) {
            $this->assertSame($call['startDate'], $call['endDate']);
        }
    }

    public function test_range_import_pages_through_each_daily_window(): void
    {
        [$site] = $this->fixture();
        config(['seo_agent.import_row_limit' => 1]);

        $fake = $this->fakeService([
            '2026-11-16' => [
                $this->gscRow('2026-11-16', 'kw-a', 1, 10),
                $this->gscRow('2026-11-16', 'kw-b', 2, 20),
            ],
        ]);

        $this->artisan('seo:import-all-gsc', ['--site-id' => $site->id, '--days' => 1])->assertSuccessful();

        $this->assertDatabaseCount('gsc_keyword_metrics', 2);
        $this->assertSame([0, 1, 2], array_column($fake->calls, 'startRow'));
    }

    public function test_a_failed_page_preserves_the_entire_previous_range(): void
    {
        [$site] = $this->fixture();
        GscKeywordMetric::create([
            'site_id' => $site->id, 'report_date' => '2026-11-15', 'query_text' => 'kw-stale',
            'page_url' => 'https://customer.example/stale', 'country' => 'usa', 'device' => 'DESKTOP',
            'clicks' => 7, 'impressions' => 70, 'imported_at' => now(),
        ]);

        $fake = $this->fakeService([
            '2026-11-14' => [$this->gscRow('2026-11-14', 'kw-a', 1, 10)],
            '2026-11-16' => [$this->gscRow('2026-11-16', 'kw-c', 4, 40)],
        ]);
        $fake->failOnDay = '2026-11-15';

        $this->artisan('seo:import-all-gsc', ['--site-id' => $site->id, '--days' => 3])->assertExitCode(1);

        // Nothing was written: the previous range is fully preserved.
        $this->assertDatabaseHas('gsc_keyword_metrics', ['site_id' => $site->id, 'report_date' => '2026-11-15', 'query_text' => 'kw-stale']);
        $this->assertDatabaseCount('gsc_keyword_metrics', 1);
    }

    public function test_a_report_date_not_matching_its_day_preserves_the_previous_range(): void
    {
        [$site] = $this->fixture();
        GscKeywordMetric::create([
            'site_id' => $site->id, 'report_date' => '2026-11-15', 'query_text' => 'kw-stale',
            'page_url' => 'https://customer.example/stale', 'country' => 'usa', 'device' => 'DESKTOP',
            'clicks' => 7, 'impressions' => 70, 'imported_at' => now(),
        ]);

        // The second day returns a date that does not match its window, which
        // must abort the import rather than silently persist data under a bogus
        // day.
        $fake = $this->fakeService([
            '2026-11-14' => [$this->gscRow('2026-11-14', 'kw-a', 1, 10)],
            '2026-11-15' => [$this->gscRow('2026-11-13', 'kw-bad', 1, 10)],
        ]);

        $this->artisan('seo:import-all-gsc', ['--site-id' => $site->id, '--days' => 3])->assertExitCode(1);

        $this->assertDatabaseHas('gsc_keyword_metrics', ['site_id' => $site->id, 'report_date' => '2026-11-15', 'query_text' => 'kw-stale']);
        $this->assertDatabaseCount('gsc_keyword_metrics', 1);
    }

    public function test_exceeding_the_row_ceiling_fails_and_preserves_the_previous_range(): void
    {
        [$site] = $this->fixture();
        config(['seo_agent.import_max_rows' => 1]);
        GscKeywordMetric::create([
            'site_id' => $site->id, 'report_date' => '2026-11-15', 'query_text' => 'kw-stale',
            'page_url' => 'https://customer.example/stale', 'country' => 'usa', 'device' => 'DESKTOP',
            'clicks' => 7, 'impressions' => 70, 'imported_at' => now(),
        ]);

        $fake = $this->fakeService([
            '2026-11-14' => [
                $this->gscRow('2026-11-14', 'kw-a', 1, 10),
                $this->gscRow('2026-11-14', 'kw-b', 2, 20),
            ],
        ]);

        $this->artisan('seo:import-all-gsc', ['--site-id' => $site->id, '--days' => 3])->assertExitCode(1);

        $this->assertDatabaseHas('gsc_keyword_metrics', ['site_id' => $site->id, 'report_date' => '2026-11-15', 'query_text' => 'kw-stale']);
        $this->assertDatabaseCount('gsc_keyword_metrics', 1);
    }

    public function test_a_site_identity_change_mid_import_aborts_replacement(): void
    {
        [$site] = $this->fixture();
        GscKeywordMetric::create([
            'site_id' => $site->id, 'report_date' => '2026-11-15', 'query_text' => 'kw-stale',
            'page_url' => 'https://customer.example/stale', 'country' => 'usa', 'device' => 'DESKTOP',
            'clicks' => 7, 'impressions' => 70, 'imported_at' => now(),
        ]);

        $siteId = $site->id;
        $fake = $this->fakeService([
            '2026-11-14' => [$this->gscRow('2026-11-14', 'kw-a', 1, 10)],
            '2026-11-15' => [$this->gscRow('2026-11-15', 'kw-a', 3, 30)],
            '2026-11-16' => [$this->gscRow('2026-11-16', 'kw-c', 4, 40)],
        ]);
        $fake->onFetch = function (string $day) use ($siteId) {
            if ($day === '2026-11-16') {
                GscSite::whereKey($siteId)->update(['google_oauth_token_id' => null]);
            }
        };

        $this->artisan('seo:import-all-gsc', ['--site-id' => $site->id, '--days' => 3])->assertExitCode(1);

        $this->assertDatabaseHas('gsc_keyword_metrics', ['site_id' => $site->id, 'report_date' => '2026-11-15', 'query_text' => 'kw-stale']);
        $this->assertDatabaseCount('gsc_keyword_metrics', 1);
    }

    private function fixture(): array
    {
        $owner = User::factory()->create();
        $site = GscSite::create([
            'user_id' => $owner->id,
            'site_url' => 'https://customer.example/',
            'is_active' => true,
        ]);
        $token = GoogleOauthToken::create([
            'user_id' => $owner->id,
            'provider' => 'google',
            'email' => 'google@example.com',
            'access_token' => 'test-token',
            'refresh_token' => 'test-refresh',
        ]);
        $site->update(['google_oauth_token_id' => $token->id]);

        return [$site->fresh(), $token];
    }

    private function gscRow(string $date, string $query, int $clicks, int $impressions): array
    {
        return [
            'query' => $query,
            'page' => 'https://customer.example/'.$query,
            'country' => 'usa',
            'device' => 'DESKTOP',
            'date' => $date,
            'clicks' => $clicks,
            'impressions' => $impressions,
            'ctr' => 0.0,
            'position' => 1.0,
        ];
    }

    private function fakeService(array $rowsByDay): object
    {
        $fake = new class extends GoogleSearchConsoleService
        {
            public array $rowsByDay = [];
            public ?string $failOnDay = null;
            public ?Closure $onFetch = null;
            public array $calls = [];

            public function fetchSearchAnalyticsRowsForRange(string $siteUrl, string $startDate, string $endDate, int $startRow = 0, int $rowLimit = 25000, ?GoogleOauthToken $tokenModel = null): array
            {
                $this->calls[] = ['siteUrl' => $siteUrl, 'startDate' => $startDate, 'endDate' => $endDate, 'startRow' => $startRow, 'rowLimit' => $rowLimit];

                if ($this->onFetch) {
                    ($this->onFetch)($startDate, $endDate, $startRow);
                }

                if ($this->failOnDay !== null && $this->failOnDay === $startDate) {
                    throw new RuntimeException('simulated fetch failure for '.$startDate);
                }

                return array_slice($this->rowsByDay[$startDate] ?? [], $startRow, $rowLimit);
            }
        };
        $fake->rowsByDay = $rowsByDay;

        $this->app->instance(GoogleSearchConsoleService::class, $fake);

        return $fake;
    }
}
