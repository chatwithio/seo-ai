<?php

namespace App\Services;

use App\Mail\CustomerActionRequiredMail;
use App\Models\CustomerActionAlert;
use App\Models\GscKeywordMetric;
use App\Models\GscSite;
use App\Models\PublishingSetting;
use App\Models\SeoAuditLog;
use App\Models\SeoContentBrief;
use App\Models\SeoContentDraft;
use App\Models\SeoKeyword;
use App\Models\SeoKeywordGroup;
use App\Models\SitePublishingConnection;
use App\Models\User;
use App\Support\CustomerActionReason as Reason;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Throwable;

class CustomerActionAlerts
{
    public const GENERATION = 'generation';

    public const PUBLISHING_METHOD = 'publish:method';

    private const MAX_MAIL_ATTEMPTS = 3;

    private const MINUTES_BETWEEN_PUBLISH_FAILURES = 20;

    public function googleRevision(GscSite $site): string
    {
        $token = $site->googleOauthToken;

        return $this->revision([$site->site_url, $token?->id, $token?->authorization_revision, $token?->refresh_token, $token?->scope]);
    }

    public function googleImportContext(GscSite $site, Reason $reason): array
    {
        return ['customer_action' => $reason->value, 'connection_revision' => $this->googleRevision($site)];
    }

    public function generationCannotStart(GscSite $site): void
    {
        if (! $site->is_active || (! $site->auto_content_enabled && ! $site->agent_enabled)) {
            return;
        }

        $revision = $this->googleRevision($site);
        $reason = $this->googleBlocker($site, $revision);

        if ($reason) {
            $this->record((int) $site->user_id, $site->id, self::GENERATION, $reason, $revision, 1);
        } else {
            $this->resolveGeneration($site);
        }
    }

    public function resolveGeneration(GscSite $site): void
    {
        $this->forScope((int) $site->user_id, $site->id)->where('operation', self::GENERATION)->delete();
    }

    public function publishingRevisions(SeoContentDraft $draft, PublishingSetting $settings, array $channels): array
    {
        if ($channels === []) {
            return $settings->content_api_enabled ? [] : [self::PUBLISHING_METHOD => $this->revision(['no-push-method'])];
        }

        $destinations = [];
        foreach ($channels as $channel) {
            $destinations['publish:'.$channel] = $this->revision([$channel, $this->destinationSettings($settings, (int) $draft->site_id, $channel)]);
        }

        return $settings->auto_publish_multiple_channels ? $destinations
            : array_fill_keys(array_keys($destinations), $this->revision($destinations));
    }

    /** @param array<string, Reason> $issues */
    public function publicationResult(SeoContentDraft $draft, PublishingSetting $settings, array $channels, array $succeeded, array $failed, array $issues, array $revisions, bool $allFailuresActionable): void
    {
        $userId = (int) $draft->user_id;
        $siteId = (int) $draft->site_id;
        $scope = $this->forScope($userId, $siteId);
        $currentSettings = PublishingSetting::find($settings->id);
        if (! $currentSettings?->auto_publish_enabled) {
            return;
        }

        if (! $settings->auto_publish_multiple_channels && $succeeded !== []) {
            foreach ($revisions as $operation => $revision) {
                (clone $scope)->where('operation', $operation)->where('revision', $revision)->delete();
            }

            return;
        }

        foreach ($succeeded as $channel) {
            $this->publicationSucceeded($draft, $channel, $revisions);
        }

        foreach ($failed as $channel) {
            if (! isset($issues[$channel]) || (! $settings->auto_publish_multiple_channels && ! $allFailuresActionable)) {
                $this->publicationUncertain($draft, $channel, $revisions);
            }
        }

        if ($channels === [] && ! $settings->content_api_enabled) {
            $this->recordPublishing($currentSettings, $siteId, self::PUBLISHING_METHOD, Reason::PublishingMissing, $revisions);

            return;
        }

        (clone $scope)->where('operation', self::PUBLISHING_METHOD)->delete();

        if ($settings->auto_publish_multiple_channels || $allFailuresActionable) {
            foreach ($issues as $channel => $reason) {
                $this->recordPublishing($currentSettings, $siteId, 'publish:'.$channel, $reason, $revisions);
            }
        }
    }

    public function publicationSucceeded(SeoContentDraft $draft, string $channel, array $revisions): void
    {
        $operation = 'publish:'.$channel;
        if (isset($revisions[$operation])) {
            $this->forScope((int) $draft->user_id, (int) $draft->site_id)
                ->where('operation', $operation)->where('revision', $revisions[$operation])->delete();
        }
    }

    public function publicationUncertain(SeoContentDraft $draft, string $channel, array $revisions): void
    {
        $operation = 'publish:'.$channel;
        $revision = $revisions[$operation] ?? null;
        if ($revision === null) {
            return;
        }

        // In single-success mode, all fallback channels share one revision.
        // Uncertainty at any of them invalidates the entire pending alert.
        $this->forScope((int) $draft->user_id, (int) $draft->site_id)
            ->whereIn('operation', array_keys(array_filter($revisions, fn ($value) => $value === $revision)))
            ->where('revision', $revision)->whereNull('sent_at')->delete();
    }

    public function deliverDue(): int
    {
        $now = now();
        $due = CustomerActionAlert::query()->whereNull('sent_at')->whereNull('sending_at')->where('due_at', '<=', $now)
            ->where('mail_attempts', '<', self::MAX_MAIL_ATTEMPTS);
        $owners = (clone $due)->select('user_id')->distinct()->orderBy('user_id')->limit(100)->pluck('user_id');
        if ($owners->isNotEmpty() && ! app()->environment('testing') && ! $this->usesDeliveringMailer((string) config('mail.default'))) {
            Log::error('Customer action emails require a delivering mail transport.');

            return 0;
        }
        $sent = 0;

        foreach ($owners as $userId) {
            try {
                $sent += (int) $this->deliverToOwner($due, (int) $userId, $now);
            } catch (Throwable $exception) {
                Log::error('Customer action email processing failed.', ['user_id' => $userId, 'exception_type' => $exception::class]);
            }
        }

        return $sent;
    }

    private function usesDeliveringMailer(string $name, array $visited = []): bool
    {
        $mailer = config('mail.mailers.'.$name);
        if (in_array($name, $visited, true) || in_array($mailer['transport'] ?? null, ['array', 'log', null], true)) {
            return false;
        }
        if (! in_array($mailer['transport'], ['failover', 'roundrobin'], true)) {
            return true;
        }

        $members = $mailer['mailers'] ?? [];

        return $members !== [] && collect($members)->every(fn ($member) => $this->usesDeliveringMailer($member, [...$visited, $name]));
    }

    private function deliverToOwner(Builder $due, int $userId, Carbon $now): bool
    {
        $deliveryId = (string) Str::uuid();
        $claimed = DB::transaction(function () use ($due, $userId, $now, $deliveryId) {
            $rows = (clone $due)->where('user_id', $userId)->orderBy('id')->limit(30)->lockForUpdate()->get();
            foreach ($rows as $row) {
                $attempt = $row->mail_attempts + 1;
                $row->update([
                    'mail_attempts' => $attempt,
                    'lease_id' => $deliveryId,
                    'due_at' => $now->copy()->addMinutes($attempt === self::MAX_MAIL_ATTEMPTS ? 360 : 30),
                ]);
            }

            return $rows;
        }, 3);

        $owner = User::find($userId);
        if ($owner && ! filter_var($owner->email, FILTER_VALIDATE_EMAIL) && $claimed->isNotEmpty()) {
            Log::warning('Customer action email recipient address is invalid.', ['user_id' => $userId]);
        }
        $issues = [];
        $included = [];
        foreach ($claimed as $row) {
            $issue = $owner && filter_var($owner->email, FILTER_VALIDATE_EMAIL) && $this->sameClaim($row)->exists()
                ? $this->currentIssue($row) : null;
            if ($issue === null) {
                $this->sameClaim($row)->delete();

                continue;
            }

            $issues[] = $issue;
            $included[] = $row;
        }

        if ($issues === []) {
            return false;
        }

        // Resolve and render before the durable handoff. Failures here can be retried.
        $pending = Mail::to($owner);
        $mail = new CustomerActionRequiredMail($issues, $deliveryId);
        view('emails.customer-action-required', ['issues' => $issues])->render();
        view('emails.customer-action-required-text', ['issues' => $issues])->render();
        if (! app()->environment('testing')) {
            $transport = Mail::mailer()->getSymfonyTransport();
            if ($transport instanceof SmtpTransport) {
                // A connection or authentication failure at this point cannot
                // have delivered this message, so the scheduler can retry it.
                $transport->start();
            }
        }

        $ready = DB::transaction(function () use ($included): bool {
            foreach ($included as $row) {
                if (! $this->sameClaim($row)->whereNull('sending_at')->lockForUpdate()->first()) {
                    return false;
                }
            }
            foreach ($included as $row) {
                $this->sameClaim($row)->update(['sending_at' => now()]);
            }

            return true;
        }, 3);
        if (! $ready) {
            return false;
        }

        // Once the transport starts, a crash or exception may mean it accepted the
        // message. Keep the marker until we can positively confirm the outcome.
        $result = $pending->send($mail);
        DB::transaction(function () use ($included, $result): void {
            foreach ($included as $row) {
                $this->sameClaim($row)->update($result === null
                    ? ['sending_at' => null]
                    : ['sent_at' => now(), 'due_at' => null, 'lease_id' => null, 'sending_at' => null]);
            }
        }, 3);

        return $result !== null;
    }

    private function recordPublishing(PublishingSetting $settings, int $siteId, string $operation, Reason $reason, array $revisions): void
    {
        $revision = $this->publishingRevision($settings, $siteId, $operation);
        if ($revision !== null && $revision === ($revisions[$operation] ?? null)) {
            $this->record((int) $settings->user_id, $siteId, $operation, $reason, $revision, 2);
        }
    }

    private function record(int $userId, int $siteId, string $operation, Reason $reason, string $revision, int $threshold): void
    {
        if ($userId < 1) {
            return;
        }

        DB::transaction(function () use ($userId, $siteId, $operation, $reason, $revision, $threshold): void {
            $now = now();
            $key = ['user_id' => $userId, 'site_id' => $siteId, 'operation' => $operation];
            CustomerActionAlert::query()->insertOrIgnore($key + [
                'reason' => $reason->value, 'revision' => $revision,
                'last_failed_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);

            $row = CustomerActionAlert::where($key)->lockForUpdate()->firstOrFail();
            if ($row->revision !== $revision || $row->reason !== $reason->value) {
                $row->fill(['reason' => $reason->value, 'revision' => $revision, 'failures' => 0, 'mail_attempts' => 0, 'lease_id' => null, 'due_at' => null, 'sent_at' => null, 'last_counted_at' => null, 'sending_at' => null]);
            }

            if ($row->sent_at === null && $row->sending_at === null && $row->mail_attempts >= self::MAX_MAIL_ATTEMPTS && $row->due_at?->lte($now)) {
                $row->fill(['mail_attempts' => 0, 'lease_id' => null, 'due_at' => null]);
            }

            if ($row->last_counted_at === null || $row->last_counted_at->lte($now->copy()->subMinutes(self::MINUTES_BETWEEN_PUBLISH_FAILURES))) {
                $row->failures = min($threshold, $row->failures + 1);
                $row->last_counted_at = $now;
            }
            $row->last_failed_at = $now;
            if ($row->failures >= $threshold && $row->sent_at === null && $row->due_at === null) {
                $row->due_at = $now;
            }
            $row->save();
        }, 3);
    }

    private function currentIssue(CustomerActionAlert $row): ?array
    {
        $reason = Reason::tryFrom($row->reason);
        if ($reason === null || $row->last_failed_at->lt(now()->subDays(7))) {
            return null;
        }

        $site = $row->site_id ? GscSite::where('user_id', $row->user_id)->whereKey($row->site_id)->first() : null;
        if ($row->site_id && ! $site?->is_active) {
            return null;
        }

        if ($row->operation === self::GENERATION) {
            if (! $site || (! $site->auto_content_enabled && ! $site->agent_enabled)
                || $this->generationCanUseLocalWork($site) || $this->googleRevision($site) !== $row->revision
                || $this->googleBlocker($site, $row->revision) !== $reason) {
                return null;
            }
        } else {
            $settings = PublishingSetting::where('user_id', $row->user_id)->first();
            if (! $settings?->auto_publish_enabled || $this->publishingRevision($settings, (int) $row->site_id, $row->operation) !== $row->revision) {
                return null;
            }
        }

        return $this->message($reason, $row->operation, $site);
    }

    private function generationCanUseLocalWork(GscSite $site): bool
    {
        if (GscKeywordMetric::where('site_id', $site->id)->where('impressions', '>', 0)
            ->when($site->keywords_updated_at, fn (Builder $query, $watermark) => $query->where('imported_at', '>=', $watermark))
            ->exists()) {
            return true;
        }

        if ($site->auto_content_enabled) {
            return SeoKeyword::forScheduledGeneration($site)->exists();
        }

        return SeoKeyword::forAgentGrouping($site)->exists()
            || SeoKeywordGroup::where('user_id', $site->user_id)->where('site_id', $site->id)->where('status', 'new')->exists()
            || SeoContentBrief::awaitingGeneration($site)->exists();
    }

    private function googleBlocker(GscSite $site, string $revision): ?Reason
    {
        $token = $site->googleOauthToken;
        if ($token && (int) $token->user_id !== (int) $site->user_id) {
            Log::error('Search Console connection ownership mismatch.', ['site_id' => $site->id]);

            return null;
        }

        if (! $token || (blank($token->refresh_token) && $token->expires_at?->isPast())) {
            return Reason::GoogleReconnect;
        }

        $scopes = preg_split('/\s+/', trim((string) $token->scope), flags: PREG_SPLIT_NO_EMPTY);
        if ($scopes && ! array_intersect($scopes, ['https://www.googleapis.com/auth/webmasters.readonly', 'https://www.googleapis.com/auth/webmasters'])) {
            return Reason::GoogleReconnect;
        }

        $outcomes = SeoAuditLog::where('user_id', $site->user_id)->where('site_id', $site->id)
            ->whereIn('action', ['gsc_import_finished', 'gsc_import_failed'])
            ->where('created_at', '>=', now()->subDays(7))
            ->latest('id')->limit(2)->get();
        $last = $outcomes->first();

        if ($last?->action !== 'gsc_import_failed' || ($last->context['connection_revision'] ?? null) !== $revision) {
            return null;
        }

        $reason = match ($last->context['customer_action'] ?? null) {
            Reason::GoogleReconnect->value => Reason::GoogleReconnect,
            Reason::GooglePropertyAccess->value => Reason::GooglePropertyAccess,
            default => null,
        };
        if ($reason === Reason::GooglePropertyAccess) {
            $previous = $outcomes->get(1);
            if ($previous?->action !== 'gsc_import_failed' || ($previous->context['connection_revision'] ?? null) !== $revision
                || ($previous->context['customer_action'] ?? null) !== $reason->value
                || $previous->created_at->gt($last->created_at->copy()->subMinutes(20))) {
                return null;
            }
        }

        return $reason;
    }

    private function publishingRevision(PublishingSetting $settings, int $siteId, string $operation): ?string
    {
        $draft = new SeoContentDraft(['user_id' => $settings->user_id, 'site_id' => $siteId ?: null]);
        $channels = app(ContentPublishingService::class)->orderedAutomaticChannels($settings, $draft);

        return $this->publishingRevisions($draft, $settings, $channels)[$operation] ?? null;
    }

    private function destinationSettings(PublishingSetting $settings, int $siteId, string $channel): array
    {
        return match ($channel) {
            'wordpress_webhook' => [$settings->wordpress_webhook_url, $settings->wordpress_webhook_secret, $settings->wordpress_post_author, $settings->wordpress_post_status],
            'general_webhook' => [$settings->general_webhook_url, $settings->general_webhook_secret],
            'wordpress_email' => [$settings->wordpress_email],
            'wix', 'mono_blog', 'mono_site' => SitePublishingConnection::where('site_id', $siteId)
                ->where('user_id', $settings->user_id)->where('is_enabled', true)
                ->whereIn('provider', $channel === 'mono_blog' ? ['mono_blog', 'mono'] : [$channel])
                ->orderBy('id')->get()->map(fn (SitePublishingConnection $connection) => [$connection->id, $connection->credentials, $connection->settings])->all(),
            default => [],
        };
    }

    private function revision(array $values): string
    {
        return hash_hmac('sha256', json_encode($values, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    private function forScope(int $userId, int $siteId): Builder
    {
        return CustomerActionAlert::where('user_id', $userId)->where('site_id', $siteId);
    }

    private function sameClaim(CustomerActionAlert $row): Builder
    {
        return CustomerActionAlert::whereKey($row->id)->where('lease_id', $row->lease_id)->whereNull('sent_at');
    }

    private function message(Reason $reason, string $operation, ?GscSite $site): array
    {
        $provider = match ($operation) {
            'publish:wordpress_webhook' => 'WordPress webhook',
            'publish:general_webhook' => 'website webhook',
            'publish:wordpress_email' => 'WordPress post by email',
            'publish:wix' => 'Wix Blog',
            'publish:mono_blog' => 'Mono Blog',
            'publish:mono_site' => 'Mono Quick Creator',
            default => 'publishing method',
        };

        [$title, $detail] = match ($reason) {
            Reason::GoogleReconnect => ['Reconnect Google Search Console', 'SEO AI could not start an article because it needs new keyword data and the Google connection needs attention. Open Google Connections, connect an account with access to this site, and approve Search Console access.'],
            Reason::GooglePropertyAccess => ['Restore Search Console property access', 'SEO AI needs new keyword data for this site. Ask a Search Console property owner to grant access to the connected Google account, or connect a Google account that already has access.'],
            Reason::PublishingMissing => ['Set up automatic publishing', 'SEO AI prepared articles but found no publishing destination on more than one run. Open Publishing Settings and enable a publishing method for this site.'],
            Reason::PublishingDestination => ['Check your '.$provider.' settings', 'The '.$provider.' could not accept delivery on more than one attempt. Open Publishing Settings, verify the destination, credentials and publishing permissions, then use Test Connection if available.'],
            Reason::WordPressAuthor => ['Set the WordPress author', 'Open Publishing Settings and enter the ID or email of an existing WordPress user allowed to author posts on this site.'],
            Reason::WordPressAction => ['Allow WordPress to create posts', 'In WordPress, open WP Webhooks → Receive Data, verify the destination URL and key, and allow the Create post action. Save the connection in SEO AI Publishing Settings.'],
        };

        $google = $operation === self::GENERATION;
        $siteUrl = $site?->site_url ?? '';
        $host = str_starts_with($siteUrl, 'sc-domain:') ? substr($siteUrl, strlen('sc-domain:')) : parse_url($siteUrl, PHP_URL_HOST);

        return [
            'title' => $title, 'detail' => $detail,
            'url' => url($google ? '/admin/google-oauth-tokens' : '/admin/settings/publishing'),
            'button' => $google ? 'Open Google Connections' : 'Open Publishing Settings',
            'site' => is_string($host) && preg_match('/\A[a-z0-9.-]{1,253}\z/i', $host) ? $host : null,
        ];
    }
}
