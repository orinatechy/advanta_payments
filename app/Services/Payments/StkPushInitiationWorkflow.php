<?php

namespace App\Services\Payments;

use App\Models\Shortcode;
use App\Models\StkPushAttempt;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Throwable;

class StkPushInitiationWorkflow
{
    public function __construct(
        private readonly MpesaStkPushService $providerService,
        private readonly MpesaStkPushCallbackService $callbackService,
    ) {}

    /**
     * @param  array{phone_number: string, amount: int, account_reference?: string|null, description?: string}  $input
     */
    public function initiate(Shortcode $shortcode, string $idempotencyKey, array $input): StkPushInitiationResult
    {
        $phone = preg_replace('/^0/', '254', ltrim($input['phone_number'], '+'));
        $normalizedInput = [
            'phone_number' => is_string($phone) ? $phone : $input['phone_number'],
            'amount' => $input['amount'],
            'account_reference' => trim($input['account_reference'] ?? '') ?: 'Payment',
            'description' => trim($input['description'] ?? 'Payment'),
        ];
        $hashInput = [
            'phone_number' => $normalizedInput['phone_number'],
            'amount' => $normalizedInput['amount'],
            'account_reference' => $normalizedInput['account_reference'],
        ];
        if ($normalizedInput['description'] !== 'Payment') {
            $hashInput['description'] = $normalizedInput['description'];
        }
        $requestHash = hash('sha256', json_encode($hashInput, JSON_THROW_ON_ERROR));

        try {
            $attempt = StkPushAttempt::query()->create([
                'shortcode_id' => $shortcode->id,
                'business_shortcode' => $shortcode->shortcode,
                'party_b' => $shortcode->party_b ?: $shortcode->shortcode,
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $requestHash,
                'phone_number' => $normalizedInput['phone_number'],
                'amount' => $normalizedInput['amount'],
                'account_reference' => $normalizedInput['account_reference'],
                'description' => $normalizedInput['description'],
                'transaction_type' => $shortcode->transaction_type,
                'environment' => $shortcode->mpesa_environment,
                'status' => 'initiating',
            ]);
        } catch (QueryException $exception) {
            $attempt = StkPushAttempt::query()
                ->where('shortcode_id', $shortcode->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($attempt === null) {
                Log::error('M-Pesa STK Push attempt could not be persisted.', ['exception_class' => $exception::class]);

                return new StkPushInitiationResult(attempt: null, persisted: false);
            }

            if (! hash_equals($attempt->request_hash, $requestHash)) {
                return new StkPushInitiationResult(attempt: $attempt, conflict: true);
            }

            return new StkPushInitiationResult(attempt: $attempt, replayed: true);
        }

        try {
            $attempt = $this->providerService->initiate($shortcode, $attempt, $normalizedInput);
        } catch (Throwable $exception) {
            Log::error('M-Pesa STK Push initiation failed unexpectedly.', [
                'attempt_id' => $attempt->id,
                'exception_class' => $exception::class,
            ]);
            $attempt->update([
                'status' => 'unknown',
                'initiation_response' => ['error' => 'Provider request outcome is unknown.'],
            ]);
            $attempt->refresh();
        }

        if ($attempt->checkout_request_id !== null) {
            try {
                $this->callbackService->reconcileUnmatchedForCheckoutRequestId($attempt->checkout_request_id);
                $attempt->refresh();
            } catch (Throwable $exception) {
                Log::error('Unmatched M-Pesa callback could not be matched after initiation.', [
                    'attempt_id' => $attempt->id,
                    'exception_class' => $exception::class,
                ]);
            }
        }

        return new StkPushInitiationResult(attempt: $attempt);
    }
}
