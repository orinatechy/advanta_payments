<?php

namespace App\Http\Controllers;

use App\Http\Requests\TransactionIndexRequest;
use App\Http\Resources\PaymentTransactionResource;
use App\Models\PaymentTransaction;
use App\Models\Shortcode;
use App\Services\Payments\PaymentTransactionQueryService;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

class TransactionController extends Controller
{
    public function index(
        TransactionIndexRequest $request,
        PaymentTransactionQueryService $queryService,
    ): Response {
        $filters = $request->filters();
        $result = $queryService->index($filters, $request->utcBoundaries());

        return Inertia::render('Transactions/Index', [
            ...$result,
            'filters' => $filters,
            'shortcodes' => Shortcode::query()
                ->select(['id', 'name', 'shortcode', 'is_active'])
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function show(
        PaymentTransaction $paymentTransaction,
        PaymentTransactionQueryService $queryService,
    ): JsonResponse {
        $transaction = $queryService->details($paymentTransaction);

        return (new PaymentTransactionResource($transaction))
            ->response()
            ->header('Cache-Control', 'private, no-store');
    }
}
