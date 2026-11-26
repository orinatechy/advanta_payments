<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * @property int $id
 * @property int $shortcode_id
 * @property string $TransactionType
 * @property string $TransID
 * @property CarbonImmutable $TransTime
 * @property numeric-string $TransAmount
 * @property string $BusinessShortCode
 * @property string|null $BillRefNumber
 * @property string|null $InvoiceNumber
 * @property numeric-string|null $OrgAccountBalance
 * @property string|null $ThirdPartyTransID
 * @property string|null $MSISDN
 * @property string|null $FirstName
 * @property CarbonImmutable $created_at
 */
#[Fillable([
    'shortcode_id',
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
])]
class PaymentTransaction extends Model
{
    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'TransTime' => 'immutable_datetime',
            'TransAmount' => 'decimal:2',
            'OrgAccountBalance' => 'decimal:2',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Shortcode, $this>
     */
    public function shortcode(): BelongsTo
    {
        return $this->belongsTo(Shortcode::class);
    }

    protected function performUpdate(Builder $query): bool
    {
        throw new LogicException('Payment transactions are immutable.');
    }

    protected function performDeleteOnModel(): void
    {
        throw new LogicException('Payment transactions cannot be deleted.');
    }
}
