<?php

namespace App\Services\Payments;

use Illuminate\Http\JsonResponse;

class PaymentAcknowledgement
{
    public function accepted(bool $duplicate = false): JsonResponse
    {
        $configuration = config('payments.acknowledgement');

        return $this->respond(
            $configuration['success_code'],
            $duplicate ? $configuration['duplicate_message'] : $configuration['success_message'],
            (int) $configuration['success_status'],
        );
    }

    public function rejected(string $reason, int $status): JsonResponse
    {
        $configuration = config('payments.acknowledgement');

        return $this->respond(
            $configuration['failure_code'],
            $configuration['messages'][$reason] ?? $configuration['messages']['unavailable'],
            $status,
        );
    }

    private function respond(int|string $code, string $message, int $status): JsonResponse
    {
        $configuration = config('payments.acknowledgement');

        return response()->json([
            $configuration['code_field'] => $code,
            $configuration['message_field'] => $message,
        ], $status);
    }
}
