<?php

namespace App\Services\Payments;

use App\Models\StkPushAttempt;
use App\Models\StkPushCallbackReceipt;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class MpesaStkPushCallbackService
{
    public function __construct(private readonly StkPushPaymentReconciliationService $reconciliationService) {}

    /**
     * Durably record a callback and apply it to a matching attempt when available.
     *
     * @param  array<string, mixed>  $payload
     * @return array{status: string, receipt_id: int}
     */
    public function receive(array $payload): array
    {
        $callback = $this->prepare($payload);

        try {
            return DB::transaction(function () use ($callback, $payload): array {
                $receipt = StkPushCallbackReceipt::query()->create([
                    ...$callback,
                    'raw_callback' => $payload,
                    'processing_status' => 'unmatched',
                    'received_at' => now('UTC'),
                ]);

                $attempt = StkPushAttempt::query()
                    ->where('checkout_request_id', $callback['checkout_request_id'])
                    ->lockForUpdate()
                    ->first();

                if ($attempt === null) {
                    return ['status' => 'unmatched', 'receipt_id' => $receipt->id];
                }

                $this->applyReceipt($receipt, $attempt);

                return ['status' => $receipt->processing_status, 'receipt_id' => $receipt->id];
            }, attempts: 3);
        } catch (QueryException $exception) {
            if (! $this->isDuplicateKey($exception)) {
                throw $exception;
            }

            $receipt = StkPushCallbackReceipt::query()
                ->where('callback_hash', $callback['callback_hash'])
                ->firstOrFail();

            StkPushCallbackReceipt::query()->whereKey($receipt->id)->increment('duplicate_count');

            return ['status' => 'duplicate', 'receipt_id' => $receipt->id];
        }
    }

    /**
     * Match durable unmatched callbacks to attempts after initiation identifiers are saved.
     */
    public function reconcileUnmatchedForCheckoutRequestId(string $checkoutRequestId): int
    {
        $processed = 0;

        StkPushCallbackReceipt::query()
            ->where('checkout_request_id', $checkoutRequestId)
            ->where('processing_status', 'unmatched')
            ->orderBy('id')
            ->chunkById(100, function ($receipts) use (&$processed): void {
                foreach ($receipts as $receipt) {
                    $wasMatched = DB::transaction(function () use ($receipt): bool {
                        $lockedReceipt = StkPushCallbackReceipt::query()
                            ->whereKey($receipt->id)
                            ->lockForUpdate()
                            ->first();

                        if ($lockedReceipt === null || $lockedReceipt->processing_status !== 'unmatched') {
                            return false;
                        }

                        $attempt = StkPushAttempt::query()
                            ->where('checkout_request_id', $lockedReceipt->checkout_request_id)
                            ->lockForUpdate()
                            ->first();

                        if ($attempt === null) {
                            return false;
                        }

                        $this->applyReceipt($lockedReceipt, $attempt);

                        return true;
                    }, attempts: 3);

                    if ($wasMatched) {
                        $processed++;
                    }
                }
            });

        return $processed;
    }

    public function reconcileAllUnmatched(): int
    {
        $processed = 0;

        StkPushCallbackReceipt::query()
            ->where('processing_status', 'unmatched')
            ->select(['id', 'checkout_request_id'])
            ->orderBy('id')
            ->chunkById(500, function ($receipts) use (&$processed): void {
                foreach ($receipts->pluck('checkout_request_id')->unique() as $checkoutRequestId) {
                    $processed += $this->reconcileUnmatchedForCheckoutRequestId((string) $checkoutRequestId);
                }
            });

        return $processed;
    }

    /**
     * Attach an unmatched receipt only after an operator has reviewed and selected its attempt.
     */
    public function manuallyAttachUnmatchedReceipt(int $receiptId, int $attemptId): bool
    {
        return DB::transaction(function () use ($receiptId, $attemptId): bool {
            $receipt = StkPushCallbackReceipt::query()->whereKey($receiptId)->lockForUpdate()->firstOrFail();
            $attempt = StkPushAttempt::query()->whereKey($attemptId)->lockForUpdate()->firstOrFail();

            if ($receipt->processing_status !== 'unmatched') {
                return false;
            }

            if ($attempt->checkout_request_id !== null
                && ! hash_equals($attempt->checkout_request_id, $receipt->checkout_request_id)) {
                $receipt->update([
                    'stk_push_attempt_id' => $attempt->id,
                    'processing_status' => 'conflict',
                    'processing_message' => 'Operator-selected attempt has a different CheckoutRequestID.',
                    'processed_at' => now('UTC'),
                ]);
                $attempt->update(['status' => 'callback_investigation']);

                return false;
            }

            $this->applyReceipt($receipt, $attempt);

            return true;
        }, attempts: 3);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function prepare(array $payload): array
    {
        $validator = Validator::make($payload, [
            'Body' => ['required', 'array'],
            'Body.stkCallback' => ['required', 'array'],
            'Body.stkCallback.MerchantRequestID' => ['required', 'string', 'max:100'],
            'Body.stkCallback.CheckoutRequestID' => ['required', 'string', 'max:100'],
            'Body.stkCallback.ResultCode' => ['required', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_int($value) && (! is_string($value) || preg_match('/\A\d+\z/', $value) !== 1)) {
                    $fail('The result code must be an integer.');
                }
            }],
            'Body.stkCallback.ResultDesc' => ['required', 'string'],
            'Body.stkCallback.CallbackMetadata' => ['sometimes', 'nullable', 'array'],
            'Body.stkCallback.CallbackMetadata.Item' => ['sometimes', 'array'],
            'Body.stkCallback.CallbackMetadata.Item.*' => ['array'],
            'Body.stkCallback.CallbackMetadata.Item.*.Name' => ['required', 'string', 'max:100'],
            'Body.stkCallback.CallbackMetadata.Item.*.Value' => ['sometimes', 'nullable'],
        ]);

        $validated = $validator->validate();
        $stkCallback = $validated['Body']['stkCallback'];
        $items = $stkCallback['CallbackMetadata']['Item'] ?? [];
        $metadata = [];

        foreach ($items as $item) {
            $name = $item['Name'];
            $metadata[$name] = $item['Value'] ?? null;
        }

        $normalizedCallback = $this->canonicalize($stkCallback);

        return [
            'checkout_request_id' => $stkCallback['CheckoutRequestID'],
            'merchant_request_id' => $stkCallback['MerchantRequestID'],
            'callback_hash' => hash('sha256', json_encode($normalizedCallback, JSON_THROW_ON_ERROR)),
            'provider_result_code' => (string) $stkCallback['ResultCode'],
            'provider_result_description' => $stkCallback['ResultDesc'],
            'mpesa_receipt_number' => $this->scalarString($metadata['MpesaReceiptNumber'] ?? null),
            'callback_amount' => $this->normalizeAmount($metadata['Amount'] ?? null),
            'callback_mobile_number' => $this->scalarString($metadata['PhoneNumber'] ?? null),
            'provider_transaction_at' => $this->parseProviderTime($metadata['TransactionDate'] ?? null)?->utc()->format('Y-m-d H:i:s'),
        ];
    }

    private function applyReceipt(StkPushCallbackReceipt $receipt, StkPushAttempt $attempt): void
    {
        $receipt->update(['stk_push_attempt_id' => $attempt->id]);
        $receipt->refresh();

        if ($attempt->verification_state === 'confirmed_success'
            && $attempt->verification_result_code !== null
            && (string) $attempt->verification_result_code !== $receipt->provider_result_code) {
            $receipt->update([
                'processing_status' => 'conflict',
                'processing_message' => 'Callback outcome conflicts with the provider-side checkout query.',
                'processed_at' => now('UTC'),
            ]);
            $attempt->update([
                'status' => 'callback_investigation',
                'reconciliation_state' => 'investigation',
            ]);

            return;
        }

        if ($attempt->provider_result_code !== null) {
            if ($this->matchesPreviouslyAppliedCallback($receipt, $attempt)) {
                $receipt->update([
                    'processing_status' => 'duplicate',
                    'processing_message' => 'An equivalent callback outcome was already recorded.',
                    'processed_at' => now('UTC'),
                ]);

                return;
            }

            $receipt->update([
                'processing_status' => 'conflict',
                'processing_message' => 'A different callback outcome was already recorded; the new callback is retained for investigation.',
                'processed_at' => now('UTC'),
            ]);
            $attempt->update(['status' => 'callback_investigation']);

            return;
        }

        $resultCode = (int) $receipt->provider_result_code;
        $issue = $this->investigationReason($receipt, $attempt);
        $isSuccessfulCallback = $resultCode === 0;

        $verifiedSuccess = $attempt->verification_state === 'confirmed_success'
            && (string) $attempt->verification_result_code === $receipt->provider_result_code
            && (int) $receipt->provider_result_code === 0;

        $attempt->update([
            'provider_result_code' => $receipt->provider_result_code,
            'provider_result_description' => $receipt->provider_result_description,
            'mpesa_receipt_number' => $receipt->mpesa_receipt_number,
            'callback_amount' => $receipt->callback_amount,
            'callback_mobile_number' => $receipt->callback_mobile_number,
            'provider_transaction_at' => $receipt->provider_transaction_at,
            'callback_received_at' => $receipt->received_at,
            'status' => $issue !== null
                ? 'callback_investigation'
                : ($verifiedSuccess ? 'verified_awaiting_details' : ($isSuccessfulCallback ? 'success_callback_unverified' : 'callback_failed')),
            'reconciliation_state' => $issue !== null
                ? 'investigation'
                : ($verifiedSuccess ? 'awaiting_details' : $attempt->reconciliation_state),
        ]);

        $receipt->update([
            'processing_status' => $issue !== null ? 'investigation' : 'processed',
            'processing_message' => $issue,
            'processed_at' => now('UTC'),
        ]);

        if ($verifiedSuccess && $issue === null) {
            $this->reconciliationService->reconcile((int) $attempt->id);
        }
    }

    private function investigationReason(StkPushCallbackReceipt $receipt, StkPushAttempt $attempt): ?string
    {
        if ($attempt->merchant_request_id !== null
            && ! hash_equals($attempt->merchant_request_id, $receipt->merchant_request_id)) {
            return 'MerchantRequestID does not match the stored initiation response.';
        }

        if ((int) $receipt->provider_result_code !== 0) {
            return null;
        }

        if ($receipt->mpesa_receipt_number === null
            || preg_match('/\A[A-Za-z0-9]{6,64}\z/', $receipt->mpesa_receipt_number) !== 1) {
            return 'Successful callback has a missing or invalid M-Pesa receipt number.';
        }

        if ($receipt->callback_amount === null) {
            return 'Successful callback has a missing or invalid amount.';
        }

        $callbackAmount = $this->normalizeAmount($receipt->getRawOriginal('callback_amount'));
        $requestedAmount = $this->normalizeAmount($attempt->getRawOriginal('amount'));
        if ($callbackAmount === null || $callbackAmount !== $requestedAmount) {
            return 'Callback amount does not match the requested amount.';
        }

        $callbackMobile = $this->normalizePhone($receipt->callback_mobile_number);
        $requestedMobile = $this->normalizePhone($attempt->phone_number);
        if ($callbackMobile === null || $requestedMobile === null || ! hash_equals($requestedMobile, $callbackMobile)) {
            return 'Callback mobile number does not match the requested mobile number.';
        }

        if ($receipt->provider_transaction_at === null) {
            return 'Successful callback has a missing or invalid transaction date.';
        }

        $callback = $receipt->raw_callback['Body']['stkCallback'] ?? [];
        if (is_array($callback)) {
            $items = $callback['CallbackMetadata']['Item'] ?? [];
            $names = [];
            foreach (is_array($items) ? $items : [] as $item) {
                if (is_array($item) && is_string($item['Name'] ?? null)) {
                    $names[$item['Name']] = true;
                }
            }
            if (! isset($names['Amount'], $names['MpesaReceiptNumber'], $names['PhoneNumber'], $names['TransactionDate'])) {
                return 'Successful callback is missing required verification metadata.';
            }
        }

        if (DB::table('stk_push_attempts')
            ->where('mpesa_receipt_number', $receipt->mpesa_receipt_number)
            ->where('id', '!=', $attempt->id)
            ->lockForUpdate()
            ->value('id') !== null) {
            return 'M-Pesa receipt number is already associated with another attempt.';
        }

        $rawCallback = $receipt->raw_callback['Body']['stkCallback'] ?? [];
        $items = is_array($rawCallback) ? ($rawCallback['CallbackMetadata']['Item'] ?? []) : [];
        $seenMetadata = [];
        foreach (is_array($items) ? $items : [] as $item) {
            if (is_array($item) && is_string($item['Name'] ?? null)) {
                $name = $item['Name'];
                $value = $item['Value'] ?? null;
                if (array_key_exists($name, $seenMetadata) && $seenMetadata[$name] !== $value) {
                    return 'Callback contains conflicting duplicate metadata names.';
                }
                $seenMetadata[$name] = $value;
            }
        }

        return null;
    }

    private function matchesPreviouslyAppliedCallback(StkPushCallbackReceipt $receipt, StkPushAttempt $attempt): bool
    {
        $transactionDateMatches = $attempt->provider_transaction_at === null || $receipt->provider_transaction_at === null
            ? $attempt->provider_transaction_at === null && $receipt->provider_transaction_at === null
            : $attempt->provider_transaction_at->equalTo($receipt->provider_transaction_at);

        return $attempt->provider_result_code === $receipt->provider_result_code
            && $attempt->provider_result_description === $receipt->provider_result_description
            && $attempt->mpesa_receipt_number === $receipt->mpesa_receipt_number
            && $attempt->callback_amount === $receipt->callback_amount
            && $attempt->callback_mobile_number === $receipt->callback_mobile_number
            && $transactionDateMatches;
    }

    private function normalizeAmount(mixed $amount): ?string
    {
        if (! is_int($amount) && ! is_float($amount) && ! is_string($amount)) {
            return null;
        }

        $amountString = (string) $amount;
        if (preg_match('/\A([0-9]{1,16})(?:\.([0-9]{1,2}))?\z/', $amountString, $matches) !== 1) {
            return null;
        }

        return ltrim($matches[1], '0') === '' ? '0.'.str_pad($matches[2] ?? '', 2, '0') : ltrim($matches[1], '0').'.'.str_pad($matches[2] ?? '', 2, '0');
    }

    private function normalizePhone(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $normalized = ltrim($phone, '+');
        if (preg_match('/\A0([17][0-9]{8})\z/', $normalized, $matches) === 1) {
            return '254'.$matches[1];
        }

        return preg_match('/\A254[17][0-9]{8}\z/', $normalized) === 1 ? $normalized : null;
    }

    private function parseProviderTime(mixed $value): ?CarbonImmutable
    {
        if (! is_int($value) && ! is_string($value)) {
            return null;
        }

        $timestamp = (string) $value;
        if (preg_match('/\A[0-9]{14}\z/', $timestamp) !== 1) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat(
            '!YmdHis',
            $timestamp,
            new DateTimeZone((string) config('payments.provider_timezone', 'Africa/Nairobi')),
        );
        $errors = DateTimeImmutable::getLastErrors();

        if ($date === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('YmdHis') !== $timestamp) {
            return null;
        }

        return CarbonImmutable::instance($date);
    }

    private function scalarString(mixed $value): ?string
    {
        return is_int($value) || is_float($value) || is_string($value) ? (string) $value : null;
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private function canonicalize(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonicalize($item);
            }
        }

        if (array_is_list($value)) {
            if (isset($value[0]['Name']) && is_array($value[0])) {
                usort($value, fn (array $left, array $right): int => [$left['Name'] ?? '', $left['Value'] ?? null] <=> [$right['Name'] ?? '', $right['Value'] ?? null]);
            }

            return $value;
        }

        ksort($value);

        return $value;
    }

    private function isDuplicateKey(QueryException $exception): bool
    {
        return ($exception->errorInfo[0] ?? null) === '23000'
            && (int) ($exception->errorInfo[1] ?? 0) === 1062;
    }
}
