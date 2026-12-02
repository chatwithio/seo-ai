<?php

namespace App\Jobs;

use App\Console\Commands\ImportSearchConsoleKeywords;
use App\Models\GscSite;
use App\Models\SeoAuditLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;
use Throwable;

class ImportGscKeywordsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $siteId;

    public $date;

    public $tries = 3;

    public $backoff = [60, 300];

    // Allow the complete Search Console import job to run for up to 30 minutes.
    public $timeout = 1800;

    public function __construct($siteId, $date = null)
    {
        $this->siteId = $siteId;
        $this->date = $date;
    }

    public function handle(): void
    {
        $eligible = GscSite::query()->whereKey($this->siteId)
            ->where('is_active', true)
            ->withDailyGoogleAccess()
            ->exists();
        if (! $eligible) {
            return;
        }

        $params = ['site_id' => $this->siteId];
        if ($this->date) {
            $params['--date'] = $this->date;
        }

        $exitCode = Artisan::call('seo:import-gsc', $params);

        if ($exitCode === ImportSearchConsoleKeywords::ACCESS_REQUIRED) {
            return; // The command recorded the account action needed to restore access.
        }

        if ($exitCode !== 0) {
            throw new RuntimeException("Search Console import failed for site {$this->siteId}; see its Activity Log.");
        }
    }

    public function failed(Throwable $exception): void
    {
        $site = GscSite::find($this->siteId);

        SeoAuditLog::create([
            'user_id' => $site?->user_id,
            'site_id' => $site?->id,
            'entity_type' => 'job_failed',
            'action' => 'import_job_failed',
            'message' => $exception->getMessage(),
        ]);
    }
}
