<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Payments\MpesaStkPushCallbackService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class StkPushCallbackController extends Controller
{
    public function __invoke(Request $request, MpesaStkPushCallbackService $callbackService): JsonResponse
    {
        $body = $request->getContent();
        if (strlen($body) > (int) config('payments.stk_push.callback_max_body_bytes', 32768)) {
            return $this->acknowledgement(1, 'Callback payload is too large.', 413);
        }

        try {
            $callbackService->receive($request->json()->all());
        } catch (ValidationException) {
            return $this->acknowledgement(1, 'Invalid callback payload.', 422);
        } catch (Throwable $exception) {
            Log::error('M-Pesa STK Push callback could not be processed.', [
                'exception_class' => $exception::class,
            ]);

            return $this->acknowledgement(1, 'Callback could not be durably recorded.', 503);
        }

        return $this->acknowledgement(0, 'Accepted');
    }

    private function acknowledgement(int $resultCode, string $description, int $status = 200): JsonResponse
    {
        return response()->json([
            'ResultCode' => $resultCode,
            'ResultDesc' => $description,
        ], $status, ['Cache-Control' => 'no-store, private']);
    }
}
