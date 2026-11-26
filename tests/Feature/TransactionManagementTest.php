<?php

use App\Models\PaymentTransaction;
use App\Models\Shortcode;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-25 12:00:00', 'Africa/Nairobi'));
});

function authorizeTransactionTest(TestCase $test): void
{
    $test->actingAs(User::factory()->create());
}

function transactionTestShortcode(string $value = '1399517', bool $isActive = true): Shortcode
{
    return Shortcode::query()->create([
        'name' => 'Collections '.$value,
        'shortcode' => $value,
        'username' => 'adv_'.$value,
        'password' => 'transaction-test-password',
        'is_active' => $isActive,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function createTestTransaction(Shortcode $shortcode, array $overrides = []): PaymentTransaction
{
    static $sequence = 0;
    $sequence++;

    return PaymentTransaction::query()->create(array_replace([
        'shortcode_id' => $shortcode->id,
        'TransactionType' => 'Customer Merchant Payment',
        'TransID' => 'TX-'.str_pad((string) $sequence, 5, '0', STR_PAD_LEFT),
        'TransTime' => '2026-11-25 09:00:00',
        'TransAmount' => '10.00',
        'BusinessShortCode' => $shortcode->shortcode,
        'BillRefNumber' => 'BILL-1',
        'InvoiceNumber' => '',
        'OrgAccountBalance' => '99.90',
        'ThirdPartyTransID' => '',
        'MSISDN' => '067c4d4361ead2c793aee7eb429a5d110f5d263174de0b005891b8da9ff3f237',
        'FirstName' => 'Casey',
    ], $overrides));
}

function transactionQueryUrl(string $url): string
{
    return (string) parse_url($url, PHP_URL_PATH).'?'.(string) parse_url($url, PHP_URL_QUERY);
}

test('guests are redirected away from the transactions page', function () {
    $this->get(route('transactions.index'))->assertRedirect(route('login'));
    $this->get(route('transactions.show', 1))->assertRedirect(route('login'));
});

test('authorized administrators see the transaction page and dynamic filter options', function () {
    authorizeTransactionTest($this);
    $shortcode = transactionTestShortcode(isActive: false);
    createTestTransaction($shortcode, ['TransactionType' => 'Customer Merchant Payment']);
    createTestTransaction($shortcode, ['TransID' => 'TX-SECOND', 'TransactionType' => 'Business Payment']);

    $this->get(route('transactions.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Transactions/Index')
        ->where('summary.total_transactions', 2)
        ->where('shortcodes.0.id', $shortcode->id)
        ->where('shortcodes.0.is_active', false)
        ->where('transaction_types', ['Business Payment', 'Customer Merchant Payment'])
        ->has('transactions.data', 2)
        ->missing('transactions.data.0.MSISDN')
        ->missing('transactions.data.0.password')
        ->missing('shortcodes.0.password')
    );
});

test('default payment period follows today in Nairobi time', function () {
    authorizeTransactionTest($this);
    $this->travelTo(CarbonImmutable::parse('2026-11-25 21:30:00', 'UTC'));
    $shortcode = transactionTestShortcode();
    createTestTransaction($shortcode, ['TransID' => 'TODAY-EAT', 'TransTime' => '2026-11-25 21:00:00']);
    createTestTransaction($shortcode, ['TransID' => 'BEFORE-TODAY-EAT', 'TransTime' => '2026-11-25 20:59:59']);
    createTestTransaction($shortcode, ['TransID' => 'AFTER-TODAY-EAT', 'TransTime' => '2026-11-26 21:00:00']);

    $this->get(route('transactions.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('filters.start_date', '2026-11-26')
        ->where('filters.end_date', '2026-11-26')
        ->where('summary.total_transactions', 1)
        ->where('transactions.data.0.transaction_id', 'TODAY-EAT')
    );
});

test('shortcode transaction ID bill reference and type filters are applied', function () {
    authorizeTransactionTest($this);
    $firstShortcode = transactionTestShortcode('1399517');
    $secondShortcode = transactionTestShortcode('2000123');
    createTestTransaction($firstShortcode, [
        'TransID' => 'COLLECTION-1',
        'BillRefNumber' => 'ORDER-ALPHA',
        'TransactionType' => 'Customer Merchant Payment',
    ]);
    createTestTransaction($firstShortcode, [
        'TransID' => 'COLLECTION-2',
        'BillRefNumber' => 'ORDER-BETA',
        'TransactionType' => 'Business Payment',
    ]);
    createTestTransaction($secondShortcode, [
        'TransID' => 'COLLECTION-3',
        'BillRefNumber' => 'ORDER-ALPHA',
        'TransactionType' => 'Customer Merchant Payment',
    ]);

    $this->get(route('transactions.index', ['shortcode_id' => $firstShortcode->id]))
        ->assertInertia(fn (Assert $page) => $page->where('summary.total_transactions', 2));
    $this->get(route('transactions.index', ['transaction_id' => 'COLLECTION-2']))
        ->assertInertia(fn (Assert $page) => $page->where('summary.total_transactions', 1)->where('transactions.data.0.transaction_id', 'COLLECTION-2'));
    $this->get(route('transactions.index', ['bill_reference' => 'ORDER-ALPHA']))
        ->assertInertia(fn (Assert $page) => $page->where('summary.total_transactions', 2));
    $this->get(route('transactions.index', ['transaction_type' => 'Business Payment']))
        ->assertInertia(fn (Assert $page) => $page->where('summary.total_transactions', 1)->where('transactions.data.0.transaction_id', 'COLLECTION-2'));
});

test('Nairobi start and end times become an inclusive start and exclusive UTC end boundary', function () {
    authorizeTransactionTest($this);
    $shortcode = transactionTestShortcode();
    createTestTransaction($shortcode, ['TransID' => 'AT-START', 'TransTime' => '2026-11-25 21:00:00']);
    createTestTransaction($shortcode, ['TransID' => 'BEFORE-END', 'TransTime' => '2026-11-25 21:01:59']);
    createTestTransaction($shortcode, ['TransID' => 'AT-EXCLUSIVE-END', 'TransTime' => '2026-11-25 21:02:00']);

    $this->get(route('transactions.index', [
        'start_date' => '2026-11-26',
        'start_time' => '00:00',
        'end_date' => '2026-11-26',
        'end_time' => '00:01',
    ]))->assertInertia(fn (Assert $page) => $page
        ->where('summary.total_transactions', 2)
        ->where('transactions.data.0.transaction_id', 'BEFORE-END')
    );
});

test('date-only end boundary includes midnight start and excludes the next Nairobi midnight', function () {
    authorizeTransactionTest($this);
    $shortcode = transactionTestShortcode();
    createTestTransaction($shortcode, ['TransID' => 'START-MIDNIGHT', 'TransTime' => '2026-11-25 21:00:00']);
    createTestTransaction($shortcode, ['TransID' => 'END-MIDNIGHT', 'TransTime' => '2026-11-26 21:00:00']);

    $this->get(route('transactions.index', ['start_date' => '2026-11-26', 'end_date' => '2026-11-26']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('summary.total_transactions', 1)
            ->where('transactions.data.0.transaction_id', 'START-MIDNIGHT'));
});

test('a delayed payment is filtered by payment time rather than system received time', function () {
    authorizeTransactionTest($this);
    $shortcode = transactionTestShortcode();
    DB::table('payment_transactions')->insert([
        'shortcode_id' => $shortcode->id,
        'TransactionType' => 'Customer Merchant Payment',
        'TransID' => 'DELAYED-PAYMENT',
        'TransTime' => '2026-11-24 21:30:00',
        'TransAmount' => '15.25',
        'BusinessShortCode' => $shortcode->shortcode,
        'BillRefNumber' => '',
        'InvoiceNumber' => '',
        'OrgAccountBalance' => null,
        'ThirdPartyTransID' => '',
        'MSISDN' => null,
        'FirstName' => '',
        'created_at' => '2026-11-25 08:30:00',
    ]);

    $this->get(route('transactions.index', ['start_date' => '2026-11-25', 'end_date' => '2026-11-25']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('summary.total_transactions', 1)
            ->where('transactions.data.0.transaction_id', 'DELAYED-PAYMENT'));
});

test('filtered transaction count and collection sum retain exact decimal precision', function () {
    authorizeTransactionTest($this);
    $shortcode = transactionTestShortcode();
    createTestTransaction($shortcode, ['TransID' => 'AMOUNT-1', 'TransAmount' => '0.10']);
    createTestTransaction($shortcode, ['TransID' => 'AMOUNT-2', 'TransAmount' => '0.20']);
    createTestTransaction($shortcode, ['TransID' => 'OUTSIDE-FILTER', 'TransactionType' => 'Other', 'TransAmount' => '900.00']);

    $this->get(route('transactions.index', ['transaction_type' => 'Customer Merchant Payment']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('summary.total_transactions', 2)
            ->where('summary.total_collections', '0.30'));
});

test('cursor pagination supports the selected page size and preserves filters', function () {
    authorizeTransactionTest($this);
    $shortcode = transactionTestShortcode();

    for ($index = 1; $index <= 27; $index++) {
        createTestTransaction($shortcode, [
            'TransID' => 'PAGE-'.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
            'TransTime' => '2026-11-25 09:00:00',
        ]);
    }

    $nextUrl = null;
    $this->get(route('transactions.index', ['per_page' => 25, 'shortcode_id' => $shortcode->id]))
        ->assertOk()
        ->assertInertia(function (Assert $page) use (&$nextUrl, $shortcode): void {
            $page
                ->where('pagination.per_page', 25)
                ->where('pagination.count', 25)
                ->where('pagination.has_more_pages', true)
                ->where('summary.total_transactions', 27)
                ->has('transactions.data', 25)
                ->where('filters.shortcode_id', $shortcode->id);
            $nextUrl = $page->toArray()['props']['pagination']['next_url'];
        });

    expect($nextUrl)->toBeString();
    $this->get(transactionQueryUrl($nextUrl))
        ->assertInertia(fn (Assert $page) => $page
            ->where('pagination.count', 2)
            ->where('pagination.has_more_pages', false)
            ->where('filters.shortcode_id', $shortcode->id)
            ->has('transactions.data', 2));
});

test('transactions are ordered by payment time then descending ID', function () {
    authorizeTransactionTest($this);
    $shortcode = transactionTestShortcode();
    $older = createTestTransaction($shortcode, ['TransID' => 'ORDER-OLDER', 'TransTime' => '2026-11-25 09:00:00']);
    $newer = createTestTransaction($shortcode, ['TransID' => 'ORDER-NEWER', 'TransTime' => '2026-11-25 09:01:00']);
    $sameTimeHigherId = createTestTransaction($shortcode, ['TransID' => 'ORDER-HIGH-ID', 'TransTime' => '2026-11-25 09:01:00']);

    $this->get(route('transactions.index'))->assertInertia(fn (Assert $page) => $page
        ->where('transactions.data.0.id', $sameTimeHigherId->id)
        ->where('transactions.data.1.id', $newer->id)
        ->where('transactions.data.2.id', $older->id));
});

test('transaction details show provider fields and distinguish payment time from received time', function () {
    authorizeTransactionTest($this);
    $shortcode = transactionTestShortcode('1399517', isActive: false);
    $transaction = createTestTransaction($shortcode, [
        'TransID' => 'DETAIL-123',
        'TransTime' => '2026-11-25 05:22:28',
        'MSISDN' => '067c4d4361ead2c793aee7eb429a5d110f5d263174de0b005891b8da9ff3f237',
    ]);

    $response = $this->getJson(route('transactions.show', $transaction))
        ->assertOk()
        ->assertJsonPath('data.TransactionType', 'Customer Merchant Payment')
        ->assertJsonPath('data.TransID', 'DETAIL-123')
        ->assertJsonPath('data.TransTime', '2026-11-25 08:22:28')
        ->assertJsonPath('data.actual_payment_time', '2026-11-25 08:22:28')
        ->assertJsonPath('data.BusinessShortCode', '1399517')
        ->assertJsonPath('data.shortcode.name', 'Collections 1399517')
        ->assertJsonPath('data.MSISDN', '067c4d4361ead2c793aee7eb429a5d110f5d263174de0b005891b8da9ff3f237')
        ->assertHeaderContains('Cache-Control', 'no-store');

    expect($response->json('data.system_received_time'))->not->toBe('2026-11-25 08:22:28');
    expect($transaction->fresh()->MSISDN)->toBe('067c4d4361ead2c793aee7eb429a5d110f5d263174de0b005891b8da9ff3f237');
});

test('deactivated shortcode payments remain listed and selectable', function () {
    authorizeTransactionTest($this);
    $shortcode = transactionTestShortcode('2000123', isActive: false);
    createTestTransaction($shortcode, ['TransID' => 'INACTIVE-HISTORY']);

    $this->get(route('transactions.index', ['shortcode_id' => $shortcode->id]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('shortcodes.0.is_active', false)
            ->where('summary.total_transactions', 1)
            ->where('transactions.data.0.shortcode.name', 'Collections 2000123'));
});

test('empty transaction results show zero count and zero decimal collections', function () {
    authorizeTransactionTest($this);
    $this->get(route('transactions.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('summary.total_transactions', 0)
        ->where('summary.total_collections', '0.00')
        ->has('transactions.data', 0));
});

test('invalid date boundaries are rejected', function (array $filters, string $errorField) {
    authorizeTransactionTest($this);
    $this->from(route('transactions.index'))
        ->get(route('transactions.index', $filters))
        ->assertRedirect(route('transactions.index'))
        ->assertSessionHasErrors($errorField);
})->with([
    'invalid calendar date' => [['start_date' => '2026-02-31'], 'start_date'],
    'time without start date' => [['start_time' => '10:00'], 'start_date'],
    'time without end date' => [['end_time' => '10:00'], 'end_date'],
    'start after end' => [['start_date' => '2026-11-26', 'start_time' => '12:00', 'end_date' => '2026-11-26', 'end_time' => '11:59'], 'end_date'],
]);

test('transaction filters reject unsupported page sizes and unknown shortcode ids', function () {
    authorizeTransactionTest($this);
    $this->from(route('transactions.index'))->get(route('transactions.index', ['per_page' => 10]))
        ->assertRedirect(route('transactions.index'))
        ->assertSessionHasErrors('per_page');
    $this->from(route('transactions.index'))->get(route('transactions.index', ['shortcode_id' => 999999]))
        ->assertRedirect(route('transactions.index'))
        ->assertSessionHasErrors('shortcode_id');
});
