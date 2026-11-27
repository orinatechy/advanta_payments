<?php

use App\Models\PaymentTransaction;
use App\Models\Shortcode;
use App\Models\StkPushAttempt;
use App\Models\StkPushCallbackReceipt;
use App\Services\Payments\MpesaStkPushCallbackService;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

function callbackTestShortcode(string $code = '1399517'): Shortcode
{
    return Shortcode::query()->create([
        'name' => 'Callback test '.$code,
        'shortcode' => $code,
        'username' => 'callback_'.$code,
        'password' => 'callback-secret',
        'is_active' => true,
        'stk_push_enabled' => true,
        'mpesa_environment' => 'sandbox',
    ]);
}

function callbackTestAttempt(array $overrides = []): StkPushAttempt
{
    $shortcode = callbackTestShortcode((string) ($overrides['shortcode'] ?? '1399517'));

    return StkPushAttempt::query()->create(array_replace([
        'shortcode_id' => $shortcode->id,
        'idempotency_key' => 'callback-key-0001',
        'request_hash' => hash('sha256', 'request'),
        'phone_number' => '254712345678',
        'amount' => 100,
        'account_reference' => 'INV-100',
        'transaction_type' => 'CustomerPayBillOnline',
        'environment' => 'sandbox',
        'status' => 'accepted',
        'merchant_request_id' => 'MRQ-1',
        'checkout_request_id' => 'CHK-1',
        'initiation_response' => ['ResponseCode' => '0'],
    ], $overrides));
}

/**
 * @param  array<int, array{Name: string, Value?: mixed}>|null  $items
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function stkCallbackPayload(?array $items = null, array $overrides = []): array
{
    $callback = array_replace([
        'MerchantRequestID' => 'MRQ-1',
        'CheckoutRequestID' => 'CHK-1',
        'ResultCode' => 0,
        'ResultDesc' => 'The service request is processed successfully.',
        'CallbackMetadata' => ['Item' => $items ?? [
            ['Name' => 'Amount', 'Value' => 100],
            ['Name' => 'MpesaReceiptNumber', 'Value' => 'UKPC731OR6'],
            ['Name' => 'TransactionDate', 'Value' => 20261127080130],
            ['Name' => 'PhoneNumber', 'Value' => 254712345678],
        ]],
    ], $overrides);

    return ['Body' => ['stkCallback' => $callback]];
}

function postStkCallback(TestCase $test, array $payload): TestResponse
{
    return $test->postJson(route('api.v1.payments.stk-push.callback'), $payload);
}

beforeEach(function (): void {
    config(['payments.provider_timezone' => 'Africa/Nairobi']);
});

test('successful callback is acknowledged publicly, parsed by metadata name and not treated as settled payment', function () {
    $attempt = callbackTestAttempt();
    $payload = stkCallbackPayload([
        ['Name' => 'PhoneNumber', 'Value' => 254712345678],
        ['Name' => 'TransactionDate', 'Value' => 20261127080130],
        ['Name' => 'MpesaReceiptNumber', 'Value' => 'UKPC731OR6'],
        ['Name' => 'Amount', 'Value' => 100],
        ['Name' => 'ExtraProviderField', 'Value' => 'ignored'],
    ]);

    postStkCallback($this, $payload)
        ->assertOk()
        ->assertExactJson(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);

    $attempt->refresh();
    expect($attempt->status)->toBe('success_callback_unverified')
        ->and($attempt->provider_result_code)->toBe('0')
        ->and($attempt->provider_result_description)->toBe('The service request is processed successfully.')
        ->and($attempt->mpesa_receipt_number)->toBe('UKPC731OR6')
        ->and($attempt->callback_amount)->toBe('100.00')
        ->and($attempt->callback_mobile_number)->toBe('254712345678')
        ->and($attempt->provider_transaction_at->format('Y-m-d H:i:s'))->toBe('2026-11-27 05:01:30')
        ->and($attempt->amount)->toBe(100)
        ->and($attempt->phone_number)->toBe('254712345678')
        ->and(PaymentTransaction::query()->count())->toBe(0)
        ->and(StkPushCallbackReceipt::query()->firstOrFail()->processing_status)->toBe('processed');
});

test('callback received after an ambiguous initiation state is applied without financial settlement', function () {
    $attempt = callbackTestAttempt(['status' => 'unknown']);

    postStkCallback($this, stkCallbackPayload())->assertOk();

    expect($attempt->fresh()->status)->toBe('success_callback_unverified')
        ->and(PaymentTransaction::query()->count())->toBe(0);
});

test('failed callback without metadata preserves exact result code and description', function () {
    $attempt = callbackTestAttempt();

    postStkCallback($this, stkCallbackPayload(null, [
        'ResultCode' => 1032,
        'ResultDesc' => 'Request cancelled by user',
        'CallbackMetadata' => null,
    ]))
        ->assertOk()
        ->assertExactJson(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);

    $attempt = $attempt->fresh();
    expect($attempt->status)->toBe('callback_failed')
        ->and($attempt->provider_result_code)->toBe('1032')
        ->and($attempt->provider_result_description)->toBe('Request cancelled by user')
        ->and($attempt->mpesa_receipt_number)->toBeNull()
        ->and($attempt->callback_amount)->toBeNull();
});

test('successful callback with omitted verification metadata is recorded for investigation', function () {
    $attempt = callbackTestAttempt();

    postStkCallback($this, stkCallbackPayload(null, ['CallbackMetadata' => null]))->assertOk();

    $attempt = $attempt->fresh();
    expect($attempt->status)->toBe('callback_investigation')
        ->and($attempt->provider_result_code)->toBe('0')
        ->and(StkPushCallbackReceipt::query()->firstOrFail()->processing_status)->toBe('investigation');
});

test('amount mobile merchant and date mismatches are retained for investigation', function (array $payload, string $expectedStatus) {
    $attempt = callbackTestAttempt();

    postStkCallback($this, $payload)->assertOk();

    expect($attempt->fresh()->status)->toBe($expectedStatus)
        ->and(StkPushCallbackReceipt::query()->firstOrFail()->processing_status)->toBe('investigation')
        ->and(PaymentTransaction::query()->count())->toBe(0);
})->with([
    'amount mismatch' => [stkCallbackPayload([
        ['Name' => 'Amount', 'Value' => 99], ['Name' => 'MpesaReceiptNumber', 'Value' => 'UKPC731OR6'],
        ['Name' => 'TransactionDate', 'Value' => 20261127080130], ['Name' => 'PhoneNumber', 'Value' => 254712345678],
    ]), 'callback_investigation'],
    'mobile mismatch' => [stkCallbackPayload([
        ['Name' => 'Amount', 'Value' => 100], ['Name' => 'MpesaReceiptNumber', 'Value' => 'UKPC731OR6'],
        ['Name' => 'TransactionDate', 'Value' => 20261127080130], ['Name' => 'PhoneNumber', 'Value' => 254711111111],
    ]), 'callback_investigation'],
    'merchant request mismatch' => [stkCallbackPayload(null, ['MerchantRequestID' => 'MRQ-WRONG']), 'callback_investigation'],
    'invalid transaction date' => [stkCallbackPayload([
        ['Name' => 'Amount', 'Value' => 100], ['Name' => 'MpesaReceiptNumber', 'Value' => 'UKPC731OR6'],
        ['Name' => 'TransactionDate', 'Value' => 20260230080130], ['Name' => 'PhoneNumber', 'Value' => 254712345678],
    ]), 'callback_investigation'],
]);

test('unknown checkout callback is durable and is matched when initiation identifiers become available', function () {
    $attempt = callbackTestAttempt(['checkout_request_id' => null, 'merchant_request_id' => null]);
    postStkCallback($this, stkCallbackPayload())->assertOk();

    $receipt = StkPushCallbackReceipt::query()->firstOrFail();
    expect($receipt->processing_status)->toBe('unmatched')
        ->and($receipt->stk_push_attempt_id)->toBeNull()
        ->and($receipt->raw_callback['Body']['stkCallback']['CheckoutRequestID'])->toBe('CHK-1');

    $attempt->update(['checkout_request_id' => 'CHK-1', 'merchant_request_id' => 'MRQ-1']);
    app(MpesaStkPushCallbackService::class)->reconcileUnmatchedForCheckoutRequestId('CHK-1');

    expect($attempt->fresh()->status)->toBe('success_callback_unverified')
        ->and($receipt->fresh()->stk_push_attempt_id)->toBe($attempt->id)
        ->and($receipt->fresh()->processing_status)->toBe('processed');
});

test('callback for an unknown checkout remains durably unmatched without creating an attempt', function () {
    postStkCallback($this, stkCallbackPayload())->assertOk();

    $receipt = StkPushCallbackReceipt::query()->firstOrFail();
    expect($receipt->processing_status)->toBe('unmatched')
        ->and($receipt->stk_push_attempt_id)->toBeNull()
        ->and(StkPushAttempt::query()->count())->toBe(0);
});

test('manual unmatched callback command recovers callbacks persisted before an attempt is matched', function () {
    postStkCallback($this, stkCallbackPayload())->assertOk();
    $attempt = callbackTestAttempt();

    $this->artisan('payments:reconcile-stk-push-callbacks')->assertSuccessful();

    expect($attempt->fresh()->status)->toBe('success_callback_unverified')
        ->and(StkPushCallbackReceipt::query()->firstOrFail()->processing_status)->toBe('processed');
});

test('operator can manually associate an unmatched callback to an ambiguous attempt without changing request data', function () {
    $attempt = callbackTestAttempt([
        'status' => 'unknown',
        'checkout_request_id' => null,
        'merchant_request_id' => null,
    ]);
    postStkCallback($this, stkCallbackPayload())->assertOk();
    $receipt = StkPushCallbackReceipt::query()->firstOrFail();

    $this->artisan('payments:reconcile-stk-push-callbacks', [
        '--receipt-id' => $receipt->id,
        '--attempt-id' => $attempt->id,
    ])->assertSuccessful();

    $attempt = $attempt->fresh();
    expect($attempt->status)->toBe('success_callback_unverified')
        ->and($attempt->checkout_request_id)->toBeNull()
        ->and($attempt->amount)->toBe(100)
        ->and($attempt->phone_number)->toBe('254712345678')
        ->and($receipt->fresh()->stk_push_attempt_id)->toBe($attempt->id);
});

test('identical callbacks are idempotently acknowledged and counted without reapplying state', function () {
    $attempt = callbackTestAttempt();
    $payload = stkCallbackPayload();

    postStkCallback($this, $payload)->assertOk();
    postStkCallback($this, $payload)->assertOk();

    expect($attempt->fresh()->status)->toBe('success_callback_unverified')
        ->and(StkPushCallbackReceipt::query()->count())->toBe(1)
        ->and(StkPushCallbackReceipt::query()->firstOrFail()->duplicate_count)->toBe(1);
});

test('conflicting duplicate callback evidence is preserved without overwriting the original outcome', function () {
    $attempt = callbackTestAttempt();
    postStkCallback($this, stkCallbackPayload())->assertOk();
    postStkCallback($this, stkCallbackPayload(null, [
        'ResultCode' => 1032,
        'ResultDesc' => 'Request cancelled by user',
        'CallbackMetadata' => null,
    ]))->assertOk();

    $attempt = $attempt->fresh();
    expect($attempt->status)->toBe('callback_investigation')
        ->and($attempt->provider_result_code)->toBe('0')
        ->and($attempt->provider_result_description)->toBe('The service request is processed successfully.')
        ->and(StkPushCallbackReceipt::query()->count())->toBe(2)
        ->and(StkPushCallbackReceipt::query()->where('processing_status', 'conflict')->count())->toBe(1);
});

test('receipt number already attached to another attempt requires investigation', function () {
    $first = callbackTestAttempt();
    postStkCallback($this, stkCallbackPayload())->assertOk();

    $second = callbackTestAttempt(['shortcode' => '1234567', 'checkout_request_id' => 'CHK-2', 'merchant_request_id' => 'MRQ-2']);
    postStkCallback($this, stkCallbackPayload(null, [
        'CheckoutRequestID' => 'CHK-2',
        'MerchantRequestID' => 'MRQ-2',
    ]))->assertOk();

    expect($first->fresh()->status)->toBe('success_callback_unverified')
        ->and($second->fresh()->status)->toBe('callback_investigation')
        ->and(StkPushCallbackReceipt::query()->where('processing_status', 'investigation')->count())->toBe(1);
});

test('malformed callbacks and oversized payloads are rejected without leaking internals', function () {
    postStkCallback($this, ['Body' => []])->assertUnprocessable()
        ->assertJsonMissing(['consumer_secret']);

    config(['payments.stk_push.callback_max_body_bytes' => 10]);
    $this->call('POST', route('api.v1.payments.stk-push.callback'), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
    ], json_encode(stkCallbackPayload(), JSON_THROW_ON_ERROR))
        ->assertStatus(413)
        ->assertJsonPath('ResultCode', 1);

    expect(StkPushCallbackReceipt::query()->count())->toBe(0);
});

test('callback endpoint does not use shortcode authentication and never modifies existing payment confirmation records', function () {
    $attempt = callbackTestAttempt();
    PaymentTransaction::query()->create([
        'shortcode_id' => $attempt->shortcode_id,
        'TransactionType' => 'Customer Merchant Payment',
        'TransID' => 'EXISTING-1',
        'TransTime' => '2026-11-27 05:00:00',
        'TransAmount' => '10.00',
        'BusinessShortCode' => '1399517',
        'MSISDN' => '254700000001',
    ]);

    postStkCallback($this, stkCallbackPayload())->assertOk();

    expect(PaymentTransaction::query()->count())->toBe(1)
        ->and(DB::table('stk_push_attempts')->where('id', $attempt->id)->value('phone_number'))->toBe('254712345678');
});
