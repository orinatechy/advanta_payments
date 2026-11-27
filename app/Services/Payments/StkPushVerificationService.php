<?php

namespace App\Services\Payments;

use App\Models\StkPushAttempt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class StkPushVerificationService
{
    public function __construct(
        private readonly MpesaStkPushQueryService $queryService,
        private readonly StkPushPaymentReconciliationService $reconciliationService,
    ) {}

    public function verify(int $attemptId): string
    {
        $claimed = DB::transaction(function () use ($attemptId): ?StkPushAttempt {
            $attempt = StkPushAttempt::query()->whereKey($attemptId)->lockForUpdate()->first();
            if ($attempt === null || $attempt->checkout_request_id === null
                || in_array($attempt->verification_state, ['confirmed_success', 'confirmed_failure', 'investigation', 'exhausted'], true)
                || $attempt->reconciliation_state === 'reconciled') {
                return null;
            }

            $now = now('UTC');
            if ($attempt->verification_next_attempt_at !== null && $attempt->verification_next_attempt_at->isFuture()) {
                return null;
            }

            if ($attempt->verification_attempt_count >= (int) config('payments.stk_push.verification_max_attempts', 8)) {
                $attempt->update(['verification_state' => 'exhausted', 'verification_next_attempt_at' => null]);

                return null;
            }

            $attempt->update([
                'verification_state' => 'querying',
                'verification_attempt_count' => $attempt->verification_attempt_count + 1,
                'verification_last_attempt_at' => $now,
                'verification_next_attempt_at' => $now->copy()->addSeconds((int) config('payments.stk_push.verification_lease_seconds', 90)),
            ]);

            return $attempt->refresh();
        }, attempts: 3);

        if ($claimed === null) {
            return 'skipped';
        }

        try {
            $result = $this->queryService->query($claimed->shortcode, $claimed);
        } catch (Throwable $exception) {
            Log::warning('M-Pesa STK Push status query failed.', [
                'attempt_id' => $claimed->id,
                'exception_class' => $exception::class,
            ]);

            return $this->recordTemporaryFailure($claimed->id, 'transport');
        }

        $body = $result['body'];
        $safeResponse = array_intersect_key($body, array_flip([
            'ResponseCode', 'ResponseDescription', 'CheckoutRequestID', 'MerchantRequestID', 'ResultCode', 'ResultDesc', 'errorCode', 'errorMessage',
        ]));
        $responseCode = $this->scalar($body['ResponseCode'] ?? null);
        $resultCode = $this->scalar($body['ResultCode'] ?? null);
        $resultDescription = $this->scalar($body['ResultDesc'] ?? null);

        if (! $result['http_success'] || $responseCode !== '0' || $resultCode === null || ! ctype_digit($resultCode)) {
            return $this->recordTemporaryFailure($claimed->id, $safeResponse, $body);
        }

        $state = DB::transaction(function () use ($claimed, $body, $safeResponse, $resultCode, $resultDescription): string {
            $attempt = StkPushAttempt::query()->whereKey($claimed->id)->lockForUpdate()->firstOrFail();
            $returnedCheckoutId = $this->scalar($body['CheckoutRequestID'] ?? null);
            $returnedMerchantId = $this->scalar($body['MerchantRequestID'] ?? null);

            if (($returnedCheckoutId !== null && ! hash_equals((string) $attempt->checkout_request_id, $returnedCheckoutId))
                || ($returnedMerchantId !== null && $attempt->merchant_request_id !== null
                    && ! hash_equals($attempt->merchant_request_id, $returnedMerchantId))) {
                $attempt->update([
                    'verification_state' => 'investigation',
                    'verification_result_code' => $resultCode,
                    'verification_result_description' => $resultDescription,
                    'verification_response' => $safeResponse,
                    'verification_next_attempt_at' => null,
                    'reconciliation_state' => 'investigation',
                    'status' => 'callback_investigation',
                ]);

                return 'investigation';
            }

            if ($attempt->status === 'callback_investigation'
                || $attempt->callbackReceipts()->whereIn('processing_status', ['conflict', 'investigation'])->exists()) {
                $attempt->update([
                    'verification_state' => 'investigation',
                    'verification_result_code' => $resultCode,
                    'verification_result_description' => $resultDescription,
                    'verification_response' => $safeResponse,
                    'verification_next_attempt_at' => null,
                    'reconciliation_state' => 'investigation',
                    'status' => 'callback_investigation',
                ]);

                return 'investigation';
            }

            if ($attempt->provider_result_code !== null && (string) $attempt->provider_result_code !== $resultCode) {
                $attempt->update([
                    'verification_state' => 'investigation',
                    'verification_result_code' => $resultCode,
                    'verification_result_description' => $resultDescription,
                    'verification_response' => $safeResponse,
                    'verification_next_attempt_at' => null,
                    'reconciliation_state' => 'investigation',
                    'status' => 'callback_investigation',
                ]);

                return 'investigation';
            }

            $success = (int) $resultCode === 0;
            $attempt->update([
                'verification_state' => $success ? 'confirmed_success' : 'confirmed_failure',
                'verification_result_code' => $resultCode,
                'verification_result_description' => $resultDescription,
                'verification_response' => $safeResponse,
                'verification_next_attempt_at' => null,
                'status' => $success ? 'verified_awaiting_details' : 'provider_confirmed_failure',
                'reconciliation_state' => $success ? 'awaiting_details' : 'not_applicable',
            ]);

            return $success ? 'confirmed_success' : 'confirmed_failure';
        }, attempts: 3);

        if ($state === 'confirmed_success') {
            $this->reconciliationService->reconcile($claimed->id);
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>|string  $response
     * @param  array<string, mixed>  $providerBody
     */
    private function recordTemporaryFailure(int $attemptId, string|array $response, array $providerBody = []): string
    {
        return DB::transaction(function () use ($attemptId, $response, $providerBody): string {
            $attempt = StkPushAttempt::query()->whereKey($attemptId)->lockForUpdate()->firstOrFail();
            $maxAttempts = (int) config('payments.stk_push.verification_max_attempts', 8);
            $exhausted = $attempt->verification_attempt_count >= $maxAttempts;
            $base = max(1, (int) config('payments.stk_push.verification_retry_base_seconds', 60));
            $cap = max($base, (int) config('payments.stk_push.verification_retry_max_seconds', 3600));
            $delay = min($cap, $base * (2 ** max(0, $attempt->verification_attempt_count - 1)));
            $safe = is_array($response) ? $response : ['error' => $response];

            $attempt->update([
                'verification_state' => $exhausted ? 'exhausted' : 'temporary_failure',
                'verification_result_code' => $this->scalar($providerBody['ResultCode'] ?? null),
                'verification_result_description' => $this->scalar($providerBody['ResultDesc'] ?? null),
                'verification_response' => array_intersect_key($safe, array_flip([
                    'ResponseCode', 'ResponseDescription', 'CheckoutRequestID', 'MerchantRequestID', 'ResultCode', 'ResultDesc', 'errorCode', 'errorMessage', 'error',
                ])),
                'verification_next_attempt_at' => $exhausted ? null : now('UTC')->addSeconds($delay),
            ]);

            return $exhausted ? 'exhausted' : 'temporary_failure';
        }, attempts: 3);
    }

    private function scalar(mixed $value): ?string
    {
        return is_string($value) || is_int($value) ? (string) $value : null;
    }
}
