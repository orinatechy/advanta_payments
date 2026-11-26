<?php

use App\Models\PaymentTransaction;
use App\Models\Shortcode;
use App\Services\Payments\PaymentIngestionService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

beforeEach(function (): void {
    config([
        'payments.confirmation.max_body_bytes' => 16384,
        'payments.provider_timezone' => 'Africa/Nairobi',
    ]);
});

function paymentShortcode(bool $isActive = true): Shortcode
{
    return Shortcode::query()->create([
        'name' => 'Advanta Collections',
        'shortcode' => '1399517',
        'username' => 'adv_1399517',
        'password' => 'shortcode-api-password',
        'is_active' => $isActive,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function paymentNotification(array $overrides = []): array
{
    return array_replace([
        'TransactionType' => 'Customer Merchant Payment',
        'TransID' => 'UKPC731OR6',
        'TransTime' => '20261125082228',
        'TransAmount' => '108.00',
        'BusinessShortCode' => '1399517',
        'BillRefNumber' => '',
        'InvoiceNumber' => '',
        'OrgAccountBalance' => '494926.11',
        'ThirdPartyTransID' => '',
        'MSISDN' => '067c4d4361ead2c793aee7eb429a5d110f5d263174de0b005891b8da9ff3f237',
        'FirstName' => 'Paul',
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $payload
 */
function postPayment(TestCase $test, array $payload): TestResponse
{
    return $test->postJson(route('api.v1.payments.confirmation'), $payload);
}

test('payment confirmation persists the notification against its shortcode with UTC payment time', function () {
    $shortcode = paymentShortcode();

    postPayment($this, paymentNotification())
        ->assertOk()
        ->assertExactJson(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);

    $payment = PaymentTransaction::query()->firstOrFail();

    expect($payment->shortcode_id)->toBe($shortcode->id)
        ->and($payment->TransTime->format('Y-m-d H:i:s'))->toBe('2026-11-25 05:22:28')
        ->and($payment->TransTime->timezoneName)->toBe('UTC')
        ->and($payment->created_at->greaterThan($payment->TransTime))->toBeTrue()
        ->and($payment->TransAmount)->toBe('108.00')
        ->and($payment->OrgAccountBalance)->toBe('494926.11')
        ->and($payment->MSISDN)->toBe('067c4d4361ead2c793aee7eb429a5d110f5d263174de0b005891b8da9ff3f237')
        ->and($payment->shortcode->is($shortcode))->toBeTrue()
        ->and(DB::selectOne('SELECT @@session.time_zone AS timezone')->timezone)->toBe('+00:00');
});

test('payment created_at reflects ingestion time for delayed payment notifications', function () {
    paymentShortcode();

    postPayment($this, paymentNotification(['TransID' => 'DELAYED-1', 'TransTime' => '20240101000000']))
        ->assertOk();

    $payment = PaymentTransaction::query()->firstOrFail();

    expect($payment->TransTime->format('Y-m-d H:i:s'))->toBe('2023-12-31 21:00:00')
        ->and($payment->created_at->format('Y-m-d H:i:s'))->not->toBe($payment->TransTime->format('Y-m-d H:i:s'));
});

test('invalid payment timestamp formats and calendar dates are rejected', function (string $timestamp) {
    paymentShortcode();

    postPayment($this, paymentNotification(['TransTime' => $timestamp]))
        ->assertUnprocessable()
        ->assertExactJson(['ResultCode' => 1, 'ResultDesc' => 'Invalid payment notification.']);

    expect(PaymentTransaction::query()->count())->toBe(0);
})->with([
    'wrong length' => '2026112508222',
    'non numeric' => '20261125AB2228',
    'invalid month day' => '20260230082228',
    'invalid hour' => '20261125252228',
    'invalid minute' => '20261125089928',
    'invalid second' => '20261125082260',
]);

test('monetary amounts reject overflow and retain decimal precision', function () {
    paymentShortcode();

    postPayment($this, paymentNotification(['TransAmount' => '108.5']))->assertOk();
    postPayment($this, paymentNotification(['TransID' => 'TOO-LARGE', 'TransAmount' => '10000000000000000.00']))
        ->assertUnprocessable();
    postPayment($this, paymentNotification(['TransID' => 'TOO-PRECISE', 'TransAmount' => '108.999']))
        ->assertUnprocessable();

    expect(PaymentTransaction::query()->count())->toBe(1)
        ->and(PaymentTransaction::query()->firstOrFail()->TransAmount)->toBe('108.50');
});

test('empty optional provider fields remain empty strings', function () {
    paymentShortcode();

    postPayment($this, paymentNotification([
        'TransID' => 'EMPTY-OPTIONALS',
        'BillRefNumber' => '',
        'InvoiceNumber' => '',
        'ThirdPartyTransID' => '',
        'MSISDN' => '',
        'FirstName' => '',
        'OrgAccountBalance' => '',
    ]))->assertOk();

    $payment = PaymentTransaction::query()->firstOrFail();

    expect($payment->BillRefNumber)->toBe('')
        ->and($payment->InvoiceNumber)->toBe('')
        ->and($payment->ThirdPartyTransID)->toBe('')
        ->and($payment->MSISDN)->toBe('')
        ->and($payment->FirstName)->toBe('');
    expect($payment->OrgAccountBalance)->toBeNull();
});

test('unknown shortcode returns a controlled error and logs only fingerprints', function () {
    Log::spy();

    postPayment($this, paymentNotification())->assertUnprocessable()
        ->assertExactJson(['ResultCode' => 1, 'ResultDesc' => 'Unknown shortcode.']);

    expect(PaymentTransaction::query()->count())->toBe(0);
    Log::shouldHaveReceived('warning')->once()->with('Payment notification references an unknown shortcode.', Mockery::on(
        fn (array $context): bool => isset($context['shortcode_fingerprint'], $context['transaction_fingerprint'])
            && ! isset($context['MSISDN'], $context['BusinessShortCode'], $context['TransID']),
    ));
});

test('payments for deactivated shortcodes are still recorded', function () {
    $shortcode = paymentShortcode(isActive: false);

    postPayment($this, paymentNotification())->assertOk();

    expect(PaymentTransaction::query()->firstOrFail()->shortcode_id)->toBe($shortcode->id);
});

test('identical duplicate notifications are idempotent and do not change the original record', function () {
    paymentShortcode();
    $payload = paymentNotification();
    postPayment($this, $payload)->assertOk();
    $original = PaymentTransaction::query()->firstOrFail();
    $createdAt = $original->created_at->format('Y-m-d H:i:s');

    postPayment($this, $payload)->assertOk()
        ->assertExactJson(['ResultCode' => 0, 'ResultDesc' => 'Duplicate accepted']);

    expect(PaymentTransaction::query()->count())->toBe(1)
        ->and($original->fresh()->created_at->format('Y-m-d H:i:s'))->toBe($createdAt);
});

test('database unique constraint handles a concurrent duplicate insert safely', function () {
    paymentShortcode();
    $attributes = [
        'shortcode_id' => Shortcode::query()->firstOrFail()->id,
        'TransactionType' => 'Customer Merchant Payment',
        'TransID' => 'UKPC731OR6',
        'TransTime' => '2026-11-25 05:22:28',
        'TransAmount' => '108.00',
        'BusinessShortCode' => '1399517',
        'BillRefNumber' => '',
        'InvoiceNumber' => '',
        'OrgAccountBalance' => '494926.11',
        'ThirdPartyTransID' => '',
        'MSISDN' => '067c4d4361ead2c793aee7eb429a5d110f5d263174de0b005891b8da9ff3f237',
        'FirstName' => 'Paul',
    ];
    PaymentTransaction::creating(function () use ($attributes): void {
        DB::table('payment_transactions')->insert($attributes);
    });

    postPayment($this, paymentNotification())
        ->assertOk()
        ->assertExactJson(['ResultCode' => 0, 'ResultDesc' => 'Duplicate accepted']);

    expect(PaymentTransaction::query()->count())->toBe(1);
});

test('conflicting duplicate payloads are rejected without overwriting the original payment', function () {
    paymentShortcode();
    postPayment($this, paymentNotification())->assertOk();
    $original = PaymentTransaction::query()->firstOrFail();
    $originalAmount = $original->TransAmount;
    Log::spy();

    postPayment($this, paymentNotification(['TransAmount' => '109.00', 'MSISDN' => 'different-sensitive-value']))
        ->assertStatus(409)
        ->assertExactJson(['ResultCode' => 1, 'ResultDesc' => 'Conflicting duplicate transaction.']);

    expect(PaymentTransaction::query()->count())->toBe(1)
        ->and($original->fresh()->TransAmount)->toBe($originalAmount)
        ->and($original->fresh()->MSISDN)->toBe('067c4d4361ead2c793aee7eb429a5d110f5d263174de0b005891b8da9ff3f237');
    Log::shouldHaveReceived('warning')->once()->with('Conflicting duplicate payment notification rejected.', Mockery::on(
        fn (array $context): bool => isset($context['conflicting_fields'])
            && ! isset($context['MSISDN'], $context['TransID'], $context['BusinessShortCode']),
    ));
});

test('payment confirmation is available without callback secrets enablement or signature headers', function () {
    paymentShortcode();

    postPayment($this, paymentNotification())
        ->assertOk()
        ->assertExactJson(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);

    expect(PaymentTransaction::query()->count())->toBe(1)
        ->and(config('payments'))->not->toHaveKey('callback');
});

test('payment confirmation has no callback-specific request throttle', function () {
    paymentShortcode();

    for ($attempt = 0; $attempt < 61; $attempt++) {
        postPayment($this, paymentNotification())->assertOk();
    }

    expect(PaymentTransaction::query()->count())->toBe(1);
});

test('oversized payment confirmation bodies are rejected', function () {
    config(['payments.confirmation.max_body_bytes' => 32]);

    postPayment($this, paymentNotification())->assertStatus(413);
    expect(PaymentTransaction::query()->count())->toBe(0);
});

test('database failures return an unavailable acknowledgement without exposing details', function () {
    paymentShortcode();
    $service = Mockery::mock(PaymentIngestionService::class);
    $service->shouldReceive('ingest')->once()->andThrow(new QueryException(
        'testing',
        'insert into payment_transactions',
        [],
        new RuntimeException('sensitive SQL details'),
    ));
    $this->app->instance(PaymentIngestionService::class, $service);

    postPayment($this, paymentNotification())
        ->assertServiceUnavailable()
        ->assertExactJson(['ResultCode' => 1, 'ResultDesc' => 'Unable to process payment notification.'])
        ->assertDontSee('sensitive SQL details');
});

test('payment transaction records cannot be updated or deleted through the model', function () {
    paymentShortcode();
    postPayment($this, paymentNotification())->assertOk();
    $payment = PaymentTransaction::query()->firstOrFail();

    expect(fn () => $payment->update(['FirstName' => 'Changed']))->toThrow(LogicException::class)
        ->and(fn () => $payment->delete())->toThrow(LogicException::class);
});

test('shortcode deletion is restricted while payment history exists', function () {
    $shortcode = paymentShortcode();
    postPayment($this, paymentNotification())->assertOk();

    expect(fn () => $shortcode->delete())->toThrow(QueryException::class)
        ->and(PaymentTransaction::query()->count())->toBe(1);
});
