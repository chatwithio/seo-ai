<?php

namespace App\Console\Commands;

use App\Models\ContentPublicationAttempt;
use App\Models\CustomerActionAlert;
use App\Models\GscSite;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class CheckSeoAutomationHealth extends Command
{
    protected $signature = 'seo:check-automation-health';

    protected $description = 'Log unresolved delivery and connection issues for SEO AI operators';

    public function handle(): int
    {
        $queue = config('queue.default');
        if (in_array(config("queue.connections.{$queue}.driver"), [null, 'sync', 'null', 'deferred', 'background'], true)) {
            Log::warning('SEO publication recovery requires a persistent asynchronous queue.');
        }

        $threshold = now()->subHour();
        $queries = [
            'unconfirmed_publications' => ContentPublicationAttempt::where('status', 'processing')->where('attempted_at', '<=', $threshold),
            'unconfirmed_customer_emails' => CustomerActionAlert::whereNull('sent_at')->where('sending_at', '<=', $threshold),
            'customer_email_retry_limit' => CustomerActionAlert::whereNull('sent_at')->whereNull('sending_at')->whereNotNull('due_at')->where('mail_attempts', '>=', 3),
            'search_console_owner_mismatches' => GscSite::where('is_active', true)->whereHas('googleOauthToken', fn ($query) => $query->whereColumn('google_oauth_tokens.user_id', '!=', 'gsc_sites.user_id')),
        ];

        foreach ($queries as $issue => $query) {
            $ids = $query->orderBy('id')->limit(100)->pluck('id');
            if ($ids->isNotEmpty()) {
                Log::warning('SEO automation needs operator attention.', ['issue' => $issue, 'sample_ids' => $ids->all()]);
            }
        }

        return self::SUCCESS;
    }
}
