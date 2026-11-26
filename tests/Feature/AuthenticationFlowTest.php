<?php

use App\Mail\LoginVerificationCode;
use App\Models\LoginOtpChallenge;
use App\Models\User;
use Database\Seeders\AdministratorSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

function administrator(): User
{
    return User::factory()->create([
        'name' => 'Administrator',
        'email' => 'tech@advantasms.com',
        'password' => Hash::make('correct-password'),
    ]);
}

function requestLogin(TestCase $test): void
{
    $test->post(route('login.store'), [
        'email' => 'tech@advantasms.com',
        'password' => 'correct-password',
    ]);
}

function emailedOtp(): string
{
    return Mail::sent(LoginVerificationCode::class)->first()->verificationCode;
}

beforeEach(function (): void {
    config(['auth.admin_email' => 'tech@advantasms.com']);
});

test('administrator seeder provisions the account once without resetting its password', function () {
    config(['auth.admin_password' => 'first-secret']);

    $this->seed(AdministratorSeeder::class);
    $administrator = User::query()->where('email', 'tech@advantasms.com')->firstOrFail();
    $originalHash = $administrator->password;

    expect($administrator->name)->toBe('Administrator')
        ->and(Hash::check('first-secret', $originalHash))->toBeTrue();

    config(['auth.admin_password' => 'changed-secret']);
    $this->seed(AdministratorSeeder::class);

    expect(User::query()->where('email', 'tech@advantasms.com')->count())->toBe(1)
        ->and($administrator->fresh()->password)->toBe($originalHash);
});

test('login page is available and protected dashboard rejects guests', function () {
    $this->get(route('login'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Auth/Login'));
    $this->get(route('dashboard'))->assertRedirect('/');
});

test('invalid credentials do not create an otp challenge', function () {
    administrator();
    Mail::fake();

    $this->post(route('login.store'), ['email' => 'tech@advantasms.com', 'password' => 'wrong-password'])
        ->assertSessionHasErrors('email');

    expect(LoginOtpChallenge::query()->count())->toBe(0);
    Mail::assertNothingSent();
    $this->get(route('dashboard'))->assertRedirect('/');
});

test('valid credentials send a hashed six digit otp without authenticating the session', function () {
    administrator();
    Mail::fake();

    $this->post(route('login.store'), ['email' => 'tech@advantasms.com', 'password' => 'correct-password'])
        ->assertRedirect('/verify-email');

    $challenge = LoginOtpChallenge::query()->firstOrFail();
    $otp = emailedOtp();

    expect($otp)->toMatch('/^\d{6}$/')
        ->and(Hash::check($otp, $challenge->code_hash))->toBeTrue()
        ->and($challenge->expires_at->timestamp)->toBe(now()->addMinutes(5)->timestamp);

    Mail::assertSent(LoginVerificationCode::class, fn (LoginVerificationCode $mail): bool => $mail->hasTo('tech@advantasms.com')
        && $mail->envelope()->subject === 'Advanta Payments – Login Verification Code'
        && str_contains($mail->render(), $otp)
    );
    $this->get(route('dashboard'))->assertRedirect('/');
});

test('otp page shows a masked destination and a correct otp authenticates once', function () {
    administrator();
    Mail::fake();
    config(['session.driver' => 'database']);
    requestLogin($this);

    $this->get(route('otp.show'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Auth/VerifyOtp')
        ->where('email', 't•••@advantasms.com')
        ->missing('code')
    );

    $otp = emailedOtp();
    $this->post(route('otp.verify'), ['code' => $otp])->assertRedirect('/dashboard');
    $this->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Dashboard')
        ->where('user.email', 'tech@advantasms.com')
    );

    expect(LoginOtpChallenge::query()->count())->toBe(0);
    $this->post(route('logout'))->assertRedirect('/');
    $this->post(route('otp.verify'), ['code' => $otp])->assertSessionHasErrors('code');
});

test('incorrect otp increments attempts and the fifth attempt consumes the challenge', function () {
    administrator();
    Mail::fake();
    requestLogin($this);

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $incorrectOtp = emailedOtp() === '000000' ? '000001' : '000000';
        $this->post(route('otp.verify'), ['code' => $incorrectOtp])->assertSessionHasErrors('code');
    }

    expect(LoginOtpChallenge::query()->count())->toBe(0);
    $this->get(route('dashboard'))->assertRedirect('/');
});

test('expired otp challenge is rejected', function () {
    administrator();
    Mail::fake();
    requestLogin($this);
    LoginOtpChallenge::query()->firstOrFail()->update(['expires_at' => now()->subSecond()]);

    $this->post(route('otp.verify'), ['code' => emailedOtp()])->assertSessionHasErrors('code');
    expect(LoginOtpChallenge::query()->count())->toBe(0);
});

test('resending replaces the previous otp and enforces cooldown', function () {
    administrator();
    Mail::fake();
    requestLogin($this);
    $firstOtp = emailedOtp();

    $this->post(route('otp.resend'))->assertSessionHasErrors('code');
    $this->travel(61)->seconds();
    $this->post(route('otp.resend'))->assertRedirect();

    $secondOtp = Mail::sent(LoginVerificationCode::class)->last()->verificationCode;
    expect($secondOtp)->not->toBe($firstOtp);

    $this->post(route('otp.verify'), ['code' => $firstOtp])->assertSessionHasErrors('code');
    $this->post(route('otp.verify'), ['code' => $secondOtp])->assertRedirect('/dashboard');
});

test('mail delivery failure clears the challenge and does not authenticate', function () {
    administrator();
    Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('delivery unavailable'));

    $this->post(route('login.store'), ['email' => 'tech@advantasms.com', 'password' => 'correct-password'])
        ->assertRedirect('/')
        ->assertSessionHasErrors('email');

    expect(LoginOtpChallenge::query()->count())->toBe(0);
    $this->get(route('dashboard'))->assertRedirect('/');
});

test('logout invalidates the authenticated session', function () {
    administrator();
    Mail::fake();
    requestLogin($this);
    $this->post(route('otp.verify'), ['code' => emailedOtp()])->assertRedirect('/dashboard');

    $this->post(route('logout'))->assertRedirect('/');
    $this->get(route('dashboard'))->assertRedirect('/');
});

test('login uses a relative redirect and keeps its otp challenge across HTTPS proxy requests', function () {
    administrator();
    Mail::fake();
    config(['session.driver' => 'database', 'session.secure' => true]);

    $this->withServerVariables([
        'HTTP_HOST' => 'payments.advanta.africa',
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_REFERER' => 'https://payments.advanta.africa/',
    ]);

    $response = $this->post('/login', [
        'email' => 'tech@advantasms.com',
        'password' => 'correct-password',
    ], ['X-Inertia' => 'true']);

    expect($response->headers->get('Location'))->toBe('/verify-email')
        ->and($response->getCookie(config('session.cookie'))?->isSecure())->toBeTrue()
        ->and($response->getStatusCode())->toBe(302)
        ->and(route('otp.show'))->toStartWith('http://');

    $challenge = LoginOtpChallenge::query()->firstOrFail();
    $sessionId = $response->getCookie(config('session.cookie'))?->getValue();

    expect($sessionId)->toBeString()
        ->and($challenge->session_hash)->toBe(hash('sha256', $sessionId))
        ->and(DB::table('sessions')->where('id', $sessionId)->exists())->toBeTrue();

    $this->get('/verify-email')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Auth/VerifyOtp'));

    expect($this->get('/dashboard')->headers->get('Location'))->toBe('/');
});

test('authentication redirects stay relative for direct HTTP requests too', function () {
    administrator();
    Mail::fake();

    $response = $this->post('/login', [
        'email' => 'tech@advantasms.com',
        'password' => 'correct-password',
    ]);

    expect($response->headers->get('Location'))->toBe('/verify-email');
});
