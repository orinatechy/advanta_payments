<?php

use App\Models\PaymentTransaction;
use App\Models\Shortcode;
use App\Models\StkPushAttempt;
use App\Models\User;
use App\Services\Payments\MpesaStkPushCallbackService;
use App\Services\Payments\StkPushPaymentReconciliationService;
use App\Services\Payments\StkPushReconciliationRunner;
use App\Services\Payments\StkPushVerificationService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

function phase5dShortcode(array $overrides = []): Shortcode
{
    return Shortcode::query()->create(array_replace([
        'name' => 'Phase 5D shortcode',
        'shortcode' => '1399517',
        'username' => 'phase5d_user',
        'password' => 'shortcode-secret',
        'is_active' => true,
        'stk_push_enabled' => true,
        'consumer_key' => 'consumer-key',
        'consumer_secret' => 'consumer-secret',
        'passkey' => 'passkey-value',
        'transaction_type' => 'CustomerPayBillOnline',
        'party_b' => '1399517',
        'mpesa_environment' => 'sandbox',
    ], $overrides));
}

function phase5dAttempt(Shortcode $shortcode, array $overrides = []): StkPushAttempt
{
    return StkPushAttempt::query()->create(array_replace([
        'shortcode_id' => $shortcode->id,
        'business_shortcode' => $shortcode->shortcode,
        'party_b' => $shortcode->party_b,
        'idempotency_key' => 'phase5d-key-'.uniqid(),
        'request_hash' => hash('sha256', 'phase5d'),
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

/** @param array<string, mixed> $overrides */
function fakePhase5dQuery(array $overrides = []): void
{
    Http::preventStrayRequests();
    Http::fake([
        'sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response(['access_token' => 'safe-test-token', 'expires_in' => 3600]),
        'sandbox.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response(array_replace([
            'ResponseCode' => '0',
            'ResponseDescription' => 'The service request has been accepted successfully',
            'CheckoutRequestID' => 'CHK-1',
            'MerchantRequestID' => 'MRQ-1',
            'ResultCode' => '0',
            'ResultDesc' => 'The service request is processed successfully.',
        ], $overrides)),
    ]);
}

function phase5dCallback(): array
{
    return ['Body' => ['stkCallback' => [
        'MerchantRequestID' => 'MRQ-1',
        'CheckoutRequestID' => 'CHK-1',
        'ResultCode' => 0,
        'ResultDesc' => 'The service request is processed successfully.',
        'CallbackMetadata' => ['Item' => [
            ['Name' => 'PhoneNumber', 'Value' => 254712345678],
            ['Name' => 'TransactionDate', 'Value' => 20261127080130],
            ['Name' => 'Amount', 'Value' => 100],
            ['Name' => 'MpesaReceiptNumber', 'Value' => 'UKPC731OR6'],
        ]],
    ]]];
}

beforeEach(function (): void {
    config([
        'payments.provider_timezone' => 'Africa/Nairobi',
        'payments.stk_push.verification_max_attempts' => 3,
        'payments.stk_push.verification_retry_base_seconds' => 60,
        'payments.stk_push.verification_retry_max_seconds' => 3600,
    ]);
});

test('provider-confirmed checkout success reconciles callback evidence into central payment transactions', function () {
    $shortcode = phase5dShortcode(['party_b' => '888001']);
    $attempt = phase5dAttempt($shortcode, ['party_b' => '888001']);
    app(MpesaStkPushCallbackService::class)->receive(phase5dCallback());
    $shortcode->update(['mpesa_environment' => 'production']);
    fakePhase5dQuery();

    expect(app(StkPushVerificationService::class)->verify((int) $attempt->id))->toBe('confirmed_success');

    $attempt->refresh();
    $payment = PaymentTransaction::query()->firstOrFail();
    expect($attempt->verification_state)->toBe('confirmed_success')
        ->and($attempt->status)->toBe('reconciled')
        ->and($attempt->reconciliation_state)->toBe('reconciled')
        ->and($attempt->payment_transaction_id)->toBe($payment->id)
        ->and($payment->TransID)->toBe('UKPC731OR6')
        ->and($payment->TransAmount)->toBe('100.00')
        ->and($payment->BusinessShortCode)->toBe('888001')
        ->and($payment->BillRefNumber)->toBe('INV-100')
        ->and($payment->MSISDN)->toBe('254712345678')
        ->and($payment->FirstName)->toBeNull()
        ->and($payment->OrgAccountBalance)->toBeNull()
        ->and($payment->ThirdPartyTransID)->toBeNull()
        ->and($payment->TransTime->format('Y-m-d H:i:s'))->toBe('2026-11-27 05:01:30');

    $this->withBasicAuth($shortcode->username, 'shortcode-secret')
        ->getJson(route('api.v1.payments.query', ['date' => '2026-11-27']))
        ->assertOk()
        ->assertJsonPath('data.0.TransID', 'UKPC731OR6');

    $this->actingAs(User::factory()->create())
        ->get(route('dashboard', ['period' => 'custom', 'start_date' => '2026-11-27', 'end_date' => '2026-11-27']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('analytics.summary.total_transactions', 1)
            ->where('analytics.summary.total_collections', '100.00'));

    Http::assertSent(function (Request $request): bool {
        if (! str_ends_with($request->url(), '/mpesa/stkpushquery/v1/query')) {
            return false;
        }

        $timestamp = $request['Timestamp'];

        return $request['BusinessShortCode'] === '1399517'
            && $request['CheckoutRequestID'] === 'CHK-1'
            && is_string($timestamp)
            && preg_match('/\A[0-9]{14}\z/', $timestamp) === 1
            && $request['Password'] === base64_encode('1399517passkey-value'.$timestamp);
    });
});

test('ResponseCode alone is not considered a successful payment and successful query without callback awaits details', function () {
    $shortcode = phase5dShortcode();
    $attempt = phase5dAttempt($shortcode);
    Http::preventStrayRequests();
    Http::fake([
        'sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response(['access_token' => 'safe-test-token', 'expires_in' => 3600]),
        'sandbox.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::sequence()
            ->push(['ResponseCode' => '0', 'CheckoutRequestID' => 'CHK-1'])
            ->push(['ResponseCode' => '0', 'ResultCode' => '0', 'ResultDesc' => 'Success', 'CheckoutRequestID' => 'CHK-1']),
    ]);

    expect(app(StkPushVerificationService::class)->verify((int) $attempt->id))->toBe('temporary_failure');
    $attempt->refresh();
    expect($attempt->verification_state)->toBe('temporary_failure')
        ->and($attempt->status)->toBe('accepted')
        ->and(PaymentTransaction::query()->count())->toBe(0);

    $attempt->update(['verification_next_attempt_at' => null]);
    expect(app(StkPushVerificationService::class)->verify((int) $attempt->id))->toBe('confirmed_success');
    expect($attempt->fresh()->reconciliation_state)->toBe('awaiting_details')
        ->and($attempt->fresh()->status)->toBe('verified_awaiting_details')
        ->and(PaymentTransaction::query()->count())->toBe(0);
});

test('provider-confirmed failed or cancelled outcome never creates a collection', function () {
    $shortcode = phase5dShortcode();
    $attempt = phase5dAttempt($shortcode);
    fakePhase5dQuery(['ResultCode' => '1032', 'ResultDesc' => 'Request cancelled by user']);

    expect(app(StkPushVerificationService::class)->verify((int) $attempt->id))->toBe('confirmed_failure');
    $attempt->refresh();
    expect($attempt->verification_state)->toBe('confirmed_failure')
        ->and($attempt->verification_result_code)->toBe('1032')
        ->and($attempt->verification_result_description)->toBe('Request cancelled by user')
        ->and($attempt->status)->toBe('provider_confirmed_failure')
        ->and(PaymentTransaction::query()->count())->toBe(0);
});

test('callback and provider disagreement is retained for investigation without reconciliation', function () {
    $shortcode = phase5dShortcode();
    $attempt = phase5dAttempt($shortcode);
    app(MpesaStkPushCallbackService::class)->receive(phase5dCallback());
    fakePhase5dQuery(['ResultCode' => '1032', 'ResultDesc' => 'Cancelled']);

    expect(app(StkPushVerificationService::class)->verify((int) $attempt->id))->toBe('investigation');
    expect($attempt->fresh()->status)->toBe('callback_investigation')
        ->and($attempt->fresh()->reconciliation_state)->toBe('investigation')
        ->and(PaymentTransaction::query()->count())->toBe(0);
});

test('verification retries are bounded and attempts without checkout identifiers are skipped', function () {
    $shortcode = phase5dShortcode();
    $noCheckout = phase5dAttempt($shortcode, ['checkout_request_id' => null]);
    expect(app(StkPushVerificationService::class)->verify((int) $noCheckout->id))->toBe('skipped');
    expect($noCheckout->fresh()->verification_attempt_count)->toBe(0);

    $attempt = phase5dAttempt($shortcode, ['verification_attempt_count' => 2]);
    Http::preventStrayRequests();
    Http::fake([
        'sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response(['access_token' => 'retry-token', 'expires_in' => 3600]),
        'sandbox.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response(['message' => 'temporary'], 503),
    ]);
    expect(app(StkPushVerificationService::class)->verify((int) $attempt->id))->toBe('exhausted');
    expect($attempt->fresh()->verification_state)->toBe('exhausted')
        ->and($attempt->fresh()->verification_next_attempt_at)->toBeNull()
        ->and($attempt->fresh()->status)->toBe('accepted');
});

test('reconciliation-first confirmation is acknowledged as duplicate with optional fields and phone representation differences', function () {
    $shortcode = phase5dShortcode();
    $attempt = phase5dAttempt($shortcode, [
        'verification_state' => 'confirmed_success',
        'verification_result_code' => '0',
        'verification_result_description' => 'Success',
        'provider_result_code' => '0',
        'provider_result_description' => 'Callback success',
        'mpesa_receipt_number' => 'UKPC731OR6',
        'callback_amount' => '100.00',
        'callback_mobile_number' => '254712345678',
        'provider_transaction_at' => '2026-11-27 05:01:30',
        'callback_received_at' => now('UTC'),
        'reconciliation_state' => 'awaiting_details',
    ]);
    app(StkPushPaymentReconciliationService::class)->reconcile((int) $attempt->id);

    $response = $this->postJson(route('api.v1.payments.confirmation'), [
        'TransactionType' => 'CustomerPayBillOnline',
        'TransID' => 'UKPC731OR6',
        'TransTime' => '20261127080130',
        'TransAmount' => '100.00',
        'BusinessShortCode' => '1399517',
        'BillRefNumber' => 'INV-100',
        'MSISDN' => 'opaque-provider-hash',
    ]);

    $response->assertOk()->assertExactJson(['ResultCode' => 0, 'ResultDesc' => 'Duplicate accepted']);
    expect(PaymentTransaction::query()->count())->toBe(1)
        ->and(PaymentTransaction::query()->firstOrFail()->MSISDN)->toBe('254712345678');
});

test('confirmation received before reconciliation is linked without a second transaction', function () {
    $shortcode = phase5dShortcode();
    $attempt = phase5dAttempt($shortcode);
    $this->postJson(route('api.v1.payments.confirmation'), [
        'TransactionType' => 'CustomerPayBillOnline',
        'TransID' => 'UKPC731OR6',
        'TransTime' => '20261127080130',
        'TransAmount' => '100.00',
        'BusinessShortCode' => '1399517',
        'BillRefNumber' => 'INV-100',
        'MSISDN' => 'opaque-provider-hash',
    ])->assertOk();

    app(MpesaStkPushCallbackService::class)->receive(phase5dCallback());
    fakePhase5dQuery();
    app(StkPushVerificationService::class)->verify((int) $attempt->id);

    expect(PaymentTransaction::query()->count())->toBe(1)
        ->and($attempt->fresh()->payment_transaction_id)->toBe(PaymentTransaction::query()->firstOrFail()->id)
        ->and($attempt->fresh()->reconciliation_state)->toBe('reconciled')
        ->and(PaymentTransaction::query()->firstOrFail()->MSISDN)->toBe('opaque-provider-hash');
});

test('reconciliation links a transaction inserted concurrently at the unique-key boundary', function () {
    $shortcode = phase5dShortcode();
    $attempt = phase5dAttempt($shortcode, [
        'verification_state' => 'confirmed_success',
        'verification_result_code' => '0',
        'provider_result_code' => '0',
        'mpesa_receipt_number' => 'UKPC731OR6',
        'callback_amount' => '100.00',
        'callback_mobile_number' => '254712345678',
        'provider_transaction_at' => '2026-11-27 05:01:30',
        'callback_received_at' => now('UTC'),
    ]);
    $attributes = [
        'shortcode_id' => $shortcode->id,
        'TransactionType' => 'CustomerPayBillOnline',
        'TransID' => 'UKPC731OR6',
        'TransTime' => '2026-11-27 05:01:30',
        'TransAmount' => '100.00',
        'BusinessShortCode' => '1399517',
        'BillRefNumber' => 'INV-100',
        'InvoiceNumber' => null,
        'OrgAccountBalance' => null,
        'ThirdPartyTransID' => null,
        'MSISDN' => '254712345678',
        'FirstName' => null,
    ];
    PaymentTransaction::creating(function () use ($attributes): void {
        DB::table('payment_transactions')->insert($attributes);
    });

    expect(app(StkPushPaymentReconciliationService::class)->reconcile((int) $attempt->id))->toBe('reconciled')
        ->and(PaymentTransaction::query()->count())->toBe(1)
        ->and($attempt->fresh()->payment_transaction_id)->toBe(PaymentTransaction::query()->firstOrFail()->id);
});

test('runner processes a bounded batch and reuses cached OAuth token across attempts', function () {
    $shortcode = phase5dShortcode();
    phase5dAttempt($shortcode, ['checkout_request_id' => 'CHK-1']);
    phase5dAttempt($shortcode, ['idempotency_key' => 'phase5d-key-second', 'checkout_request_id' => 'CHK-2']);
    Http::preventStrayRequests();
    Http::fake([
        'sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response(['access_token' => 'one-token', 'expires_in' => 3600]),
        'sandbox.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response([
            'ResponseCode' => '0', 'ResultCode' => '1032', 'ResultDesc' => 'Cancelled',
        ]),
    ]);

    $stats = app(StkPushReconciliationRunner::class)->run(1);

    expect($stats['queried'])->toBe(1)
        ->and(StkPushAttempt::query()->where('verification_attempt_count', 1)->count())->toBe(1);
    Http::assertSentCount(2);
});
