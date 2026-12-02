<?php

namespace App\Services;

use App\Exceptions\PublicationInProgress;
use App\Exceptions\PublishingConfigurationRequired;
use App\Jobs\RetryCustomerPublicationJob;
use App\Models\ContentPublicationAttempt;
use App\Models\PublishingSetting;
use App\Models\SeoAuditLog;
use App\Models\SeoContentDraft;
use App\Models\SitePublishingConnection;
use App\Support\CustomerActionReason;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class ContentPublishingService
{
    public function __construct(
        protected WixPublishingService $wix,
        protected MonoPublishingService $monoBlog,
        protected MonoQuickCreatorService $monoSite,
        protected PublicationRetryPolicy $retryPolicy,
    ) {}

    /**
     * Automatically deliver a newly generated article using the user's
     * configured priority and delivery behavior.
     *
     * @return array{
     *     attempted: array<int, string>,
     *     succeeded: array<int, string>,
     *     failed: array<string, string>,
     *     customer_configuration_blocked: bool
     * }
     */
    public function publishAutomatically(SeoContentDraft $draft, ?int $recoveryVersion = null, ?string $recoveryFingerprint = null): array
    {
        $draft->refresh();
        $draft->loadMissing('group.site');
        $draft->site_id ??= $draft->group?->site_id;

        $settings = PublishingSetting::where('user_id', $draft->user_id)->first();
        $result = [
            'attempted' => [],
            'succeeded' => [],
            'failed' => [],
            'customer_configuration_blocked' => false,
        ];

        if ($recoveryVersion !== null && (max(1, (int) $draft->content_version) !== $recoveryVersion
            || $this->requestFingerprint($draft, 'automatic-recovery') !== $recoveryFingerprint)) {
            return $result;
        }

        if ($draft->site_id && ! $draft->site()->where('user_id', $draft->user_id)->exists()) {
            return $result;
        }

        // Automatic delivery is only allowed after the AI review explicitly
        // approves the article. This also makes retries idempotent once a
        // successful channel has marked the article as published.
        if (! $settings || ! $this->retryPolicy->canRun(
            $draft->status,
            (bool) $settings->auto_publish_enabled,
            (bool) $settings->auto_publish_multiple_channels,
        )) {
            return $result;
        }

        $channels = $this->orderedAutomaticChannels($settings, $draft);
        $configuredChannels = $channels;
        $customerIssues = [];
        $alerts = app(CustomerActionAlerts::class);
        $alertRevisions = rescue(fn () => $alerts->publishingRevisions($draft, $settings, $configuredChannels), []);

        if ($settings->auto_publish_multiple_channels) {
            $successfulChannels = ContentPublicationAttempt::query()
                ->where('seo_content_draft_id', $draft->id)
                ->where('content_version', max(1, (int) $draft->content_version))
                ->where('status', 'succeeded')
                ->pluck('channel')
                ->all();
            $channels = $this->retryPolicy->pendingChannels($channels, $successfulChannels, true);
        }

        foreach ($channels as $channel) {
            $result['attempted'][] = $channel;

            try {
                $this->publish($draft, $channel, $recoveryVersion, $recoveryFingerprint);
                $result['succeeded'][] = $channel;

                if (! $settings->auto_publish_multiple_channels) {
                    break;
                }
            } catch (Throwable $exception) {
                $result['failed'][$channel] = $exception->getMessage();
                if ($exception instanceof PublishingConfigurationRequired) {
                    $customerIssues[$channel] = $exception->reason;
                } elseif ($recoveryVersion !== null) {
                    break;
                }

                if ($exception instanceof PublicationInProgress && ! $settings->auto_publish_multiple_channels) {
                    break;
                }
            }
        }

        $allFailuresActionable = $customerIssues !== [] && count($customerIssues) === count($result['failed']);
        $result['customer_configuration_blocked'] = ($settings->auto_publish_multiple_channels || $result['succeeded'] === [])
            && ($allFailuresActionable || ($configuredChannels === [] && ! $settings->content_api_enabled));

        rescue(fn () => $alerts->publicationResult(
            $draft, $settings, $configuredChannels, $result['succeeded'], array_keys($result['failed']), $customerIssues, $alertRevisions,
            $allFailuresActionable,
        ));

        $queue = config('queue.default');
        if ($recoveryVersion === null && $result['customer_configuration_blocked']
            && ! in_array(config("queue.connections.{$queue}.driver"), [null, 'sync', 'null', 'deferred', 'background'], true)) {
            rescue(function () use ($draft): void {
                RetryCustomerPublicationJob::dispatch($draft->id, max(1, (int) $draft->content_version), $this->requestFingerprint($draft, 'automatic-recovery'))
                    ->delay(now()->addMinutes(30));
            });
        }

        return $result;
    }

    /**
     * @return array{message: string, published_url: ?string, external_id?: ?string, already_delivered?: bool}
     */
    public function publish(SeoContentDraft $draft, string $channel, ?int $recoveryVersion = null, ?string $recoveryFingerprint = null): array
    {
        $draft->loadMissing(['brief', 'site', 'group.site']);
        $draft->site_id ??= $draft->group?->site_id;

        $settings = PublishingSetting::where('user_id', $draft->user_id)->first();

        if (! $settings) {
            throw new RuntimeException('Publishing Settings have not been configured.');
        }

        $alerts = app(CustomerActionAlerts::class);
        $alertRevisions = rescue(fn () => $alerts->publishingRevisions($draft, $settings, $this->orderedAutomaticChannels($settings, $draft)), []);

        $version = max(1, (int) $draft->content_version);
        $fingerprint = $this->requestFingerprint($draft, $channel);
        [$attempt, $claimed] = DB::transaction(function () use ($draft, $channel, $version, $fingerprint, $recoveryVersion, $recoveryFingerprint, $settings): array {
            // Every sender takes the same draft lock before claiming an attempt. The
            // recovery check and its claim must see the same publication ledger.
            $current = SeoContentDraft::query()->whereKey($draft->id)->lockForUpdate()->firstOrFail();
            if (max(1, (int) $current->content_version) !== $version) {
                throw new PublicationInProgress('The article changed while this delivery was being prepared.');
            }

            $attempts = $current->publicationAttempts()->where('content_version', $version);
            if ($recoveryVersion !== null && ($version !== $recoveryVersion
                || $this->requestFingerprint($current, 'automatic-recovery') !== $recoveryFingerprint
                || ! $this->retryPolicy->canRun($current->status, (bool) $settings->auto_publish_enabled, (bool) $settings->auto_publish_multiple_channels)
                || ($draft->site_id && ! $draft->site()->where('user_id', $draft->user_id)->where('is_active', true)->exists())
                || (clone $attempts)->blockingCustomerRecovery((bool) $settings->auto_publish_multiple_channels)->exists())) {
                throw new PublicationInProgress('The saved publication attempts no longer support an automatic retry.');
            }
            if (! $settings->auto_publish_multiple_channels && (clone $attempts)->where('status', 'processing')->exists()) {
                throw new PublicationInProgress('Delivery is already in progress or its outcome is unconfirmed. Check the destination before retrying.');
            }

            $attempt = $attempts->firstOrCreate(['channel' => $channel, 'content_version' => $version], [
                'user_id' => $draft->user_id, 'site_id' => $draft->site_id, 'status' => 'pending', 'request_fingerprint' => $fingerprint,
            ]);
            $claimed = ContentPublicationAttempt::whereKey($attempt->id)->whereIn('status', ['pending', 'failed'])->update([
                'status' => 'processing', 'request_fingerprint' => $fingerprint, 'error' => null,
                'customer_action_reason' => null, 'attempted_at' => now(),
            ]);

            return [$attempt, $claimed];
        }, 3);

        if ($claimed === 0) {
            $attempt->refresh();
            if ($attempt->status !== 'succeeded') {
                throw new PublicationInProgress('Delivery is already in progress or its outcome is unconfirmed. Check the destination before retrying.');
            }

            return [
                'message' => 'This article version was already delivered through this method.',
                'published_url' => $attempt->external_url,
                'external_id' => $attempt->external_id,
                'already_delivered' => true,
            ];
        }

        $attempt->refresh();

        try {
            $result = match ($channel) {
                'general_webhook' => $this->publishToGeneralWebhook($draft, $settings),
                'wordpress_webhook' => $this->publishToWordPressWebhook($draft, $settings),
                'wordpress_email' => $this->publishToWordPressEmail($draft, $settings),
                'wix' => $this->publishToWix($draft),
                'mono', 'mono_blog' => $this->publishToMonoBlog($draft),
                'mono_site' => $this->publishToMonoSite($draft),
                default => throw new RuntimeException('Unknown publishing method.'),
            };
        } catch (PublicationInProgress $exception) {
            rescue(fn () => $alerts->publicationUncertain($draft, $channel, $alertRevisions));
            throw $this->unconfirmedDelivery($attempt, $exception->getMessage(), $exception);
        } catch (ConnectionException $exception) {
            rescue(fn () => $alerts->publicationUncertain($draft, $channel, $alertRevisions));
            throw $this->unconfirmedDelivery($attempt, 'The destination did not confirm delivery. Check for the article before retrying.', $exception);
        } catch (Throwable $exception) {
            if (! $exception instanceof PublishingConfigurationRequired) {
                rescue(fn () => $alerts->publicationUncertain($draft, $channel, $alertRevisions));
            }
            $attempt->update([
                'status' => 'failed',
                'error' => str($exception->getMessage())->limit(5000, ''),
                'customer_action_reason' => $exception instanceof PublishingConfigurationRequired ? $exception->reason->value : null,
            ]);
            SeoAuditLog::create([
                'user_id' => $draft->user_id,
                'site_id' => $draft->site_id,
                'entity_type' => 'content_publishing',
                'entity_id' => $draft->id,
                'action' => 'content_delivery_failed',
                'message' => $exception->getMessage(),
                'context' => ['channel' => $channel, 'content_version' => $version],
            ]);

            throw $exception;
        }

        // If saving the receipt fails after remote delivery, keep the attempt
        // in processing. Creating another remote post would risk a duplicate.
        try {
            DB::transaction(function () use ($attempt, $draft, $result, $channel, $fingerprint, $version): void {
                $current = SeoContentDraft::query()->whereKey($draft->id)->lockForUpdate()->firstOrFail();
                $attempt->update([
                    'status' => 'succeeded',
                    'external_id' => $result['external_id'] ?? null,
                    'external_url' => $result['published_url'] ?? null,
                    'error' => null,
                    'succeeded_at' => now(),
                ]);

                $currentVersion = max(1, (int) $current->content_version);
                if ($currentVersion !== $version) {
                    return;
                }
                if ($this->requestFingerprint($current, $channel) !== $fingerprint) {
                    // The receipt belongs to the content sent, not the later edit.
                    $current->update(['content_version' => $version + 1]);

                    return;
                }
                $current->update([
                    'status' => 'published',
                    'published_url' => $result['published_url'] ?? $current->published_url,
                    'published_at' => now(),
                ]);
            });
        } catch (Throwable $exception) {
            rescue(fn () => $alerts->publicationUncertain($draft, $channel, $alertRevisions));
            throw $this->unconfirmedDelivery($attempt, 'The destination accepted delivery, but the receipt could not be saved. Check the destination before retrying.', $exception);
        }

        rescue(function () use ($draft, $channel, $version, $result): void {
            SeoAuditLog::create([
                'user_id' => $draft->user_id,
                'site_id' => $draft->site_id,
                'entity_type' => 'content_publishing',
                'entity_id' => $draft->id,
                'action' => 'content_delivered',
                'message' => $result['message'],
                'context' => [
                    'channel' => $channel,
                    'content_version' => $version,
                    'published_url' => $result['published_url'],
                    'warning' => $result['warning'] ?? null,
                ],
            ]);
        });
        rescue(fn () => $alerts->publicationSucceeded($draft, $channel, $alertRevisions));

        return $result;
    }

    private function unconfirmedDelivery(ContentPublicationAttempt $attempt, string $message, Throwable $cause): PublicationInProgress
    {
        rescue(function () use ($attempt, $message): void {
            $updated = ContentPublicationAttempt::whereKey($attempt->id)
                ->where('status', 'processing')
                ->update(['error' => $message]);

            if ($updated > 0) {
                SeoAuditLog::create([
                    'user_id' => $attempt->user_id,
                    'site_id' => $attempt->site_id,
                    'entity_type' => 'content_publishing',
                    'entity_id' => $attempt->seo_content_draft_id,
                    'action' => 'content_delivery_unconfirmed',
                    'message' => $message,
                    'context' => ['channel' => $attempt->channel, 'content_version' => $attempt->content_version],
                ]);
            }
        });

        return new PublicationInProgress($message, previous: $cause);
    }

    public function reconcileUnconfirmed(int $attemptId, ?string $externalId, ?string $url, bool $confirmedAbsent): void
    {
        if ($confirmedAbsent === ($externalId !== null || $url !== null)
            || ($externalId !== null && strlen($externalId) > 255)
            || ($url !== null && (! filter_var($url, FILTER_VALIDATE_URL) || ! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)))) {
            throw new InvalidArgumentException('Provide either a verified destination receipt or --confirmed-absent.');
        }

        $snapshot = ContentPublicationAttempt::find($attemptId);
        if (! $snapshot) {
            throw new InvalidArgumentException('Publication attempt was not found.');
        }

        DB::transaction(function () use ($attemptId, $snapshot, $externalId, $url, $confirmedAbsent): void {
            $draft = SeoContentDraft::whereKey($snapshot->seo_content_draft_id)->lockForUpdate()->first();
            $attempt = ContentPublicationAttempt::whereKey($attemptId)->lockForUpdate()->first();
            if (! $draft || ! $attempt || $attempt->status !== 'processing' || ! $attempt->attempted_at
                || $attempt->attempted_at->gt(now()->subHour()) || (int) $attempt->user_id !== (int) $draft->user_id) {
                throw new InvalidArgumentException('Only an unconfirmed attempt at least one hour old can be reconciled.');
            }

            $attempt->update([
                'status' => $confirmedAbsent ? 'failed' : 'succeeded',
                'customer_action_reason' => null,
                'external_id' => $confirmedAbsent ? null : ($externalId ?? $attempt->external_id),
                'external_url' => $confirmedAbsent ? null : ($url ?? $attempt->external_url),
                'error' => $confirmedAbsent ? 'Operator verified that there was no publication at the destination.' : null,
                'succeeded_at' => $confirmedAbsent ? null : now(),
            ]);

            if (! $confirmedAbsent && max(1, (int) $draft->content_version) === $attempt->content_version) {
                if ($this->requestFingerprint($draft, $attempt->channel) === $attempt->request_fingerprint) {
                    $draft->update(['status' => 'published', 'published_url' => $url ?? $draft->published_url, 'published_at' => now()]);
                } else {
                    // The attempt confirms the old content only.
                    $draft->update(['content_version' => $attempt->content_version + 1]);
                }
            }

            SeoAuditLog::create([
                'user_id' => $attempt->user_id, 'site_id' => $attempt->site_id, 'entity_type' => 'content_publishing',
                'entity_id' => $draft->id, 'action' => 'content_delivery_reconciled',
                'message' => $confirmedAbsent ? 'The destination was checked and the article was not found.' : 'The article was confirmed at the destination.',
                'context' => ['attempt_id' => $attemptId, 'status' => $attempt->status],
            ]);
        }, 3);
    }

    /**
     * @return array<string, string>
     */
    public static function availableChannels(PublishingSetting $settings, ?SeoContentDraft $draft = null): array
    {
        $channels = [];

        if ($settings->general_webhook_enabled && filled($settings->general_webhook_url)) {
            $channels['general_webhook'] = '🌐 General Website Webhook';
        }

        if ($settings->wordpress_webhook_enabled && filled($settings->wordpress_webhook_url)) {
            $channels['wordpress_webhook'] = '⚡ WordPress Webhook (Direct API)';
        }

        if ($settings->wordpress_email_enabled && filled($settings->wordpress_email)) {
            $channels['wordpress_email'] = '✉️ WordPress Post by Email';
        }

        if ($draft?->site_id && SitePublishingConnection::query()
            ->where('user_id', $draft->user_id)
            ->where('site_id', $draft->site_id)
            ->where('provider', 'wix')
            ->where('is_enabled', true)
            ->exists()) {
            $channels['wix'] = '✨ Wix Blog';
        }

        if ($draft?->site_id && SitePublishingConnection::query()
            ->where('user_id', $draft->user_id)
            ->where('site_id', $draft->site_id)
            ->whereIn('provider', ['mono', 'mono_blog'])
            ->where('is_enabled', true)
            ->exists()) {
            $channels['mono_blog'] = '📝 Mono Blog (SiteAPI)';
        }

        if ($draft?->site_id && SitePublishingConnection::query()
            ->where('user_id', $draft->user_id)
            ->where('site_id', $draft->site_id)
            ->where('provider', 'mono_site')
            ->where('is_enabled', true)
            ->exists()) {
            $channels['mono_site'] = '🏗️ Mono Site (Quick Creator)';
        }

        return $channels;
    }

    /**
     * @return array<int, string>
     */
    public function orderedAutomaticChannels(PublishingSetting $settings, ?SeoContentDraft $draft = null): array
    {
        $priorities = [
            'wordpress_email' => (int) ($settings->wordpress_email_priority ?: 10),
            'wordpress_webhook' => (int) ($settings->wordpress_webhook_priority ?: 20),
            'general_webhook' => (int) ($settings->general_webhook_priority ?: 30),
        ];
        $channels = array_keys(self::availableChannels($settings, $draft));

        if (in_array('mono_blog', $channels, true) || in_array('mono', $channels, true)) {
            $key = in_array('mono_blog', $channels, true) ? 'mono_blog' : 'mono';
            $priorities[$key] = (int) SitePublishingConnection::query()
                ->where('user_id', $draft->user_id)
                ->where('site_id', $draft->site_id)
                ->whereIn('provider', ['mono', 'mono_blog'])
                ->value('priority') ?: 50;
        }

        if (in_array('mono_site', $channels, true)) {
            $priorities['mono_site'] = (int) SitePublishingConnection::query()
                ->where('user_id', $draft->user_id)
                ->where('site_id', $draft->site_id)
                ->where('provider', 'mono_site')
                ->value('priority') ?: 60;
        }

        if (in_array('wix', $channels, true)) {
            $priorities['wix'] = (int) SitePublishingConnection::query()
                ->where('user_id', $draft->user_id)
                ->where('site_id', $draft->site_id)
                ->where('provider', 'wix')
                ->value('priority') ?: 40;
        }

        usort(
            $channels,
            fn (string $left, string $right): int => [$priorities[$left], $left] <=> [$priorities[$right], $right],
        );

        return $channels;
    }

    /**
     * @return array{message: string, published_url: ?string}
     */
    private function publishToGeneralWebhook(SeoContentDraft $draft, PublishingSetting $settings): array
    {
        if (! $settings->general_webhook_enabled || blank($settings->general_webhook_url)) {
            throw new RuntimeException('The general website webhook is not enabled.');
        }

        $payload = [
            'event' => 'content.ready',
            'sent_at' => now()->toIso8601String(),
            'article' => $this->articlePayload($draft),
        ];

        $response = $this->postWebhook(
            $settings->general_webhook_url,
            $payload,
            $settings->general_webhook_secret,
            $draft,
        );

        return [
            'message' => 'Content sent to the general website webhook.',
            'published_url' => $this->publishedUrlFromResponse($response),
        ];
    }

    /**
     * @return array{message: string, published_url: ?string}
     */
    private function publishToWordPressWebhook(SeoContentDraft $draft, PublishingSetting $settings): array
    {
        if (! $settings->wordpress_webhook_enabled || blank($settings->wordpress_webhook_url)) {
            throw new RuntimeException('The WordPress webhook is not enabled.');
        }

        $payload = [
            'event' => 'wordpress.create_post',
            'post_title' => $draft->title,
            'post_name' => $draft->slug,
            'post_content' => $draft->html,
            'post_status' => $settings->wordpress_post_status,
            'meta_title' => $draft->meta_title,
            'meta_description' => $draft->meta_description,
            'primary_keyword' => $draft->brief?->primary_keyword,
            'language' => $draft->language,
            'source_article_id' => $draft->id,
            'content_version' => max(1, (int) $draft->content_version),
            'site_id' => $draft->site?->id ?? $draft->group?->site?->id,
            'source_url' => $draft->source_url,
            'featured_image' => $this->featuredImagePayload($draft),
        ];

        parse_str((string) parse_url($settings->wordpress_webhook_url, PHP_URL_QUERY), $query);
        $isWpWebhooks = isset($query['wpwhpro_action']);
        $imageWarning = null;

        if ($isWpWebhooks) {
            if (blank($settings->wordpress_post_author)) {
                throw new PublishingConfigurationRequired('Set the WordPress author ID or email in Publishing Settings before publishing.', CustomerActionReason::WordPressAuthor);
            }

            $payload['action'] = 'create_post';
            $payload['post_type'] = 'post';
            $author = trim(preg_replace('/^author\s*=\s*/i', '', trim($settings->wordpress_post_author)));
            if (! (ctype_digit($author) && (int) $author > 0) && ! filter_var($author, FILTER_VALIDATE_EMAIL)) {
                throw new PublishingConfigurationRequired('WordPress author must be a positive user ID (2 or author=2) or an existing WordPress user email.', CustomerActionReason::WordPressAuthor);
            }
            $payload['post_author'] = $author;

            if ($image = $this->featuredImagePayload($draft)) {
                try {
                    $imageResponse = $this->postWebhook(
                        $settings->wordpress_webhook_url,
                        [
                            'event' => 'wordpress.create_url_attachment',
                            'action' => 'create_url_attachment',
                            'url' => $image['url'],
                            'attachment_image_alt' => $image['alt'],
                            'attachment_title' => $draft->title,
                        ],
                        $settings->wordpress_webhook_secret,
                        $draft,
                    )->json();

                    $attachmentId = data_get($imageResponse, 'data.attach_id');
                    if (data_get($imageResponse, 'success') !== true || ! is_numeric($attachmentId) || $attachmentId <= 0) {
                        throw new RuntimeException('WordPress image import failed. Enable create_url_attachment in WP Webhooks Pro and ensure the image URL is publicly reachable. '.str(
                            is_string(data_get($imageResponse, 'msg')) ? $imageResponse['msg'] : 'No attachment ID returned.',
                        )->limit(500));
                    }

                    $payload['manage_meta_data'] = json_encode([
                        'update_post_meta' => [['meta_key' => '_thumbnail_id', 'meta_value' => (int) $attachmentId]],
                    ], JSON_THROW_ON_ERROR);
                } catch (Throwable $exception) {
                    // Image delivery is optional. Never block or duplicate the
                    // article because its featured image could not be imported.
                    $imageWarning = 'Article delivered without its featured image. '.str(str_replace(
                        array_filter([$settings->wordpress_webhook_url, $settings->wordpress_webhook_secret]),
                        '[redacted]',
                        $exception->getMessage(),
                    ))->limit(500);
                }
            }
        }

        $response = $this->postWebhook(
            $settings->wordpress_webhook_url,
            $payload,
            $settings->wordpress_webhook_secret,
            $draft,
        );

        $data = $response->json();

        if ($isWpWebhooks && (! is_array($data) || ($data['success'] ?? null) !== true
            || ! is_numeric(data_get($data, 'data.post_id')) || data_get($data, 'data.post_id') <= 0)) {
            if (is_array($data) && ($data['success'] ?? null) === false
                && ($data['msg'] ?? null) === 'It looks like your current webhook call has no action argument defined, it is deactivated or it does not have any action function.') {
                throw new PublishingConfigurationRequired('WP Webhooks did not confirm post creation: allow the Create post action for this webhook.', CustomerActionReason::WordPressAction);
            }

            if (! is_array($data) || ($data['success'] ?? null) !== false) {
                throw new PublicationInProgress('WP Webhooks did not confirm post creation. Check WordPress before retrying.');
            }

            throw new RuntimeException('WP Webhooks did not confirm post creation: '.str(
                is_array($data) && is_string($data['msg'] ?? null)
                    ? $data['msg'] : 'Expected success=true and a positive data.post_id.',
            )->limit(500));
        }

        return [
            'message' => $imageWarning ?? 'Content sent to the WordPress publishing webhook.',
            'warning' => $imageWarning,
            'published_url' => $isWpWebhooks
                ? data_get($data, 'data.permalink') : $this->publishedUrlFromResponse($response),
            'external_id' => $isWpWebhooks ? (string) data_get($data, 'data.post_id') : null,
        ];
    }

    /**
     * @return array{message: string, published_url: null}
     */
    private function publishToWordPressEmail(SeoContentDraft $draft, PublishingSetting $settings): array
    {
        if (! $settings->wordpress_email_enabled || blank($settings->wordpress_email)) {
            throw new RuntimeException('WordPress post-by-email is not enabled.');
        }

        if (! filter_var($settings->wordpress_email, FILTER_VALIDATE_EMAIL)) {
            throw new PublishingConfigurationRequired('Set a valid WordPress post-by-email destination address.');
        }

        $html = $draft->featured_image_status === 'ready' && $draft->featured_image_url
            ? '<p><img src="'.e($draft->featured_image_url).'" alt="'.e($draft->featured_image_alt ?: $draft->title).'" /></p>'.$draft->html
            : $draft->html;

        Mail::html($html, function ($message) use ($draft, $settings): void {
            $message
                ->to($settings->wordpress_email)
                ->subject($draft->title);
        });

        return [
            'message' => "Content emailed to {$settings->wordpress_email} for WordPress publishing.",
            'published_url' => null,
        ];
    }

    private function postWebhook(
        string $url,
        array $payload,
        ?string $secret,
        SeoContentDraft $draft,
    ): Response {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers = [
            'Accept' => 'application/json',
            'X-SEOAI-Event' => $payload['event'],
            'X-SEOAI-Idempotency-Key' => 'article-'.$draft->id.'-v'.max(1, (int) $draft->content_version)
                .($payload['event'] === 'wordpress.create_url_attachment' ? '-image' : ''),
        ];

        if (filled($secret)) {
            $headers['X-SEOAI-Signature'] = 'sha256='.hash_hmac('sha256', $json, $secret);
        }

        $response = Http::timeout(30)
            ->withHeaders($headers)
            ->withBody($json, 'application/json')
            ->post($url);

        if (! $response->successful()) {
            $reason = $response->json('code');
            if (in_array($response->status(), [401, 403], true)
                && in_array($reason, ['invalid_api_key', 'invalid_signature', 'rest_forbidden', 'rest_not_logged_in'], true)) {
                throw new PublishingConfigurationRequired("Publishing destination rejected the webhook (HTTP {$response->status()}). Verify its URL, credentials and permissions.");
            }
            if ($response->serverError()) {
                throw new PublicationInProgress('The publishing destination returned a server error without confirming delivery. Check the destination before retrying.');
            }

            throw new RuntimeException(
                "Publishing webhook returned HTTP {$response->status()}: ".str($response->body())->limit(500),
            );
        }

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function articlePayload(SeoContentDraft $draft): array
    {
        return [
            'id' => $draft->id,
            'title' => $draft->title,
            'slug' => $draft->slug,
            'html' => $draft->html,
            'plain_text' => $draft->plain_text ?: strip_tags($draft->html),
            'meta_title' => $draft->meta_title,
            'meta_description' => $draft->meta_description,
            'primary_keyword' => $draft->brief?->primary_keyword,
            'language' => $draft->language,
            'status' => $draft->status,
            'content_version' => max(1, (int) $draft->content_version),
            'site_id' => $draft->site?->id ?? $draft->group?->site?->id,
            'source_url' => $draft->source_url,
            'featured_image' => $this->featuredImagePayload($draft),
            'site' => [
                'id' => $draft->site?->id ?? $draft->group?->site?->id,
                'url' => $draft->site?->site_url ?? $draft->group?->site?->site_url,
                'name' => $draft->site?->name ?? $draft->group?->site?->name,
            ],
            'created_at' => $draft->created_at?->toIso8601String(),
            'updated_at' => $draft->updated_at?->toIso8601String(),
        ];
    }

    private function publishedUrlFromResponse(Response $response): ?string
    {
        $data = $response->json();

        if (! is_array($data)) {
            return null;
        }

        return $data['published_url']
            ?? $data['post_url']
            ?? $data['url']
            ?? $data['link']
            ?? null;
    }

    /**
     * @return array{url: string, alt: string}|null
     */
    private function featuredImagePayload(SeoContentDraft $draft): ?array
    {
        if ($draft->featured_image_status !== 'ready' || blank($draft->featured_image_url)) {
            return null;
        }

        return [
            'url' => $draft->featured_image_url,
            'alt' => $draft->featured_image_alt ?: $draft->title,
        ];
    }

    /**
     * @return array{message: string, published_url: ?string, external_id: string}
     */
    private function publishToWix(SeoContentDraft $draft): array
    {
        $connection = SitePublishingConnection::query()
            ->where('user_id', $draft->user_id)
            ->where('site_id', $draft->site_id)
            ->where('provider', 'wix')
            ->where('is_enabled', true)
            ->first();

        if (! $connection) {
            throw new RuntimeException('Wix publishing is not enabled for this article site.');
        }

        return $this->wix->publish($draft, $connection);
    }

    /**
     * @return array{message: string, published_url: ?string, external_id: string}
     */
    private function publishToMonoBlog(SeoContentDraft $draft): array
    {
        $connection = SitePublishingConnection::query()
            ->where('user_id', $draft->user_id)
            ->where('site_id', $draft->site_id)
            ->whereIn('provider', ['mono', 'mono_blog'])
            ->where('is_enabled', true)
            ->first();

        if (! $connection) {
            throw new RuntimeException('Mono Blog publishing is not enabled for this article site.');
        }

        return $this->monoBlog->publish($draft, $connection);
    }

    /**
     * @return array{message: string, published_url: ?string, external_id: string}
     */
    private function publishToMonoSite(SeoContentDraft $draft): array
    {
        $connection = SitePublishingConnection::query()
            ->where('user_id', $draft->user_id)
            ->where('site_id', $draft->site_id)
            ->where('provider', 'mono_site')
            ->where('is_enabled', true)
            ->first();

        if (! $connection) {
            throw new RuntimeException('Mono Site (Quick Creator) is not enabled for this article site.');
        }

        return $this->monoSite->publish($draft, $connection);
    }

    private function requestFingerprint(SeoContentDraft $draft, string $channel): string
    {
        return hash('sha256', json_encode([
            'draft_id' => $draft->id,
            'version' => max(1, (int) $draft->content_version),
            'channel' => $channel,
            'title' => $draft->title,
            'slug' => $draft->slug,
            'html' => $draft->html,
            'image' => $draft->featured_image_url,
            'image_alt' => $draft->featured_image_alt,
            'meta_title' => $draft->meta_title,
            'meta_description' => $draft->meta_description,
            'language' => $draft->language,
            'source_url' => $draft->source_url,
            'site' => $draft->site_id ?? $draft->group?->site_id,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
