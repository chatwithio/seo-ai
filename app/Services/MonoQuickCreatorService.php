<?php

namespace App\Services;

use App\Exceptions\PublishingConfigurationRequired;
use App\Models\SeoContentDraft;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Service for interacting with Mono Quick Creator API (v1).
 *
 * OpenAPI Spec: https://qc-api.yggdrasil.dev-mono.net/api/v1/api-docs/#/
 * Base URL:     https://qc-api.yggdrasil.dev-mono.net/api/v1
 * Auth:         Bearer Token (HAL API validated)
 *
 * Key Endpoints:
 *   POST /generate-content          - AI-powered content generation for templates
 *   POST /sites                     - Queue new site creation using template + content
 *   GET  /jobs/{jobId}              - Track site creation job status
 *   GET  /sites/{siteId}/editor-url - Get editor login ticket and URLs
 *   GET  /templates                 - List available templates
 */
class MonoQuickCreatorService
{
    /**
     * Generate content via Mono Quick Creator /generate-content endpoint.
     *
     * @param  array<string, mixed>  $input
     * @return array{path: string, response: array<string, mixed>}
     */
    public function generate(array $input): array
    {
        $baseUrl = rtrim((string) ($input['base_url'] ?? config('services.mono.base_url', 'https://qc-api.yggdrasil.dev-mono.net/api/v1')), '/');
        $token = (string) ($input['api_token'] ?? $input['token'] ?? config('services.mono.token'));
        $templateId = (int) ($input['template_id'] ?? $input['templateId'] ?? config('services.mono.template_id'));

        if ($baseUrl === '' || $token === '' || $templateId <= 0) {
            throw new RuntimeException('Mono API base URL, token, and template ID must be configured.');
        }

        // Build conformant GenerateContentPayload schema
        $companyName = (string) ($input['company'] ?? $input['companyName'] ?? '');
        $businessType = (string) ($input['business_type'] ?? $input['businessType'] ?? 'generalContractor');
        $services = is_array($input['services'] ?? null)
            ? implode(', ', $input['services'])
            : (string) ($input['services'] ?? '');
        $descriptionShort = (string) ($input['description_short'] ?? $input['descriptionShort'] ?? $input['description'] ?? $companyName);
        $siteLanguage = strtoupper((string) ($input['site_language'] ?? $input['siteLanguage'] ?? $this->normalizeLanguageCode($input['language'] ?? 'EN')));

        $globalData = array_filter([
            'companyName' => $companyName,
            'descriptionShort' => $descriptionShort,
            'services' => $services,
            'businessType' => $businessType,
            'siteLanguage' => $siteLanguage,
            'descriptionLong' => $input['description_long'] ?? $input['descriptionLong'] ?? null,
            'mission' => $input['mission'] ?? null,
            'email' => $input['email'] ?? null,
            'phone' => $input['phone'] ?? null,
            'address' => $input['address'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        $payload = [
            'templateId' => $templateId,
            'globalData' => $globalData,
        ];

        $tone = $this->normalizeTone($input['tone'] ?? $input['toneOfVoice'] ?? null);
        $audience = $this->normalizeAudience($input['audience'] ?? $input['targetAudience'] ?? null);

        if ($tone || $audience) {
            $payload['aiOptions'] = array_filter([
                'toneOfVoice' => $tone,
                'targetAudience' => $audience,
            ]);
        }

        if (! empty($input['additionalLocales'])) {
            $payload['additionalLocales'] = (array) $input['additionalLocales'];
        }

        Log::info('[MonoQuickCreator] Calling /generate-content', [
            'template_id' => $templateId,
            'company' => $companyName,
            'language' => $siteLanguage,
        ]);

        $response = Http::withToken($token)
            ->acceptJson()
            ->connectTimeout(15)
            ->timeout(120)
            ->post($baseUrl.'/generate-content', $payload);

        if (in_array($response->status(), [401, 403], true)
            && in_array($response->json('code'), ['invalid_token', 'invalid_api_key', 'insufficient_scope'], true)) {
            throw new PublishingConfigurationRequired(
                'Mono Quick Creator rejected the API token (HTTP '.$response->status().').'
            );
        }

        if (! $response->successful()) {
            $errorMsg = $response->json('message') ?? $response->body();
            throw new RuntimeException("Mono content generation failed (HTTP {$response->status()}): {$errorMsg}");
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw new RuntimeException('Mono returned an invalid JSON response.');
        }

        $path = 'mono-examples/'.now()->format('Ymd-His').'-'.Str::random(8).'.json';
        Storage::disk('local')->put($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return ['path' => $path, 'response' => $data];
    }

    /**
     * Generate content for a Mono template based on an SeoContentDraft.
     *
     * @param  array<string, mixed>  $overrides
     * @return array{path: string, response: array<string, mixed>}
     */
    public function generateFromDraft(SeoContentDraft $draft, array $overrides = []): array
    {
        $site = $draft->site;
        $companyName = $site?->name ?: parse_url((string) ($site?->site_url ?? 'https://example.com'), PHP_URL_HOST) ?: 'My Company';

        $input = array_merge([
            'company' => $companyName,
            'business_type' => $overrides['business_type'] ?? 'localBusiness',
            'services' => $draft->title,
            'description_short' => (string) ($draft->meta_description ?: Str::limit(strip_tags((string) $draft->html), 200)),
            'language' => $draft->language ?: 'EN',
            'tone' => 'Professional',
            'audience' => 'B2B',
        ], $overrides);

        return $this->generate($input);
    }

    /**
     * Creates a new site using Mono Quick Creator /sites endpoint.
     *
     * @param  array<string, mixed>  $sitePayload
     * @return array{jobId: int, status: string}
     */
    public function createSite(array $sitePayload, ?string $token = null, ?string $baseUrl = null): array
    {
        $baseUrl = rtrim((string) ($baseUrl ?: config('services.mono.base_url', 'https://qc-api.yggdrasil.dev-mono.net/api/v1')), '/');
        $token = (string) ($token ?: config('services.mono.token'));

        if ($baseUrl === '' || $token === '') {
            throw new RuntimeException('Mono API base URL and token must be configured.');
        }

        $response = Http::withToken($token)
            ->acceptJson()
            ->connectTimeout(15)
            ->timeout(60)
            ->post($baseUrl.'/sites', $sitePayload);

        if (in_array($response->status(), [401, 403], true)
            && in_array($response->json('code'), ['invalid_token', 'invalid_api_key', 'insufficient_scope'], true)) {
            throw new PublishingConfigurationRequired(
                'Mono Quick Creator rejected the API token (HTTP '.$response->status().').'
            );
        }

        if (! $response->successful()) {
            $errorMsg = $response->json('message') ?? $response->body();
            throw new RuntimeException("Mono site creation failed (HTTP {$response->status()}): {$errorMsg}");
        }

        $data = $response->json('data') ?? $response->json();

        return [
            'jobId' => (int) ($data['jobId'] ?? 0),
            'status' => (string) ($data['status'] ?? 'queued'),
        ];
    }

    /**
     * Get job status for an asynchronous site creation job.
     *
     * @return array<string, mixed>
     */
    public function getJobStatus(int $jobId): array
    {
        $baseUrl = rtrim((string) config('services.mono.base_url', 'https://qc-api.yggdrasil.dev-mono.net/api/v1'), '/');
        $token = (string) config('services.mono.token');

        $response = Http::withToken($token)
            ->acceptJson()
            ->connectTimeout(15)
            ->timeout(30)
            ->get($baseUrl.'/jobs/'.$jobId);

        if (! $response->successful()) {
            throw new RuntimeException("Mono job query failed (HTTP {$response->status()}): ".$response->body());
        }

        return (array) ($response->json('data') ?? $response->json());
    }

    /**
     * Get editor login URL for a site.
     */
    public function getSiteEditorUrl(int $siteId): string
    {
        $baseUrl = rtrim((string) config('services.mono.base_url', 'https://qc-api.yggdrasil.dev-mono.net/api/v1'), '/');
        $token = (string) config('services.mono.token');

        $response = Http::withToken($token)
            ->acceptJson()
            ->connectTimeout(15)
            ->timeout(30)
            ->get($baseUrl.'/sites/'.$siteId.'/editor-url');

        if (! $response->successful()) {
            throw new RuntimeException("Mono editor URL query failed (HTTP {$response->status()}): ".$response->body());
        }

        return (string) ($response->json('data.loginUrl') ?? $response->json('loginUrl') ?? '');
    }

    /**
     * Publishes a draft by generating AI content and creating a new site via Quick Creator.
     *
     * @return array{message: string, published_url: ?string, external_id: string}
     */
    public function publish(SeoContentDraft $draft, \App\Models\SitePublishingConnection $connection): array
    {
        $this->assertConnection($draft, $connection);

        $credentials = $connection->credentials ?? [];
        $settings    = $connection->settings ?? [];
        $baseUrl     = rtrim((string) ($settings['base_url'] ?? config('services.mono.base_url', 'https://qc-api.yggdrasil.dev-mono.net/api/v1')), '/');
        $customerToken = $credentials['api_token'] ?? $credentials['token'] ?? null;
        $customerTemplate = $settings['template_id'] ?? null;
        $token       = (string) ($customerToken ?? config('services.mono.token'));
        $templateId  = (int) ($customerTemplate ?? config('services.mono.template_id'));

        if (blank($token) || $templateId <= 0) {
            if ((blank($token) && $customerToken === null) || ($templateId <= 0 && $customerTemplate === null)) {
                throw new RuntimeException('Shared Mono Quick Creator credentials or template are not configured.');
            }

            throw new PublishingConfigurationRequired(
                'Mono Quick Creator publishing needs an API token and template ID before a site can be created.',
            );
        }

        $site         = $draft->site;
        $companyName  = (string) ($settings['company_name'] ?? $site?->name ?: parse_url((string) ($site?->site_url ?? 'https://example.com'), PHP_URL_HOST) ?: 'Company');
        $businessType = (string) ($settings['business_type'] ?? 'generalContractor');
        $language     = strtoupper($this->normalizeLanguageCode($draft->language ?: 'EN'));

        $input = [
            'base_url'          => $baseUrl,
            'api_token'         => $token,
            'template_id'       => $templateId,
            'company'           => $companyName,
            'business_type'     => $businessType,
            'services'          => $draft->title,
            'description_short' => Str::limit(strip_tags((string) ($draft->meta_description ?: $draft->plain_text ?: $draft->title)), 300, ''),
            'site_language'     => $language,
            'tone'              => $settings['tone_of_voice'] ?? 'Professional',
            'audience'          => $settings['target_audience'] ?? 'B2B',
        ];

        // 1. Generate content
        $genResult = $this->usingPublishingToken(fn () => $this->generate($input), $customerToken !== null);
        $generatedData = $genResult['response']['data'] ?? [];

        // 2. Create site with the generated content
        $sitePayload = [
            'templateId' => $templateId,
            'globalData' => [
                'companyName'      => $companyName,
                'businessType'     => $businessType,
                'descriptionShort' => $input['description_short'],
                'services'         => $input['services'],
                'siteLanguage'     => $language,
                'email'            => $settings['email'] ?? null,
                'phone'            => $settings['phone'] ?? null,
            ],
            'content' => [
                'aiData' => $generatedData,
            ],
        ];

        $siteResult = $this->usingPublishingToken(fn () => $this->createSite($sitePayload, $token, $baseUrl), $customerToken !== null);
        $jobId = $siteResult['jobId'];

        return [
            'message'       => "Mono site creation job queued (Job ID: {$jobId}).",
            'published_url' => null,
            'external_id'   => (string) $jobId,
        ];
    }

    private function usingPublishingToken(callable $operation, bool $customerConfigured): array
    {
        try {
            return $operation();
        } catch (PublishingConfigurationRequired $exception) {
            if (! $customerConfigured) {
                throw new RuntimeException('The shared Mono Quick Creator credential was rejected.', previous: $exception);
            }

            throw $exception;
        }
    }

    public function testConnection(\App\Models\SitePublishingConnection $connection): string
    {
        $credentials = $connection->credentials ?? [];
        $settings    = $connection->settings ?? [];
        $baseUrl     = rtrim((string) ($settings['base_url'] ?? config('services.mono.base_url', 'https://qc-api.yggdrasil.dev-mono.net/api/v1')), '/');
        $token       = (string) ($credentials['api_token'] ?? $credentials['token'] ?? config('services.mono.token'));

        if (blank($token)) {
            throw new RuntimeException('Mono Quick Creator Bearer API token is required.');
        }

        $response = Http::withToken($token)
            ->acceptJson()
            ->connectTimeout(15)
            ->timeout(30)
            ->get($baseUrl.'/templates', ['type' => 'ai']);

        if ($response->status() === 401) {
            throw new RuntimeException('Mono Quick Creator authentication failed — check your Bearer token.');
        }

        if (! $response->successful()) {
            throw new RuntimeException('Mono Quick Creator connection failed with HTTP '.$response->status().'.');
        }

        $connection->update([
            'last_tested_at'    => now(),
            'last_test_status'  => 'success',
            'last_test_message' => 'Mono Quick Creator API access verified.',
        ]);

        return 'Mono Quick Creator API access verified.';
    }

    private function assertConnection(SeoContentDraft $draft, \App\Models\SitePublishingConnection $connection): void
    {
        if (! $connection->is_enabled || $connection->provider !== 'mono_site') {
            throw new RuntimeException('Mono Site (Quick Creator) is not enabled for this site.');
        }

        if ((int) $connection->user_id !== (int) $draft->user_id
            || (int) $connection->site_id !== (int) $draft->site_id) {
            throw new RuntimeException('This Mono Site connection does not belong to the article site.');
        }
    }

    private function normalizeLanguageCode(?string $lang): string
    {
        $code = strtoupper(trim((string) $lang));

        return match ($code) {
            'DANISH', 'DA' => 'DA',
            'GERMAN', 'DE' => 'DE',
            'SPANISH', 'ES' => 'ES',
            'FRENCH', 'FR' => 'FR',
            'DUTCH', 'NL' => 'NL',
            'SWEDISH', 'SV' => 'SV',
            'NORWEGIAN', 'NO' => 'NO',
            'ITALIAN', 'IT' => 'IT',
            'PORTUGUESE', 'PT' => 'PT',
            'POLISH', 'PL' => 'PL',
            default => 'EN',
        };
    }

    private function normalizeTone(?string $tone): ?string
    {
        if (blank($tone)) {
            return null;
        }

        $tones = ['Professional', 'Friendly', 'Direct', 'Trust', 'Expert', 'Premium', 'Local', 'Creative'];
        foreach ($tones as $t) {
            if (strcasecmp($tone, $t) === 0) {
                return $t;
            }
        }

        return 'Professional';
    }

    private function normalizeAudience(?string $audience): ?string
    {
        if (blank($audience)) {
            return null;
        }

        $audiences = ['Local', 'Families', 'Value', 'Premium', 'Urgent', 'B2B', 'Eco', 'Trendy'];
        foreach ($audiences as $a) {
            if (strcasecmp($audience, $a) === 0) {
                return $a;
            }
        }

        return 'B2B';
    }
}

