<?php

use App\Models\PaymentTransaction;
use App\Models\Shortcode;
use App\Models\StkPushAttempt;
use App\Models\User;
use Illuminate\Support\Facades\Http;

function stkPushAdminShortcode(string $value = '211111', bool $active = true): Shortcode
{
    return Shortcode::query()->create([
        'name' => 'Admin M-Pesa '.$value,
        'shortcode' => $value,
        'username' => 'admin_stk_'.$value,
        'password' => 'admin-secret-'.$value,
        'is_active' => $active,
        'consumer_key' => 'consumer-key-'.$value,
        'consumer_secret' => 'consumer-secret-'.$value,
        'passkey' => 'passkey-'.$value,
        'transaction_type' => 'CustomerPayBillOnline',
        'party_b' => $value,
        'mpesa_environment' => 'sandbox',
        'stk_push_enabled' => true,
    ]);
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    config([
        'payments.stk_push.environments.sandbox' => 'https://sandbox.safaricom.co.ke',
        'app.url' => 'https://payments.example.test',
    ]);
});

test('stk push monitoring requires an authenticated administrator', function () {
    $this->get(route('stk-push.index'))->assertRedirect(route('login'));

    $this->actingAs(User::factory()->create())
        ->get(route('stk-push.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('StkPush/Index')
            ->has('summary.total_requests')
            ->has('attempts.data')
            ->has('eligibleShortcodes'));
});

test('listing uses the requested filters and shows historical inactive shortcodes without credentials', function () {
    $this->actingAs(User::factory()->create());
    $shortcode = stkPushAdminShortcode('111111', active: false);
    $attempt = StkPushAttempt::query()->create([
        'shortcode_id' => $shortcode->id,
        'idempotency_key' => 'admin-test-0001',
        'request_hash' => hash('sha256', 'request'),
        'phone_number' => '254712345678',
        'amount' => 120,
        'account_reference' => 'INV-A1',
        'description' => 'School fees',
        'transaction_type' => $shortcode->transaction_type,
        'environment' => 'sandbox',
        'status' => 'accepted',
        'checkout_request_id' => 'CHECK-ADMIN-1',
        'initiation_response' => ['ResponseCode' => '0', 'ResponseDescription' => 'Accepted', 'Passkey' => 'must-not-leak'],
    ]);

    $this->get(route('stk-push.index', [
        'start_date' => now('Africa/Nairobi')->toDateString(),
        'end_date' => now('Africa/Nairobi')->toDateString(),
        'mobile' => '0712345678',
        'shortcode_id' => $shortcode->id,
        'account_reference' => 'INV-A1',
        'checkout_request_id' => 'CHECK-ADMIN-1',
        'per_page' => 25,
    ]))->assertOk()
        ->assertInertia(fn ($page) => $page->component('StkPush/Index')
            ->where('summary.total_requests', 1)
            ->where('summary.processing', 1)
            ->where('attempts.data.0.id', $attempt->id)
            ->where('attempts.data.0.amount', '120.00')
            ->where('attempts.data.0.shortcode.is_active', false)
            ->missing('attempts.data.0.initiation_response')
            ->missing('eligibleShortcodes.0.id'));
});

test('summary counts only reconciled attempts as successful and links their central payment transaction', function () {
    $this->actingAs(User::factory()->create());
    $shortcode = stkPushAdminShortcode('111117');
    $payment = PaymentTransaction::query()->create([
        'shortcode_id' => $shortcode->id,
        'TransactionType' => 'CustomerPayBillOnline',
        'TransID' => 'ABC987',
        'TransTime' => now('UTC')->subMinutes(5),
        'TransAmount' => '100.00',
        'BusinessShortCode' => $shortcode->shortcode,
        'BillRefNumber' => 'REF-SUCCESS',
        'MSISDN' => '254712345678',
    ]);
    $attempt = StkPushAttempt::query()->create([
        'shortcode_id' => $shortcode->id,
        'idempotency_key' => 'admin-test-success',
        'request_hash' => hash('sha256', 'request-success'),
        'phone_number' => '254712345678',
        'amount' => 100,
        'account_reference' => 'REF-SUCCESS',
        'description' => 'Payment',
        'transaction_type' => $shortcode->transaction_type,
        'environment' => 'sandbox',
        'status' => 'reconciled',
        'provider_result_code' => '0',
        'verification_state' => 'confirmed_success',
        'verification_result_code' => '0',
        'reconciliation_state' => 'reconciled',
        'mpesa_receipt_number' => 'ABC987',
        'payment_transaction_id' => $payment->id,
    ]);

    $this->get(route('stk-push.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('summary.total_requests', 1)
            ->where('summary.successful', 1)
            ->where('attempts.data.0.status', 'SUCCESS')
            ->missing('eligibleShortcodes.0.consumer_key')
            ->missing('eligibleShortcodes.0.consumer_secret')
            ->missing('eligibleShortcodes.0.passkey'));

    $this->getJson(route('stk-push.details', $attempt))
        ->assertOk()
        ->assertJsonPath('data.reconciliation.payment_transaction.transaction_id', 'ABC987')
        ->assertJsonPath('data.reconciliation.payment_transaction.url', route('transactions.show', $payment));
});

test('listing paginates requests while preserving the active shortcode filter', function () {
    $this->actingAs(User::factory()->create());
    $shortcode = stkPushAdminShortcode('111118');
    foreach (range(1, 26) as $number) {
        StkPushAttempt::query()->create([
            'shortcode_id' => $shortcode->id,
            'idempotency_key' => 'admin-page-'.str_pad((string) $number, 4, '0', STR_PAD_LEFT),
            'request_hash' => hash('sha256', 'request-page-'.$number),
            'phone_number' => '254712345678',
            'amount' => 100,
            'account_reference' => 'REF-PAGE',
            'description' => 'Payment',
            'transaction_type' => $shortcode->transaction_type,
            'environment' => 'sandbox',
            'status' => 'accepted',
        ]);
    }

    $query = ['shortcode_id' => $shortcode->id, 'start_date' => now('Africa/Nairobi')->toDateString(), 'per_page' => 25];
    $this->get(route('stk-push.index', $query))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('attempts.total', 26)
            ->has('attempts.data', 25)
            ->where('attempts.links.3.url', fn (string $url): bool => str_contains($url, 'shortcode_id='.$shortcode->id)));

    $this->get(route('stk-push.index', [...$query, 'page' => 2]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('attempts.data', 1)
            ->where('attempts.total', 26));
});

test('details expose callback evidence and safe provider fields but never raw payloads or credentials', function () {
    $this->actingAs(User::factory()->create());
    $shortcode = stkPushAdminShortcode();
    $attempt = StkPushAttempt::query()->create([
        'shortcode_id' => $shortcode->id,
        'idempotency_key' => 'admin-test-0002',
        'request_hash' => hash('sha256', 'request-2'),
        'phone_number' => '254712345678',
        'amount' => 100,
        'account_reference' => 'REF-2',
        'description' => 'Payment',
        'transaction_type' => $shortcode->transaction_type,
        'environment' => 'sandbox',
        'status' => 'success_callback_unverified',
        'checkout_request_id' => 'CHECK-ADMIN-2',
        'initiation_response' => ['ResponseCode' => '0', 'ResponseDescription' => 'Accepted', 'ConsumerSecret' => 'hidden'],
    ]);
    $attempt->callbackReceipts()->create([
        'checkout_request_id' => 'CHECK-ADMIN-2',
        'merchant_request_id' => 'MRQ-ADMIN-2',
        'callback_hash' => hash('sha256', 'callback'),
        'provider_result_code' => '0',
        'provider_result_description' => 'Success callback',
        'mpesa_receipt_number' => 'ABC123',
        'callback_amount' => '100.00',
        'callback_mobile_number' => '254712345678',
        'raw_callback' => ['Secret' => 'private payload'],
        'processing_status' => 'processed',
        'received_at' => now('UTC'),
    ]);

    $this->getJson(route('stk-push.details', $attempt))
        ->assertOk()
        ->assertHeader('Cache-Control', 'must-revalidate, no-cache, no-store, private')
        ->assertJsonPath('data.request.status', 'VERIFYING')
        ->assertJsonPath('data.callbacks.0.receipt_number', 'ABC123')
        ->assertJsonMissingPath('data.callbacks.0.raw_callback')
        ->assertJsonMissingPath('data.initiation.ConsumerSecret')
        ->assertJsonMissingPath('data.initiation.Passkey');
});

test('administrator can initiate once using the existing workflow and accepted outcome remains processing', function () {
    Http::fake([
        'sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response(['access_token' => 'token-admin', 'expires_in' => 3600]),
        'sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::response([
            'ResponseCode' => '0', 'ResponseDescription' => 'Accepted', 'MerchantRequestID' => 'MRQ-ADMIN-1',
            'CheckoutRequestID' => 'ADMIN-CHK-1', 'CustomerMessage' => 'Accepted',
        ]),
    ]);
    $this->actingAs(User::factory()->create());
    $shortcode = stkPushAdminShortcode('111112');
    $payload = [
        'shortcode_id' => $shortcode->id,
        'phone_number' => '0712345678',
        'amount' => 100,
        'description' => 'School fees',
        'idempotency_key' => 'admin-key-0001',
    ];

    $this->post(route('stk-push.initiate'), $payload)
        ->assertRedirect(route('stk-push.index'))
        ->assertSessionHas('status', 'STK Push request accepted. It is processing; acceptance does not confirm payment.');
    $this->post(route('stk-push.initiate'), $payload)->assertRedirect(route('stk-push.index'));

    expect(StkPushAttempt::query()->count())->toBe(1)
        ->and(StkPushAttempt::query()->firstOrFail()->description)->toBe('School fees')
        ->and(StkPushAttempt::query()->firstOrFail()->account_reference)->toBe('Payment');
    Http::assertSentCount(2);
});

test('disabled shortcode and verification attempts without checkout identifiers cannot trigger provider requests', function () {
    $this->actingAs(User::factory()->create());
    $shortcode = stkPushAdminShortcode('111113');
    $disabled = stkPushAdminShortcode('111114');
    $disabled->update(['stk_push_enabled' => false]);
    $payload = [
        'shortcode_id' => $disabled->id,
        'phone_number' => '0712345678',
        'amount' => 100,
        'account_reference' => 'INV-100',
        'description' => 'Payment',
        'idempotency_key' => 'admin-key-0002',
    ];
    $this->post(route('stk-push.initiate'), $payload)->assertSessionHasErrors('shortcode_id');

    $attempt = StkPushAttempt::query()->create([
        'shortcode_id' => $shortcode->id,
        'idempotency_key' => 'admin-test-0003',
        'request_hash' => hash('sha256', 'request-3'),
        'phone_number' => '254712345678',
        'amount' => 100,
        'account_reference' => 'REF-3',
        'description' => 'Payment',
        'transaction_type' => $shortcode->transaction_type,
        'environment' => 'sandbox',
        'status' => 'unknown',
    ]);

    $this->post(route('stk-push.verify', $attempt))->assertRedirect();
    Http::assertNothingSent();
});

test('manual status check reuses persisted verification and does not call M-Pesa during a cooldown', function () {
    Http::fake([
        'sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response(['access_token' => 'token-admin', 'expires_in' => 3600]),
        'sandbox.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response([
            'ResponseCode' => '0',
            'ResponseDescription' => 'The service request has been accepted successfully',
            'CheckoutRequestID' => 'ADMIN-CHK-2',
            'ResultCode' => '0',
            'ResultDesc' => 'The service request is processed successfully.',
        ]),
    ]);
    $this->actingAs(User::factory()->create());
    $shortcode = stkPushAdminShortcode('111115');
    $attempt = StkPushAttempt::query()->create([
        'shortcode_id' => $shortcode->id,
        'idempotency_key' => 'admin-test-0004',
        'request_hash' => hash('sha256', 'request-4'),
        'phone_number' => '254712345678',
        'amount' => 100,
        'account_reference' => 'REF-4',
        'description' => 'Payment',
        'transaction_type' => $shortcode->transaction_type,
        'environment' => 'sandbox',
        'status' => 'accepted',
        'checkout_request_id' => 'ADMIN-CHK-2',
        'merchant_request_id' => 'MRQ-1',
    ]);

    $this->post(route('stk-push.verify', $attempt))->assertRedirect();
    expect($attempt->refresh()->verification_state)->toBe('confirmed_success')
        ->and($attempt->status)->toBe('verified_awaiting_details')
        ->and($attempt->payment_transaction_id)->toBeNull();
    Http::assertSentCount(2);

    $this->post(route('stk-push.verify', $attempt))->assertRedirect();
    Http::assertSentCount(2);
});
