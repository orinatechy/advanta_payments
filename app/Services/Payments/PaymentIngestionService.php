<?php

namespace App\Services\Payments;

use App\Models\PaymentTransaction;
use App\Models\Shortcode;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

class PaymentIngestionService
{
    /**
     * Validate and persist an immutable payment notification.
     *
     * @param  array<string, mixed>  $payload
     */
    public function ingest(array $payload): PaymentIngestionResult
    {
        $validator = Validator::make($payload, [
            'TransactionType' => ['required', 'string', 'max:100'],
            'TransID' => ['required', 'string', 'max:50'],
            'TransTime' => ['required', 'string', 'size:14', 'regex:/\A[0-9]{14}\z/'],
            'TransAmount' => ['required', 'string', 'max:128'],
            'BusinessShortCode' => ['required', 'string', 'max:30'],
            'BillRefNumber' => ['sometimes', 'nullable', 'string', 'max:100'],
            'InvoiceNumber' => ['sometimes', 'nullable', 'string', 'max:100'],
            'OrgAccountBalance' => ['sometimes', 'nullable', 'string', 'max:128'],
            'ThirdPartyTransID' => ['sometimes', 'nullable', 'string', 'max:100'],
            'MSISDN' => ['sometimes', 'nullable', 'string', 'max:255'],
            'FirstName' => ['sometimes', 'nullable', 'string', 'max:150'],
        ]);

        $validator->after(function ($validator) use ($payload): void {
            if (! $validator->errors()->has('TransTime') && isset($payload['TransTime']) && is_string($payload['TransTime'])) {
                try {
                    $this->parseProviderTime($payload['TransTime']);
                } catch (Throwable) {
                    $validator->errors()->add('TransTime', 'The payment timestamp is invalid.');
                }
            }

            foreach (['TransAmount', 'OrgAccountBalance'] as $amountField) {
                $amount = $payload[$amountField] ?? null;

                if ($amountField === 'OrgAccountBalance' && ($amount === null || $amount === '')) {
                    continue;
                }

                if (is_string($amount) && ! $validator->errors()->has($amountField)) {
                    try {
                        $this->normalizeAmount($amount);
                    } catch (Throwable) {
                        $validator->errors()->add($amountField, 'The monetary value must fit DECIMAL(18,2).');
                    }
                }
            }
        });

        $validated = $validator->validate();
        $shortcode = Shortcode::query()->where('shortcode', $validated['BusinessShortCode'])->first();

        if ($shortcode === null) {
            Log::warning('Payment notification references an unknown shortcode.', [
                'shortcode_fingerprint' => hash('sha256', $validated['BusinessShortCode']),
                'transaction_fingerprint' => hash('sha256', $validated['TransID']),
            ]);

            throw new UnknownPaymentShortcode;
        }

        $attributes = [
            'shortcode_id' => $shortcode->id,
            'TransactionType' => $validated['TransactionType'],
            'TransID' => $validated['TransID'],
            'TransTime' => $this->parseProviderTime($validated['TransTime'])->utc()->format('Y-m-d H:i:s'),
            'TransAmount' => $this->normalizeAmount($validated['TransAmount']),
            'BusinessShortCode' => $validated['BusinessShortCode'],
            'BillRefNumber' => $validated['BillRefNumber'] ?? null,
            'InvoiceNumber' => $validated['InvoiceNumber'] ?? null,
            'OrgAccountBalance' => isset($validated['OrgAccountBalance']) && $validated['OrgAccountBalance'] !== ''
                ? $this->normalizeAmount($validated['OrgAccountBalance'])
                : null,
            'ThirdPartyTransID' => $validated['ThirdPartyTransID'] ?? null,
            'MSISDN' => $validated['MSISDN'] ?? null,
            'FirstName' => $validated['FirstName'] ?? null,
        ];

        try {
            PaymentTransaction::query()->create($attributes);

            return new PaymentIngestionResult;
        } catch (QueryException $exception) {
            if (! $this->isDuplicateKey($exception)) {
                throw $exception;
            }

            $existing = PaymentTransaction::query()
                ->where('shortcode_id', $shortcode->id)
                ->where('TransID', $validated['TransID'])
                ->first();

            if ($existing === null) {
                throw $exception;
            }

            if ($this->matches($existing, $attributes)) {
                return new PaymentIngestionResult(duplicate: true);
            }

            Log::warning('Conflicting duplicate payment notification rejected.', [
                'shortcode_fingerprint' => hash('sha256', $validated['BusinessShortCode']),
                'transaction_fingerprint' => hash('sha256', $validated['TransID']),
                'conflicting_fields' => $this->conflictingFields($existing, $attributes),
            ]);

            return new PaymentIngestionResult(conflict: true);
        }
    }

    private function parseProviderTime(string $timestamp): CarbonImmutable
    {
        if (preg_match('/\A[0-9]{14}\z/', $timestamp) !== 1) {
            throw new \InvalidArgumentException('Invalid payment timestamp format.');
        }

        $date = DateTimeImmutable::createFromFormat(
            '!YmdHis',
            $timestamp,
            new DateTimeZone((string) config('payments.provider_timezone')),
        );
        $errors = DateTimeImmutable::getLastErrors();

        if ($date === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('YmdHis') !== $timestamp) {
            throw new \InvalidArgumentException('Invalid payment calendar date.');
        }

        return CarbonImmutable::instance($date);
    }

    private function normalizeAmount(string $amount): string
    {
        if (preg_match('/\A([0-9]+)(?:\.([0-9]{1,2}))?\z/', $amount, $matches) !== 1) {
            throw new \InvalidArgumentException('Invalid decimal amount.');
        }

        $whole = ltrim($matches[1], '0') ?: '0';
        $fraction = str_pad($matches[2] ?? '', 2, '0');

        if (strlen($whole) > 16) {
            throw new \InvalidArgumentException('Decimal amount exceeds DECIMAL(18,2).');
        }

        return $whole.'.'.$fraction;
    }

    private function isDuplicateKey(QueryException $exception): bool
    {
        return (int) ($exception->errorInfo[1] ?? 0) === 1062;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function matches(PaymentTransaction $existing, array $attributes): bool
    {
        foreach ($attributes as $attribute => $value) {
            $existingValue = match ($attribute) {
                'TransTime' => CarbonImmutable::parse((string) $existing->getRawOriginal('TransTime'), 'UTC')->format('Y-m-d H:i:s'),
                'TransAmount', 'OrgAccountBalance' => $existing->{$attribute} === null
                    ? null
                    : (string) $existing->{$attribute},
                default => $existing->{$attribute},
            };

            if ($existingValue !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return list<string>
     */
    private function conflictingFields(PaymentTransaction $existing, array $attributes): array
    {
        $fields = [];

        foreach ($attributes as $attribute => $value) {
            $existingValue = match ($attribute) {
                'TransTime' => CarbonImmutable::parse((string) $existing->getRawOriginal('TransTime'), 'UTC')->format('Y-m-d H:i:s'),
                'TransAmount', 'OrgAccountBalance' => $existing->{$attribute} === null
                    ? null
                    : (string) $existing->{$attribute},
                default => $existing->{$attribute},
            };

            if ($existingValue !== $value) {
                $fields[] = $attribute;
            }
        }

        return $fields;
    }
}
