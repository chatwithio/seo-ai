<?php

namespace Tests\Feature;

use App\Exceptions\GoogleReconnectRequired;
use App\Jobs\RetryCustomerPublicationJob;
use App\Models\CustomerActionAlert;
use App\Models\GoogleOauthToken;
use App\Models\GscKeywordMetric;
use App\Models\GscSite;
use App\Models\PublishingSetting;
use App\Models\SeoAuditLog;
use App\Models\SeoContentDraft;
use App\Models\SeoKeyword;
use App\Models\SitePublishingConnection;
use App\Models\User;
use App\Services\ContentPublishingService;
use App\Services\CustomerActionAlerts;
use App\Services\GoogleSearchConsoleService;
use App\Support\CustomerActionReason;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class CustomerActionAlertsTest extends TestCase
{
    use RefreshDatabase;

    public function test_two_definitive_rejections_send_one_actionable_email_to_the_owner(): void
    {
        [$owner, $site, $draft] = $this->fixture();
        Http::fake(['*' => Http::response(['code' => 'invalid_api_key', 'message' => 'secret=do-not-include'], 401)]);
        $publisher = app(ContentPublishingService::class);
        $alerts = app(CustomerActionAlerts::class);

        $publisher->publishAutomatically($draft);
        $this->assertSame(0, $alerts->deliverDue());
        $publisher->publishAutomatically($draft);
        $this->assertSame(0, $alerts->deliverDue());
        $this->travel(21)->minutes();
        $publisher->publishAutomatically($draft);
        $this->artisan('seo:send-customer-action-alerts')->expectsOutput('Customer action emails sent: 1')->assertSuccessful();
        $publisher->publishAutomatically($draft);
        $this->assertSame(0, $alerts->deliverDue());

        $message = $this->messages()->sole()->getOriginalMessage();
        $this->assertSame($owner->email, $message->getTo()[0]->getAddress());
        $this->assertCount(1, $message->getTo());
        foreach ([$message->getHtmlBody(), $message->getTextBody()] as $body) {
            $this->assertStringContainsString('Check your WordPress webhook settings', $body);
            $this->assertStringContainsString('/admin/settings/publishing', $body);
            $this->assertStringContainsString('customer.example', $body);
            $this->assertStringNotContainsString('do-not-include', $body);
            $this->assertStringNotContainsString('private-key', $body);
        }
    }

    public static function nonActionableFailures(): array
    {
        return [[429, 'AI credits exhausted'], [500, 'SQLSTATE and PHP source'], [503, 'Maintenance'], [200, '<html>not a publication receipt</html>'], [401, 'proxy unauthorized'], [403, 'proxy forbidden'], [404, 'proxy not found']];
    }

    #[DataProvider('nonActionableFailures')]
    public function test_internal_temporary_and_ambiguous_replies_never_create_an_email(int $status, string $body): void
    {
        [, , $draft] = $this->fixture();
        Http::fake(['*' => Http::response($body, $status)]);

        app(ContentPublishingService::class)->publishAutomatically($draft);
        app(ContentPublishingService::class)->publishAutomatically($draft);

        $this->assertDatabaseCount('customer_action_alerts', 0);
        $this->assertSame(0, app(CustomerActionAlerts::class)->deliverDue());
        $this->assertCount(0, $this->messages());
    }

    public function test_successful_fallback_and_config_changes_cancel_unnecessary_alerts(): void
    {
        [$owner, , $draft] = $this->fixture();
        Http::fake([
            'https://wordpress.example/*' => Http::response(['code' => 'invalid_api_key'], 403),
            'https://fallback.example/*' => Http::response(['url' => 'https://fallback.example/article']),
        ]);
        $publisher = app(ContentPublishingService::class);
        $alerts = app(CustomerActionAlerts::class);

        $publisher->publishAutomatically($draft);
        $this->travel(21)->minutes();
        $publisher->publishAutomatically($draft);
        $this->assertDatabaseHas('customer_action_alerts', ['failures' => 2]);
        $owner->publishingSetting()->update(['general_webhook_enabled' => true, 'general_webhook_url' => 'https://fallback.example/publish']);
        $outcome = $publisher->publishAutomatically($draft);
        $this->assertSame(['general_webhook'], $outcome['succeeded'], json_encode($outcome));
        $this->assertSame(0, $alerts->deliverDue());

        $draft->update(['status' => 'approved']);
        $owner->publishingSetting()->update(['general_webhook_enabled' => false]);
        $publisher->publishAutomatically($draft);
        $this->travel(21)->minutes();
        $publisher->publishAutomatically($draft);
        $owner->publishingSetting()->update(['wordpress_webhook_url' => 'https://changed.example/?wpwhpro_action=main']);
        $this->assertSame(0, $alerts->deliverDue());
        $this->assertDatabaseCount('customer_action_alerts', 0);
    }

    public function test_confirmed_manual_delivery_cancels_a_pending_automatic_alert(): void
    {
        [, , $draft] = $this->fixture();
        Http::fake(['*' => Http::sequence()
            ->push(['code' => 'invalid_api_key'], 401)
            ->push(['code' => 'invalid_api_key'], 401)
            ->push(['success' => true, 'data' => ['post_id' => 100]])]);
        $publisher = app(ContentPublishingService::class);
        $publisher->publishAutomatically($draft);
        $this->travel(21)->minutes();
        $publisher->publishAutomatically($draft);
        $this->assertDatabaseHas('customer_action_alerts', ['failures' => 2]);

        $publisher->publish($draft, 'wordpress_webhook');

        $this->assertSame(0, app(CustomerActionAlerts::class)->deliverDue());
        $this->assertDatabaseCount('customer_action_alerts', 0);
    }

    public function test_scheduled_generation_with_missing_google_auth_notifies_once(): void
    {
        [$owner, $site] = $this->fixture();
        config(['app.timezone' => 'UTC']);
        $this->travelTo(now('UTC')->setTime(11, 29));
        $owner->publishingSetting()->update(['automation_publish_time' => '11:23']);

        $this->artisan('seo:auto-generate-content --scheduled')->assertSuccessful();
        $alerts = app(CustomerActionAlerts::class);
        $this->assertSame(1, $alerts->deliverDue());
        $alerts->generationCannotStart($site);
        $this->assertSame(0, $alerts->deliverDue());
        $this->assertStringContainsString('Reconnect Google Search Console', $this->messages()->sole()->getOriginalMessage()->getTextBody());
    }

    public function test_legacy_seo_agent_reports_missing_google_access_when_it_has_no_work(): void
    {
        [, $site] = $this->fixture();
        $site->update(['auto_content_enabled' => false, 'agent_enabled' => true]);

        $this->artisan('seo:run-agent', ['site_id' => $site->id])->assertSuccessful();
        $this->assertSame(1, app(CustomerActionAlerts::class)->deliverDue());
    }

    public function test_multichannel_alert_does_not_resend_a_successful_destination(): void
    {
        [$owner, , $draft] = $this->fixture();
        $owner->publishingSetting()->update([
            'auto_publish_multiple_channels' => true, 'general_webhook_enabled' => true, 'general_webhook_url' => 'https://fallback.example/hook',
        ]);
        Http::fake([
            'https://wordpress.example/*' => Http::response(['code' => 'invalid_api_key'], 401),
            'https://fallback.example/*' => Http::response(['url' => 'https://fallback.example/article']),
        ]);
        $publisher = app(ContentPublishingService::class);

        $this->assertSame(['general_webhook'], $publisher->publishAutomatically($draft)['succeeded']);
        $this->travel(21)->minutes();
        $this->assertSame(['wordpress_webhook'], $publisher->publishAutomatically($draft)['attempted']);
        $this->assertSame(1, app(CustomerActionAlerts::class)->deliverDue());
        Http::assertSentCount(3);
    }

    public function test_queued_recovery_resumes_only_the_failed_multichannel_destination(): void
    {
        [$owner, , $draft] = $this->fixture();
        config(['queue.default' => 'database']);
        Queue::fake();
        $owner->publishingSetting()->update([
            'auto_publish_multiple_channels' => true, 'general_webhook_enabled' => true, 'general_webhook_url' => 'https://fallback.example/hook',
        ]);
        Http::fake([
            'https://wordpress.example/*' => Http::sequence()->push(['code' => 'invalid_api_key'], 401)
                ->push(['success' => true, 'data' => ['post_id' => 99]]),
            'https://fallback.example/*' => Http::response(['url' => 'https://fallback.example/article']),
        ]);
        $publisher = app(ContentPublishingService::class);
        $publisher->publishAutomatically($draft);
        $this->assertSame('published', $draft->refresh()->status);
        $owner->publishingSetting()->update(['wordpress_webhook_url' => 'https://wordpress.example/?wpwhpro_action=main&wpwhpro_api_key=fixed']);

        Queue::pushed(RetryCustomerPublicationJob::class)->sole()->handle($publisher);

        $this->assertSame(2, $draft->publicationAttempts()->where('status', 'succeeded')->count());
        Http::assertSentCount(3);
    }

    public function test_import_evidence_is_connection_specific_and_billing_errors_are_ignored(): void
    {
        [, $site] = $this->fixture();
        $token = GoogleOauthToken::create([
            'user_id' => $site->user_id, 'provider' => 'google', 'email' => 'google@example.com',
            'access_token' => 'current-token', 'refresh_token' => 'current-refresh-token',
        ]);
        $site->update(['google_oauth_token_id' => $token->id]);
        $site->refresh();
        $alerts = app(CustomerActionAlerts::class);

        $log = SeoAuditLog::create([
            'user_id' => $site->user_id, 'site_id' => $site->id, 'entity_type' => 'gsc_import',
            'action' => 'gsc_import_failed', 'message' => 'MySQL server error',
        ]);
        $alerts->generationCannotStart($site);
        $this->assertSame(0, $alerts->deliverDue());

        $log->update(['context' => $alerts->googleImportContext($site, CustomerActionReason::GooglePropertyAccess)]);
        $alerts->generationCannotStart($site);
        $this->assertDatabaseCount('customer_action_alerts', 0);
        $this->travel(21)->minutes();
        $log->replicate()->save();
        $alerts->generationCannotStart($site);
        $this->assertDatabaseCount('customer_action_alerts', 1);
        $token->update(['authorization_revision' => '01e2a6df-8703-4de5-a027-7efab6c75fe4']);
        $this->assertSame(0, $alerts->deliverDue());
        $this->assertDatabaseCount('customer_action_alerts', 0);
    }

    public function test_missing_push_destination_does_not_alert_api_only_users(): void
    {
        [$owner, , $draft] = $this->fixture();
        $owner->publishingSetting()->update(['wordpress_webhook_enabled' => false, 'content_api_enabled' => true]);
        $publisher = app(ContentPublishingService::class);
        $publisher->publishAutomatically($draft);
        $this->travel(21)->minutes();
        $publisher->publishAutomatically($draft);
        $this->assertDatabaseCount('customer_action_alerts', 0);

        $owner->publishingSetting()->update(['content_api_enabled' => false]);
        $publisher->publishAutomatically($draft);
        $this->assertSame(0, app(CustomerActionAlerts::class)->deliverDue());
        $this->travel(21)->minutes();
        $publisher->publishAutomatically($draft);
        $this->assertSame(1, app(CustomerActionAlerts::class)->deliverDue());
        $this->assertSame('publishing_missing', CustomerActionAlert::sole()->reason);
    }

    public function test_shared_provider_credential_does_not_trigger_customer_email(): void
    {
        [$owner, $site, $draft] = $this->fixture();
        $owner->publishingSetting()->update(['wordpress_webhook_enabled' => false]);
        config(['services.mono.token' => 'server-only', 'services.mono.template_id' => 10]);
        $connection = SitePublishingConnection::create([
            'user_id' => $owner->id, 'site_id' => $site->id, 'provider' => 'mono_site',
            'is_enabled' => true, 'credentials' => [], 'settings' => ['base_url' => 'https://mono.example/api'],
        ]);
        Http::fake(['*' => Http::response(['code' => 'invalid_token'], 401)]);
        $publisher = app(ContentPublishingService::class);
        $publisher->publishAutomatically($draft);
        $this->travel(21)->minutes();
        $publisher->publishAutomatically($draft);
        $this->assertDatabaseCount('customer_action_alerts', 0);

        $connection->update(['credentials' => ['api_token' => 'customer-configured']]);
        $publisher->publishAutomatically($draft);
        $this->travel(21)->minutes();
        $publisher->publishAutomatically($draft);
        $this->assertSame('publishing_destination', CustomerActionAlert::sole()->reason);
    }

    public function test_customer_mail_transport_failure_is_retried_without_duplicate_delivery(): void
    {
        [, $site] = $this->fixture();
        $alerts = app(CustomerActionAlerts::class);
        $alerts->generationCannotStart($site);
        $mailer = Mail::getFacadeRoot();
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('SMTP failure'));

        $this->assertSame(0, $alerts->deliverDue());
        Mail::swap($mailer);
        $this->assertSame(0, $alerts->deliverDue());
        $this->travel(31)->minutes();
        $this->assertSame(1, $alerts->deliverDue());
        $this->assertSame(0, $alerts->deliverDue());
        $this->assertCount(1, $this->messages());
    }

    public function test_ambiguous_mail_handoff_does_not_resend_or_block_another_owner(): void
    {
        [$firstOwner, $firstSite] = $this->fixture();
        [$secondOwner, $secondSite] = $this->fixture();
        $alerts = app(CustomerActionAlerts::class);
        $alerts->generationCannotStart($firstSite);
        $alerts->generationCannotStart($secondSite);
        $mailer = Mail::getFacadeRoot();
        $second = $mailer->to($secondOwner);
        $ambiguous = \Mockery::mock(\Illuminate\Mail\PendingMail::class);
        $ambiguous->shouldReceive('send')->once()->andThrow(new RuntimeException('SMTP acknowledgement lost'));
        Mail::shouldReceive('to')->once()->withArgs(fn ($owner) => $owner->is($firstOwner))->andReturn($ambiguous);
        Mail::shouldReceive('to')->once()->withArgs(fn ($owner) => $owner->is($secondOwner))->andReturn($second);

        $this->assertSame(1, $alerts->deliverDue());
        $this->assertNotNull(CustomerActionAlert::where('user_id', $firstOwner->id)->sole()->sending_at);
        Mail::swap($mailer);
        $this->travel(7)->hours();
        $alerts->generationCannotStart($firstSite);
        $this->assertSame(0, $alerts->deliverDue());
        $this->assertSame($secondOwner->email, $this->messages()->sole()->getOriginalMessage()->getTo()[0]->getAddress());
    }

    public function test_pending_google_email_is_cancelled_if_a_keyword_becomes_eligible(): void
    {
        [, $site] = $this->fixture();
        $alerts = app(CustomerActionAlerts::class);
        $alerts->generationCannotStart($site);
        SeoKeyword::create(['site_id' => $site->id, 'query_text' => 'new keyword', 'total_impressions' => 100]);

        $this->assertSame(0, $alerts->deliverDue());
        $this->assertDatabaseCount('customer_action_alerts', 0);
    }

    public function test_pending_google_email_is_cancelled_while_imported_metrics_await_aggregation(): void
    {
        [, $site] = $this->fixture();
        $alerts = app(CustomerActionAlerts::class);
        $alerts->generationCannotStart($site);
        $site->update(['last_imported_at' => now()->subDays(2), 'keywords_updated_at' => now()->subDay()]);
        GscKeywordMetric::create(['site_id' => $site->id, 'report_date' => now()->toDateString(), 'query_text' => 'new keyword', 'impressions' => 100, 'imported_at' => now()]);

        $this->assertSame(0, $alerts->deliverDue());
        $this->assertDatabaseCount('customer_action_alerts', 0);
    }

    public function test_google_sdk_http_400_invalid_grant_is_classified_as_reconnect_required(): void
    {
        $service = new class extends GoogleSearchConsoleService
        {
            protected function httpClient(): Client
            {
                return new Client(['handler' => HandlerStack::create(new MockHandler([
                    new Response(400, ['content-type' => 'application/json'], '{"error":"invalid_grant"}'),
                ]))]);
            }
        };
        $token = new GoogleOauthToken(['access_token' => 'expired', 'refresh_token' => 'revoked', 'expires_at' => null]);

        $this->expectException(GoogleReconnectRequired::class);
        $service->makeClient($token);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([200])]
    #[\PHPUnit\Framework\Attributes\TestWith([401])]
    public function test_google_sdk_401_refreshes_once_without_sending_a_reconnect_email(int $retryStatus): void
    {
        [, $site] = $this->fixture();
        $token = GoogleOauthToken::create([
            'user_id' => $site->user_id, 'provider' => 'google', 'email' => 'google@example.com',
            'access_token' => 'old-token', 'refresh_token' => 'usable-grant', 'expires_at' => now()->addHour(),
        ]);
        $site->update(['google_oauth_token_id' => $token->id]);
        $json = ['content-type' => 'application/json'];
        $authError = '{"error":{"code":401,"message":"Invalid Credentials","errors":[{"reason":"authError"}]}}';
        $responses = new MockHandler([
            new Response(401, $json, $authError),
            new Response(200, $json, '{"access_token":"renewed-token","expires_in":3600,"token_type":"Bearer"}'),
            new Response($retryStatus, $json, $retryStatus === 200 ? '{}' : $authError),
        ]);
        $this->app->instance(GoogleSearchConsoleService::class, new class($responses) extends GoogleSearchConsoleService
        {
            public function __construct(private MockHandler $responses) {}

            protected function httpClient(): Client
            {
                return new Client(['handler' => HandlerStack::create($this->responses)]);
            }
        });

        $this->artisan('seo:import-gsc', ['site_id' => $site->id])->assertExitCode($retryStatus === 200 ? 0 : 1);
        $this->assertSame(0, $responses->count());
        $this->assertSame('Bearer renewed-token', $responses->getLastRequest()->getHeaderLine('Authorization'));
        $this->assertSame('renewed-token', $token->refresh()->access_token);

        $alerts = app(CustomerActionAlerts::class);
        $alerts->generationCannotStart($site->refresh());
        $this->assertSame(0, $alerts->deliverDue());
        $this->assertDatabaseCount('customer_action_alerts', 0);
    }

    public function test_waiting_google_refresh_cannot_overwrite_a_new_authorization(): void
    {
        [, $site] = $this->fixture();
        $token = GoogleOauthToken::create([
            'user_id' => $site->user_id, 'provider' => 'google', 'email' => 'google@example.com',
            'access_token' => 'old-token', 'refresh_token' => 'old-grant', 'expires_at' => now()->subHour(),
            'authorization_revision' => 'old-authorization',
        ]);
        $site->update(['google_oauth_token_id' => $token->id]);
        $responses = new MockHandler([function () use ($token): Response {
            GoogleOauthToken::whereKey($token->id)->update([
                'access_token' => 'new-token', 'refresh_token' => 'new-grant', 'expires_at' => now()->addHour(),
                'authorization_revision' => 'new-authorization',
            ]);

            return new Response(200, ['content-type' => 'application/json'], '{"access_token":"stale-refresh","expires_in":3600,"token_type":"Bearer"}');
        }]);
        $this->app->instance(GoogleSearchConsoleService::class, new class($responses) extends GoogleSearchConsoleService
        {
            public function __construct(private MockHandler $responses) {}

            protected function httpClient(): Client
            {
                return new Client(['handler' => HandlerStack::create($this->responses)]);
            }
        });

        $this->artisan('seo:import-gsc', ['site_id' => $site->id])->assertExitCode(1);
        $this->assertSame('new-token', $token->refresh()->access_token);
        $this->assertSame('new-grant', $token->refresh_token);
        app(CustomerActionAlerts::class)->generationCannotStart($site->refresh());
        $this->assertDatabaseCount('customer_action_alerts', 0);
    }

    public function test_google_sdk_scope_denial_instructs_reconnect_instead_of_property_changes(): void
    {
        [, $site] = $this->fixture();
        $token = GoogleOauthToken::create([
            'user_id' => $site->user_id, 'provider' => 'google', 'email' => 'google@example.com',
            'access_token' => 'test', 'expires_at' => now()->addHour(),
        ]);
        $site->update(['google_oauth_token_id' => $token->id]);
        $this->app->instance(GoogleSearchConsoleService::class, new class extends GoogleSearchConsoleService
        {
            protected function httpClient(): Client
            {
                return new Client(['handler' => HandlerStack::create(new MockHandler([
                    new Response(403, ['content-type' => 'application/json'], '{"error":{"code":403,"message":"Scope not granted","errors":[{"reason":"insufficientPermissions"}]}}'),
                ]))]);
            }
        });

        $this->artisan('seo:import-gsc', ['site_id' => $site->id])->assertExitCode(2);
        $alerts = app(CustomerActionAlerts::class);
        $alerts->generationCannotStart($site->refresh());

        $this->assertSame(1, $alerts->deliverDue());
        $this->assertStringContainsString('Reconnect Google Search Console', $this->messages()->sole()->getOriginalMessage()->getTextBody());
    }

    public function test_google_sdk_property_denial_requires_two_separate_imports_before_email(): void
    {
        [, $site] = $this->fixture();
        $token = GoogleOauthToken::create([
            'user_id' => $site->user_id, 'provider' => 'google', 'email' => 'google@example.com',
            'access_token' => 'test', 'expires_at' => now()->addHours(2),
        ]);
        $site->update(['google_oauth_token_id' => $token->id]);
        $this->app->instance(GoogleSearchConsoleService::class, new class extends GoogleSearchConsoleService
        {
            protected function httpClient(): Client
            {
                return new Client(['handler' => HandlerStack::create(new MockHandler([
                    new Response(403, ['content-type' => 'application/json'], '{"error":{"code":403,"message":"User does not have sufficient permission for site","errors":[{"reason":"forbidden"}]}}'),
                ]))]);
            }
        });
        $alerts = app(CustomerActionAlerts::class);

        $this->artisan('seo:import-gsc', ['site_id' => $site->id])->assertExitCode(2);
        $alerts->generationCannotStart($site->refresh());
        $this->assertSame(0, $alerts->deliverDue());
        $this->travel(21)->minutes();
        $this->artisan('seo:import-gsc', ['site_id' => $site->id])->assertExitCode(2);
        $alerts->generationCannotStart($site->refresh());

        $this->assertSame(1, $alerts->deliverDue());
        $this->assertStringContainsString('Restore Search Console property access', $this->messages()->sole()->getOriginalMessage()->getTextBody());
    }

    public function test_other_tenant_google_tokens_are_not_used_and_do_not_send_mail(): void
    {
        [, $site] = $this->fixture();
        $other = User::factory()->create();
        $token = GoogleOauthToken::create(['user_id' => $other->id, 'provider' => 'google', 'email' => 'other@example.com', 'access_token' => 'test']);
        $site->update(['google_oauth_token_id' => $token->id]);
        $this->mock(GoogleSearchConsoleService::class)->shouldNotReceive('fetchSearchAnalyticsRows');

        $this->artisan('seo:import-gsc', ['site_id' => $site->id])->assertFailed();
        $alerts = app(CustomerActionAlerts::class);
        $alerts->generationCannotStart($site->refresh());
        $this->assertSame(0, $alerts->deliverDue());
        $this->assertDatabaseCount('customer_action_alerts', 0);
    }

    public function test_confirmed_setup_failure_queues_recovery_for_the_same_article(): void
    {
        [$owner, , $draft] = $this->fixture();
        config(['queue.default' => 'database']);
        Http::fake(['*' => Http::sequence()
            ->push(['code' => 'invalid_api_key'], 401)
            ->push(['success' => true, 'data' => ['post_id' => 99, 'permalink' => 'https://wordpress.example/post']])]);
        $publisher = app(ContentPublishingService::class);

        $publisher->publishAutomatically($draft);
        $this->assertDatabaseHas('jobs', ['queue' => 'scheduled-content']);
        $owner->publishingSetting()->update(['wordpress_webhook_url' => 'https://wordpress.example/?wpwhpro_action=main&wpwhpro_api_key=fixed']);
        $this->travel(31)->minutes();
        $this->artisan('queue:work database --queue=scheduled-content --once --sleep=0 --tries=1')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame('published', $draft->refresh()->status);
        $this->assertSame('99', $draft->publicationAttempts()->sole()->external_id);
        $this->assertSame(0, app(CustomerActionAlerts::class)->deliverDue());
    }

    public function test_queued_recovery_stops_if_a_later_attempt_is_unconfirmed(): void
    {
        [, , $draft] = $this->fixture();
        config(['queue.default' => 'database']);
        Queue::fake();
        Http::fake(['*' => Http::sequence()->push(['code' => 'invalid_api_key'], 401)
            ->push(['code' => 'invalid_api_key'], 401)->push('PHP/SQL failure', 500)]);
        $publisher = app(ContentPublishingService::class);

        $publisher->publishAutomatically($draft);
        $this->travel(21)->minutes();
        $publisher->publishAutomatically($draft);
        $this->assertDatabaseHas('customer_action_alerts', ['failures' => 2]);
        $publisher->publishAutomatically($draft);
        Queue::pushed(RetryCustomerPublicationJob::class)->first()->handle($publisher);

        Http::assertSentCount(3);
        $this->assertNull($draft->publicationAttempts()->sole()->customer_action_reason);
        $this->assertSame(0, app(CustomerActionAlerts::class)->deliverDue());
    }

    public function test_recovery_does_not_try_a_fallback_after_wordpress_accepts_without_a_receipt(): void
    {
        [$owner, , $draft] = $this->fixture();
        config(['queue.default' => 'database']);
        Queue::fake();
        Http::fake(['https://wordpress.example/*' => Http::sequence()->push(['code' => 'invalid_api_key'], 401)->push(['success' => true])]);
        $publisher = app(ContentPublishingService::class);
        $publisher->publishAutomatically($draft);
        $owner->publishingSetting()->update(['general_webhook_enabled' => true, 'general_webhook_url' => 'https://fallback.example/hook']);

        Queue::pushed(RetryCustomerPublicationJob::class)->sole()->handle($publisher);

        Http::assertSentCount(2);
        $this->assertSame('processing', $draft->publicationAttempts()->sole()->status);
        $this->assertSame('approved', $draft->refresh()->status);
        $this->assertSame(0, app(CustomerActionAlerts::class)->deliverDue());
    }

    public function test_uncertainty_clears_all_pending_alerts_for_the_same_fallback_configuration(): void
    {
        [$owner, , $draft] = $this->fixture();
        $owner->publishingSetting()->update(['general_webhook_enabled' => true, 'general_webhook_url' => 'https://fallback.example/hook']);
        Http::fake([
            'https://wordpress.example/*' => Http::sequence()->push(['code' => 'invalid_api_key'], 401)
                ->push(['code' => 'invalid_api_key'], 401)->push('gateway failure', 500),
            'https://fallback.example/*' => Http::response(['code' => 'invalid_signature'], 403),
        ]);
        $publisher = app(ContentPublishingService::class);
        $publisher->publishAutomatically($draft);
        $this->travel(21)->minutes();
        $publisher->publishAutomatically($draft);
        $this->assertDatabaseCount('customer_action_alerts', 2);

        $publisher->publishAutomatically($draft);

        Http::assertSentCount(5);
        $this->assertSame(0, app(CustomerActionAlerts::class)->deliverDue());
        $this->assertDatabaseCount('customer_action_alerts', 0);
    }

    public function test_a_receipt_does_not_mark_a_concurrent_edit_as_published(): void
    {
        [, , $draft] = $this->fixture();
        Http::fake(function ($request) use ($draft) {
            $this->assertSame('<p>Article body</p>', $request['post_content']);
            $draft->fresh()->update(['html' => '<p>Edited in flight</p>']);

            return Http::response(['success' => true, 'data' => ['post_id' => 109]]);
        });

        app(ContentPublishingService::class)->publishAutomatically($draft);

        $this->assertSame('succeeded', $draft->publicationAttempts()->sole()->status);
        $this->assertSame('109', $draft->publicationAttempts()->sole()->external_id);
        $this->assertSame('approved', $draft->refresh()->status);
        $this->assertSame(2, $draft->content_version);
    }

    public function test_wix_draft_without_live_confirmation_does_not_clear_a_delivery_failure(): void
    {
        [$owner, $site, $draft] = $this->fixture();
        $owner->publishingSetting()->update(['wordpress_webhook_enabled' => false]);
        SitePublishingConnection::create([
            'user_id' => $owner->id, 'site_id' => $site->id, 'provider' => 'wix', 'is_enabled' => true,
            'credentials' => ['api_key' => 'test'], 'settings' => ['wix_site_id' => 'site-test', 'post_status' => 'publish'],
        ]);
        Http::fake([
            'https://www.wixapis.com/blog/v3/draft-posts' => Http::response(['draftPost' => ['id' => 'wix-draft']]),
            'https://www.wixapis.com/blog/v3/draft-posts/wix-draft/publish' => Http::response([], 403),
            'https://www.wixapis.com/blog/v3/posts/wix-draft' => Http::response([], 404),
        ]);

        $result = app(ContentPublishingService::class)->publishAutomatically($draft);

        $this->assertSame([], $result['succeeded']);
        $this->assertSame('approved', $draft->refresh()->status);
        $this->assertSame('processing', $draft->publicationAttempts()->sole()->status);
        $this->assertSame('wix-draft', $draft->publicationAttempts()->sole()->external_id);
        $this->assertDatabaseCount('customer_action_alerts', 0);
    }

    private function fixture(): array
    {
        Http::preventStrayRequests();
        $owner = User::factory()->create();
        $site = GscSite::create(['user_id' => $owner->id, 'site_url' => 'https://customer.example/', 'auto_content_enabled' => true]);
        PublishingSetting::where('user_id', $owner->id)->update([
            'auto_publish_enabled' => true, 'wordpress_webhook_enabled' => true,
            'wordpress_webhook_url' => 'https://wordpress.example/?wpwhpro_action=main&wpwhpro_api_key=private-key',
            'wordpress_post_author' => '2', 'wordpress_post_status' => 'publish', 'wordpress_webhook_priority' => 1,
        ]);
        $draft = SeoContentDraft::create([
            'user_id' => $owner->id, 'site_id' => $site->id, 'title' => 'Test article',
            'html' => '<p>Article body</p>', 'status' => 'approved',
        ]);

        return [$owner, $site->refresh(), $draft];
    }

    private function messages()
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages();
    }
}
