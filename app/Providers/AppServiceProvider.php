<?php

namespace App\Providers;

use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)->by(Str::lower((string) $request->input('email')).'|'.$request->ip()));
        RateLimiter::for('otp-verify', fn (Request $request) => Limit::perMinute(10)->by(hash('sha256', $request->session()->getId()).'|'.$request->ip()));
        RateLimiter::for('otp-resend', fn (Request $request) => Limit::perMinute(3)->by(hash('sha256', $request->session()->getId()).'|'.$request->ip()));
        RateLimiter::for('payment-query', fn (Request $request) => Limit::perMinute((int) config('payments.query.rate_limit', 120))
            ->by('shortcode:'.(string) $request->attributes->get('authenticated_shortcode_id', 'unauthenticated')));
        RateLimiter::for('stk-push', fn (Request $request) => Limit::perMinute(10)
            ->by('shortcode:'.(string) $request->attributes->get('authenticated_shortcode_id', 'unauthenticated')));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
