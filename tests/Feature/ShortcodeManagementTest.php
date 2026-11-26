<?php

use App\Models\Shortcode;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->actingAs(User::factory()->create());
});

test('guests cannot access shortcode management or create a shortcode', function () {
    auth()->logout();

    $this->get(route('shortcodes.index'))->assertRedirect(route('login'));
    $this->post(route('shortcodes.store'), ['name' => 'Collections', 'shortcode' => '1399517'])->assertRedirect(route('login'));

    expect(Shortcode::query()->count())->toBe(0);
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
        ->and($shortcode->is_active)->toBeTrue();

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
