<?php

namespace App\Services\Payments;

use App\Models\StkPushAttempt;

class StkPushCustomerStatus
{
    /** @return literal-string */
    public function expression(): string
    {
        return <<<'SQL'
            CASE
                WHEN stk_push_attempts.verification_state IN ('investigation', 'exhausted')
                    OR stk_push_attempts.reconciliation_state = 'investigation'
                    OR stk_push_attempts.status IN ('unknown', 'callback_investigation')
                    THEN 'UNKNOWN'
                WHEN stk_push_attempts.verification_state = 'confirmed_success'
                    AND stk_push_attempts.verification_result_code = '0'
                    AND stk_push_attempts.provider_result_code = '0'
                    AND stk_push_attempts.reconciliation_state = 'reconciled'
                    AND stk_push_attempts.status = 'reconciled'
                    AND stk_push_attempts.payment_transaction_id IS NOT NULL
                    AND EXISTS (
                        SELECT 1 FROM payment_transactions
                        WHERE payment_transactions.id = stk_push_attempts.payment_transaction_id
                            AND payment_transactions.shortcode_id = stk_push_attempts.shortcode_id
                            AND payment_transactions.TransID = stk_push_attempts.mpesa_receipt_number
                    )
                    THEN 'SUCCESS'
                WHEN stk_push_attempts.verification_state = 'confirmed_failure'
                    AND stk_push_attempts.verification_result_code = '1032'
                    THEN 'CANCELLED'
                WHEN stk_push_attempts.verification_state = 'confirmed_failure'
                    THEN 'FAILED'
                WHEN stk_push_attempts.verification_state IN ('querying', 'temporary_failure', 'confirmed_success')
                    OR stk_push_attempts.status IN ('success_callback_unverified', 'callback_failed', 'verified_awaiting_details')
                    OR stk_push_attempts.provider_result_code IS NOT NULL
                    THEN 'VERIFYING'
                WHEN stk_push_attempts.status IN ('initiating', 'accepted')
                    OR stk_push_attempts.verification_state = 'pending'
                    THEN 'PROCESSING'
                ELSE 'UNKNOWN'
            END
            SQL;
    }

    public function forAttempt(StkPushAttempt $attempt): string
    {
        $status = StkPushAttempt::query()
            ->whereKey($attempt->id)
            ->selectRaw($this->expression().' AS customer_status')
            ->value('customer_status');

        return is_string($status) ? $status : 'UNKNOWN';
    }
}
