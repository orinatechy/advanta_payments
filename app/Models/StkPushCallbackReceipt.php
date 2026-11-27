<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string|null $callback_amount
 * @property CarbonImmutable|null $provider_transaction_at
 * @property CarbonImmutable $received_at
 * @property CarbonImmutable|null $processed_at
 * @property array<string, mixed> $raw_callback
 */
#[Fillable([
    'stk_push_attempt_id',
    'checkout_request_id',
    'merchant_request_id',
    'callback_hash',
    'provider_result_code',
    'provider_result_description',
    'mpesa_receipt_number',
    'callback_amount',
    'callback_mobile_number',
    'provider_transaction_at',
    'raw_callback',
    'processing_status',
    'processing_message',
    'duplicate_count',
    'received_at',
    'processed_at',
])]
class StkPushCallbackReceipt extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'callback_amount' => 'decimal:2',
            'provider_transaction_at' => 'immutable_datetime',
            'raw_callback' => 'array',
            'received_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<StkPushAttempt, $this>
     */
    public function attempt(): BelongsTo
    {
        return $this->belongsTo(StkPushAttempt::class, 'stk_push_attempt_id');
    }
}
