<?php

namespace App\Services;

use App\Exceptions\GoogleReconnectRequired;
use App\Models\GoogleOauthToken;
use App\Models\SeoAuditLog;
use App\Support\CustomerActionReason;
use Exception;
use Google\Client;
use Google\Service\SearchConsole;
use Google\Service\SearchConsole\SearchAnalyticsQueryRequest;
use Google\Service\Exception as GoogleServiceException;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\HandlerStack;
use Illuminate\Support\Facades\DB;
use Psr\Http\Message\RequestInterface;

class GoogleSearchConsoleService
{
    public function makeClient(?GoogleOauthToken $tokenModel = null): Client
    {
        $client = new Client;
        $client->setClientId(config('services.google.client_id'));
        $client->setClientSecret(config('services.google.client_secret'));
        $client->setRedirectUri(config('services.google.redirect_uri'));
        $client->addScope('https://www.googleapis.com/auth/webmasters.readonly');
        $client->addScope('https://www.googleapis.com/auth/userinfo.email');
        $client->setAccessType('offline');
        $client->setPrompt('consent');

        $client->setHttpClient($this->httpClient());

        if (! $tokenModel) {
            throw new Exception('A Google account token is required.');
        }

        $token = [
            'access_token' => $tokenModel->access_token,
            'refresh_token' => $tokenModel->refresh_token,
            'created' => time(),
            'expires_in' => $tokenModel->expires_at ? ($tokenModel->expires_at->timestamp - time()) : ($tokenModel->refresh_token ? 0 : 3600),
        ];

        $client->setAccessToken($token);

        if ($client->isAccessTokenExpired()) {
            $this->refreshAccessToken($client, $tokenModel);
        }

        return $client;
    }

    private function refreshAccessToken(Client $client, GoogleOauthToken $tokenModel): void
    {
        if (! $tokenModel->refresh_token) {
            throw new GoogleReconnectRequired('The Google connection cannot renew its access token. Reconnect the Google account in Google Connections.');
        }

        try {
            $newAccessToken = $client->fetchAccessTokenWithRefreshToken($tokenModel->refresh_token);
        } catch (RequestException $exception) {
            $response = $exception->getResponse();
            $body = $response?->getStatusCode() === 400 ? json_decode((string) $response->getBody(), true) : null;
            if (($body['error'] ?? null) === 'invalid_grant') {
                throw new GoogleReconnectRequired('Google authorization expired or was revoked. Reconnect the Google account in Google Connections.', previous: $exception);
            }

            throw $exception;
        }

        if (filled($newAccessToken['access_token'] ?? null)) {
            $attributes = [
                'access_token' => $newAccessToken['access_token'],
                'refresh_token' => $newAccessToken['refresh_token'] ?? $tokenModel->refresh_token,
                'expires_at' => isset($newAccessToken['expires_in']) ? now()->addSeconds($newAccessToken['expires_in']) : null,
            ];

            DB::transaction(function () use ($tokenModel, $attributes): void {
                $current = GoogleOauthToken::query()->lockForUpdate()->find($tokenModel->id);
                if (! $current || $current->authorization_revision !== $tokenModel->authorization_revision
                    || $current->refresh_token !== $tokenModel->refresh_token) {
                    throw new Exception('Google connection changed while refreshing its access token.');
                }

                $current->update($attributes);
            }, 3);

            $tokenModel->forceFill($attributes)->syncOriginal();
        } elseif (($newAccessToken['error'] ?? null) === 'invalid_grant') {
            throw new GoogleReconnectRequired('Google authorization expired or was revoked. Reconnect the Google account in Google Connections.');
        } else {
            throw new Exception('Google token refresh failed: '.($newAccessToken['error'] ?? 'no access token returned'));
        }
    }

    private function request(?GoogleOauthToken $tokenModel, callable $operation): mixed
    {
        $client = $this->makeClient($tokenModel);

        try {
            return $operation(new SearchConsole($client));
        } catch (GoogleServiceException $exception) {
            if ($exception->getCode() !== 401 || ! $tokenModel) {
                throw $exception;
            }

            if (! $tokenModel->refresh_token) {
                if (collect($exception->getErrors() ?? [])->pluck('reason')->intersect(['authError', 'invalidCredentials'])->isNotEmpty()) {
                    throw new GoogleReconnectRequired('The Google connection cannot renew its access token. Reconnect the Google account in Google Connections.', previous: $exception);
                }

                throw $exception;
            }

            $this->refreshAccessToken($client, $tokenModel);

            return $operation(new SearchConsole($client));
        }
    }

    protected function httpClient(): HttpClient
    {
        $stack = HandlerStack::create();
        $stack->push(function (callable $handler) {
            return function (RequestInterface $request, array $options) use ($handler) {
                $request = $request->withHeader('Connection', 'close')
                    ->withProtocolVersion('1.1');
                $options['version'] = 1.1;
                $options['curl'][CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_1_1;
                $options['curl'][CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
                $options['curl'][CURLOPT_FRESH_CONNECT] = true;

                return $handler($request, $options);
            };
        });

        return new HttpClient([
            'handler' => $stack,
            // Keep individual Google calls bounded so stalled connections do
            // not exhaust PHP-FPM/Apache workers. The surrounding import may
            // continue for up to one hour across multiple requests.
            'timeout' => 600.0,
            'connect_timeout' => 15.0,
        ]);
    }

    public function listSites(?GoogleOauthToken $tokenModel = null): array
    {
        try {
            $sites = $this->request($tokenModel, fn (SearchConsole $service) => $service->sites->listSites());
            $result = [];
            foreach ($sites->getSiteEntry() ?? [] as $site) {
                $result[] = [
                    'siteUrl' => $site->getSiteUrl(),
                    'permissionLevel' => $site->getPermissionLevel(),
                ];
            }

            return $result;
        } catch (Exception $e) {
            SeoAuditLog::create([
                'user_id' => $tokenModel?->user_id,
                'entity_type' => 'system',
                'action' => 'gsc_list_sites_failed',
                'message' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    public function fetchSearchAnalyticsRows(string $siteUrl, string $date, int $startRow = 0, int $rowLimit = 25000, ?GoogleOauthToken $tokenModel = null): array
    {
        $request = new SearchAnalyticsQueryRequest;
        $request->setStartDate($date);
        $request->setEndDate($date);
        $request->setDimensions(['query', 'page', 'country', 'device']);
        $request->setType('web');
        $request->setRowLimit($rowLimit);
        $request->setStartRow($startRow);

        try {
            $response = $this->request($tokenModel, fn (SearchConsole $service) => $service->searchanalytics->query($siteUrl, $request));
            $rows = $response->getRows();

            $result = [];
            if ($rows) {
                foreach ($rows as $row) {
                    $keys = $row->getKeys();
                    $result[] = [
                        'query' => $keys[0] ?? '',
                        'page' => $keys[1] ?? '',
                        'country' => $keys[2] ?? '',
                        'device' => $keys[3] ?? '',
                        'clicks' => $row->getClicks(),
                        'impressions' => $row->getImpressions(),
                        'ctr' => $row->getCtr(),
                        'position' => $row->getPosition(),
                    ];
                }
            }

            return $result;
        } catch (Exception $e) {
            $this->throwIfPropertyAccessDenied($e);
            SeoAuditLog::create([
                'user_id' => $tokenModel?->user_id,
                'entity_type' => 'system',
                'action' => 'gsc_fetch_failed',
                'message' => $e->getMessage(),
                'context' => ['siteUrl' => $siteUrl, 'date' => $date, 'startRow' => $startRow],
            ]);
            throw $e;
        }
    }

    public function fetchSearchAnalyticsRowsForRange(string $siteUrl, string $startDate, string $endDate, int $startRow = 0, int $rowLimit = 25000, ?GoogleOauthToken $tokenModel = null): array
    {
        $request = new SearchAnalyticsQueryRequest;
        $request->setStartDate($startDate);
        $request->setEndDate($endDate);
        $request->setDimensions(['query', 'page', 'country', 'device', 'date']);
        $request->setType('web');
        $request->setRowLimit($rowLimit);
        $request->setStartRow($startRow);

        try {
            $response = $this->request($tokenModel, fn (SearchConsole $service) => $service->searchanalytics->query($siteUrl, $request));
            $rows = $response->getRows();

            $result = [];
            if ($rows) {
                foreach ($rows as $row) {
                    $keys = $row->getKeys();
                    $result[] = [
                        'query' => $keys[0] ?? '',
                        'page' => $keys[1] ?? '',
                        'country' => $keys[2] ?? '',
                        'device' => $keys[3] ?? '',
                        'date' => $keys[4] ?? null,
                        'clicks' => $row->getClicks(),
                        'impressions' => $row->getImpressions(),
                        'ctr' => $row->getCtr(),
                        'position' => $row->getPosition(),
                    ];
                }
            }

            return $result;
        } catch (Exception $e) {
            $this->throwIfPropertyAccessDenied($e);
            SeoAuditLog::create([
                'user_id' => $tokenModel?->user_id,
                'entity_type' => 'system',
                'action' => 'gsc_fetch_range_failed',
                'message' => $e->getMessage(),
                'context' => ['siteUrl' => $siteUrl, 'startDate' => $startDate, 'endDate' => $endDate, 'startRow' => $startRow],
            ]);
            throw $e;
        }
    }

    private function throwIfPropertyAccessDenied(Exception $exception): void
    {
        if (! $exception instanceof GoogleServiceException || ! in_array($exception->getCode(), [401, 403], true)) {
            return;
        }

        $providerError = json_decode($exception->getMessage(), true)['error'] ?? [];
        $details = $providerError['details'] ?? [];
        $reasons = collect($exception->getErrors() ?? [])->merge(is_array($details) ? $details : [])->pluck('reason');
        if ($reasons->intersect(['insufficientPermissions', 'ACCESS_TOKEN_SCOPE_INSUFFICIENT'])->isNotEmpty()) {
            throw new GoogleReconnectRequired('Google authorization does not include usable Search Console access. Reconnect in Google Connections.', previous: $exception);
        }

        if ($exception->getCode() === 403 && $reasons->contains('forbidden')
            && str_contains(strtolower((string) ($providerError['message'] ?? '')), 'permission for site')
            && $reasons->intersect(['accessNotConfigured', 'SERVICE_DISABLED', 'rateLimitExceeded', 'userRateLimitExceeded', 'quotaExceeded'])->isEmpty()) {
            throw new GoogleReconnectRequired('Search Console denied access to this property. Grant the connected Google account access to the property, or connect an account that already has access.', CustomerActionReason::GooglePropertyAccess, $exception);
        }
    }

    /**
     * Fetch page-level performance without the much larger keyword/country/device dimensions.
     *
     * @return array<int, array{page: string, clicks: float, impressions: float, ctr: float, position: float}>
     */
    public function fetchPagePerformanceForRange(
        string $siteUrl,
        string $startDate,
        string $endDate,
        int $startRow = 0,
        int $rowLimit = 1000,
        ?GoogleOauthToken $tokenModel = null,
    ): array {
        $request = new SearchAnalyticsQueryRequest;
        $request->setStartDate($startDate);
        $request->setEndDate($endDate);
        $request->setDimensions(['page']);
        $request->setType('web');
        $request->setRowLimit($rowLimit);
        $request->setStartRow($startRow);

        try {
            $response = $this->request($tokenModel, fn (SearchConsole $service) => $service->searchanalytics->query($siteUrl, $request));
            $result = [];

            foreach ($response->getRows() ?: [] as $row) {
                $keys = $row->getKeys();
                $result[] = [
                    'page' => (string) ($keys[0] ?? ''),
                    'clicks' => (float) $row->getClicks(),
                    'impressions' => (float) $row->getImpressions(),
                    'ctr' => (float) $row->getCtr(),
                    'position' => (float) $row->getPosition(),
                ];
            }

            return $result;
        } catch (Exception $e) {
            SeoAuditLog::create([
                'user_id' => $tokenModel?->user_id,
                'entity_type' => 'content_improvement',
                'action' => 'page_performance_fetch_failed',
                'message' => $e->getMessage(),
                'context' => compact('siteUrl', 'startDate', 'endDate', 'startRow'),
            ]);

            throw $e;
        }
    }
}
