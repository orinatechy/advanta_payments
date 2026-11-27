<?php

namespace App\Services\Payments;

use App\Models\Shortcode;
use App\Models\StkPushAttempt;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class MpesaStkPushService
{
    public function __construct(private readonly MpesaOAuthTokenService $tokenService) {}

    /**
     * Send an STK Push request once. Any transport failure is left in an unknown state
     * because the provider may have received the request before the connection failed.
     *
     * @param  array{phone_number: string, amount: int, account_reference: string, description?: string}  $input
     */
    public function initiate(Shortcode $shortcode, StkPushAttempt $attempt, array $input): StkPushAttempt
    {
        try {
            $accessToken = $this->tokenService->accessToken($shortcode);
        } catch (ConnectionException|RuntimeException $exception) {
            $attempt->update([
                'status' => 'failed',
                'initiation_response' => ['error' => 'OAuth token acquisition failed.'],
            ]);

            return $attempt->refresh();
        }

        $timestamp = now((string) config('payments.provider_timezone', 'Africa/Nairobi'))->format('YmdHis');
        $password = base64_encode($shortcode->shortcode.$shortcode->passkey.$timestamp);
        $callbackUrl = rtrim((string) config('app.url'), '/').'/api/v1/payments/stk-push/callback';

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->withToken($accessToken)
                ->connectTimeout((int) config('payments.stk_push.connect_timeout', 3))
                ->timeout((int) config('payments.stk_push.timeout', 15))
                ->post($this->baseUrl($shortcode).'/mpesa/stkpush/v1/processrequest', [
                    'BusinessShortCode' => $shortcode->shortcode,
                    'Password' => $password,
                    'Timestamp' => $timestamp,
                    'TransactionType' => $shortcode->transaction_type,
                    'Amount' => $input['amount'],
                    'PartyA' => $input['phone_number'],
                    'PartyB' => $shortcode->party_b ?: $shortcode->shortcode,
                    'PhoneNumber' => $input['phone_number'],
                    'CallBackURL' => $callbackUrl,
                    'AccountReference' => $input['account_reference'],
                    'TransactionDesc' => $input['description'] ?? 'Payment',
                ]);
        } catch (ConnectionException) {
            $attempt->update([
                'status' => 'unknown',
                'initiation_response' => ['error' => 'Provider request outcome is unknown after a connection failure.'],
            ]);

            return $attempt->refresh();
        }

        $body = $response->json();
        $safeResponse = is_array($body) ? $this->safeProviderResponse($body) : ['body' => null];

        if ($response->successful()
            && (string) ($body['ResponseCode'] ?? '') === '0'
            && filled($body['MerchantRequestID'] ?? null)
            && filled($body['CheckoutRequestID'] ?? null)) {
            $attempt->update([
                'status' => 'accepted',
                'merchant_request_id' => (string) $body['MerchantRequestID'],
                'checkout_request_id' => (string) $body['CheckoutRequestID'],
                'initiation_response' => $safeResponse,
            ]);

            return $attempt->refresh();
        }

        $providerReturnedDecision = is_array($body) && array_key_exists('ResponseCode', $body);
        $attempt->update([
            'status' => $response->serverError() || ($response->successful() && ! $providerReturnedDecision)
                ? 'unknown'
                : 'rejected',
            'initiation_response' => $safeResponse,
        ]);

        return $attempt->refresh();
    }

    private function baseUrl(Shortcode $shortcode): string
    {
        $key = $shortcode->mpesa_environment === 'sandbox' ? 'sandbox' : 'production';

        return (string) config("payments.stk_push.environments.{$key}");
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function safeProviderResponse(array $body): array
    {
        return array_intersect_key($body, array_flip([
            'ResponseCode',
            'ResponseDescription',
            'CustomerMessage',
            'MerchantRequestID',
            'CheckoutRequestID',
            'errorCode',
            'errorMessage',
        ]));
    }
}
