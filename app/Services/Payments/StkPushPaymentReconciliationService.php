<?php

namespace App\Services\Payments;

use App\Models\PaymentTransaction;
use App\Models\StkPushAttempt;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StkPushPaymentReconciliationService
{
    public function __construct(private readonly PaymentTransactionConsistencyMatcher $matcher) {}

    public function reconcile(int $attemptId): string
    {
        return DB::transaction(function () use ($attemptId): string {
            $attempt = StkPushAttempt::query()->whereKey($attemptId)->lockForUpdate()->first();
            if ($attempt === null) {
                return 'missing';
            }

            if ($attempt->reconciliation_state === 'reconciled' && $attempt->payment_transaction_id !== null) {
                return 'reconciled';
            }

            if ($attempt->verification_state !== 'confirmed_success'
                || $attempt->status === 'callback_investigation'
                || (int) ($attempt->verification_result_code ?? -1) !== 0) {
                return $attempt->reconciliation_state;
            }

            $issue = $this->evidenceIssue($attempt);
            if ($issue !== null) {
                $attempt->update(['reconciliation_state' => $issue === 'details' ? 'awaiting_details' : 'investigation']);
                if ($issue !== 'details') {
                    $attempt->update(['status' => 'callback_investigation']);
                }

                return $issue === 'details' ? 'awaiting_details' : 'investigation';
            }

            $attributes = [
                'shortcode_id' => $attempt->shortcode_id,
                'TransactionType' => $attempt->transaction_type,
                'TransID' => (string) $attempt->mpesa_receipt_number,
                'TransTime' => $attempt->provider_transaction_at->utc()->format('Y-m-d H:i:s'),
                'TransAmount' => $this->decimal((string) $attempt->callback_amount),
                'BusinessShortCode' => (string) ($attempt->party_b ?: $attempt->business_shortcode),
                'BillRefNumber' => $attempt->account_reference,
                'InvoiceNumber' => null,
                'OrgAccountBalance' => null,
                'ThirdPartyTransID' => null,
                'MSISDN' => $attempt->callback_mobile_number,
                'FirstName' => null,
            ];

            $existing = PaymentTransaction::query()
                ->where('shortcode_id', $attempt->shortcode_id)
                ->where('TransID', $attempt->mpesa_receipt_number)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                if (! $this->matcher->matches($existing, $attributes, true)) {
                    return $this->flagConflict($attempt, $existing->id, $this->matcher->conflictingFields($existing, $attributes, true));
                }

                $attempt->update([
                    'payment_transaction_id' => $existing->id,
                    'reconciliation_state' => 'reconciled',
                    'reconciled_at' => now('UTC'),
                    'status' => 'reconciled',
                ]);

                return 'reconciled';
            }

            try {
                $transaction = PaymentTransaction::query()->create($attributes);
            } catch (QueryException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1062) {
                    throw $exception;
                }

                $existing = PaymentTransaction::query()
                    ->where('shortcode_id', $attempt->shortcode_id)
                    ->where('TransID', $attempt->mpesa_receipt_number)
                    ->lockForUpdate()
                    ->first();

                if ($existing === null) {
                    throw $exception;
                }

                if (! $this->matcher->matches($existing, $attributes, true)) {
                    return $this->flagConflict($attempt, $existing->id, $this->matcher->conflictingFields($existing, $attributes, true));
                }

                $transaction = $existing;
            }

            $attempt->update([
                'payment_transaction_id' => $transaction->id,
                'reconciliation_state' => 'reconciled',
                'reconciled_at' => now('UTC'),
                'status' => 'reconciled',
            ]);

            return 'reconciled';
        }, attempts: 3);
    }

    private function evidenceIssue(StkPushAttempt $attempt): ?string
    {
        if ($attempt->verification_result_code === null || (int) $attempt->verification_result_code !== 0) {
            return 'investigation';
        }

        if ($attempt->callback_received_at === null) {
            return 'details';
        }

        if ($attempt->provider_result_code === null || (int) $attempt->provider_result_code !== 0) {
            return 'investigation';
        }

        if ($attempt->mpesa_receipt_number === null || $attempt->callback_amount === null
            || $attempt->callback_mobile_number === null || $attempt->provider_transaction_at === null) {
            return 'details';
        }

        if (preg_match('/\A[A-Za-z0-9]{6,64}\z/', $attempt->mpesa_receipt_number) !== 1) {
            return 'investigation';
        }

        if ($this->decimal((string) $attempt->callback_amount) !== $this->decimal((string) $attempt->amount)) {
            return 'investigation';
        }

        if ($this->normalizePhone($attempt->callback_mobile_number) !== $this->normalizePhone($attempt->phone_number)) {
            return 'investigation';
        }

        if ($attempt->party_b === null && $attempt->business_shortcode === null) {
            return 'investigation';
        }

        return null;
    }

    /** @param list<string> $fields */
    private function flagConflict(StkPushAttempt $attempt, int $transactionId, array $fields): string
    {
        $attempt->update([
            'payment_transaction_id' => $transactionId,
            'reconciliation_state' => 'investigation',
            'status' => 'callback_investigation',
        ]);
        Log::warning('STK Push reconciliation conflicts with an existing payment transaction.', [
            'attempt_id' => $attempt->id,
            'payment_transaction_id' => $transactionId,
            'conflicting_fields' => $fields,
        ]);

        return 'investigation';
    }

    private function normalizePhone(string $phone): ?string
    {
        $digits = ltrim($phone, '+');
        if (preg_match('/\A0([17][0-9]{8})\z/', $digits, $matches) === 1) {
            return '254'.$matches[1];
        }

        return preg_match('/\A254[17][0-9]{8}\z/', $digits) === 1 ? $digits : null;
    }

    private function decimal(string $amount): string
    {
        if (preg_match('/\A([0-9]+)(?:\.([0-9]{1,2}))?\z/', $amount, $matches) !== 1) {
            return 'invalid';
        }

        return (ltrim($matches[1], '0') ?: '0').'.'.str_pad($matches[2] ?? '', 2, '0');
    }
}
