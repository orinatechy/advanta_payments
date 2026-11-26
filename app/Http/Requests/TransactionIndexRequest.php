<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use LogicException;

class TransactionIndexRequest extends FormRequest
{
    private const USER_TIMEZONE = 'Africa/Nairobi';

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'shortcode_id' => ['nullable', 'integer', 'min:1', 'exists:shortcodes,id'],
            'transaction_id' => ['nullable', 'string', 'max:50'],
            'bill_reference' => ['nullable', 'string', 'max:100'],
            'transaction_type' => ['nullable', 'string', 'max:100'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'end_time' => ['nullable', 'date_format:H:i'],
            'per_page' => ['nullable', 'integer', Rule::in([25, 50, 100])],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $startDate = $this->input('start_date');
            $startTime = $this->input('start_time');
            $endDate = $this->input('end_date');
            $endTime = $this->input('end_time');

            if ($startTime !== null && $startDate === null) {
                $validator->errors()->add('start_date', 'A start date is required when a start time is selected.');
            }

            if ($endTime !== null && $endDate === null) {
                $validator->errors()->add('end_date', 'An end date is required when an end time is selected.');
            }

            if ($validator->errors()->hasAny(['start_date', 'start_time', 'end_date', 'end_time'])) {
                return;
            }

            if (! is_string($startDate) || ! is_string($endDate)) {
                return;
            }

            $start = $this->localDateTime($startDate, is_string($startTime) ? $startTime : '00:00');
            $end = $this->localDateTime($endDate, is_string($endTime) ? $endTime : '00:00');

            $endExclusive = is_string($endTime) ? $end->addMinute() : $end->addDay();

            if ($start->greaterThanOrEqualTo($endExclusive)) {
                $validator->errors()->add('end_date', 'The end of the payment period must be after its start.');
            }
        });
    }

    /**
     * @return array{shortcode_id: int|null, transaction_id: string|null, bill_reference: string|null, transaction_type: string|null, start_date: string|null, start_time: string|null, end_date: string|null, end_time: string|null, per_page: int}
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
        }

        return [
            'shortcode_id' => isset($validated['shortcode_id']) ? (int) $validated['shortcode_id'] : null,
            'transaction_id' => $validated['transaction_id'] ?? null,
            'bill_reference' => $validated['bill_reference'] ?? null,
            'transaction_type' => $validated['transaction_type'] ?? null,
            'start_date' => $startDate,
            'start_time' => $validated['start_time'] ?? null,
            'end_date' => $endDate,
            'end_time' => $validated['end_time'] ?? null,
            'per_page' => isset($validated['per_page']) ? (int) $validated['per_page'] : 25,
        ];
    }

    /**
     * @return array{start: string|null, end: string|null}
     */
    public function utcBoundaries(): array
    {
        $filters = $this->filters();
        $start = $filters['start_date'] === null
            ? null
            : $this->localDateTime($filters['start_date'], $filters['start_time'] ?? '00:00')->utc()->format('Y-m-d H:i:s');

        $end = null;

        if ($filters['end_date'] !== null) {
            $endBoundary = $this->localDateTime($filters['end_date'], $filters['end_time'] ?? '00:00');
            $end = ($filters['end_time'] === null ? $endBoundary->addDay() : $endBoundary->addMinute())
                ->utc()
                ->format('Y-m-d H:i:s');
        }

        return ['start' => $start, 'end' => $end];
    }

    private function localDateTime(string $date, string $time): CarbonImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i',
            "{$date} {$time}",
            new DateTimeZone(self::USER_TIMEZONE),
        );
        $errors = DateTimeImmutable::getLastErrors();

        if ($parsed === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $parsed->format('Y-m-d H:i') !== "{$date} {$time}") {
            throw new LogicException('Validated transaction date boundary could not be parsed.');
        }

        return CarbonImmutable::instance($parsed);
    }
}
