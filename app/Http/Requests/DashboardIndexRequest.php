<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use LogicException;

class DashboardIndexRequest extends FormRequest
{
    private const TIMEZONE = 'Africa/Nairobi';

    private const PERIODS = ['today', 'yesterday', 'last_7_days', 'last_30_days', 'this_month', 'last_month', 'custom'];

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        return $this->query();
    }

    /**
     * @return array<string, array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'period' => ['sometimes', 'required', 'string', Rule::in(self::PERIODS)],
            'shortcode_id' => ['nullable', 'integer', 'min:1', 'exists:shortcodes,id'],
            'start_date' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'end_date' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $unsupported = array_diff(array_keys($this->query()), ['period', 'shortcode_id', 'start_date', 'end_date']);

            if ($unsupported !== []) {
                $validator->errors()->add('query', 'Unsupported dashboard filters were provided.');
            }

            $period = $this->query('period', 'today');

            if ($period !== 'custom' || $validator->errors()->hasAny(['period', 'start_date', 'end_date'])) {
                return;
            }

            $startDate = $this->query('start_date');
            $endDate = $this->query('end_date');

            if (! is_string($startDate) || ! is_string($endDate)) {
                return;
            }

            try {
                $start = $this->parseDate($startDate);
                $end = $this->parseDate($endDate);
            } catch (LogicException) {
                $validator->errors()->add('start_date', 'Enter valid calendar dates in YYYY-MM-DD format.');

                return;
            }

            if ($end->lessThan($start)) {
                $validator->errors()->add('end_date', 'The end date must be on or after the start date.');
            } elseif ($end->greaterThan($start->addDays(365))) {
                $validator->errors()->add('end_date', 'Custom dashboard ranges cannot exceed 366 days.');
            }
        });
    }

    /**
     * @return array{period: string, start_date: string, end_date: string, shortcode_id: int|null}
     */
    public function filters(): array
    {
        $validated = $this->validated();
        $period = $validated['period'] ?? 'today';
        $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();

        [$start, $end] = match ($period) {
            'yesterday' => [$today->subDay(), $today->subDay()],
            'last_7_days' => [$today->subDays(6), $today],
            'last_30_days' => [$today->subDays(29), $today],
            'this_month' => [$today->startOfMonth(), $today],
            'last_month' => [$today->subMonthNoOverflow()->startOfMonth(), $today->startOfMonth()->subDay()],
            'custom' => [$this->parseDate((string) $validated['start_date']), $this->parseDate((string) $validated['end_date'])],
            default => [$today, $today],
        };

        return [
            'period' => $period,
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'shortcode_id' => isset($validated['shortcode_id']) ? (int) $validated['shortcode_id'] : null,
        ];
    }

    /**
     * @return array{start: string, end: string}
     */
    public function utcBoundaries(): array
    {
        $filters = $this->filters();
        $start = $this->parseDate($filters['start_date']);
        $endExclusive = $this->parseDate($filters['end_date'])->addDay();

        return [
            'start' => $start->utc()->format('Y-m-d H:i:s'),
            'end' => $endExclusive->utc()->format('Y-m-d H:i:s'),
        ];
    }

    private function parseDate(string $date): CarbonImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone(self::TIMEZONE));
        $errors = DateTimeImmutable::getLastErrors();

        if ($parsed === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $parsed->format('Y-m-d') !== $date) {
            throw new LogicException('The dashboard date is not a valid calendar date.');
        }

        return CarbonImmutable::instance($parsed);
    }
}
