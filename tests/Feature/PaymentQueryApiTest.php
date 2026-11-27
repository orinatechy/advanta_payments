<?php

use App\Models\PaymentTransaction;
use App\Models\Shortcode;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

function queryApiShortcode(string $value = '1399517', string $password = 'query-api-secret'): Shortcode
{
    return Shortcode::query()->create([
        'name' => 'Collections '.$value,
        'shortcode' => $value,
        'username' => 'adv_'.$value,
        'password' => $password,
        'is_active' => true,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function queryApiPayment(Shortcode $shortcode, array $overrides = []): PaymentTransaction
{
    static $sequence = 0;
    $sequence++;

    return PaymentTransaction::query()->create(array_replace([
        'shortcode_id' => $shortcode->id,
        'TransactionType' => 'Customer Merchant Payment',
        'TransID' => 'QUERY-'.str_pad((string) $sequence, 5, '0', STR_PAD_LEFT),
        'TransTime' => '2026-06-02 21:00:00',
        'TransAmount' => '100.00',
        'BusinessShortCode' => $shortcode->shortcode,
        'BillRefNumber' => '',
        'InvoiceNumber' => '',
        'OrgAccountBalance' => '200.00',
        'ThirdPartyTransID' => '',
        'MSISDN' => '254712345678',
        'FirstName' => 'Amina',
    ], $overrides));
}

function queryApiRequest(TestCase $test, Shortcode $shortcode, array $query = [])
{
    return $test->withBasicAuth($shortcode->username, 'query-api-secret')
        ->getJson(route('api.v1.payments.query', $query));
}

test('shortcode basic authentication returns only this active shortcode payment data', function () {
    $shortcode = queryApiShortcode();
    $payment = queryApiPayment($shortcode);

    queryApiRequest($this, $shortcode, ['date' => '2026-06-03'])
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.0.TransID', $payment->TransID)
        ->assertJsonPath('data.0.TransTime', '2026-06-03 00:00:00')
        ->assertJsonPath('data.0.TransAmount', '100.00')
        ->assertJsonMissingPath('data.0.id')
        ->assertJsonMissingPath('data.0.shortcode_id')
        ->assertJsonMissingPath('data.0.password');
});

test('payment query formats the provider transaction time with separators', function () {
    $shortcode = queryApiShortcode();
    queryApiPayment($shortcode, [
        'TransID' => 'FORMATTED-TIME',
        'TransTime' => '2026-11-26 10:20:07',
    ]);

    queryApiRequest($this, $shortcode, ['date' => '2026-11-26'])
        ->assertOk()
        ->assertJsonPath('data.0.TransTime', '2026-11-26 13:20:07');
});

test('missing invalid and unknown basic credentials receive the same generic authentication error', function () {
    $shortcode = queryApiShortcode();

    $missing = $this->getJson(route('api.v1.payments.query', ['date' => '2026-06-03']))->assertUnauthorized();
    $invalidPassword = $this->withBasicAuth($shortcode->username, 'wrong-password')
        ->getJson(route('api.v1.payments.query', ['date' => '2026-06-03']))
        ->assertUnauthorized();
    $unknownUsername = $this->withBasicAuth('adv_unknown', 'wrong-password')
        ->getJson(route('api.v1.payments.query', ['date' => '2026-06-03']))
        ->assertUnauthorized();

    expect($missing->json('message'))->toBe('Invalid authentication credentials.')
        ->and($invalidPassword->json())->toBe($missing->json())
        ->and($unknownUsername->json())->toBe($missing->json());
});

test('deactivated shortcodes cannot query and password regeneration invalidates the previous password', function () {
    $shortcode = queryApiShortcode();
    queryApiPayment($shortcode);

    $this->actingAs(User::factory()->create())
        ->post(route('shortcodes.regenerate-password', $shortcode))
        ->assertRedirect();
    $newPassword = session()->get('inertia.flash_data')['credentials']['password'];

    $this->withBasicAuth($shortcode->username, 'query-api-secret')
        ->getJson(route('api.v1.payments.query', ['date' => '2026-06-03']))
        ->assertUnauthorized();
    $this->withBasicAuth($shortcode->username, $newPassword)
        ->getJson(route('api.v1.payments.query', ['date' => '2026-06-03']))
        ->assertOk();

    $shortcode->update(['is_active' => false]);
    $this->withBasicAuth($shortcode->username, $newPassword)
        ->getJson(route('api.v1.payments.query', ['date' => '2026-06-03']))
        ->assertUnauthorized();
});

test('date query uses Nairobi midnight boundaries and payment time rather than received time', function () {
    $shortcode = queryApiShortcode();
    queryApiPayment($shortcode, [
        'TransID' => 'BOUNDARY-START',
        'TransTime' => '2026-06-02 21:00:00',
        'created_at' => '2026-06-04 08:00:00',
    ]);
    queryApiPayment($shortcode, [
        'TransID' => 'BOUNDARY-END',
        'TransTime' => '2026-06-03 21:00:00',
        'created_at' => '2026-06-03 21:00:01',
    ]);
    queryApiPayment($shortcode, [
        'TransID' => 'DELAYED-RECEIPT',
        'TransTime' => '2026-06-02 20:59:59',
        'created_at' => '2026-06-03 22:00:00',
    ]);

    queryApiRequest($this, $shortcode, ['date' => '2026-06-03'])
        ->assertOk()
        ->assertJsonPath('data.0.TransID', 'BOUNDARY-START')
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.TransTime', '2026-06-03 00:00:00');
});

test('mobile-only queries match local, international and plus-prefixed Kenyan numbers exactly', function () {
    $shortcode = queryApiShortcode();
    queryApiPayment($shortcode, ['TransID' => 'LOCAL-07', 'MSISDN' => '0712345678']);
    queryApiPayment($shortcode, ['TransID' => 'LOCAL-01', 'MSISDN' => '0112345678']);
    queryApiPayment($shortcode, ['TransID' => 'INTL-07', 'MSISDN' => '254712345678']);
    queryApiPayment($shortcode, ['TransID' => 'PLUS-01', 'MSISDN' => '+254112345678']);
    queryApiPayment($shortcode, ['TransID' => 'OTHER', 'MSISDN' => '254799999999']);

    queryApiRequest($this, $shortcode, ['mobile' => '+254712345678'])
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.TransID', 'LOCAL-07')
        ->assertJsonPath('data.1.TransID', 'INTL-07');
    queryApiRequest($this, $shortcode, ['mobile' => '0112345678'])
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.TransID', 'LOCAL-01')
        ->assertJsonPath('data.1.TransID', 'PLUS-01');
});

test('hashed msisdn identifiers are matched exactly without interpreting them', function () {
    $shortcode = queryApiShortcode();
    $hashLikeIdentifier = '067c4d4361ead2c793aee7eb429a5d110f5d263174de0b005891b8da9ff3f237';
    queryApiPayment($shortcode, ['TransID' => 'HASHED', 'MSISDN' => $hashLikeIdentifier]);
    queryApiPayment($shortcode, ['TransID' => 'UPPERCASE', 'MSISDN' => strtoupper($hashLikeIdentifier)]);

    queryApiRequest($this, $shortcode, ['mobile' => $hashLikeIdentifier])
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.MSISDN', $hashLikeIdentifier);
    queryApiRequest($this, $shortcode, ['mobile' => '254712345678'])
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

test('combined date and mobile filters are applied with and and isolate each shortcode', function () {
    $first = queryApiShortcode('1399517');
    $second = queryApiShortcode('1234567');
    queryApiPayment($first, ['TransID' => 'MATCH-1', 'MSISDN' => '254712345678']);
    queryApiPayment($first, ['TransID' => 'OTHER-MOBILE', 'MSISDN' => '254111111111']);
    queryApiPayment($first, ['TransID' => 'OTHER-DATE', 'MSISDN' => '254712345678', 'TransTime' => '2026-06-03 21:00:00']);
    queryApiPayment($second, ['TransID' => 'OTHER-SHORTCODE', 'MSISDN' => '254712345678']);

    queryApiRequest($this, $first, ['date' => '2026-06-03', 'mobile' => '0712345678'])
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.TransID', 'MATCH-1');
    queryApiRequest($this, $second, ['mobile' => '254712345678'])
        ->assertOk()
        ->assertJsonPath('data.0.TransID', 'OTHER-SHORTCODE');
});

test('query without date or mobile returns the documented validation error', function () {
    $shortcode = queryApiShortcode();

    queryApiRequest($this, $shortcode)
        ->assertUnprocessable()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'At least one of date or mobile must be provided.');
});

test('invalid calendar dates and unsupported mobile values are rejected', function (array $query) {
    $shortcode = queryApiShortcode();

    queryApiRequest($this, $shortcode, $query)
        ->assertUnprocessable()
        ->assertJsonPath('success', false);
})->with([
    'impossible calendar date' => [['date' => '2026-02-30']],
    'wrong date format' => [['date' => '03-06-2026']],
    'unsupported local prefix' => [['mobile' => '0212345678']],
    'wrong mobile length' => [['mobile' => '071234567']],
    'empty mobile' => [['mobile' => '']],
    'unverified opaque identifier' => [['mobile' => 'customer-id-123']],
]);

test('unsupported shortcode override and credentials in query are rejected', function (string $parameter) {
    $shortcode = queryApiShortcode();

    queryApiRequest($this, $shortcode, ['date' => '2026-06-03', $parameter => 'another-shortcode'])
        ->assertUnprocessable()
        ->assertJsonPath('success', false);
})->with(['shortcode_id', 'username', 'password', 'from', 'to', 'transaction_id']);

test('empty query results are a successful no-store response with exact pagination shape', function () {
    $shortcode = queryApiShortcode();

    queryApiRequest($this, $shortcode, ['date' => '2026-06-03'])
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertExactJson([
            'success' => true,
            'data' => [],
            'pagination' => ['per_page' => 100, 'has_more' => false, 'next_cursor' => null],
        ]);
});

test('cursor pagination uses deterministic ordering and rejects tampered filter and cross-shortcode cursors', function () {
    config(['payments.query.default_page_size' => 2, 'payments.query.max_page_size' => 3]);
    $first = queryApiShortcode('1399517');
    $second = queryApiShortcode('1234567');

    foreach (['CURSOR-1', 'CURSOR-2', 'CURSOR-3'] as $transactionId) {
        queryApiPayment($first, ['TransID' => $transactionId, 'TransTime' => '2026-06-02 22:00:00']);
    }
    queryApiPayment($second, ['TransID' => 'SECOND-SHORTCODE']);

    $firstPage = queryApiRequest($this, $first, ['mobile' => '254712345678'])
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.TransID', 'CURSOR-1')
        ->assertJsonPath('data.1.TransID', 'CURSOR-2')
        ->assertJsonPath('pagination.per_page', 2)
        ->assertJsonPath('pagination.has_more', true);
    $cursor = $firstPage->json('pagination.next_cursor');

    expect($cursor)->toBeString()->not->toContain('TransTime');
    queryApiRequest($this, $first, ['mobile' => '254712345678', 'cursor' => $cursor])
        ->assertOk()
        ->assertJsonPath('data.0.TransID', 'CURSOR-3')
        ->assertJsonPath('pagination.has_more', false)
        ->assertJsonPath('pagination.next_cursor', null);
    queryApiRequest($this, $first, ['date' => '2026-06-03', 'cursor' => $cursor])->assertUnprocessable();
    queryApiRequest($this, $second, ['mobile' => '254712345678', 'cursor' => $cursor])->assertUnprocessable();
    queryApiRequest($this, $first, ['mobile' => '254712345678', 'cursor' => $cursor.'tampered'])->assertUnprocessable();
});

test('page size is bounded by configured maximum and query rate limit is shortcode specific', function () {
    config(['payments.query.max_page_size' => 2, 'payments.query.rate_limit' => 2]);
    $shortcode = queryApiShortcode();
    queryApiPayment($shortcode);

    queryApiRequest($this, $shortcode, ['mobile' => '254712345678', 'per_page' => 3])->assertUnprocessable();
    queryApiRequest($this, $shortcode, ['mobile' => '254712345678'])->assertOk();
    queryApiRequest($this, $shortcode, ['mobile' => '254712345678'])->assertTooManyRequests();
});

test('failed authentication attempts are rate limited independently', function () {
    config(['payments.query.auth_failure_limit' => 1]);
    $shortcode = queryApiShortcode();

    $this->withBasicAuth($shortcode->username, 'incorrect')
        ->getJson(route('api.v1.payments.query', ['date' => '2026-06-03']))
        ->assertUnauthorized();
    $this->withBasicAuth($shortcode->username, 'incorrect')
        ->getJson(route('api.v1.payments.query', ['date' => '2026-06-03']))
        ->assertTooManyRequests();
});

test('query representation preserves provider field names and empty optional fields', function () {
    $shortcode = queryApiShortcode();
    $payment = queryApiPayment($shortcode, [
        'TransID' => 'FIELDS',
        'BillRefNumber' => '',
        'InvoiceNumber' => '',
        'ThirdPartyTransID' => '',
        'MSISDN' => '',
        'FirstName' => '',
    ]);

    $response = queryApiRequest($this, $shortcode, ['date' => '2026-06-03'])->assertOk();

    expect(array_keys($response->json('data.0')))->toBe([
        'TransactionType', 'TransID', 'TransTime', 'TransAmount', 'BusinessShortCode',
        'BillRefNumber', 'InvoiceNumber', 'OrgAccountBalance', 'ThirdPartyTransID', 'MSISDN', 'FirstName',
    ])
        ->and($response->json('data.0.TransID'))->toBe($payment->TransID)
        ->and($response->json('data.0.BillRefNumber'))->toBe('')
        ->and($response->json('data.0.MSISDN'))->toBe('');
});

test('mobile matching remains case sensitive for provider identifiers', function () {
    $shortcode = queryApiShortcode();
    queryApiPayment($shortcode, ['TransID' => 'HASH-LOWER', 'MSISDN' => str_repeat('a', 64)]);
    queryApiPayment($shortcode, ['TransID' => 'HASH-UPPER', 'MSISDN' => str_repeat('A', 64)]);

    queryApiRequest($this, $shortcode, ['mobile' => str_repeat('a', 64)])
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.TransID', 'HASH-LOWER');
});

test('transmission remains limited to one authenticated shortcode even when IDs collide across accounts', function () {
    $first = queryApiShortcode('1399517');
    $second = queryApiShortcode('1234567');
    queryApiPayment($first, ['TransID' => 'SAME-ID', 'MSISDN' => '254712345678']);
    queryApiPayment($second, ['TransID' => 'SAME-ID', 'MSISDN' => '254712345678']);

    queryApiRequest($this, $first, ['mobile' => '254712345678'])->assertJsonCount(1, 'data')->assertJsonPath('data.0.BusinessShortCode', '1399517');
    queryApiRequest($this, $second, ['mobile' => '254712345678'])->assertJsonCount(1, 'data')->assertJsonPath('data.0.BusinessShortCode', '1234567');
});

test('invalid shortcode credentials are not accepted from query or request body parameters', function () {
    $shortcode = queryApiShortcode();

    $this->getJson(route('api.v1.payments.query', ['date' => '2026-06-03', 'username' => $shortcode->username, 'password' => 'query-api-secret']))
        ->assertUnauthorized();
    $this->call(
        'GET',
        route('api.v1.payments.query', ['date' => '2026-06-03']),
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'PHP_AUTH_USER' => $shortcode->username,
            'PHP_AUTH_PW' => 'query-api-secret',
        ],
        json_encode(['shortcode_id' => 99], JSON_THROW_ON_ERROR),
    )
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

test('shortcode password values remain stored as hashes', function () {
    $shortcode = queryApiShortcode();

    expect($shortcode->password)->not->toBe('query-api-secret')
        ->and(Hash::check('query-api-secret', $shortcode->password))->toBeTrue();
});
