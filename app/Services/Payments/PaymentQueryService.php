<?php

namespace App\Services\Payments;

use App\Http\Resources\Api\V1\PaymentQueryTransactionResource;
use App\Models\PaymentTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Cursor;

class PaymentQueryService
{
    /**
     * @param  array{date: string|null, mobile: string|null, msisdn_values: list<string>, per_page: int, cursor: string|null}  $filters
     * @param  array{start: string, end: string}|null  $utcDateBoundaries
     * @return array{data: list<array<string, mixed>>, pagination: array{per_page: int, has_more: bool, next_cursor: string|null}}
     */
    public function query(
        int $shortcodeId,
        array $filters,
        ?array $utcDateBoundaries,
        ?Cursor $cursor,
        PaymentQueryCursorCodec $cursorCodec,
    ): array {
        $query = PaymentTransaction::query()
            ->where('shortcode_id', $shortcodeId)
            ->when($filters['msisdn_values'] !== [], function (Builder $query) use ($filters): void {
                $values = $filters['msisdn_values'];
                $placeholders = implode(', ', array_fill(0, count($values), '?'));

                $query->whereIn('MSISDN', $values)
                    ->whereRaw('BINARY MSISDN IN ('.$placeholders.')', $values);
            })
            ->when($utcDateBoundaries !== null, function (Builder $query) use ($utcDateBoundaries): void {
                $query->where('TransTime', '>=', $utcDateBoundaries['start'])
                    ->where('TransTime', '<', $utcDateBoundaries['end']);
            })
            ->orderBy('TransTime')
            ->orderBy('id');

        $transactions = $query->cursorPaginate(
            $filters['per_page'],
            [
                'id',
                'TransactionType',
                'TransID',
                'TransTime',
                'TransAmount',
                'BusinessShortCode',
                'BillRefNumber',
                'InvoiceNumber',
                'OrgAccountBalance',
                'ThirdPartyTransID',
                'MSISDN',
                'FirstName',
            ],
            'cursor',
            $cursor,
        );

        $data = [];

        foreach ($transactions->items() as $transaction) {
            $data[] = (new PaymentQueryTransactionResource($transaction))->resolve();
        }

        $nextCursor = $transactions->hasMorePages()
            ? $cursorCodec->encode($transactions->nextCursor(), $shortcodeId, $filters['date'], $filters['mobile'])
            : null;

        return [
            'data' => $data,
            'pagination' => [
                'per_page' => $filters['per_page'],
                'has_more' => $transactions->hasMorePages(),
                'next_cursor' => $nextCursor,
            ],
        ];
    }
}
