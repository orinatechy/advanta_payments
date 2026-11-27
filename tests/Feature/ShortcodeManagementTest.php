<?php

use App\Models\Shortcode;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->actingAs(User::factory()->create());
});

test('guests cannot access shortcode management or create a shortcode', function () {
    auth()->logout();

    $this->get(route('shortcodes.index'))->assertRedirect(route('login'));
    $this->post(route('shortcodes.store'), ['name' => 'Collections', 'shortcode' => '1399517'])->assertRedirect(route('login'));
    $shortcode = Shortcode::query()->create([
        'name' => 'Existing',
        'shortcode' => '1399518',
        'username' => 'adv_1399518',
        'password' => 'secret',
    ]);
    $this->patch(route('shortcodes.update', $shortcode), ['name' => 'Changed'])->assertRedirect(route('login'));

    expect(Shortcode::query()->count())->toBe(1)
        ->and($shortcode->fresh()->name)->toBe('Existing');
});

test('shortcode creation generates unique credentials and only exposes them as one time flash data', function () {
    $response = $this->post(route('shortcodes.store'), ['name' => 'Advanta Collections', 'shortcode' => '001399517']);
    $response->assertRedirect(route('shortcodes.index'))
        ->assertHeader('Cache-Control', 'must-revalidate, no-cache, no-store, private')
        ->assertInertiaFlash('credentials.username', 'adv_001399517');

    $shortcode = Shortcode::query()->firstOrFail();
    $credentials = session()->get('inertia.flash_data')['credentials'];

    expect($shortcode->shortcode)->toBe('001399517')
        ->and($shortcode->username)->toBe('adv_001399517')
        ->and(strlen($credentials['password']))->toBeGreaterThanOrEqual(32)
        ->and($shortcode->password)->not->toBe($credentials['password'])
        ->and(Hash::check($credentials['password'], $shortcode->password))->toBeTrue()
        ->and($shortcode->is_active)->toBeTrue()
        ->and($shortcode->stk_push_enabled)->toBeFalse()
        ->and($shortcode->mpesa_environment)->toBe('production')
        ->and($shortcode->party_b)->toBe('001399517');

    $this->get(route('shortcodes.index'))
        ->assertHeader('Cache-Control', 'must-revalidate, no-cache, no-store, private')
        ->assertInertia(fn (Assert $page) => $page
            ->component('Shortcodes/Index')
            ->hasFlash('credentials')
            ->where('shortcodes.data.0.shortcode', '001399517')
            ->missing('shortcodes.data.0.password')
        );
    $this->get(route('shortcodes.index'))->assertInertia(fn (Assert $page) => $page->missingFlash('credentials'));
});

test('shortcode can be created with enabled STK Push credentials encrypted at rest', function () {
    $credentials = [
        'consumer_key' => 'consumer-key-one',
        'consumer_secret' => 'consumer-secret-one',
        'passkey' => 'passkey-one',
    ];

    $this->post(route('shortcodes.store'), [
        'name' => 'STK Collections',
        'shortcode' => '001399519',
        'stk_push_enabled' => true,
        ...$credentials,
        'transaction_type' => 'CustomerPayBillOnline',
        'mpesa_environment' => 'sandbox',
    ])->assertRedirect(route('shortcodes.index'));

    $shortcode = Shortcode::query()->where('shortcode', '001399519')->firstOrFail();

    expect($shortcode->stk_push_enabled)->toBeTrue()
        ->and($shortcode->transaction_type)->toBe('CustomerPayBillOnline')
        ->and($shortcode->party_b)->toBe('001399519')
        ->and($shortcode->mpesa_environment)->toBe('sandbox')
        ->and($shortcode->consumer_key)->toBe($credentials['consumer_key'])
        ->and($shortcode->consumer_secret)->toBe($credentials['consumer_secret'])
        ->and($shortcode->passkey)->toBe($credentials['passkey'])
        ->and($shortcode->toArray())->not->toHaveKeys(['consumer_key', 'consumer_secret', 'passkey']);

    foreach ($credentials as $field => $plaintext) {
        $encryptedValue = DB::table('shortcodes')->where('id', $shortcode->id)->value($field);

        expect($encryptedValue)->not->toBe($plaintext)
            ->and($encryptedValue)->not->toContain($plaintext);
    }

    $this->get(route('shortcodes.index'))->assertInertia(fn (Assert $page) => $page
        ->where('shortcodes.data.0.stk_push_enabled', true)
        ->where('shortcodes.data.0.consumer_key_configured', true)
        ->where('shortcodes.data.0.consumer_secret_configured', true)
        ->where('shortcodes.data.0.passkey_configured', true)
        ->missing('shortcodes.data.0.consumer_key')
        ->missing('shortcodes.data.0.consumer_secret')
        ->missing('shortcodes.data.0.passkey')
    );
});

test('shortcode edit replaces individual credentials while empty credential fields preserve saved values', function () {
    $shortcode = Shortcode::query()->create([
        'name' => 'Collections',
        'shortcode' => '001399520',
        'username' => 'adv_001399520',
        'password' => 'shortcode-password',
        'consumer_key' => 'old-consumer-key',
        'consumer_secret' => 'old-consumer-secret',
        'passkey' => 'old-passkey',
        'transaction_type' => 'CustomerPayBillOnline',
        'party_b' => '998877',
        'mpesa_environment' => 'production',
        'stk_push_enabled' => true,
    ]);

    $this->patch(route('shortcodes.update', $shortcode), [
        'name' => 'Collections Updated',
        'stk_push_enabled' => true,
        'consumer_key' => 'replacement-consumer-key',
        'consumer_secret' => '',
        'passkey' => null,
        'transaction_type' => 'CustomerBuyGoodsOnline',
        'party_b' => '445566',
        'mpesa_environment' => 'sandbox',
    ])->assertRedirect(route('shortcodes.index'));

    expect($shortcode->fresh()->name)->toBe('Collections Updated')
        ->and($shortcode->fresh()->consumer_key)->toBe('replacement-consumer-key')
        ->and($shortcode->fresh()->consumer_secret)->toBe('old-consumer-secret')
        ->and($shortcode->fresh()->passkey)->toBe('old-passkey')
        ->and($shortcode->fresh()->transaction_type)->toBe('CustomerBuyGoodsOnline')
        ->and($shortcode->fresh()->party_b)->toBe('445566')
        ->and($shortcode->fresh()->mpesa_environment)->toBe('sandbox')
        ->and($shortcode->fresh()->stk_push_enabled)->toBeTrue();
});

test('shortcodes keep independent M-Pesa credentials and inactive records cannot initiate STK Push', function () {
    $first = Shortcode::query()->create([
        'name' => 'First',
        'shortcode' => '001399521',
        'username' => 'adv_001399521',
        'password' => 'first-password',
        'consumer_key' => 'first-key',
        'consumer_secret' => 'first-secret',
        'passkey' => 'first-passkey',
        'stk_push_enabled' => true,
    ]);
    $second = Shortcode::query()->create([
        'name' => 'Second',
        'shortcode' => '001399522',
        'username' => 'adv_001399522',
        'password' => 'second-password',
        'consumer_key' => 'second-key',
        'consumer_secret' => 'second-secret',
        'passkey' => 'second-passkey',
        'stk_push_enabled' => true,
    ]);

    expect($first->fresh()->consumer_key)->toBe('first-key')
        ->and($second->fresh()->consumer_key)->toBe('second-key')
        ->and($first->fresh()->canInitiateStkPush())->toBeTrue();

    $first->update(['is_active' => false]);

    expect($first->fresh()->stk_push_enabled)->toBeTrue()
        ->and($first->fresh()->canInitiateStkPush())->toBeFalse()
        ->and($second->fresh()->canInitiateStkPush())->toBeTrue();
});

test('disabling and re-enabling STK Push preserves credentials and shortcode API passwords', function () {
    $shortcode = Shortcode::query()->create([
        'name' => 'Collections',
        'shortcode' => '001399525',
        'username' => 'adv_001399525',
        'password' => 'existing-api-password',
        'consumer_key' => 'saved-consumer-key',
        'consumer_secret' => 'saved-consumer-secret',
        'passkey' => 'saved-passkey',
        'transaction_type' => 'CustomerPayBillOnline',
        'party_b' => '001399525',
        'stk_push_enabled' => true,
    ]);
    $passwordHash = $shortcode->password;

    $this->patch(route('shortcodes.update', $shortcode), [
        'name' => 'Collections',
        'stk_push_enabled' => false,
        'consumer_key' => '',
        'consumer_secret' => '',
        'passkey' => '',
        'transaction_type' => '',
        'party_b' => '001399525',
        'mpesa_environment' => 'production',
    ])->assertRedirect(route('shortcodes.index'));

    expect($shortcode->fresh()->stk_push_enabled)->toBeFalse()
        ->and($shortcode->fresh()->consumer_key)->toBe('saved-consumer-key');

    $this->patch(route('shortcodes.update', $shortcode), [
        'name' => 'Collections',
        'stk_push_enabled' => true,
        'consumer_key' => '',
        'consumer_secret' => '',
        'passkey' => '',
        'transaction_type' => 'CustomerPayBillOnline',
        'party_b' => '001399525',
        'mpesa_environment' => 'production',
    ])->assertRedirect(route('shortcodes.index'));

    expect($shortcode->fresh()->stk_push_enabled)->toBeTrue()
        ->and($shortcode->fresh()->consumer_secret)->toBe('saved-consumer-secret')
        ->and($shortcode->fresh()->passkey)->toBe('saved-passkey')
        ->and($shortcode->fresh()->password)->toBe($passwordHash)
        ->and($shortcode->fresh()->username)->toBe('adv_001399525');
});

test('enabling STK Push without required credentials or transaction type is rejected', function () {
    $this->from(route('shortcodes.index'))->post(route('shortcodes.store'), [
        'name' => 'Incomplete STK',
        'shortcode' => '001399526',
        'stk_push_enabled' => true,
    ])->assertSessionHasErrors(['consumer_key', 'consumer_secret', 'passkey', 'transaction_type']);

    expect(Shortcode::query()->where('shortcode', '001399526')->exists())->toBeFalse();
});

test('enabling STK Push requires credentials and valid transaction configuration without flashing credentials', function () {
    $shortcode = Shortcode::query()->create([
        'name' => 'Collections',
        'shortcode' => '001399523',
        'username' => 'adv_001399523',
        'password' => 'shortcode-password',
    ]);
    $consumerKey = 'must-not-be-flashed-consumer-key';
    $consumerSecret = 'must-not-be-flashed-consumer-secret';
    $passkey = 'must-not-be-flashed-passkey';

    $this->from(route('shortcodes.index'))->patch(route('shortcodes.update', $shortcode), [
        'name' => 'Collections',
        'stk_push_enabled' => true,
        'consumer_key' => $consumerKey,
        'consumer_secret' => $consumerSecret,
        'passkey' => $passkey,
        'transaction_type' => '',
        'party_b' => $shortcode->shortcode,
        'mpesa_environment' => 'production',
    ])
        ->assertSessionHasErrors(['transaction_type'])
        ->assertSessionMissing('_old_input.consumer_key')
        ->assertSessionMissing('_old_input.consumer_secret')
        ->assertSessionMissing('_old_input.passkey');

    expect($shortcode->fresh()->stk_push_enabled)->toBeFalse()
        ->and($shortcode->fresh()->consumer_key)->toBeNull()
        ->and($this->get(route('shortcodes.index'))->getContent())->not->toContain($consumerKey)
        ->and($this->get(route('shortcodes.index'))->getContent())->not->toContain($consumerSecret)
        ->and($this->get(route('shortcodes.index'))->getContent())->not->toContain($passkey);
});

test('STK Push rejects unsupported transaction types and environments', function (array $configuration) {
    $this->from(route('shortcodes.index'))->post(route('shortcodes.store'), [
        'name' => 'Invalid STK',
        'shortcode' => '001399524',
        'stk_push_enabled' => true,
        'consumer_key' => 'consumer-key',
        'consumer_secret' => 'consumer-secret',
        'passkey' => 'passkey',
        'party_b' => '001399524',
        'transaction_type' => 'CustomerPayBillOnline',
        'mpesa_environment' => 'production',
        ...$configuration,
    ])->assertSessionHasErrors($configuration['invalid_field']);

    expect(Shortcode::query()->where('shortcode', '001399524')->exists())->toBeFalse();
})->with([
    'transaction type' => [['transaction_type' => 'InvalidTransaction', 'invalid_field' => 'transaction_type']],
    'environment' => [['mpesa_environment' => 'development', 'invalid_field' => 'mpesa_environment']],
]);

test('generated shortcode credentials authenticate successfully against the payment query API', function () {
    $this->post(route('shortcodes.store'), ['name' => 'Advanta Collections', 'shortcode' => '001399518'])
        ->assertRedirect(route('shortcodes.index'));
    $credentials = session()->get('inertia.flash_data')['credentials'];

    $this->withBasicAuth($credentials['username'], $credentials['password'])
        ->getJson(route('api.v1.payments.query', ['date' => '2026-11-25']))
        ->assertOk()
        ->assertJsonPath('success', true);
});

test('database uniqueness rejects duplicate shortcode values', function () {
    Shortcode::query()->create(['name' => 'One', 'shortcode' => '12345', 'username' => 'adv_12345', 'password' => 'secret']);

    $this->from(route('shortcodes.index'))->post(route('shortcodes.store'), ['name' => 'Duplicate', 'shortcode' => '12345'])
        ->assertSessionHasErrors('shortcode');

    expect(Shortcode::query()->count())->toBe(1);
});

test('shortcode name is editable while shortcode and username stay immutable', function () {
    $shortcode = Shortcode::query()->create(['name' => 'Original', 'shortcode' => '654321', 'username' => 'adv_654321', 'password' => 'secret']);

    $this->patch(route('shortcodes.update', $shortcode), [
        'name' => 'Updated',
        'shortcode' => '111111',
        'username' => 'changed',
    ])->assertRedirect(route('shortcodes.index'));

    expect($shortcode->fresh()->name)->toBe('Updated')
        ->and($shortcode->fresh()->shortcode)->toBe('654321')
        ->and($shortcode->fresh()->username)->toBe('adv_654321');
});

test('password regeneration invalidates the previous password and flashes the new one once', function () {
    $shortcode = Shortcode::query()->create(['name' => 'Collections', 'shortcode' => '123456', 'username' => 'adv_123456', 'password' => 'previous-password']);
    $previousHash = $shortcode->password;

    $this->post(route('shortcodes.regenerate-password', $shortcode))
        ->assertRedirect(route('shortcodes.index'))
        ->assertHeader('Cache-Control', 'must-revalidate, no-cache, no-store, private')
        ->assertInertiaFlash('credentials.username', 'adv_123456');

    $newPassword = session()->get('inertia.flash_data')['credentials']['password'];
    expect(strlen($newPassword))->toBeGreaterThanOrEqual(32)
        ->and($shortcode->fresh()->username)->toBe('adv_123456')
        ->and($shortcode->fresh()->password)->not->toBe($previousHash)
        ->and(Hash::check('previous-password', $shortcode->fresh()->password))->toBeFalse()
        ->and(Hash::check($newPassword, $shortcode->fresh()->password))->toBeTrue();

    $this->get(route('shortcodes.index'))->assertInertia(fn (Assert $page) => $page
        ->hasFlash('credentials.password', $newPassword)
        ->missing('shortcodes.data.0.password'));
});

test('administrator can activate and deactivate a shortcode', function () {
    $shortcode = Shortcode::query()->create(['name' => 'Collections', 'shortcode' => '123456', 'username' => 'adv_123456', 'password' => 'secret']);

    $this->patch(route('shortcodes.status', $shortcode), ['is_active' => false])->assertRedirect(route('shortcodes.index'));
    expect($shortcode->fresh()->is_active)->toBeFalse();

    $this->patch(route('shortcodes.status', $shortcode), ['is_active' => true])->assertRedirect(route('shortcodes.index'));
    expect($shortcode->fresh()->is_active)->toBeTrue();
});

test('shortcode listing supports status and search filters with server pagination', function () {
    Shortcode::query()->create(['name' => 'Advanta Collections', 'shortcode' => '111111', 'username' => 'adv_111111', 'password' => 'secret']);
    Shortcode::query()->create(['name' => 'Inactive', 'shortcode' => '222222', 'username' => 'adv_222222', 'password' => 'secret', 'is_active' => false]);

    $this->get(route('shortcodes.index', ['status' => 'inactive', 'search' => '222']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Shortcodes/Index')
            ->where('shortcodes.total', 1)
            ->where('shortcodes.data.0.shortcode', '222222')
            ->where('filters.status', 'inactive'));
});
