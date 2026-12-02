<?php

namespace App\Console\Commands;

use App\Exceptions\GoogleReconnectRequired;
use App\Models\GscKeywordMetric;
use App\Models\GscSite;
use App\Models\SeoAuditLog;
use App\Services\CustomerActionAlerts;
use App\Services\GoogleSearchConsoleService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ImportSearchConsoleKeywords extends Command
{
    public const ACCESS_REQUIRED = 2;

    protected $signature = 'seo:import-gsc {site_id} {--date=}';

    protected $description = 'Import keyword data from Google Search Console';

    public function handle(GoogleSearchConsoleService $gscService)
    {
        $siteId = $this->argument('site_id');
        $site = GscSite::findOrFail($siteId);

        $delayDays = config('seo_agent.import_delay_days', 3);
        $date = $this->option('date') ?: now()->subDays($delayDays)->format('Y-m-d');

        $this->info("Importing GSC data for site: {$site->site_url} on date: {$date}");

        SeoAuditLog::create([
            'user_id' => $site->user_id,
            'site_id' => $site->id,
            'entity_type' => 'gsc_import',
            'action' => 'gsc_import_started',
            'message' => "Starting import for {$date}",
        ]);

        $startRow = 0;
        $rowLimit = config('seo_agent.import_row_limit', 25000);
        $totalImported = 0;
        $records = [];

        try {
            $token = $site->ownedGoogleToken();
            if (! $token) {
                throw new GoogleReconnectRequired('Connect a Google account with Search Console access to this site.');
            }

            while (true) {
                $this->info("Fetching rows starting at {$startRow}...");
                $rows = $gscService->fetchSearchAnalyticsRows(
                    $site->site_url,
                    $date,
                    $startRow,
                    $rowLimit,
                    $token
                );

                if (empty($rows)) {
                    break;
                }

                foreach ($rows as $row) {
                    $records[] = [
                        'site_id' => $site->id,
                        'report_date' => $date,
                        'query_text' => Str::limit(mb_convert_encoding((string) $row['query'], 'UTF-8', 'UTF-8'), 500, ''),
                        'page_url' => mb_convert_encoding((string) $row['page'], 'UTF-8', 'UTF-8'),
                        'country' => $row['country'],
                        'device' => $row['device'],
                        'clicks' => $row['clicks'],
                        'impressions' => $row['impressions'],
                        'ctr' => $row['ctr'],
                        'position' => $row['position'],
                    ];
                }

                $fetched = count($rows);
                $totalImported += $fetched;
                $startRow += $fetched;

                if ($fetched < $rowLimit) {
                    break;
                }
            }

            DB::transaction(function () use ($site, $date, $records): void {
                $current = GscSite::whereKey($site->id)->lockForUpdate()->firstOrFail();
                foreach (['user_id', 'google_oauth_token_id', 'site_url'] as $attribute) {
                    if ($current->{$attribute} !== $site->{$attribute}) {
                        throw new \RuntimeException('The Search Console connection changed during this import.');
                    }
                }

                $importedAt = now();
                GscKeywordMetric::where('site_id', $site->id)->where('report_date', $date)->delete();
                foreach (array_chunk($records, 500) as $chunk) {
                    GscKeywordMetric::upsert(array_map(fn ($row) => $row + [
                        'imported_at' => $importedAt, 'created_at' => $importedAt, 'updated_at' => $importedAt,
                    ], $chunk), ['site_id', 'report_date', 'query_text', 'page_url', 'country', 'device'],
                        ['clicks', 'impressions', 'ctr', 'position', 'imported_at', 'updated_at']);
                }

                $current->update(['last_imported_at' => $importedAt]);
            }, 5);

            SeoAuditLog::create([
                'user_id' => $site->user_id,
                'site_id' => $site->id,
                'entity_type' => 'gsc_import',
                'action' => 'gsc_import_finished',
                'message' => "Imported {$totalImported} rows for {$date}",
            ]);

            $this->info("Successfully imported {$totalImported} rows.");

            return 0;

        } catch (\Exception $e) {
            SeoAuditLog::create([
                'user_id' => $site->user_id,
                'site_id' => $site->id,
                'entity_type' => 'gsc_import',
                'action' => 'gsc_import_failed',
                'message' => $e->getMessage(),
                'context' => $e instanceof GoogleReconnectRequired ? app(CustomerActionAlerts::class)->googleImportContext($site, $e->reason) : null,
            ]);
            $this->error('Import failed: '.$e->getMessage());

            return $e instanceof GoogleReconnectRequired ? self::ACCESS_REQUIRED : self::FAILURE;
        }
    }
}
