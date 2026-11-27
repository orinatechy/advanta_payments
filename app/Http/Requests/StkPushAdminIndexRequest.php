<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use LogicException;

class StkPushAdminIndexRequest extends FormRequest
{
    private const USER_TIMEZONE = 'Africa/Nairobi';

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, array<mixed>|string> */
    public function rules(): array
    {
        return [
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'shortcode_id' => ['nullable', 'integer', 'min:1', 'exists:shortcodes,id'],
            'mobile' => ['nullable', 'string', 'max:16', 'regex:/\A(?:\+?254|0)[17][0-9]{8}\z/'],
            'status' => ['nullable', Rule::in(['PROCESSING', 'VERIFYING', 'SUCCESS', 'FAILED', 'CANCELLED', 'UNKNOWN'])],
            'account_reference' => ['nullable', 'string', 'max:12'],
            'checkout_request_id' => ['nullable', 'string', 'max:100'],
            'mpesa_receipt_number' => ['nullable', 'string', 'max:64'],
            'per_page' => ['nullable', 'integer', Rule::in([25, 50, 100])],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $startDate = $this->input('start_date');
            $endDate = $this->input('end_date');

            if (! is_string($startDate) || ! is_string($endDate)) {
                return;
            }

            try {
                if ($this->localDate($startDate)->greaterThan($this->localDate($endDate))) {
                    $validator->errors()->add('end_date', 'The end date must be on or after the start date.');
                }
            } catch (LogicException) {
                $validator->errors()->add('end_date', 'The selected date range is invalid.');
            }
        });
    }

    /**
     * @return array{start_date: string, end_date: string, shortcode_id: int|null, mobile: string|null, status: string|null, account_reference: string|null, checkout_request_id: string|null, mpesa_receipt_number: string|null, per_page: int}
     */
    public function filters(): array
    {
        $validated = $this->validated();
        $startDate = $validated['start_date'] ?? null;
        $endDate = $validated['end_date'] ?? null;

        if ($startDate === null && $endDate === null) {
            $today = CarbonImmutable::now(self::USER_TIMEZONE)->toDateString();
            $startDate = $today;
            $endDate = $today;
        } else {
            $startDate ??= $endDate;
            $endDate ??= $startDate;
        }

        $mobile = $validated['mobile'] ?? null;
        if (is_string($mobile)) {
            $digits = ltrim($mobile, '+');
            $mobile = str_starts_with($digits, '0') ? '254'.substr($digits, 1) : $digits;
        }

        return [
            'start_date' => (string) $startDate,
            'end_date' => (string) $endDate,
            'shortcode_id' => isset($validated['shortcode_id']) ? (int) $validated['shortcode_id'] : null,
            'mobile' => $mobile,
            'status' => $validated['status'] ?? null,
            'account_reference' => $validated['account_reference'] ?? null,
            'checkout_request_id' => $validated['checkout_request_id'] ?? null,
            'mpesa_receipt_number' => $validated['mpesa_receipt_number'] ?? null,
            'per_page' => isset($validated['per_page']) ? (int) $validated['per_page'] : 25,
        ];
    }

    /** @return array{start: string, end: string} */
    public function utcBoundaries(): array
    {
        $filters = $this->filters();

        return [
            'start' => $this->localDate($filters['start_date'])->utc()->format('Y-m-d H:i:s'),
            'end' => $this->localDate($filters['end_date'])->addDay()->utc()->format('Y-m-d H:i:s'),
        ];
    }

    private function localDate(string $date): CarbonImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone(self::USER_TIMEZONE));
        $errors = DateTimeImmutable::getLastErrors();

        if ($parsed === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $parsed->format('Y-m-d') !== $date) {
            throw new LogicException('The selected date is invalid.');
        }

        return CarbonImmutable::instance($parsed);
    }
}
