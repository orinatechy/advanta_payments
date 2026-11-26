<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Payments\PaymentAcknowledgement;
use App\Services\Payments\PaymentIngestionService;
use App\Services\Payments\UnknownPaymentShortcode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

class PaymentConfirmationController extends Controller
{
    public function __invoke(
        Request $request,
        PaymentIngestionService $ingestionService,
        PaymentAcknowledgement $acknowledgement,
    ): JsonResponse {
        if (strlen($request->getContent()) > (int) config('payments.confirmation.max_body_bytes')) {
            return $acknowledgement->rejected('payload_too_large', 413);
        }

        if (! $request->isJson()) {
            return $acknowledgement->rejected('invalid_payload', 422);
        }

        try {
            $payload = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $acknowledgement->rejected('invalid_payload', 422);
        }

        if (! is_array($payload) || array_is_list($payload)) {
            return $acknowledgement->rejected('invalid_payload', 422);
        }

        try {
            $result = $ingestionService->ingest($payload);
        } catch (ValidationException) {
            return $acknowledgement->rejected('invalid_payload', 422);
        } catch (UnknownPaymentShortcode) {
            return $acknowledgement->rejected('unknown_shortcode', 422);
        } catch (Throwable $exception) {
            Log::error('Payment notification could not be persisted.', [
                'exception_class' => $exception::class,
            ]);

            return $acknowledgement->rejected('unavailable', 503);
        }

        if ($result->conflict) {
            return $acknowledgement->rejected('conflicting_duplicate', 409);
        }

        return $acknowledgement->accepted($result->duplicate);
    }
}
