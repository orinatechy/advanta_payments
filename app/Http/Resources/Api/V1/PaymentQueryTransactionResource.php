<?php

namespace App\Http\Resources\Api\V1;

use App\Models\PaymentTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PaymentTransaction
 */
class PaymentQueryTransactionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'TransactionType' => $this->TransactionType,
            'TransID' => $this->TransID,
            'TransTime' => $this->TransTime
                ->setTimezone((string) config('payments.provider_timezone', 'Africa/Nairobi'))
                ->format('Y-m-d H:i:s'),
            'TransAmount' => $this->TransAmount,
            'BusinessShortCode' => $this->BusinessShortCode,
            'BillRefNumber' => $this->BillRefNumber,
            'InvoiceNumber' => $this->InvoiceNumber,
            'OrgAccountBalance' => $this->OrgAccountBalance,
            'ThirdPartyTransID' => $this->ThirdPartyTransID,
            'MSISDN' => $this->MSISDN,
            'FirstName' => $this->FirstName,
        ];
    }
}
