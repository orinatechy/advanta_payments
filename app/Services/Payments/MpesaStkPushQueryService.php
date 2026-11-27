<?php

namespace App\Services\Payments;

use App\Models\Shortcode;
use App\Models\StkPushAttempt;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class MpesaStkPushQueryService
{
    public function __construct(private readonly MpesaOAuthTokenService $tokenService) {}

    /** @return array{http_success: bool, body: array<string, mixed>} */
    public function query(Shortcode $shortcode, StkPushAttempt $attempt): array
    {
        if (blank($attempt->checkout_request_id)) {
            throw new RuntimeException('Cannot query an STK Push attempt without CheckoutRequestID.');
        }

        $timestamp = now((string) config('payments.provider_timezone', 'Africa/Nairobi'))->format('YmdHis');
        $businessShortcode = (string) ($attempt->business_shortcode ?: $shortcode->shortcode);
        $environment = $attempt->environment;
        $password = base64_encode($businessShortcode.(string) $shortcode->passkey.$timestamp);
        $response = Http::acceptJson()
            ->asJson()
            ->withToken($this->tokenService->accessToken($shortcode, $environment))
            ->connectTimeout((int) config('payments.stk_push.connect_timeout', 3))
            ->timeout((int) config('payments.stk_push.timeout', 15))
            ->post($this->tokenService->baseUrl($shortcode, $environment).'/mpesa/stkpushquery/v1/query', [
                'BusinessShortCode' => $businessShortcode,
                'Password' => $password,
                'Timestamp' => $timestamp,
                'CheckoutRequestID' => $attempt->checkout_request_id,
            ]);

        $body = $response->json();

        return ['http_success' => $response->successful(), 'body' => is_array($body) ? $body : []];
    }
}
