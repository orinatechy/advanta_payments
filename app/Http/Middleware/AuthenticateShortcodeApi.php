<?php

namespace App\Http\Middleware;

use App\Models\Shortcode;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class AuthenticateShortcodeApi
{
    public function __construct(private RateLimiter $limiter) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (SymfonyResponse)  $next
     */
    public function handle(Request $request, Closure $next): SymfonyResponse
    {
        $username = $request->getUser();
        $password = $request->getPassword();
        $failureKey = 'payment-query-auth:'.hash('sha256', mb_strtolower((string) $username).'|'.$request->ip());
        $ipFailureKey = 'payment-query-auth-ip:'.hash('sha256', (string) $request->ip());
        $attemptLimit = (int) config('payments.query.auth_failure_limit', 10);
        $decaySeconds = (int) config('payments.query.auth_failure_decay_seconds', 60);

        if ($this->limiter->tooManyAttempts($failureKey, $attemptLimit)
            || $this->limiter->tooManyAttempts($ipFailureKey, $attemptLimit)) {
            $retryAfter = max(
                $this->limiter->availableIn($failureKey),
                $this->limiter->availableIn($ipFailureKey),
            );

            return $this->authenticationResponse(429)
                ->header('Retry-After', (string) $retryAfter);
        }

        try {
            $shortcode = is_string($username) && $username !== ''
                ? Shortcode::query()->where('username', $username)->first()
                : null;
            $passwordIsValid = $shortcode !== null
                && is_string($password)
                && Hash::check($password, $shortcode->password);
        } catch (\Throwable $exception) {
            Log::error('Shortcode API authentication could not be completed.', [
                'exception_class' => $exception::class,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to authenticate this request.',
            ], 503, ['Cache-Control' => 'no-store, private']);
        }

        if (! $passwordIsValid || ! $shortcode->is_active) {
            $this->limiter->hit($failureKey, $decaySeconds);
            $this->limiter->hit($ipFailureKey, $decaySeconds);

            return $this->authenticationResponse();
        }

        $this->limiter->clear($failureKey);
        $request->attributes->set('authenticated_shortcode', $shortcode);
        $request->attributes->set('authenticated_shortcode_id', $shortcode->id);

        return $next($request);
    }

    private function authenticationResponse(int $status = 401): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Invalid authentication credentials.',
        ], $status, [
            'WWW-Authenticate' => 'Basic realm="Advanta Payments API"',
            'Cache-Control' => 'no-store',
        ]);
    }
}
