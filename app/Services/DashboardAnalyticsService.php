<?php

namespace App\Services;

use App\Models\PaymentTransaction;
use App\Models\Shortcode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;

class DashboardAnalyticsService
{
    private const TIMEZONE = 'Africa/Nairobi';

    /**
     * @param  array{period: string, start_date: string, end_date: string, shortcode_id: int|null}  $filters
     * @param  array{start: string, end: string}  $utcBoundaries
     * @return array{summary: array{total_collections: string, total_transactions: int, average_transaction: string, active_shortcodes: int}, chart_grouping: string, chart_points: list<array{key: string, label: string, tooltip_label: string, amount: string, transaction_count: int}>, shortcode_collections: list<array{id: int, name: string, shortcode: string, transaction_count: int, total_collections: string, average_transaction: string}>, recent_transactions: list<array{id: int, transaction_id: string, shortcode: array{name: string, value: string}, customer_name: string|null, amount: string, payment_time: string}>, shortcodes: list<array{id: int, name: string, shortcode: string, is_active: bool}>}
     */
    public function analytics(array $filters, array $utcBoundaries): array
    {
        $summary = $this->filteredTransactions($filters, $utcBoundaries)
            ->selectRaw('COUNT(*) AS total_transactions')
            ->selectRaw('COALESCE(SUM(TransAmount), 0.00) AS total_collections')
            ->selectRaw('COALESCE(ROUND(AVG(TransAmount), 2), 0.00) AS average_transaction')
            ->first();

        $shortcodes = Shortcode::query()
            ->select(['id', 'name', 'shortcode', 'is_active'])
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $activeShortcodes = $filters['shortcode_id'] === null
            ? $shortcodes->where('is_active', true)->count()
            : (int) (bool) $shortcodes->firstWhere('id', $filters['shortcode_id'])?->is_active;

        [$grouping, $chartPoints] = $this->chartPoints($filters, $utcBoundaries);

        return [
            'summary' => [
                'total_collections' => $this->decimalString((string) ($summary?->getAttribute('total_collections') ?? '0.00')),
                'total_transactions' => (int) ($summary?->getAttribute('total_transactions') ?? 0),
                'average_transaction' => $this->decimalString((string) ($summary?->getAttribute('average_transaction') ?? '0.00')),
                'active_shortcodes' => $activeShortcodes,
            ],
            'chart_grouping' => $grouping,
            'chart_points' => $chartPoints,
            'shortcode_collections' => $this->collectionsByShortcode($filters, $utcBoundaries),
            'recent_transactions' => $this->recentTransactions($filters, $utcBoundaries),
            'shortcodes' => array_values($shortcodes->map(static fn (Shortcode $shortcode): array => [
                'id' => $shortcode->id,
                'name' => $shortcode->name,
                'shortcode' => $shortcode->shortcode,
                'is_active' => $shortcode->is_active,
            ])->all()),
        ];
    }

    /**
     * @param  array{period: string, start_date: string, end_date: string, shortcode_id: int|null}  $filters
     * @param  array{start: string, end: string}  $utcBoundaries
     * @return Builder<PaymentTransaction>
     */
    private function filteredTransactions(array $filters, array $utcBoundaries): Builder
    {
        return PaymentTransaction::query()
            ->where('TransTime', '>=', $utcBoundaries['start'])
            ->where('TransTime', '<', $utcBoundaries['end'])
            ->when($filters['shortcode_id'] !== null, fn (Builder $query): Builder => $query->where('shortcode_id', $filters['shortcode_id']));
    }

    /**
     * @param  array{period: string, start_date: string, end_date: string, shortcode_id: int|null}  $filters
     * @param  array{start: string, end: string}  $utcBoundaries
     * @return array{string, list<array{key: string, label: string, tooltip_label: string, amount: string, transaction_count: int}>}
     */
    private function chartPoints(array $filters, array $utcBoundaries): array
    {
        $start = CarbonImmutable::parse($filters['start_date'], self::TIMEZONE)->startOfDay();
        $end = CarbonImmutable::parse($filters['end_date'], self::TIMEZONE)->startOfDay();
        $days = (int) $start->diff($end)->format('%a') + 1;
        $grouping = $days === 1 ? 'hourly' : ($days <= 90 ? 'daily' : 'monthly');
        $points = $this->emptyChartBuckets($start, $end, $grouping);

        $hourlyAggregates = $this->filteredTransactions($filters, $utcBoundaries)
            ->selectRaw("DATE_FORMAT(TransTime, '%Y-%m-%d %H:00:00') AS utc_hour")
            ->selectRaw('COUNT(*) AS transaction_count, COALESCE(SUM(TransAmount), 0.00) AS total_collections')
            ->groupBy('utc_hour')
            ->orderBy('utc_hour')
            ->get();

        foreach ($hourlyAggregates as $aggregate) {
            $localHour = CarbonImmutable::parse((string) $aggregate->getAttribute('utc_hour'), 'UTC')->setTimezone(self::TIMEZONE);
            $key = match ($grouping) {
                'hourly' => $localHour->format('Y-m-d H:00'),
                'daily' => $localHour->toDateString(),
                default => $localHour->format('Y-m'),
            };

            if (! isset($points[$key])) {
                continue;
            }

            $points[$key]['amount'] = $this->addDecimalStrings(
                $points[$key]['amount'],
                (string) $aggregate->getAttribute('total_collections'),
            );
            $points[$key]['transaction_count'] += (int) $aggregate->getAttribute('transaction_count');
        }

        return [$grouping, array_values($points)];
    }

    /**
     * @return array<string, array{key: string, label: string, tooltip_label: string, amount: string, transaction_count: int}>
     */
    private function emptyChartBuckets(CarbonImmutable $start, CarbonImmutable $end, string $grouping): array
    {
        $buckets = [];
        $cursor = match ($grouping) {
            'hourly' => $start,
            'daily' => $start,
            default => $start->startOfMonth(),
        };
        $last = match ($grouping) {
            'hourly' => $start->addDay()->subHour(),
            'daily' => $end,
            default => $end->startOfMonth(),
        };

        while ($cursor->lessThanOrEqualTo($last)) {
            $key = match ($grouping) {
                'hourly' => $cursor->format('Y-m-d H:00'),
                'daily' => $cursor->toDateString(),
                default => $cursor->format('Y-m'),
            };
            $label = match ($grouping) {
                'hourly' => $cursor->format('g A'),
                'daily' => $cursor->format('M j'),
                default => $cursor->format('M Y'),
            };
            $tooltip = match ($grouping) {
                'hourly' => $cursor->format('D, M j, g:i A').' EAT',
                'daily' => $cursor->format('l, F j, Y'),
                default => $cursor->format('F Y'),
            };

            $buckets[$key] = [
                'key' => $key,
                'label' => $label,
                'tooltip_label' => $tooltip,
                'amount' => '0.00',
                'transaction_count' => 0,
            ];

            $cursor = match ($grouping) {
                'hourly' => $cursor->addHour(),
                'daily' => $cursor->addDay(),
                default => $cursor->addMonthNoOverflow()->startOfMonth(),
            };
        }

        return $buckets;
    }

    /**
     * @param  array{period: string, start_date: string, end_date: string, shortcode_id: int|null}  $filters
     * @param  array{start: string, end: string}  $utcBoundaries
     * @return list<array{id: int, name: string, shortcode: string, transaction_count: int, total_collections: string, average_transaction: string}>
     */
    private function collectionsByShortcode(array $filters, array $utcBoundaries): array
    {
        return array_values(Shortcode::query()
            ->leftJoin('payment_transactions', function (JoinClause $join) use ($utcBoundaries): void {
                $join->on('payment_transactions.shortcode_id', '=', 'shortcodes.id')
                    ->where('payment_transactions.TransTime', '>=', $utcBoundaries['start'])
                    ->where('payment_transactions.TransTime', '<', $utcBoundaries['end']);
            })
            ->when($filters['shortcode_id'] !== null, fn ($query) => $query->where('shortcodes.id', $filters['shortcode_id']))
            ->select(['shortcodes.id', 'shortcodes.name', 'shortcodes.shortcode'])
            ->selectRaw('COUNT(payment_transactions.id) AS transaction_count')
            ->selectRaw('COALESCE(SUM(payment_transactions.TransAmount), 0.00) AS total_collections')
            ->selectRaw('COALESCE(ROUND(AVG(payment_transactions.TransAmount), 2), 0.00) AS average_transaction')
            ->groupBy('shortcodes.id', 'shortcodes.name', 'shortcodes.shortcode')
            ->orderByDesc('total_collections')
            ->orderBy('shortcodes.name')
            ->orderBy('shortcodes.id')
            ->get()
            ->map(fn ($shortcode): array => [
                'id' => (int) $shortcode->getAttribute('id'),
                'name' => (string) $shortcode->getAttribute('name'),
                'shortcode' => (string) $shortcode->getAttribute('shortcode'),
                'transaction_count' => (int) $shortcode->getAttribute('transaction_count'),
                'total_collections' => $this->decimalString((string) $shortcode->getAttribute('total_collections')),
                'average_transaction' => $this->decimalString((string) $shortcode->getAttribute('average_transaction')),
            ])
            ->all());
    }

    /**
     * @param  array{period: string, start_date: string, end_date: string, shortcode_id: int|null}  $filters
     * @param  array{start: string, end: string}  $utcBoundaries
     * @return list<array{id: int, transaction_id: string, shortcode: array{name: string, value: string}, customer_name: string|null, amount: string, payment_time: string}>
     */
    private function recentTransactions(array $filters, array $utcBoundaries): array
    {
        return array_values($this->filteredTransactions($filters, $utcBoundaries)
            ->select([
                'payment_transactions.id',
                'payment_transactions.shortcode_id',
                'payment_transactions.TransID',
                'payment_transactions.TransTime',
                'payment_transactions.TransAmount',
                'payment_transactions.BusinessShortCode',
                'payment_transactions.FirstName',
            ])
            ->with(['shortcode:id,name,shortcode'])
            ->orderByDesc('payment_transactions.TransTime')
            ->orderByDesc('payment_transactions.id')
            ->limit(10)
            ->get()
            ->map(static fn (PaymentTransaction $transaction): array => [
                'id' => $transaction->id,
                'transaction_id' => $transaction->TransID,
                'shortcode' => [
                    'name' => $transaction->shortcode->name,
                    'value' => $transaction->BusinessShortCode,
                ],
                'customer_name' => $transaction->FirstName,
                'amount' => $transaction->TransAmount,
                'payment_time' => $transaction->TransTime->setTimezone(self::TIMEZONE)->format('Y-m-d H:i:s'),
            ])
            ->all());
    }

    private function decimalString(string $amount): string
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return (ltrim($whole, '0') ?: '0').'.'.str_pad(substr($fraction, 0, 2), 2, '0');
    }

    private function addDecimalStrings(string $left, string $right): string
    {
        $toCents = static function (string $amount): string {
            [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

            return ltrim($whole.str_pad(substr($fraction, 0, 2), 2, '0'), '0') ?: '0';
        };

        $leftDigits = strrev($toCents($left));
        $rightDigits = strrev($toCents($right));
        $length = max(strlen($leftDigits), strlen($rightDigits));
        $carry = 0;
        $sum = '';

        for ($index = 0; $index < $length; $index++) {
            $digitSum = (int) ($leftDigits[$index] ?? '0') + (int) ($rightDigits[$index] ?? '0') + $carry;
            $sum .= (string) ($digitSum % 10);
            $carry = intdiv($digitSum, 10);
        }

        if ($carry > 0) {
            $sum .= (string) $carry;
        }

        $cents = strrev($sum);
        $cents = str_pad($cents, 3, '0', STR_PAD_LEFT);
        $whole = ltrim(substr($cents, 0, -2), '0') ?: '0';

        return $whole.'.'.substr($cents, -2);
    }
}
