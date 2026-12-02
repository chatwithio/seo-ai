<?php

namespace App\Console\Commands;

use App\Exceptions\GoogleReconnectRequired;
use App\Models\GscKeywordMetric;
use App\Models\GscSite;
use App\Models\SeoAuditLog;
use App\Services\AccountOnboardingService;
use App\Services\BackgroundTaskManager;
use App\Services\CustomerActionAlerts;
use App\Services\GoogleSearchConsoleService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class ImportAllSearchConsoleKeywords extends Command
{
    protected $signature = 'seo:import-all-gsc
        {--user-id= : Import all active sites owned by this user}
        {--site-id= : Import only this active site}
        {--token-id= : Import active sites linked to this Google account}
        {--days=365 : Number of available Search Console days to import}';

    protected $description = 'Import a configurable date range of GSC keywords for one user, Google account, or site';

    public function handle(
        GoogleSearchConsoleService $gscService,
        AccountOnboardingService $onboarding,
    ) {
        $userId = $this->option('user-id');
        $siteId = $this->option('site-id');
        $tokenId = $this->option('token-id');
        $days = max(1, min((int) $this->option('days'), 486));

        if (! $userId && ! $siteId) {
            $this->error('Either --user-id or --site-id is required.');

            return 1;
        }

        $scope = $siteId
            ? 'site:'.(int) $siteId
            : ($tokenId
                ? 'user:'.(int) $userId.':token:'.(int) $tokenId
                : 'user:'.(int) $userId);
        $lockKey = 'seo:import-all-gsc:lock:'.$scope;
        $lockData = BackgroundTaskManager::getLock($lockKey);

        if ($lockData) {
            $pid = $lockData['pid'] ?? null;
            $startTime = $lockData['start_time'] ?? 0;
            $elapsed = time() - $startTime;

            $this->error("Another import process is already active (PID: {$pid}, running for {$elapsed} seconds). Use Background Tasks to terminate it if needed.");

            return 1;
        }

        // Acquire lock and register
        $command = $siteId
            ? 'seo:import-all-gsc --site-id='.(int) $siteId
            : 'seo:import-all-gsc --user-id='.(int) $userId;

        if ($tokenId) {
            $command .= ' --token-id='.(int) $tokenId;
        }

        $command .= ' --days='.$days;

        $taskSiteId = $siteId ? (int) $siteId : null;
        $taskUserId = $userId
            ? (int) $userId
            : GscSite::whereKey($taskSiteId)->value('user_id');
        BackgroundTaskManager::register($lockKey, 'Import GSC Keywords', $command, $taskUserId, $taskSiteId);

        try {
            $sitesQuery = GscSite::where('is_active', true);

            if ($siteId) {
                $sitesQuery->whereKey((int) $siteId);
            }

            if ($userId) {
                $sitesQuery->where('user_id', (int) $userId);
            }

            if ($tokenId) {
                $sitesQuery->where('google_oauth_token_id', (int) $tokenId);
            }

            $sites = $sitesQuery->get();

            if ($sites->isEmpty()) {
                $this->info('No active sites found to import.');

                return 0;
            }

            BackgroundTaskManager::update($lockKey, [
                'status_text' => "Preparing the latest {$days} days of Search Console data...",
                'progress_current' => 0,
                'progress_total' => $sites->count(),
                'progress_percent' => 0,
                'imported_rows' => 0,
            ]);

            $delayDays = config('seo_agent.import_delay_days', 3);
            $endDateValue = now()->subDays($delayDays)->startOfDay();
            $startDate = $endDateValue->copy()->subDays($days - 1)->format('Y-m-d');
            $endDate = $endDateValue->format('Y-m-d');

            $this->info("Starting {$days}-day keyword import from {$startDate} to {$endDate}");

            $failedSites = 0;

            $allSitesImportedRows = 0;

            foreach ($sites as $siteIndex => $site) {
                $this->info("Importing GSC data for site: {$site->site_url}");

                BackgroundTaskManager::update($lockKey, [
                    'status_text' => 'Importing '.($site->name ?: $site->site_url),
                    'progress_current' => $siteIndex,
                    'current_site' => $site->site_url,
                    'progress_percent' => (int) floor(($siteIndex / $sites->count()) * 100),
                ]);

                SeoAuditLog::create([
                    'user_id' => $site->user_id,
                    'site_id' => $site->id,
                    'entity_type' => 'gsc_import',
                    'action' => 'gsc_import_started',
                    'message' => "Starting {$days}-day import from {$startDate} to {$endDate}",
                ]);

                $rowLimit = config('seo_agent.import_row_limit', 25000);
                $maxRows = (int) config('seo_agent.import_max_rows', 1000000);
                $totalImported = 0;
                $spool = false;

                try {
                    // Spool fetched rows to a private, auto-removed temp stream
                    // instead of holding them all in memory: a long range can
                    // return far more rows than a single API window's cap.
                    $spool = fopen('php://temp', 'w+b');
                    if ($spool === false) {
                        throw new RuntimeException('Unable to open the import spool; previous data preserved.');
                    }

                    $token = $site->ownedGoogleToken();
                    if (! $token) {
                        throw new GoogleReconnectRequired('No connected Google Account token found for site.');
                    }

                    // Google's Search Analytics API returns only the top rows
                    // for a query, omits days with no data, and caps the rows
                    // it will return. A single large range can therefore be
                    // silently truncated and its daily rows mixed together.
                    // Fetch one day at a time and page through each day fully,
                    // so every row carries a trustworthy per-day date and no
                    // day is silently skipped. This still imports only what
                    // Google elects to return, not a guaranteed full corpus.
                    $dayCursor = CarbonImmutable::parse($startDate);
                    $endCursor = CarbonImmutable::parse($endDate);

                    while ($dayCursor->lte($endCursor)) {
                        $day = $dayCursor->format('Y-m-d');
                        $startRow = 0;

                        while (true) {
                            $this->info("Fetching rows for {$day} starting at {$startRow}...");

                            $rows = $gscService->fetchSearchAnalyticsRowsForRange(
                                $site->site_url,
                                $day,
                                $day,
                                $startRow,
                                $rowLimit,
                                $token
                            );

                            if (empty($rows)) {
                                break;
                            }

                            foreach ($rows as $row) {
                                $reportDate = $row['date'] ?? null;
                                $this->assertReportDateMatches($reportDate, $day);
                                $row['report_date'] = $reportDate;
                                $payload = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n";
                                if (fwrite($spool, $payload) !== strlen($payload)) {
                                    throw new RuntimeException('Failed to write a complete row to the import spool; previous data preserved.');
                                }
                            }

                            $fetched = count($rows);
                            $totalImported += $fetched;
                            $startRow += $fetched;

                            if ($totalImported > $maxRows) {
                                throw new RuntimeException("Import exceeded the {$maxRows}-row ceiling for a single run; previous data preserved.");
                            }

                            BackgroundTaskManager::update($lockKey, [
                                'status_text' => 'Importing '.($site->name ?: $site->site_url)." — {$totalImported} rows received",
                                'imported_rows' => $allSitesImportedRows + $totalImported,
                            ]);

                            if ($fetched < $rowLimit) {
                                break;
                            }
                        }

                        $dayCursor = $dayCursor->addDay();
                    }

                    // Only after every daily page has been fetched successfully
                    // replace the exact requested range atomically. An empty day
                    // is a valid result and clears that day. Any exception above
                    // preserves the previous range untouched. Lock the site row
                    // and confirm it still belongs to the same owner/connection/
                    // property before deleting anything, so a concurrent change
                    // (for example a reconnected Google account) cannot corrupt
                    // data.
                    DB::transaction(function () use ($spool, $site, $startDate, $endDate) {
                        $lockedSite = GscSite::query()->whereKey($site->id)->lockForUpdate()->first();

                        if (! $lockedSite) {
                            throw new RuntimeException("Site {$site->id} disappeared during import; previous data preserved.");
                        }

                        if ((int) $lockedSite->user_id !== (int) $site->user_id
                            || (int) $lockedSite->google_oauth_token_id !== (int) $site->google_oauth_token_id
                            || $lockedSite->site_url !== $site->site_url) {
                            throw new RuntimeException("Site {$site->id} owner, connection, or property changed during import; previous data preserved.");
                        }

                        // Rewind on every attempt so a transaction retry replays
                        // the spool from the start.
                        if (rewind($spool) === false) {
                            throw new RuntimeException('Unable to rewind the import spool; previous data preserved.');
                        }

                        GscKeywordMetric::where('site_id', $site->id)
                            ->whereBetween('report_date', [$startDate, $endDate])
                            ->delete();

                        $timestamp = now();
                        $batch = [];

                        while (($line = fgets($spool)) !== false) {
                            $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);

                            $batch[] = [
                                'site_id' => $site->id,
                                'report_date' => $row['report_date'],
                                'query_text' => Str::limit(
                                    mb_convert_encoding((string) $row['query'], 'UTF-8', 'UTF-8'),
                                    500,
                                    '',
                                ),
                                'page_url' => mb_convert_encoding((string) $row['page'], 'UTF-8', 'UTF-8'),
                                'country' => $row['country'],
                                'device' => $row['device'],
                                'clicks' => $row['clicks'],
                                'impressions' => $row['impressions'],
                                'ctr' => $row['ctr'],
                                'position' => $row['position'],
                                'imported_at' => $timestamp,
                                'created_at' => $timestamp,
                                'updated_at' => $timestamp,
                            ];

                            if (count($batch) === 1000) {
                                GscKeywordMetric::upsert(
                                    $batch,
                                    ['site_id', 'report_date', 'query_text', 'page_url', 'country', 'device'],
                                    ['clicks', 'impressions', 'ctr', 'position', 'imported_at', 'updated_at'],
                                );
                                $batch = [];
                            }
                        }

                        // fgets returns false at clean end-of-file and on a read
                        // error; only a true EOF means we replayed every row.
                        if (! feof($spool)) {
                            throw new RuntimeException('Read error while replaying the import spool; previous data preserved.');
                        }

                        if ($batch !== []) {
                            GscKeywordMetric::upsert(
                                $batch,
                                ['site_id', 'report_date', 'query_text', 'page_url', 'country', 'device'],
                                ['clicks', 'impressions', 'ctr', 'position', 'imported_at', 'updated_at'],
                            );
                        }

                        // Mark the site imported inside the same transaction, on
                        // the locked row, so a rollback leaves last_imported_at
                        // untouched too.
                        $lockedSite->update(['last_imported_at' => $timestamp]);
                    }, 5);

                    $onboarding->markImportProgress($site->fresh());

                    $allSitesImportedRows += $totalImported;

                    // Automatically trigger aggregation to update seo_keywords table
                    $this->info('Aggregating keywords into SEO Keywords table...');
                    Artisan::call('seo:aggregate-keywords', ['site_id' => $site->id]);

                    SeoAuditLog::create([
                        'user_id' => $site->user_id,
                        'site_id' => $site->id,
                        'entity_type' => 'gsc_import',
                        'action' => 'gsc_import_finished',
                        'message' => "Imported {$totalImported} rows for date range {$startDate} to {$endDate}",
                    ]);

                    $this->info("Successfully imported {$totalImported} rows.");

                } catch (\Exception $e) {
                    $failedSites++;
                    SeoAuditLog::create([
                        'user_id' => $site->user_id,
                        'site_id' => $site->id,
                        'entity_type' => 'gsc_import',
                        'action' => 'gsc_import_failed',
                        'message' => $e->getMessage(),
                        'context' => $e instanceof GoogleReconnectRequired ? app(CustomerActionAlerts::class)->googleImportContext($site, $e->reason) : null,
                    ]);
                    $this->error("Import failed for site {$site->site_url}: ".$e->getMessage());
                } finally {
                    if (is_resource($spool)) {
                        fclose($spool);
                    }
                }

                BackgroundTaskManager::update($lockKey, [
                    'status_text' => 'Completed '.($siteIndex + 1).' of '.$sites->count().' sites',
                    'progress_current' => $siteIndex + 1,
                    'progress_percent' => (int) floor((($siteIndex + 1) / $sites->count()) * 100),
                    'imported_rows' => $allSitesImportedRows,
                    'failed_sites' => $failedSites,
                ]);
            }

            if ($failedSites > 0) {
                $this->error("Keyword import completed with {$failedSites} failed site(s).");

                return 1;
            }

            $this->info('Keyword import completed successfully.');

            return 0;
        } finally {
            BackgroundTaskManager::unregister($lockKey);
        }
    }

    /**
     * Reject any report date that is missing, malformed, or does not match the
     * exact single-day window being fetched, so an invalid Google response
     * cannot silently corrupt historical data. Throwing here aborts the whole
     * import for the site and preserves the previous range.
     */
    private function assertReportDateMatches(?string $date, string $day): void
    {
        if (! is_string($date)
            || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
            || CarbonImmutable::parse($date)->format('Y-m-d') !== $date
            || $date !== $day) {
            throw new RuntimeException('Search Console returned a report date that does not match the requested day: expected '.$day.', got '.var_export($date, true));
        }
    }
}
