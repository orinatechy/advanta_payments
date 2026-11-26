<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\PaymentQueryRequest;
use App\Models\Shortcode;
use App\Services\Payments\PaymentQueryCursorCodec;
use App\Services\Payments\PaymentQueryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Throwable;

class PaymentQueryController extends Controller
{
    public function __invoke(
        PaymentQueryRequest $request,
        PaymentQueryService $queryService,
        PaymentQueryCursorCodec $cursorCodec,
    ): JsonResponse {
        $shortcode = $request->attributes->get('authenticated_shortcode');

        if (! $shortcode instanceof Shortcode) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid authentication credentials.',
            ], 401, ['Cache-Control' => 'no-store, private']);
        }

        $filters = $request->queryFilters();
        $cursor = $cursorCodec->decode(
            $filters['cursor'],
            $shortcode->id,
            $filters['date'],
            $filters['mobile'],
        );

        if ($filters['cursor'] !== null && $cursor === null) {
            return response()->json([
                'success' => false,
                'message' => 'The pagination cursor is invalid or does not match this query.',
            ], 422, ['Cache-Control' => 'no-store, private']);
        }

        try {
            $result = $queryService->query(
                $shortcode->id,
                $filters,
                $filters['date'] === null ? null : $request->utcDateBoundaries(),
                $cursor,
                $cursorCodec,
            );
        } catch (Throwable $exception) {
            Log::error('Payment query could not be completed.', [
                'exception_class' => $exception::class,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to retrieve payment transactions.',
            ], 503, ['Cache-Control' => 'no-store, private']);
        }

        return response()->json([
            'success' => true,
            ...$result,
        ], 200, ['Cache-Control' => 'no-store, private']);
    }
}
