<?php

namespace App\Jobs;

use App\Models\GscSite;
use App\Models\PublishingSetting;
use App\Models\SeoContentDraft;
use App\Services\ContentPublishingService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class RetryCustomerPublicationJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 15;

    public int $timeout = 1800;

    public int $uniqueFor = 1382400;

    public function __construct(public int $draftId, public int $contentVersion, public string $contentFingerprint)
    {
        $this->onQueue('scheduled-content');
    }

    public function uniqueId(): string
    {
        return $this->draftId.':'.$this->contentVersion.':'.$this->contentFingerprint;
    }

    public function handle(ContentPublishingService $publisher): void
    {
        $draft = SeoContentDraft::find($this->draftId);
        if (! $draft || max(1, (int) $draft->content_version) !== $this->contentVersion) {
            return;
        }

        $settings = PublishingSetting::where('user_id', $draft->user_id)->first();
        $multiple = (bool) $settings?->auto_publish_multiple_channels;
        if (! $settings?->auto_publish_enabled || ($draft->status !== 'approved' && ! ($multiple && $draft->status === 'published'))) {
            return;
        }

        $siteId = $draft->site_id ?? $draft->group?->site_id;
        if ($siteId && ! GscSite::whereKey($siteId)->where('user_id', $draft->user_id)->where('is_active', true)->exists()) {
            return;
        }

        if ($draft->publicationAttempts()->where('content_version', $this->contentVersion)
            ->blockingCustomerRecovery($multiple)->exists()) {
            return;
        }

        $result = $publisher->publishAutomatically($draft, recoveryVersion: $this->contentVersion, recoveryFingerprint: $this->contentFingerprint);
        if ($result['customer_configuration_blocked']) {
            if ($this->attempts() < $this->tries) {
                $this->release(86400);
            } else {
                Log::warning('SEO publication recovery exhausted.', ['draft_id' => $draft->id, 'content_version' => $this->contentVersion]);
            }
        }
    }
}
