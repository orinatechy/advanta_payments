<?php

namespace App\Services\Payments;

use App\Models\StkPushAttempt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Pagination\LengthAwarePaginator;

class StkPushAdminQueryService
{
    public function __construct(private readonly StkPushCustomerStatus $customerStatus) {}

    /**
     * @param  array{start_date: string, end_date: string, shortcode_id: int|null, mobile: string|null, status: string|null, account_reference: string|null, checkout_request_id: string|null, mpesa_receipt_number: string|null, per_page: int}  $filters
     * @param  array{start: string, end: string}  $utcBoundaries
     * @return array{attempts: LengthAwarePaginator<int, array{id: int, created_at: string|null, shortcode: array{name: string, value: string, is_active: bool}, mobile: string, amount: string, account_reference: string, checkout_request_id: string|null, receipt_number: string|null, status: string, can_verify: bool}>, summary: array{total_requests: int, successful: int, processing: int, verifying: int, failed: int, cancelled: int, unknown: int}}
     */
    public function index(array $filters, array $utcBoundaries): array
    {
        $query = $this->filteredQuery($filters, $utcBoundaries);
        $expression = $this->customerStatus->expression();
        $groupedCounts = (clone $query)
            ->selectRaw('('.$expression.') AS customer_status, COUNT(*) AS request_count')
            ->groupBy('customer_status')
            ->get();
        $counts = [
            'SUCCESS' => 0,
            'PROCESSING' => 0,
            'VERIFYING' => 0,
            'FAILED' => 0,
            'CANCELLED' => 0,
            'UNKNOWN' => 0,
        ];

        foreach ($groupedCounts as $count) {
            $status = (string) $count->getAttribute('customer_status');
            if (array_key_exists($status, $counts)) {
                $counts[$status] = (int) $count->getAttribute('request_count');
            }
        }

        $attempts = (clone $query)
            ->select([
                'stk_push_attempts.id',
                'stk_push_attempts.shortcode_id',
                'stk_push_attempts.phone_number',
                'stk_push_attempts.amount',
                'stk_push_attempts.account_reference',
                'stk_push_attempts.description',
                'stk_push_attempts.checkout_request_id',
                'stk_push_attempts.mpesa_receipt_number',
                'stk_push_attempts.verification_state',
                'stk_push_attempts.verification_attempt_count',
                'stk_push_attempts.verification_next_attempt_at',
                'stk_push_attempts.reconciliation_state',
                'stk_push_attempts.created_at',
            ])
            ->selectRaw('('.$expression.') AS customer_status')
            ->with('shortcode:id,name,shortcode,is_active')
            ->orderByDesc('stk_push_attempts.created_at')
            ->orderByDesc('stk_push_attempts.id')
            ->paginate($filters['per_page'])
            ->withQueryString();

        $attempts->setCollection($attempts->getCollection()->map(fn (StkPushAttempt $attempt): array => [
            'id' => $attempt->id,
            'created_at' => $attempt->created_at?->setTimezone('Africa/Nairobi')->format('Y-m-d H:i:s'),
            'shortcode' => [
                'name' => $attempt->shortcode->name,
                'value' => $attempt->shortcode->shortcode,
                'is_active' => $attempt->shortcode->is_active,
            ],
            'mobile' => $attempt->phone_number,
            'amount' => number_format((float) $attempt->amount, 2, '.', ''),
            'account_reference' => $attempt->account_reference,
            'checkout_request_id' => $attempt->checkout_request_id,
            'receipt_number' => $attempt->mpesa_receipt_number,
            'status' => (string) $attempt->getAttribute('customer_status'),
            'can_verify' => $this->canVerify($attempt),
        ])->values());

        return [
            'attempts' => $attempts,
            'summary' => [
                'total_requests' => array_sum($counts),
                'successful' => $counts['SUCCESS'],
                'processing' => $counts['PROCESSING'],
                'verifying' => $counts['VERIFYING'],
                'failed' => $counts['FAILED'],
                'cancelled' => $counts['CANCELLED'],
                'unknown' => $counts['UNKNOWN'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function details(StkPushAttempt $attempt): array
    {
        $attempt->load([
            'shortcode:id,name,shortcode,is_active',
            'callbackReceipts' => fn (HasMany $query) => $query
                ->select([
                    'id',
                    'stk_push_attempt_id',
                    'checkout_request_id',
                    'merchant_request_id',
                    'provider_result_code',
                    'provider_result_description',
                    'mpesa_receipt_number',
                    'callback_amount',
                    'callback_mobile_number',
                    'provider_transaction_at',
                    'processing_status',
                    'processing_message',
                    'duplicate_count',
                    'received_at',
                ])
                ->orderBy('received_at')
                ->orderBy('id'),
            'paymentTransaction:id,shortcode_id,TransID',
        ]);

        $initiation = $attempt->initiation_response ?? [];
        $providerFields = ['ResponseCode', 'ResponseDescription', 'CustomerMessage', 'MerchantRequestID', 'CheckoutRequestID'];
        $callbackHistory = $attempt->callbackReceipts->map(fn ($receipt): array => [
            'received_at' => $receipt->received_at->setTimezone('Africa/Nairobi')->format('Y-m-d H:i:s'),
            'checkout_request_id' => $receipt->checkout_request_id,
            'merchant_request_id' => $receipt->merchant_request_id,
            'processing_status' => $receipt->processing_status,
            'result_code' => $receipt->provider_result_code,
            'result_description' => $receipt->provider_result_description,
            'amount' => $receipt->callback_amount,
            'mobile' => $receipt->callback_mobile_number,
            'receipt_number' => $receipt->mpesa_receipt_number,
            'transaction_date' => $receipt->provider_transaction_at?->setTimezone('Africa/Nairobi')->format('Y-m-d H:i:s'),
            'duplicate_count' => $receipt->duplicate_count,
            'investigation' => in_array($receipt->processing_status, ['conflict', 'investigation'], true),
            'investigation_reason' => in_array($receipt->processing_status, ['conflict', 'investigation'], true)
                ? $receipt->processing_message
                : null,
        ])->values()->all();
        $payment = $attempt->paymentTransaction;

        return [
            'request' => [
                'id' => $attempt->id,
                'shortcode' => [
                    'name' => $attempt->shortcode->name,
                    'value' => $attempt->business_shortcode ?: $attempt->shortcode->shortcode,
                    'is_active' => $attempt->shortcode->is_active,
                ],
                'mobile' => $attempt->phone_number,
                'amount' => number_format((float) $attempt->amount, 2, '.', ''),
                'account_reference' => $attempt->account_reference,
                'description' => $attempt->description,
                'created_at' => $attempt->created_at?->setTimezone('Africa/Nairobi')->format('Y-m-d H:i:s'),
                'status' => $this->customerStatus->forAttempt($attempt),
                'internal_status' => $attempt->status,
            ],
            'can_verify' => $this->canVerify($attempt),
            'initiation' => array_intersect_key($initiation, array_flip($providerFields)),
            'callback' => [
                'result_code' => $attempt->provider_result_code,
                'result_description' => $attempt->provider_result_description,
                'amount' => $attempt->callback_amount,
                'mobile' => $attempt->callback_mobile_number,
                'receipt_number' => $attempt->mpesa_receipt_number,
                'transaction_date' => $attempt->provider_transaction_at?->setTimezone('Africa/Nairobi')->format('Y-m-d H:i:s'),
                'received_at' => $attempt->callback_received_at?->setTimezone('Africa/Nairobi')->format('Y-m-d H:i:s'),
            ],
            'verification' => [
                'state' => $attempt->verification_state,
                'result_code' => $attempt->verification_result_code,
                'result_description' => $attempt->verification_result_description,
                'attempt_count' => $attempt->verification_attempt_count,
                'last_attempt_at' => $attempt->verification_last_attempt_at?->setTimezone('Africa/Nairobi')->format('Y-m-d H:i:s'),
                'next_attempt_at' => $attempt->verification_next_attempt_at?->setTimezone('Africa/Nairobi')->format('Y-m-d H:i:s'),
            ],
            'reconciliation' => [
                'state' => $attempt->reconciliation_state,
                'reconciled_at' => $attempt->reconciled_at?->setTimezone('Africa/Nairobi')->format('Y-m-d H:i:s'),
                'payment_transaction' => $payment === null ? null : [
                    'transaction_id' => $payment->TransID,
                    'url' => route('transactions.show', $payment->id),
                ],
                'investigation_reason' => $this->investigationReason($attempt, $callbackHistory),
            ],
            'callbacks' => $callbackHistory,
        ];
    }

    /**
     * @param  array{start_date: string, end_date: string, shortcode_id: int|null, mobile: string|null, status: string|null, account_reference: string|null, checkout_request_id: string|null, mpesa_receipt_number: string|null, per_page: int}  $filters
     * @param  array{start: string, end: string}  $utcBoundaries
     * @return Builder<StkPushAttempt>
     */
    private function filteredQuery(array $filters, array $utcBoundaries): Builder
    {
        $query = StkPushAttempt::query()
            ->where('created_at', '>=', $utcBoundaries['start'])
            ->where('created_at', '<', $utcBoundaries['end'])
            ->when($filters['shortcode_id'] !== null, fn (Builder $builder): Builder => $builder->where('shortcode_id', $filters['shortcode_id']))
            ->when($filters['mobile'] !== null, fn (Builder $builder): Builder => $builder->where('phone_number', $filters['mobile']))
            ->when($filters['account_reference'] !== null, fn (Builder $builder): Builder => $builder->where('account_reference', $filters['account_reference']))
            ->when($filters['checkout_request_id'] !== null, fn (Builder $builder): Builder => $builder->where('checkout_request_id', $filters['checkout_request_id']))
            ->when($filters['mpesa_receipt_number'] !== null, fn (Builder $builder): Builder => $builder->where('mpesa_receipt_number', $filters['mpesa_receipt_number']));

        if ($filters['status'] !== null) {
            $query->whereRaw('('.$this->customerStatus->expression().') = ?', [$filters['status']]);
        }

        return $query;
    }

    /** @param array<int, array<string, mixed>> $callbackHistory */
    private function investigationReason(StkPushAttempt $attempt, array $callbackHistory): ?string
    {
        foreach ($callbackHistory as $receipt) {
            if (is_string($receipt['investigation_reason'] ?? null) && $receipt['investigation_reason'] !== '') {
                return $receipt['investigation_reason'];
            }
        }

        if (in_array($attempt->verification_state, ['investigation', 'exhausted'], true)
            || $attempt->reconciliation_state === 'investigation'
            || $attempt->status === 'callback_investigation') {
            return 'This request requires administrator review.';
        }

        return null;
    }

    private function canVerify(StkPushAttempt $attempt): bool
    {
        return $attempt->checkout_request_id !== null
            && ! in_array($attempt->verification_state, ['confirmed_success', 'confirmed_failure', 'investigation', 'exhausted'], true)
            && $attempt->reconciliation_state !== 'reconciled'
            && $attempt->verification_attempt_count < (int) config('payments.stk_push.verification_max_attempts', 8)
            && ($attempt->verification_next_attempt_at === null || ! $attempt->verification_next_attempt_at->isFuture());
    }
}
