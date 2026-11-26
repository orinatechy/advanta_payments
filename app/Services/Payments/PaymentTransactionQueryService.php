<?php

namespace App\Services\Payments;

use App\Models\PaymentTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class PaymentTransactionQueryService
{
    /**
     * @param  array{shortcode_id: int|null, transaction_id: string|null, bill_reference: string|null, transaction_type: string|null, start_date: string|null, start_time: string|null, end_date: string|null, end_time: string|null, per_page: int}  $filters
     * @param  array{start: string|null, end: string|null}  $utcBoundaries
     * @return array{transactions: array{data: list<array<string, mixed>>}, summary: array{total_transactions: int, total_collections: string}, transaction_types: Collection<int, string>, pagination: array{previous_url: string|null, next_url: string|null, has_more_pages: bool, count: int, per_page: int}}
     */
    public function index(array $filters, array $utcBoundaries): array
    {
        $query = $this->filteredQuery($filters, $utcBoundaries);

        $summary = (clone $query)
            ->selectRaw('COUNT(*) AS total_transactions, COALESCE(SUM(TransAmount), CAST(0 AS DECIMAL(18, 2))) AS total_collections')
            ->first();

        $transactions = (clone $query)
            ->select([
                'payment_transactions.id',
                'payment_transactions.shortcode_id',
                'payment_transactions.TransactionType',
                'payment_transactions.TransID',
                'payment_transactions.TransTime',
                'payment_transactions.TransAmount',
                'payment_transactions.BusinessShortCode',
                'payment_transactions.BillRefNumber',
                'payment_transactions.FirstName',
            ])
            ->with(['shortcode:id,name,shortcode'])
            ->orderByDesc('payment_transactions.TransTime')
            ->orderByDesc('payment_transactions.id')
            ->cursorPaginate($filters['per_page'])
            ->withQueryString();

        $pagination = [
            'previous_url' => $transactions->previousPageUrl(),
            'next_url' => $transactions->nextPageUrl(),
            'has_more_pages' => $transactions->hasMorePages(),
            'count' => $transactions->count(),
            'per_page' => $filters['per_page'],
        ];

        $rows = $transactions->getCollection()
            ->map(fn (PaymentTransaction $transaction): array => $this->listingRow($transaction))
            ->all();

        return [
            'transactions' => ['data' => array_values($rows)],
            'summary' => [
                'total_transactions' => (int) ($summary?->getAttribute('total_transactions') ?? 0),
                'total_collections' => $this->decimalString((string) ($summary?->getAttribute('total_collections') ?? '0.00')),
            ],
            'transaction_types' => PaymentTransaction::query()
                ->select('TransactionType')
                ->distinct()
                ->orderBy('TransactionType')
                ->pluck('TransactionType')
                ->map(static fn (mixed $type): string => (string) $type)
                ->values(),
            'pagination' => $pagination,
        ];
    }

    public function details(PaymentTransaction $transaction): PaymentTransaction
    {
        return $transaction->load('shortcode:id,name,shortcode');
    }

    /**
     * @param  array{shortcode_id: int|null, transaction_id: string|null, bill_reference: string|null, transaction_type: string|null, start_date: string|null, start_time: string|null, end_date: string|null, end_time: string|null, per_page: int}  $filters
     * @param  array{start: string|null, end: string|null}  $utcBoundaries
     * @return Builder<PaymentTransaction>
     */
    private function filteredQuery(array $filters, array $utcBoundaries): Builder
    {
        return PaymentTransaction::query()
            ->when($filters['shortcode_id'] !== null, fn (Builder $query): Builder => $query->where('shortcode_id', $filters['shortcode_id']))
            ->when($filters['transaction_id'] !== null, fn (Builder $query): Builder => $query->where('TransID', $filters['transaction_id']))
            ->when($filters['bill_reference'] !== null, fn (Builder $query): Builder => $query->where('BillRefNumber', $filters['bill_reference']))
            ->when($filters['transaction_type'] !== null, fn (Builder $query): Builder => $query->where('TransactionType', $filters['transaction_type']))
            ->when($utcBoundaries['start'] !== null, fn (Builder $query): Builder => $query->where('TransTime', '>=', $utcBoundaries['start']))
            ->when($utcBoundaries['end'] !== null, fn (Builder $query): Builder => $query->where('TransTime', '<', $utcBoundaries['end']));
    }

    /**
     * @return array<string, mixed>
     */
    private function listingRow(PaymentTransaction $transaction): array
    {
        $shortcode = $transaction->shortcode;

        return [
            'id' => $transaction->id,
            'transaction_id' => $transaction->TransID,
            'shortcode' => [
                'id' => $transaction->shortcode_id,
                'name' => $shortcode->name,
                'value' => $transaction->BusinessShortCode,
            ],
            'customer_name' => $transaction->FirstName,
            'bill_reference' => $transaction->BillRefNumber,
            'transaction_type' => $transaction->TransactionType,
            'amount' => $transaction->TransAmount,
            'payment_time' => $transaction->TransTime
                ->setTimezone('Africa/Nairobi')
                ->format('Y-m-d H:i:s'),
        ];
    }

    private function decimalString(string $amount): string
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return (ltrim($whole, '0') ?: '0').'.'.str_pad(substr($fraction, 0, 2), 2, '0');
    }
}
