<?php

use App\Models\PaymentTransaction;
use App\Models\Shortcode;
use App\Models\StkPushAttempt;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

function phase5eShortcode(string $code = '1399701', bool $active = true, bool $stkEnabled = true): Shortcode
{
    return Shortcode::query()->create([
        'name' => 'Phase 5E '.$code,
        'shortcode' => $code,
        'username' => 'phase5e_'.$code,
        'password' => 'phase5e-password',
        'is_active' => $active,
        'stk_push_enabled' => $stkEnabled,
        'consumer_key' => 'consumer-key-secret-value',
        'consumer_secret' => 'consumer-secret-secret-value',
        'passkey' => 'passkey-secret-value',
    ]);
}

function phase5eAttempt(Shortcode $shortcode, string $requestId = 'CHK-5E-1', array $overrides = []): StkPushAttempt
{
    return StkPushAttempt::query()->create(array_replace([
        'shortcode_id' => $shortcode->id,
        'business_shortcode' => $shortcode->shortcode,
        'party_b' => $shortcode->shortcode,
        'idempotency_key' => 'phase5e-key-'.$requestId,
        'request_hash' => hash('sha256', $requestId),
        'phone_number' => '254712345678',
        'amount' => 125,
        'account_reference' => 'INV-5E',
        'transaction_type' => 'CustomerPayBillOnline',
        'environment' => 'sandbox',
        'status' => 'accepted',
        'checkout_request_id' => $requestId,
        'merchant_request_id' => 'MRQ-'.$requestId,
        'verification_state' => 'pending',
        'reconciliation_state' => 'not_ready',
    ], $overrides));
}

function phase5eStatusRequest(TestCase $test, Shortcode $shortcode, string $requestId)
{
    return $test->withBasicAuth($shortcode->username, 'phase5e-password')
        ->getJson(route('api.v1.payments.stk-push.status', ['request_id' => $requestId]));
}

function phase5ePayment(Shortcode $shortcode, StkPushAttempt $attempt): PaymentTransaction
{
    return PaymentTransaction::query()->create([
        'shortcode_id' => $shortcode->id,
        'TransactionType' => $attempt->transaction_type,
        'TransID' => $attempt->mpesa_receipt_number,
        'TransTime' => $attempt->provider_transaction_at,
        'TransAmount' => $attempt->callback_amount,
        'BusinessShortCode' => $attempt->party_b,
        'BillRefNumber' => $attempt->account_reference,
        'MSISDN' => $attempt->callback_mobile_number,
    ]);
}

beforeEach(function (): void {
    config(['payments.query.rate_limit' => 120]);
});

test('authenticated shortcode can query its attempt with customer-safe fields and no side effects', function () {
    Http::preventStrayRequests();
    $this->travelTo(CarbonImmutable::parse('2026-11-27 12:00:00', 'UTC'));
    $shortcode = phase5eShortcode();
    $attempt = phase5eAttempt($shortcode);
    $updatedAt = $attempt->updated_at->toIso8601String();

    phase5eStatusRequest($this, $shortcode, (string) $attempt->checkout_request_id)
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('request_id', 'CHK-5E-1')
        ->assertJsonPath('status', 'PROCESSING')
        ->assertJsonPath('amount', '125.00')
        ->assertJsonPath('mobile', '254712345678')
        ->assertJsonPath('account_reference', 'INV-5E')
        ->assertJsonPath('receipt_number', null)
        ->assertJsonPath('transaction_date', null)
        ->assertJsonPath('result_code', null)
        ->assertJsonPath('created_at', '2026-11-27T15:00:00+03:00')
        ->assertJsonPath('updated_at', '2026-11-27T15:00:00+03:00')
        ->assertJsonMissingPath('id')
        ->assertJsonMissingPath('attempt_id')
        ->assertJsonMissingPath('payment_transaction_id')
        ->assertJsonMissingPath('raw_callback')
        ->assertJsonMissingPath('verification_response')
        ->assertJsonMissingPath('investigation_message')
        ->assertDontSee('consumer-key-secret-value')
        ->assertDontSee('consumer-secret-secret-value')
        ->assertDontSee('passkey-secret-value')
        ->assertDontSee('phase5e-password');

    expect($attempt->fresh()->updated_at->toIso8601String())->toBe($updatedAt)
        ->and(StkPushAttempt::query()->count())->toBe(1)
        ->and(PaymentTransaction::query()->count())->toBe(0);
    Http::assertNothingSent();
});

test('invalid credentials receive 401 and inactive shortcodes remain unable to query', function () {
    $shortcode = phase5eShortcode();
    $inactive = phase5eShortcode('1399702', active: false);
    phase5eAttempt($shortcode);
    phase5eAttempt($inactive, 'CHK-5E-INACTIVE');

    $this->withBasicAuth($shortcode->username, 'wrong-password')
        ->getJson(route('api.v1.payments.stk-push.status', ['request_id' => 'CHK-5E-1']))
        ->assertUnauthorized();
    phase5eStatusRequest($this, $inactive, 'CHK-5E-INACTIVE')->assertUnauthorized();
});

test('nonexistent and cross-shortcode request identifiers both return 404', function () {
    $first = phase5eShortcode();
    $second = phase5eShortcode('1399702');
    phase5eAttempt($first, 'CHK-5E-OWNED');

    phase5eStatusRequest($this, $second, 'CHK-5E-OWNED')->assertNotFound();
    phase5eStatusRequest($this, $first, 'CHK-5E-MISSING')->assertNotFound();
});

test('active shortcode can query historical requests after STK Push initiation is disabled', function () {
    $shortcode = phase5eShortcode(stkEnabled: false);
    phase5eAttempt($shortcode);

    phase5eStatusRequest($this, $shortcode, 'CHK-5E-1')->assertOk()->assertJsonPath('status', 'PROCESSING');
});

test('successful unverified callback result remains VERIFYING and exposes its result as unverified', function () {
    $shortcode = phase5eShortcode();
    $attempt = phase5eAttempt($shortcode, overrides: [
        'status' => 'success_callback_unverified',
        'provider_result_code' => '0',
        'provider_result_description' => 'The service request is processed successfully.',
        'mpesa_receipt_number' => 'UKPC731OR6',
        'callback_amount' => '125.00',
        'callback_mobile_number' => '254712345678',
        'provider_transaction_at' => '2026-11-27 05:01:30',
        'callback_received_at' => '2026-11-27 05:02:00',
    ]);

    phase5eStatusRequest($this, $shortcode, (string) $attempt->checkout_request_id)
        ->assertOk()
        ->assertJsonPath('status', 'VERIFYING')
        ->assertJsonPath('result_code', '0')
        ->assertJsonPath('result_description', 'The service request is processed successfully.')
        ->assertJsonPath('result_source', 'callback_unverified')
        ->assertJsonPath('result_verified', false)
        ->assertJsonPath('receipt_number', 'UKPC731OR6')
        ->assertJsonPath('transaction_date', '2026-11-27T08:01:30+03:00');
});

test('provider-confirmed success awaiting reconciliation remains VERIFYING, including missing receipt', function () {
    $shortcode = phase5eShortcode();
    $attempt = phase5eAttempt($shortcode, overrides: [
        'status' => 'verified_awaiting_details',
        'verification_state' => 'confirmed_success',
        'verification_result_code' => '0',
        'verification_result_description' => 'Checkout completed.',
        'reconciliation_state' => 'awaiting_details',
    ]);

    phase5eStatusRequest($this, $shortcode, (string) $attempt->checkout_request_id)
        ->assertOk()
        ->assertJsonPath('status', 'VERIFYING')
        ->assertJsonPath('receipt_number', null)
        ->assertJsonPath('result_code', '0')
        ->assertJsonPath('result_source', 'provider_verified')
        ->assertJsonPath('result_verified', true);
});

test('only reconciled verified payment linked to its transaction returns SUCCESS', function () {
    $shortcode = phase5eShortcode();
    $attempt = phase5eAttempt($shortcode, overrides: [
        'status' => 'reconciled',
        'verification_state' => 'confirmed_success',
        'verification_result_code' => '0',
        'verification_result_description' => 'Checkout completed.',
        'provider_result_code' => '0',
        'provider_result_description' => 'The service request is processed successfully.',
        'mpesa_receipt_number' => 'UKPC731OR6',
        'callback_amount' => '125.00',
        'callback_mobile_number' => '254712345678',
        'provider_transaction_at' => '2026-11-27 05:01:30',
        'callback_received_at' => '2026-11-27 05:02:00',
        'reconciliation_state' => 'reconciled',
        'reconciled_at' => '2026-11-27 05:03:00',
    ]);
    $payment = phase5ePayment($shortcode, $attempt);
    $attempt->update(['payment_transaction_id' => $payment->id]);

    phase5eStatusRequest($this, $shortcode, (string) $attempt->checkout_request_id)
        ->assertOk()
        ->assertJsonPath('status', 'SUCCESS')
        ->assertJsonPath('receipt_number', 'UKPC731OR6')
        ->assertJsonPath('result_source', 'provider_verified')
        ->assertJsonPath('result_verified', true)
        ->assertJsonMissingPath('payment_transaction_id');
});

test('provider-confirmed failures map to FAILED or CANCELLED without rewriting provider descriptions', function () {
    $shortcode = phase5eShortcode();
    $failed = phase5eAttempt($shortcode, 'CHK-5E-FAILED', [
        'status' => 'provider_confirmed_failure',
        'verification_state' => 'confirmed_failure',
        'verification_result_code' => '1',
        'verification_result_description' => 'The transaction failed.',
        'reconciliation_state' => 'not_applicable',
    ]);
    $cancelled = phase5eAttempt($shortcode, 'CHK-5E-CANCELLED', [
        'status' => 'provider_confirmed_failure',
        'verification_state' => 'confirmed_failure',
        'verification_result_code' => '1032',
        'verification_result_description' => 'Request cancelled by user',
        'reconciliation_state' => 'not_applicable',
    ]);

    phase5eStatusRequest($this, $shortcode, (string) $failed->checkout_request_id)
        ->assertOk()->assertJsonPath('status', 'FAILED')
        ->assertJsonPath('result_description', 'The transaction failed.');
    phase5eStatusRequest($this, $shortcode, (string) $cancelled->checkout_request_id)
        ->assertOk()->assertJsonPath('status', 'CANCELLED')
        ->assertJsonPath('result_description', 'Request cancelled by user');
});

test('ambiguous, exhausted, conflicting, and unreconciled outcomes map to UNKNOWN or VERIFYING, never SUCCESS', function () {
    $shortcode = phase5eShortcode();
    $unknown = phase5eAttempt($shortcode, 'CHK-5E-UNKNOWN', ['status' => 'unknown']);
    $exhausted = phase5eAttempt($shortcode, 'CHK-5E-EXHAUSTED', [
        'verification_state' => 'exhausted',
        'verification_attempt_count' => 8,
    ]);
    $conflicting = phase5eAttempt($shortcode, 'CHK-5E-CONFLICT', [
        'status' => 'callback_investigation',
        'verification_state' => 'investigation',
        'reconciliation_state' => 'investigation',
    ]);
    $unlinked = phase5eAttempt($shortcode, 'CHK-5E-UNLINKED', [
        'status' => 'reconciled',
        'verification_state' => 'confirmed_success',
        'verification_result_code' => '0',
        'reconciliation_state' => 'reconciled',
        'mpesa_receipt_number' => 'UKPC731OR6',
    ]);

    phase5eStatusRequest($this, $shortcode, (string) $unknown->checkout_request_id)->assertJsonPath('status', 'UNKNOWN');
    phase5eStatusRequest($this, $shortcode, (string) $exhausted->checkout_request_id)->assertJsonPath('status', 'UNKNOWN');
    phase5eStatusRequest($this, $shortcode, (string) $conflicting->checkout_request_id)->assertJsonPath('status', 'UNKNOWN');
    phase5eStatusRequest($this, $shortcode, (string) $unlinked->checkout_request_id)->assertJsonPath('status', 'VERIFYING');
});

test('query rate limit returns 429 and disabled STK Push does not bypass inactive shortcode checks', function () {
    Cache::flush();
    $inactiveDisabled = phase5eShortcode('1399702', active: false, stkEnabled: false);
    phase5eAttempt($inactiveDisabled, 'CHK-5E-INACTIVE-DISABLED');
    phase5eStatusRequest($this, $inactiveDisabled, 'CHK-5E-INACTIVE-DISABLED')->assertUnauthorized();

    Cache::flush();
    config(['payments.query.rate_limit' => 1]);
    $shortcode = phase5eShortcode();
    phase5eAttempt($shortcode);

    phase5eStatusRequest($this, $shortcode, 'CHK-5E-1')->assertOk();
    phase5eStatusRequest($this, $shortcode, 'CHK-5E-1')->assertStatus(429);
});
