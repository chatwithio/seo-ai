<?php

namespace App\Jobs;

use App\Models\SeoKeyword;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

class GenerateScheduledContentJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public int $uniqueFor = 86400;

    public function __construct(public int $keywordId, public bool $skipAutoPublish = false)
    {
        $this->onQueue('scheduled-content');
    }

    public function uniqueId(): string
    {
        return (string) $this->keywordId;
    }

    public function handle(): void
    {
        $keyword = SeoKeyword::with('site')->find($this->keywordId);
        if (! $keyword?->site?->is_active || ! $keyword->site->auto_content_enabled
            || ! in_array((int) $keyword->content_generation_status, [SeoKeyword::CONTENT_READY, SeoKeyword::CONTENT_FAILED], true)) {
            return;
        }

        $status = Artisan::call('seo:generate-content', [
            '--keyword-ids' => (string) $this->keywordId,
            '--skip-auto-publish' => $this->skipAutoPublish,
        ]);

        if ($status !== 0) {
            throw new RuntimeException("Scheduled content generation failed for keyword {$this->keywordId}; see its Activity Log.");
        }
    }
}
