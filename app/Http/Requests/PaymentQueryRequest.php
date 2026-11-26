<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use LogicException;

class PaymentQueryRequest extends FormRequest
{
    private const ALLOWED_QUERY_PARAMETERS = ['date', 'mobile', 'per_page', 'cursor'];

    public function authorize(): bool
    {
        return $this->attributes->get('authenticated_shortcode_id') !== null;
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
            'date' => ['sometimes', 'required', 'string', 'date_format:Y-m-d'],
            'mobile' => ['sometimes', 'required', 'string', 'max:255', 'regex:/\A(?:0[17][0-9]{8}|254[17][0-9]{8}|\+254[17][0-9]{8}|[A-Fa-f0-9]{64})\z/'],
            'per_page' => ['sometimes', 'required', 'integer', 'min:1', 'max:'.max(1, (int) config('payments.query.max_page_size', 500))],
            'cursor' => ['sometimes', 'required', 'string', 'max:2048'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $unsupported = array_diff(array_keys($this->query()), self::ALLOWED_QUERY_PARAMETERS);

            if ($unsupported !== []) {
                $validator->errors()->add('query', 'Unsupported query parameters were provided.');
            }

            if (! $this->query->has('date') && ! $this->query->has('mobile')) {
                $validator->errors()->add('query', 'At least one of date or mobile must be provided.');
            }

            $date = $this->query('date');

            if (is_string($date) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date) === 1) {
                try {
                    $this->parseDate($date);
                } catch (LogicException) {
                    $validator->errors()->add('date', 'The date must be a valid calendar date in YYYY-MM-DD format.');
                }
            }
        });
    }

    protected function failedValidation(Validator $validator): never
    {
        $errors = $validator->errors()->messages();
        $message = collect($errors)->flatten()->first() ?? 'The query parameters are invalid.';

        throw new HttpResponseException(response()->json([
            'success' => false,
            'message' => $message,
            'errors' => $errors,
        ], 422, ['Cache-Control' => 'no-store, private']));
    }

    /**
     * @return array{date: string|null, mobile: string|null, msisdn_values: list<string>, per_page: int, cursor: string|null}
     */
    public function queryFilters(): array
    {
        $validated = $this->validated();
        $mobile = $validated['mobile'] ?? null;
        $msisdnValues = [];

        if (is_string($mobile)) {
            if (preg_match('/\A(?:0[17][0-9]{8}|254[17][0-9]{8}|\+254[17][0-9]{8})\z/', $mobile) === 1) {
                $normalized = $this->normalizeKenyanMobile($mobile);
                $msisdnValues = [
                    $normalized,
                    '+'.$normalized,
                    '0'.substr($normalized, 3),
                ];
                $mobile = $normalized;
            } else {
                $msisdnValues = [$mobile];
            }
        }

        $maximum = max(1, (int) config('payments.query.max_page_size', 500));
        $default = min(max(1, (int) config('payments.query.default_page_size', 100)), $maximum);

        return [
            'date' => $validated['date'] ?? null,
            'mobile' => $mobile,
            'msisdn_values' => array_values(array_unique($msisdnValues)),
            'per_page' => isset($validated['per_page']) ? (int) $validated['per_page'] : $default,
            'cursor' => $validated['cursor'] ?? null,
        ];
    }

    /**
     * @return array{start: string, end: string}
     */
    public function utcDateBoundaries(): array
    {
        $date = $this->queryFilters()['date'];

        if ($date === null) {
            throw new LogicException('A date filter is required to calculate date boundaries.');
        }

        $start = $this->parseDate($date);

        return [
            'start' => $start->utc()->format('Y-m-d H:i:s'),
            'end' => $start->addDay()->utc()->format('Y-m-d H:i:s'),
        ];
    }

    private function normalizeKenyanMobile(string $mobile): string
    {
        $digits = ltrim($mobile, '+');

        return str_starts_with($digits, '0') ? '254'.substr($digits, 1) : $digits;
    }

    private function parseDate(string $date): CarbonImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $date,
            new DateTimeZone((string) config('payments.query.timezone', 'Africa/Nairobi')),
        );
        $errors = DateTimeImmutable::getLastErrors();

        if ($parsed === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $parsed->format('Y-m-d') !== $date) {
            throw new LogicException('The supplied payment date is not a valid calendar date.');
        }

        return CarbonImmutable::instance($parsed);
    }
}
