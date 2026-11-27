<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $amount
 * @property string|null $callback_amount
 * @property string|null $callback_mobile_number
 * @property CarbonImmutable|null $provider_transaction_at
 * @property CarbonImmutable|null $callback_received_at
 * @property string|null $business_shortcode
 * @property string|null $party_b
 * @property array<string, mixed>|null $initiation_response
 * @property string $verification_state
 * @property string|null $verification_result_code
 * @property string|null $verification_result_description
 * @property int $verification_attempt_count
 * @property CarbonImmutable|null $verification_last_attempt_at
 * @property CarbonImmutable|null $verification_next_attempt_at
 * @property array<string, mixed>|null $verification_response
 * @property string $reconciliation_state
 * @property string $description
 * @property CarbonImmutable|null $reconciled_at
 * @property int|null $payment_transaction_id
 */
#[Fillable([
    'shortcode_id',
    'idempotency_key',
    'request_hash',
    'phone_number',
    'amount',
    'account_reference',
    'description',
    'transaction_type',
    'environment',
    'status',
    'merchant_request_id',
    'checkout_request_id',
    'initiation_response',
    'provider_result_code',
    'provider_result_description',
    'mpesa_receipt_number',
    'callback_amount',
    'callback_mobile_number',
    'provider_transaction_at',
    'callback_received_at',
    'business_shortcode',
    'party_b',
    'verification_state',
    'verification_result_code',
    'verification_result_description',
    'verification_attempt_count',
    'verification_last_attempt_at',
    'verification_next_attempt_at',
    'verification_response',
    'reconciliation_state',
    'reconciled_at',
    'payment_transaction_id',
])]
class StkPushAttempt extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'initiation_response' => 'array',
            'callback_amount' => 'decimal:2',
            'provider_transaction_at' => 'immutable_datetime',
            'callback_received_at' => 'immutable_datetime',
            'verification_attempt_count' => 'integer',
            'verification_last_attempt_at' => 'immutable_datetime',
            'verification_next_attempt_at' => 'immutable_datetime',
            'verification_response' => 'array',
            'reconciled_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Shortcode, $this>
     */
    public function shortcode(): BelongsTo
    {
        return $this->belongsTo(Shortcode::class);
    }

    /**
     * @return HasMany<StkPushCallbackReceipt, $this>
     */
    public function callbackReceipts(): HasMany
    {
        return $this->hasMany(StkPushCallbackReceipt::class);
    }

    /**
     * @return BelongsTo<PaymentTransaction, $this>
     */
    public function paymentTransaction(): BelongsTo
    {
        return $this->belongsTo(PaymentTransaction::class);
    }
}
