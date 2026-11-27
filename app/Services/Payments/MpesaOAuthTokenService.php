<?php

namespace App\Services\Payments;

use App\Models\Shortcode;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class MpesaOAuthTokenService
{
    public function accessToken(Shortcode $shortcode, ?string $environment = null): string
    {
        $environment ??= $shortcode->mpesa_environment;
        $consumerKey = (string) $shortcode->consumer_key;
        $consumerSecret = (string) $shortcode->consumer_secret;
        $credentialsFingerprint = hash('sha256', $consumerKey.'|'.$consumerSecret);
        $cacheKey = 'mpesa:oauth:'.$environment.':'.$shortcode->id.':'.$credentialsFingerprint;
        $cachedToken = Cache::get($cacheKey);

        if (is_string($cachedToken) && $cachedToken !== '') {
            return $cachedToken;
        }

        $response = Http::acceptJson()
            ->withBasicAuth($consumerKey, $consumerSecret)
            ->connectTimeout((int) config('payments.stk_push.connect_timeout', 3))
            ->timeout((int) config('payments.stk_push.timeout', 15))
            ->get($this->baseUrl($shortcode, $environment).'/oauth/v1/generate', ['grant_type' => 'client_credentials']);

        $body = $response->json();
        $token = is_array($body) ? ($body['access_token'] ?? null) : null;

        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new RuntimeException('M-Pesa OAuth token acquisition failed.');
        }

        $expiresIn = max(1, (int) ($body['expires_in'] ?? 3600) - 60);
        Cache::put($cacheKey, $token, $expiresIn);

        return $token;
    }

    public function baseUrl(Shortcode $shortcode, ?string $environment = null): string
    {
        $environment = ($environment ?? $shortcode->mpesa_environment) === 'sandbox' ? 'sandbox' : 'production';

        return (string) config("payments.stk_push.environments.{$environment}");
    }
}
