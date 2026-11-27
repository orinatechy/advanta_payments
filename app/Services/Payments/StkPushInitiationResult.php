<?php

namespace App\Services\Payments;

use App\Models\StkPushAttempt;

final readonly class StkPushInitiationResult
{
    public function __construct(
        public ?StkPushAttempt $attempt,
        public bool $replayed = false,
        public bool $conflict = false,
        public bool $persisted = true,
    ) {}
}
