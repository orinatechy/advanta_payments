<?php

namespace App\Http\Resources;

use App\Models\PaymentTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PaymentTransaction
 */
class PaymentTransactionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $paymentTime = $this->TransTime->setTimezone('Africa/Nairobi');
        $receivedTime = $this->created_at->setTimezone('Africa/Nairobi');

        return [
            'TransactionType' => $this->TransactionType,
            'TransID' => $this->TransID,
            'TransTime' => $paymentTime->format('Y-m-d H:i:s'),
            'TransAmount' => $this->TransAmount,
            'BusinessShortCode' => $this->BusinessShortCode,
            'BillRefNumber' => $this->BillRefNumber,
            'InvoiceNumber' => $this->InvoiceNumber,
            'OrgAccountBalance' => $this->OrgAccountBalance,
            'ThirdPartyTransID' => $this->ThirdPartyTransID,
            'MSISDN' => $this->MSISDN,
            'FirstName' => $this->FirstName,
            'shortcode' => [
                'name' => $this->shortcode?->name,
                'value' => $this->shortcode->shortcode ?? $this->BusinessShortCode,
            ],
            'actual_payment_time' => $paymentTime->format('Y-m-d H:i:s'),
            'system_received_time' => $receivedTime->format('Y-m-d H:i:s'),
        ];
    }
}
