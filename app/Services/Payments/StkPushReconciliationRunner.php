<?php

namespace App\Services\Payments;

use App\Models\StkPushAttempt;

class StkPushReconciliationRunner
{
    public function __construct(
        private readonly StkPushVerificationService $verificationService,
        private readonly StkPushPaymentReconciliationService $reconciliationService,
    ) {}

    /** @return array{queried: int, reconciled: int, awaiting_details: int, investigated: int} */
    public function run(int $limit): array
    {
        $limit = max(1, min($limit, 250));
        $ids = StkPushAttempt::query()
            ->whereNotNull('checkout_request_id')
            ->whereNotIn('verification_state', ['confirmed_failure', 'investigation', 'exhausted'])
            ->whereNotIn('reconciliation_state', ['reconciled', 'investigation'])
            ->where(function ($query): void {
                $query->whereIn('verification_state', ['pending', 'temporary_failure', 'querying'])
                    ->orWhere(function ($verified): void {
                        $verified->where('verification_state', 'confirmed_success')
                            ->whereNotNull('callback_received_at');
                    });
            })
            ->where(function ($query): void {
                $query->whereNull('verification_next_attempt_at')
                    ->orWhere('verification_next_attempt_at', '<=', now('UTC'))
                    ->orWhere(function ($verified): void {
                        $verified->where('verification_state', 'confirmed_success')
                            ->whereNotNull('callback_received_at');
                    });
            })
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'status', 'verification_state', 'checkout_request_id', 'callback_received_at', 'verification_next_attempt_at']);

        $stats = ['queried' => 0, 'reconciled' => 0, 'awaiting_details' => 0, 'investigated' => 0];
        foreach ($ids as $attempt) {
            if ($attempt->verification_state === 'confirmed_success') {
                $result = $this->reconciliationService->reconcile((int) $attempt->id);
            } else {
                $stats['queried']++;
                $result = $this->verificationService->verify((int) $attempt->id);
            }

            if ($result === 'reconciled') {
                $stats['reconciled']++;
            } elseif ($result === 'awaiting_details' || $result === 'confirmed_success') {
                $stats['awaiting_details']++;
            } elseif ($result === 'investigation') {
                $stats['investigated']++;
            }
        }

        return $stats;
    }
}
