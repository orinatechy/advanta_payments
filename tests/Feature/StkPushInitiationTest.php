<?php

use App\Models\Shortcode;
use App\Models\StkPushAttempt;
use App\Models\StkPushCallbackReceipt;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

function stkPushShortcode(string $value = '1399517', bool $active = true): Shortcode
{
    return Shortcode::query()->create([
        'name' => 'M-Pesa '.$value,
        'shortcode' => $value,
        'username' => 'stk_'.$value,
        'password' => 'stk-secret-'.$value,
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

function stkPushTokenResponse(string $token = 'token-value')
{
    return Http::response(['access_token' => $token, 'expires_in' => 3600]);
}

function stkPushAcceptedResponse(string $reference = 'CHK-1')
{
    return Http::response([
        'ResponseCode' => '0',
        'ResponseDescription' => 'Success. Request accepted for processing',
        'MerchantRequestID' => 'MRQ-1',
        'CheckoutRequestID' => $reference,
        'CustomerMessage' => 'Success. Request accepted for processing',
    ]);
}

function stkPushPost(TestCase $test, Shortcode $shortcode, array $payload = []): TestResponse
{
    return $test->withBasicAuth($shortcode->username, 'stk-secret-'.$shortcode->shortcode)
        ->postJson(route('api.v1.payments.stk-push'), array_replace([
            'phone_number' => '0712345678',
            'amount' => 100,
            'account_reference' => 'INV-100',
        ], $payload));
}

beforeEach(function (): void {
    Cache::flush();
    Http::preventStrayRequests();
    config([
        'payments.stk_push.environments.sandbox' => 'https://sandbox.safaricom.co.ke',
        'payments.stk_push.environments.production' => 'https://api.safaricom.co.ke',
        'app.url' => 'https://payments.example.test',
    ]);
});

test('authenticated eligible shortcode sends a correctly signed sandbox request and persists provider identifiers', function () {
    Http::fake([
        'sandbox.safaricom.co.ke/oauth/v1/generate*' => stkPushTokenResponse(),
        'sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => stkPushAcceptedResponse(),
    ]);

    $shortcode = stkPushShortcode();
    $response = stkPushPost($this, $shortcode)
        ->assertAccepted()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.status', 'accepted')
        ->assertJsonPath('data.checkout_request_id', 'CHK-1');

    $attempt = StkPushAttempt::query()->firstOrFail();
    expect($attempt->shortcode_id)->toBe($shortcode->id)
        ->and($attempt->phone_number)->toBe('254712345678')
        ->and($attempt->amount)->toBe(100)
        ->and($attempt->merchant_request_id)->toBe('MRQ-1')
        ->and($attempt->checkout_request_id)->toBe('CHK-1')
        ->and($attempt->initiation_response['ResponseCode'])->toBe('0')
        ->and($response->json('data.attempt_id'))->toBe($attempt->id);

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/oauth/v1/generate')
        && $request->hasHeader('Authorization'));
    Http::assertSent(function (Request $request): bool {
        if (! str_contains($request->url(), '/mpesa/stkpush/v1/processrequest')) {
            return false;
        }

        $body = $request->data();
        $timestamp = $body['Timestamp'];

        return $body['BusinessShortCode'] === '1399517'
            && $body['Password'] === base64_encode('1399517passkey-1399517'.$timestamp)
            && preg_match('/^\d{14}$/', $timestamp) === 1
            && $body['TransactionType'] === 'CustomerPayBillOnline'
            && $body['PartyA'] === '254712345678'
            && $body['PartyB'] === '1399517'
            && $body['Amount'] === 100
            && $body['AccountReference'] === 'INV-100'
            && $body['CallBackURL'] === 'https://payments.example.test/api/v1/payments/stk-push/callback';
    });
});

test('oauth tokens are cached per shortcode and credentials are not stored as plaintext', function () {
    Http::fake([
        'sandbox.safaricom.co.ke/oauth/v1/generate*' => function (Request $request) {
            return Http::response(['access_token' => 'token-'.substr(hash('sha256', $request->header('Authorization')[0]), 0, 8), 'expires_in' => 3600]);
        },
        'sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => stkPushAcceptedResponse(),
    ]);

    $first = stkPushShortcode('1399517');
    $second = stkPushShortcode('1234567');
    stkPushPost($this, $first)->assertAccepted();
    stkPushPost($this, $first)->assertAccepted();
    stkPushPost($this, $second)->assertAccepted();

    Http::assertSentCount(5);
    expect(DB::table('shortcodes')->where('id', $first->id)->value('consumer_key'))
        ->not->toBe('consumer-key-1399517')
        ->and($first->toArray())->not->toHaveKey('consumer_key')
        ->and($first->toArray())->not->toHaveKey('consumer_secret')
        ->and($first->toArray())->not->toHaveKey('passkey');
});

test('client initiation does not require an idempotency key and creates a new attempt for each request', function () {
    Http::fake([
        'sandbox.safaricom.co.ke/oauth/v1/generate*' => stkPushTokenResponse(),
        'sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => stkPushAcceptedResponse(),
    ]);
    $shortcode = stkPushShortcode();

    stkPushPost($this, $shortcode)->assertAccepted()->assertJsonMissingPath('data.replayed');
    stkPushPost($this, $shortcode)->assertAccepted()->assertJsonMissingPath('data.replayed');

    Http::assertSentCount(3);
    expect(StkPushAttempt::query()->count())->toBe(2);
});

test('account reference is optional and defaults to Payment for the provider request', function () {
    Http::fake([
        'sandbox.safaricom.co.ke/oauth/v1/generate*' => stkPushTokenResponse(),
        'sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => stkPushAcceptedResponse(),
    ]);
    $shortcode = stkPushShortcode();

    $this->withBasicAuth($shortcode->username, 'stk-secret-'.$shortcode->shortcode)
        ->postJson(route('api.v1.payments.stk-push'), [
            'phone_number' => '0712345678',
            'amount' => 100,
        ])
        ->assertAccepted()
        ->assertJsonPath('success', true);

    expect(StkPushAttempt::query()->firstOrFail()->account_reference)->toBe('Payment');
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/mpesa/stkpush/v1/processrequest')
        && $request->data()['AccountReference'] === 'Payment');
});

test('timeout outcome remains unknown and another API request creates a new provider attempt', function () {
    Http::fake([
        'sandbox.safaricom.co.ke/oauth/v1/generate*' => stkPushTokenResponse(),
        'sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::failedConnection(),
    ]);
    $shortcode = stkPushShortcode();

    stkPushPost($this, $shortcode)->assertAccepted()->assertJsonPath('data.status', 'unknown');
    stkPushPost($this, $shortcode)->assertAccepted()->assertJsonPath('data.status', 'unknown');

    expect(StkPushAttempt::query()->count())->toBe(2)
        ->and(StkPushAttempt::query()->where('status', 'unknown')->count())->toBe(2);
    Http::assertSentCount(3);
});

test('explicit provider rejection is persisted without exposing credentials', function () {
    Http::fake([
        'sandbox.safaricom.co.ke/oauth/v1/generate*' => stkPushTokenResponse(),
        'sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::response([
            'ResponseCode' => '1',
            'ResponseDescription' => 'Rejected request',
        ]),
    ]);
    $shortcode = stkPushShortcode();

    $response = stkPushPost($this, $shortcode)->assertStatus(502)
        ->assertJsonPath('data.status', 'rejected');

    expect(StkPushAttempt::query()->firstOrFail()->status)->toBe('rejected')
        ->and(json_encode($response->json(), JSON_THROW_ON_ERROR))
        ->not->toContain('consumer-secret')
        ->not->toContain('passkey-')
        ->not->toContain('token-value');
});

test('OAuth failures are persisted as failed without sending an STK request', function () {
    Http::fake([
        'sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response(['error' => 'invalid_client'], 401),
    ]);
    $shortcode = stkPushShortcode();

    stkPushPost($this, $shortcode)->assertStatus(502)
        ->assertJsonPath('data.status', 'failed');

    expect(StkPushAttempt::query()->firstOrFail()->status)->toBe('failed');
    Http::assertSentCount(1);
});

test('disabled inactive and unauthenticated shortcodes cannot initiate an STK Push', function () {
    Http::fake();
    $disabled = stkPushShortcode();
    $disabled->update(['stk_push_enabled' => false]);
    stkPushPost($this, $disabled)->assertForbidden();

    $inactive = stkPushShortcode('1234567', active: false);
    stkPushPost($this, $inactive)->assertUnauthorized();

    $this->postJson(route('api.v1.payments.stk-push'), [
        'phone_number' => '0712345678', 'amount' => 100, 'account_reference' => 'INV-100',
    ])->assertUnauthorized();

    Http::assertNothingSent();
    expect(StkPushAttempt::query()->count())->toBe(0);
});

test('shortcodes with STK Push enabled but missing credentials cannot initiate', function () {
    Http::fake();
    $shortcode = stkPushShortcode();
    $shortcode->update(['passkey' => null]);

    stkPushPost($this, $shortcode)->assertUnprocessable()
        ->assertJsonPath('message', 'STK Push is not fully configured for this shortcode.');

    Http::assertNothingSent();
    expect(StkPushAttempt::query()->count())->toBe(0);
});

test('invalid phone amount and account reference fail validation before provider requests', function (array $payload) {
    Http::fake();
    $shortcode = stkPushShortcode();

    stkPushPost($this, $shortcode, $payload)->assertUnprocessable();

    Http::assertNothingSent();
    expect(StkPushAttempt::query()->count())->toBe(0);
})->with([
    'phone' => [['phone_number' => '12345']],
    'zero amount' => [['amount' => 0]],
    'too high amount' => [['amount' => 150001]],
    'reference too long' => [['account_reference' => 'REFERENCE-TOO-LONG']],
]);

test('HTTPS forwarded request receives JSON initiation response and provider URLs remain HTTPS', function () {
    Http::fake([
        'sandbox.safaricom.co.ke/oauth/v1/generate*' => stkPushTokenResponse(),
        'sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => stkPushAcceptedResponse(),
    ]);
    $shortcode = stkPushShortcode();

    $this->withServerVariables(['HTTP_X_FORWARDED_PROTO' => 'https'])
        ->withBasicAuth($shortcode->username, 'stk-secret-'.$shortcode->shortcode)
        ->postJson(route('api.v1.payments.stk-push'), [
            'phone_number' => '+254712345678', 'amount' => 1, 'account_reference' => 'ORDER1',
        ])
        ->assertAccepted()
        ->assertJsonPath('data.status', 'accepted');

    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://'));
});

test('callback arriving before initiation identifiers are persisted is recovered before initiation returns', function () {
    $test = $this;
    Http::fake([
        'sandbox.safaricom.co.ke/oauth/v1/generate*' => stkPushTokenResponse(),
        'sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => function (Request $request) use ($test) {
            $test->postJson(route('api.v1.payments.stk-push.callback'), [
                'Body' => ['stkCallback' => [
                    'MerchantRequestID' => 'MRQ-1',
                    'CheckoutRequestID' => 'CHK-1',
                    'ResultCode' => 0,
                    'ResultDesc' => 'The service request is processed successfully.',
                    'CallbackMetadata' => ['Item' => [
                        ['Name' => 'PhoneNumber', 'Value' => '254712345678'],
                        ['Name' => 'TransactionDate', 'Value' => 20261127080130],
                        ['Name' => 'Amount', 'Value' => 100],
                        ['Name' => 'MpesaReceiptNumber', 'Value' => 'UKPC731OR6'],
                    ]],
                ]],
            ])->assertOk();

            return stkPushAcceptedResponse('CHK-1');
        },
    ]);

    $shortcode = stkPushShortcode();
    stkPushPost($this, $shortcode)->assertAccepted()
        ->assertJsonPath('data.status', 'success_callback_unverified');

    expect(StkPushAttempt::query()->firstOrFail()->status)->toBe('success_callback_unverified')
        ->and(StkPushCallbackReceipt::query()->firstOrFail()->processing_status)->toBe('processed');
});
