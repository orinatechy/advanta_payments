<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\InitiateStkPushRequest;
use App\Models\Shortcode;
use App\Models\StkPushAttempt;
use App\Services\Payments\StkPushInitiationWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

class StkPushController extends Controller
{
    public function __invoke(
        InitiateStkPushRequest $request,
        StkPushInitiationWorkflow $workflow,
    ): JsonResponse {
        $shortcode = $request->attributes->get('authenticated_shortcode');
        if (! $shortcode instanceof Shortcode) {
            return $this->error('Invalid authentication credentials.', 401);
        }

        if (! $shortcode->canInitiateStkPush()) {
            return $this->error('This shortcode is not eligible for STK Push.', 403);
        }

        if (blank($shortcode->consumer_key) || blank($shortcode->consumer_secret) || blank($shortcode->passkey)
            || blank($shortcode->transaction_type)) {
            return $this->error('STK Push is not fully configured for this shortcode.', 422);
        }

        $result = $workflow->initiate($shortcode, (string) Str::uuid(), [
            'phone_number' => (string) $request->validated('phone_number'),
            'amount' => (int) $request->validated('amount'),
            'account_reference' => (string) ($request->validated('account_reference') ?? ''),
        ]);

        if (! $result->persisted || $result->attempt === null) {
            return $this->error('Unable to persist the payment attempt.', 503);
        }

        return $this->attemptResponse($result->attempt);
    }

    private function attemptResponse(StkPushAttempt $attempt): JsonResponse
    {
        $status = match ($attempt->status) {
            'accepted' => 202,
            'rejected', 'failed', 'provider_confirmed_failure' => 502,
            default => 202,
        };

        return response()->json([
            'success' => ! in_array($attempt->status, ['rejected', 'failed', 'provider_confirmed_failure'], true),
            'message' => match ($attempt->status) {
                'accepted' => 'STK Push request accepted by M-Pesa.',
                'initiating' => 'STK Push request is being processed.',
                'unknown' => 'The provider outcome is unknown. Check the request status before submitting another prompt.',
                'rejected', 'failed' => 'M-Pesa did not accept the STK Push request.',
                'success_callback_unverified' => 'A successful callback was received; payment remains unverified.',
                'callback_failed' => 'M-Pesa reported a failed or cancelled payment request.',
                'callback_investigation' => 'A callback requires investigation.',
                'verified_awaiting_details' => 'M-Pesa confirmed checkout success; payment details are awaiting reconciliation.',
                'provider_confirmed_failure' => 'M-Pesa confirmed that the checkout did not complete.',
                'reconciled' => 'The payment was verified and recorded.',
                default => 'STK Push request status is unavailable.',
            },
            'data' => [
                'attempt_id' => $attempt->id,
                'status' => $attempt->status,
                'merchant_request_id' => $attempt->merchant_request_id,
                'checkout_request_id' => $attempt->checkout_request_id,
                'provider_response' => $attempt->initiation_response,
            ],
        ], $status, ['Cache-Control' => 'no-store, private']);
    }

    private function error(string $message, int $status): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
        ], $status, ['Cache-Control' => 'no-store, private']);
    }
}
