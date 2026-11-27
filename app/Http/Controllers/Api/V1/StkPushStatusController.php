<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Shortcode;
use App\Models\StkPushAttempt;
use App\Services\Payments\StkPushCustomerStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StkPushStatusController extends Controller
{
    public function __invoke(Request $request, string $requestId, StkPushCustomerStatus $customerStatus): JsonResponse
    {
        $shortcode = $request->attributes->get('authenticated_shortcode');
        if (! $shortcode instanceof Shortcode) {
            return response()->json(['success' => false, 'message' => 'Invalid authentication credentials.'], 401);
        }

        $attempt = StkPushAttempt::query()
            ->where('shortcode_id', $shortcode->id)
            ->where('checkout_request_id', $requestId)
            ->first();

        if ($attempt === null) {
            return response()->json(['success' => false, 'message' => 'STK Push request not found.'], 404);
        }

        $status = $customerStatus->forAttempt($attempt);
        $providerConfirmed = in_array($attempt->verification_state, ['confirmed_success', 'confirmed_failure'], true);
        $resultCode = $providerConfirmed ? $attempt->verification_result_code : $attempt->provider_result_code;
        $resultDescription = $providerConfirmed
            ? $attempt->verification_result_description
            : $attempt->provider_result_description;

        return response()->json([
            'request_id' => $attempt->checkout_request_id,
            'status' => $status,
            'amount' => number_format((float) $attempt->amount, 2, '.', ''),
            'mobile' => $attempt->phone_number,
            'account_reference' => $attempt->account_reference,
            'receipt_number' => $attempt->mpesa_receipt_number,
            'transaction_date' => $this->nairobiIso8601($attempt->provider_transaction_at?->toImmutable()),
            'result_code' => $resultCode,
            'result_description' => $resultDescription,
            'result_source' => $resultCode === null ? null : ($providerConfirmed ? 'provider_verified' : 'callback_unverified'),
            'result_verified' => $resultCode !== null && $providerConfirmed,
            'created_at' => $this->nairobiIso8601($attempt->created_at?->toImmutable()),
            'updated_at' => $this->nairobiIso8601($attempt->updated_at?->toImmutable()),
        ], 200, ['Cache-Control' => 'no-store, private']);
    }

    private function nairobiIso8601(?CarbonImmutable $value): ?string
    {
        return $value?->setTimezone('Africa/Nairobi')->toIso8601String();
    }
}
