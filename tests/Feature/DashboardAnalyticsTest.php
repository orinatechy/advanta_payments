<?php

use App\Models\PaymentTransaction;
use App\Models\Shortcode;
use App\Models\User;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-25 12:00:00', 'Africa/Nairobi'));
});

function dashboardAuthorize(): void
{
    test()->actingAs(User::factory()->create());
}

function dashboardShortcode(string $value, bool $active = true): Shortcode
{
    return Shortcode::query()->create([
        'name' => 'Shortcode '.$value,
        'shortcode' => $value,
        'username' => 'adv_'.$value,
        'password' => 'dashboard-test-password',
        'is_active' => $active,
    ]);
}

/** @param array<string, mixed> $overrides */
function dashboardPayment(Shortcode $shortcode, array $overrides = []): PaymentTransaction
{
    static $sequence = 0;
    $sequence++;

    return PaymentTransaction::query()->create(array_replace([
        'shortcode_id' => $shortcode->id,
        'TransactionType' => 'Customer Merchant Payment',
        'TransID' => 'DASH-'.str_pad((string) $sequence, 5, '0', STR_PAD_LEFT),
        'TransTime' => '2026-11-25 09:00:00',
        'TransAmount' => '10.00',
        'BusinessShortCode' => $shortcode->shortcode,
        'BillRefNumber' => '',
        'InvoiceNumber' => '',
        'OrgAccountBalance' => '999999.99',
        'ThirdPartyTransID' => '',
        'MSISDN' => 'private-provider-identifier',
        'FirstName' => 'Test Customer',
    ], $overrides));
}

test('guests cannot access dashboard analytics', function () {
    $this->get(route('dashboard'))->assertRedirect(route('login'));
});

test('dashboard defaults to today in nairobi and returns actual financial totals', function () {
    dashboardAuthorize();
    $this->travelTo(CarbonImmutable::parse('2026-11-25 21:30:00', 'UTC'));
    $shortcode = dashboardShortcode('1399517');
    dashboardPayment($shortcode, ['TransID' => 'IN-DAY', 'TransTime' => '2026-11-25 21:00:00', 'TransAmount' => '10.10']);
    dashboardPayment($shortcode, ['TransID' => 'OUTSIDE', 'TransTime' => '2026-11-25 20:59:59', 'TransAmount' => '500.00']);

    $this->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Dashboard')
        ->where('filters.period', 'today')
        ->where('filters.start_date', '2026-11-26')
        ->where('filters.end_date', '2026-11-26')
        ->where('analytics.summary.total_transactions', 1)
        ->where('analytics.summary.total_collections', '10.10')
        ->where('analytics.summary.average_transaction', '10.10')
        ->where('analytics.summary.active_shortcodes', 1)
        ->where('analytics.chart_grouping', 'hourly')
        ->has('analytics.chart_points', 24)
    );
});

test('an ingested delayed payment appears on its payment day and reconciles with transactions', function () {
    dashboardAuthorize();
    $this->travelTo(CarbonImmutable::parse('2026-11-26 12:00:00', 'Africa/Nairobi'));
    $shortcode = dashboardShortcode('1399597');

    $this->postJson(route('api.v1.payments.confirmation'), [
        'TransactionType' => 'Customer Merchant Payment',
        'TransID' => 'DASHBOARD-INGESTED-DELAYED',
        'TransTime' => '20261125082228',
        'TransAmount' => '108.00',
        'BusinessShortCode' => $shortcode->shortcode,
        'BillRefNumber' => '',
        'InvoiceNumber' => '',
        'OrgAccountBalance' => '494926.11',
        'ThirdPartyTransID' => '',
        'MSISDN' => 'opaque-dashboard-test-identifier',
        'FirstName' => 'Test Customer',
    ])->assertOk()->assertExactJson(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);

    $payment = PaymentTransaction::query()->where('TransID', 'DASHBOARD-INGESTED-DELAYED')->firstOrFail();
    expect($payment->TransTime->format('Y-m-d H:i:s'))->toBe('2026-11-25 05:22:28')
        ->and($payment->created_at->isAfter($payment->TransTime))->toBeTrue();

    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('filters.period', 'today')
        ->where('filters.start_date', '2026-11-26')
        ->where('analytics.summary.total_transactions', 0)
        ->where('analytics.summary.total_collections', '0.00')
        ->has('analytics.recent_transactions', 0)
    );

    $this->get(route('dashboard', ['period' => 'yesterday']))->assertInertia(fn (Assert $page) => $page
        ->where('filters.start_date', '2026-11-25')
        ->where('analytics.summary.total_transactions', 1)
        ->where('analytics.summary.total_collections', '108.00')
        ->where('analytics.shortcode_collections.0.transaction_count', 1)
        ->where('analytics.shortcode_collections.0.total_collections', '108.00')
        ->where('analytics.recent_transactions.0.transaction_id', 'DASHBOARD-INGESTED-DELAYED')
    );

    $this->get(route('transactions.index', [
        'shortcode_id' => $shortcode->id,
        'start_date' => '2026-11-25',
        'end_date' => '2026-11-25',
    ]))->assertInertia(fn (Assert $page) => $page
        ->where('summary.total_transactions', 1)
        ->where('summary.total_collections', '108.00')
        ->where('transactions.data.0.transaction_id', 'DASHBOARD-INGESTED-DELAYED')
    );
});

test('dashboard date presets and custom date range filter payments by actual payment time', function () {
    dashboardAuthorize();
    $shortcode = dashboardShortcode('1399518');
    dashboardPayment($shortcode, ['TransID' => 'PREVIOUS', 'TransTime' => '2026-11-23 20:00:00']);
    dashboardPayment($shortcode, ['TransID' => 'DELAYED', 'TransTime' => '2026-11-24 18:00:00', 'created_at' => '2026-11-25 08:00:00']);

    $this->travelTo(CarbonImmutable::parse('2026-11-25 08:00:00', 'Africa/Nairobi'));
    $this->get(route('dashboard', ['period' => 'yesterday']))->assertInertia(fn (Assert $page) => $page
        ->where('filters.start_date', '2026-11-24')
        ->where('analytics.summary.total_transactions', 1)
        ->where('analytics.recent_transactions.0.transaction_id', 'DELAYED')
    );

    $this->get(route('dashboard', ['period' => 'last_7_days']))->assertInertia(fn (Assert $page) => $page
        ->where('filters.start_date', '2026-11-19')
        ->where('analytics.summary.total_transactions', 2)
        ->where('analytics.chart_grouping', 'daily')
        ->has('analytics.chart_points', 7)
        ->where('analytics.chart_points.0.amount', '0.00')
        ->where('analytics.chart_points.0.transaction_count', 0)
    );

    $this->get(route('dashboard', ['period' => 'last_30_days']))->assertInertia(fn (Assert $page) => $page
        ->where('filters.start_date', '2026-10-27')
        ->where('analytics.chart_grouping', 'daily')
        ->has('analytics.chart_points', 30)
    );

    $this->get(route('dashboard', ['period' => 'this_month']))->assertInertia(fn (Assert $page) => $page
        ->where('filters.start_date', '2026-11-01')
        ->where('filters.end_date', '2026-11-25')
    );

    $this->get(route('dashboard', ['period' => 'last_month']))->assertInertia(fn (Assert $page) => $page
        ->where('filters.start_date', '2026-10-01')
        ->where('filters.end_date', '2026-10-31')
    );

    $this->get(route('dashboard', ['period' => 'custom', 'start_date' => '2026-11-24', 'end_date' => '2026-11-25']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.period', 'custom')
            ->where('analytics.summary.total_transactions', 1)
            ->has('analytics.chart_points', 2)
        );
});

test('shortcode selection, exact decimal aggregations, shortcode zero rows and privacy stay consistent', function () {
    dashboardAuthorize();
    $first = dashboardShortcode('1399519', true);
    $inactive = dashboardShortcode('1399520', false);
    dashboardShortcode('1399522', false);
    dashboardPayment($first, ['TransID' => 'FIRST-A', 'TransAmount' => '0.10']);
    dashboardPayment($first, ['TransID' => 'FIRST-B', 'TransAmount' => '0.20']);
    dashboardPayment($inactive, ['TransID' => 'INACTIVE-HISTORIC', 'TransAmount' => '1.25']);

    $this->get(route('dashboard', ['shortcode_id' => $first->id]))->assertInertia(fn (Assert $page) => $page
        ->where('analytics.summary.total_transactions', 2)
        ->where('analytics.summary.total_collections', '0.30')
        ->where('analytics.summary.average_transaction', '0.15')
        ->where('analytics.summary.active_shortcodes', 1)
        ->has('analytics.shortcode_collections', 1)
        ->where('analytics.shortcode_collections.0.id', $first->id)
        ->where('analytics.shortcode_collections.0.transaction_count', 2)
        ->where('analytics.shortcode_collections.0.total_collections', '0.30')
        ->where('analytics.recent_transactions.0.transaction_id', 'FIRST-B')
        ->missing('analytics.recent_transactions.0.MSISDN')
        ->missing('analytics.shortcodes.0.password')
        ->missing('analytics.shortcodes.0.password_hash')
    );

    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('analytics.summary.total_transactions', 3)
        ->where('analytics.summary.active_shortcodes', 1)
        ->has('analytics.shortcode_collections', 3)
        ->where('analytics.shortcode_collections.2.transaction_count', 0)
    );

    $this->get(route('dashboard', ['shortcode_id' => $inactive->id]))->assertInertia(fn (Assert $page) => $page
        ->where('analytics.summary.total_transactions', 1)
        ->where('analytics.summary.active_shortcodes', 0)
        ->where('analytics.shortcode_collections.0.id', $inactive->id)
    );
});

test('dashboard monthly charts include every local month bucket and empty results are zeroed', function () {
    dashboardAuthorize();
    dashboardShortcode('1399521');
    $this->travelTo(CarbonImmutable::parse('2026-11-25 08:00:00', 'Africa/Nairobi'));

    $this->get(route('dashboard', ['period' => 'custom', 'start_date' => '2026-07-01', 'end_date' => '2026-11-25']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('analytics.summary.total_transactions', 0)
            ->where('analytics.summary.total_collections', '0.00')
            ->where('analytics.summary.average_transaction', '0.00')
            ->where('analytics.chart_grouping', 'monthly')
            ->has('analytics.chart_points', 5)
            ->where('analytics.chart_points.0.amount', '0.00')
        );
});

test('invalid custom dashboard ranges are rejected', function () {
    dashboardAuthorize();

    $this->get(route('dashboard', ['period' => 'custom', 'start_date' => '2026-02-30', 'end_date' => '2026-03-01']))->assertSessionHasErrors('start_date');
    $this->get(route('dashboard', ['period' => 'custom', 'start_date' => '2026-11-26', 'end_date' => '2026-11-25']))->assertSessionHasErrors('end_date');
    $this->get(route('dashboard', ['period' => 'custom', 'start_date' => '2025-01-01', 'end_date' => '2026-11-25']))->assertSessionHasErrors('end_date');
});
