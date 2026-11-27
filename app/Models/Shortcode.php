<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'name',
    'shortcode',
    'username',
    'password',
    'is_active',
    'consumer_key',
    'consumer_secret',
    'passkey',
    'transaction_type',
    'party_b',
    'mpesa_environment',
    'stk_push_enabled',
])]
#[Hidden(['password', 'consumer_key', 'consumer_secret', 'passkey'])]
class Shortcode extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'consumer_key' => 'encrypted',
            'consumer_secret' => 'encrypted',
            'passkey' => 'encrypted',
            'stk_push_enabled' => 'boolean',
        ];
    }

    public function canInitiateStkPush(): bool
    {
        return $this->is_active && $this->stk_push_enabled;
    }

    /**
     * @return HasMany<PaymentTransaction, $this>
     */
    public function paymentTransactions(): HasMany
    {
        return $this->hasMany(PaymentTransaction::class);
    }

    /**
     * @return HasMany<StkPushAttempt, $this>
     */
    public function stkPushAttempts(): HasMany
    {
        return $this->hasMany(StkPushAttempt::class);
    }
}
