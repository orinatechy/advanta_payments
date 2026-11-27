<?php

namespace App\Services\Payments;

use App\Models\PaymentTransaction;
use Carbon\CarbonImmutable;

class PaymentTransactionConsistencyMatcher
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return list<string>
     */
    public function conflictingFields(PaymentTransaction $existing, array $attributes, bool $allowStkPhoneRepresentation = false): array
    {
        $fields = [];
        foreach ($attributes as $field => $value) {
            $stored = $this->normalizedStored($existing, $field);
            $incoming = $this->normalizedIncoming($field, $value);

            if ($field === 'MSISDN' && $allowStkPhoneRepresentation && $this->equivalentPhoneOrOpaque($stored, $incoming)) {
                continue;
            }

            if (in_array($field, ['BillRefNumber', 'InvoiceNumber', 'OrgAccountBalance', 'ThirdPartyTransID', 'MSISDN', 'FirstName'], true)
                && ($stored === null || $stored === '') !== ($incoming === null || $incoming === '')) {
                continue;
            }

            if ($stored !== $incoming) {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    /** @param array<string, mixed> $attributes */
    public function matches(PaymentTransaction $existing, array $attributes, bool $allowStkPhoneRepresentation = false): bool
    {
        return $this->conflictingFields($existing, $attributes, $allowStkPhoneRepresentation) === [];
    }

    private function normalizedStored(PaymentTransaction $transaction, string $field): mixed
    {
        $value = match ($field) {
            'TransTime' => CarbonImmutable::parse((string) $transaction->getRawOriginal('TransTime'), 'UTC')->format('Y-m-d H:i:s'),
            'TransAmount', 'OrgAccountBalance' => $transaction->{$field} === null ? null : (string) $transaction->{$field},
            default => $transaction->{$field},
        };

        return $value === '' ? null : $value;
    }

    private function normalizedIncoming(string $field, mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        return match ($field) {
            'TransAmount', 'OrgAccountBalance' => $this->normalizeDecimal((string) $value),
            default => $value,
        };
    }

    private function normalizeDecimal(string $value): string
    {
        if (preg_match('/\A([0-9]+)(?:\.([0-9]{1,2}))?\z/', $value, $matches) !== 1) {
            return $value;
        }

        return (ltrim($matches[1], '0') ?: '0').'.'.str_pad($matches[2] ?? '', 2, '0');
    }

    private function equivalentPhoneOrOpaque(mixed $left, mixed $right): bool
    {
        if ($left === null || $right === null) {
            return $left === $right;
        }

        $leftPhone = $this->normalizeKenyanPhone((string) $left);
        $rightPhone = $this->normalizeKenyanPhone((string) $right);

        if ($leftPhone !== null && $rightPhone !== null) {
            return hash_equals($leftPhone, $rightPhone);
        }

        if (($leftPhone === null) !== ($rightPhone === null)) {
            return true;
        }

        return hash_equals((string) $left, (string) $right);
    }

    private function normalizeKenyanPhone(string $value): ?string
    {
        $digits = ltrim($value, '+');
        if (preg_match('/\A0([17][0-9]{8})\z/', $digits, $matches) === 1) {
            return '254'.$matches[1];
        }

        return preg_match('/\A254[17][0-9]{8}\z/', $digits) === 1 ? $digits : null;
    }
}
