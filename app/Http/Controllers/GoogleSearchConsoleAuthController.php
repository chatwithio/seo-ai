<?php

namespace App\Http\Controllers;

use App\Models\GoogleOauthToken;
use App\Services\AccountOnboardingService;
use Google\Client;
use Google\Service\Oauth2;
use GuzzleHttp\HandlerStack;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Process\PhpExecutableFinder;

class GoogleSearchConsoleAuthController extends Controller
{
    public function redirect(Request $request)
    {
        $state = Str::random(64);
        $request->session()->put('google_connect', [
            'state' => $state,
            'user_id' => (int) $request->user()->getAuthIdentifier(),
            'expires_at' => now()->addMinutes(10)->timestamp,
        ]);
        $client = $this->getClient();
        $client->setState($state);
        $authUrl = $client->createAuthUrl();

        return redirect()->away($authUrl);
    }

    public function callback(Request $request, AccountOnboardingService $onboarding)
    {
        $connection = $request->session()->pull('google_connect');
        $state = $request->query('state');
        $code = $request->query('code');
        if (! is_array($connection) || ! is_string($state) || ! is_string($code) || $code === ''
            || $connection['user_id'] !== (int) $request->user()->getAuthIdentifier()
            || $connection['expires_at'] <= now()->timestamp
            || ! hash_equals($connection['state'], $state)) {
            return redirect('/admin')->with('error', 'Google connection could not be verified. Start Connect Google Account again.');
        }

        $client = $this->getClient();
        $token = $client->fetchAccessTokenWithAuthCode($code);

        if (isset($token['error'])) {
            return redirect('/admin')->with('error', 'Google OAuth failed: '.$token['error']);
        }

        if (empty($token['access_token'])) {
            return redirect('/admin')->with('error', 'Google did not return an access token. Start Connect Google Account again.');
        }

        $client->setAccessToken($token);

        try {
            $oauth2 = new Oauth2($client);
            $userInfo = $oauth2->userinfo->get();
            $email = $userInfo->getEmail();
        } catch (\Exception $e) {
            return redirect('/admin')->with('error', 'Failed to retrieve user email: '.$e->getMessage());
        }

        if (empty($email)) {
            return redirect('/admin')->with('error', 'Google account email is required but was not found.');
        }

        $existing = GoogleOauthToken::where([
            'user_id' => auth()->id(),
            'provider' => 'google',
            'email' => $email,
        ])->first();

        $userId = (int) auth()->id();

        $googleToken = GoogleOauthToken::updateOrCreate(
            ['user_id' => auth()->id(), 'provider' => 'google', 'email' => $email],
            [
                'access_token' => $token['access_token'],
                'refresh_token' => $token['refresh_token'] ?? ($existing ? $existing->refresh_token : null),
                'expires_at' => isset($token['expires_in']) ? now()->addSeconds($token['expires_in']) : null,
                'scope' => $token['scope'] ?? $existing?->scope,
                'authorization_revision' => (string) Str::uuid(),
            ]
        );
        $onboarding->start($googleToken);

        if ($userId > 0) {
            $php = (new PhpExecutableFinder)->find(false) ?: 'php';
            $basePath = base_path();
            $tokenId = (int) $googleToken->id;
            exec(
                'cd '.escapeshellarg($basePath)
                .' && '.escapeshellarg($php)
                ." artisan seo:sync-gsc-sites --user-id={$userId} --token-id={$tokenId} > /dev/null 2>&1 &",
            );
        }

        $message = $existing
            ? 'Google account reconnected. Refreshing its Search Console sites now...'
            : 'Google account connected. We are checking which Search Console sites you can access.';

        return redirect($googleToken->is_onboarding ? '/admin/onboarding' : '/admin')->with('success', $message);
    }

    private function getClient(): Client
    {
        $client = new Client;
        $client->setClientId(config('services.google.client_id'));
        $client->setClientSecret(config('services.google.client_secret'));
        $client->setRedirectUri(config('services.google.redirect_uri'));
        $client->addScope('https://www.googleapis.com/auth/webmasters.readonly');
        $client->addScope('https://www.googleapis.com/auth/userinfo.email');
        $client->setAccessType('offline');
        $client->setPrompt('consent');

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

        $httpClient = new \GuzzleHttp\Client([
            'handler' => $stack,
            'timeout' => 15.0,
            'connect_timeout' => 5.0,
        ]);
        $client->setHttpClient($httpClient);

        return $client;
    }
}
