<?php

namespace App\Services\Payments;

final readonly class PaymentIngestionResult
{
    public function __construct(public bool $duplicate = false, public bool $conflict = false) {}
}
