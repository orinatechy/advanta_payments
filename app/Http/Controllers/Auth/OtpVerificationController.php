<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\LoginOtpChallenge;
use App\Models\User;
use App\Services\Authentication\OtpAuthenticationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class OtpVerificationController extends Controller
{
    public function show(Request $request): Response|RedirectResponse
    {
        $challenge = $this->challenge($request);

        if ($challenge === null) {
            return $this->redirectToRelativeRoute('login')->withErrors(['email' => 'Your verification session has expired. Please sign in again.']);
        }

        [$name, $domain] = explode('@', config('auth.admin_email'), 2);

        return Inertia::render('Auth/VerifyOtp', [
            'email' => substr($name, 0, 1).str_repeat('•', max(2, strlen($name) - 1)).'@'.$domain,
            'resendAvailableAt' => $challenge->last_sent_at->addSeconds(60)->timestamp,
        ]);
    }

    public function verify(Request $request): RedirectResponse
    {
        $validated = $request->validate(['code' => ['required', 'regex:/^\d{6}$/']]);
        $sessionHash = hash('sha256', $request->session()->getId());
        $result = DB::transaction(function () use ($sessionHash, $validated): string {
            $challenge = LoginOtpChallenge::query()->where('session_hash', $sessionHash)->lockForUpdate()->first();

            if ($challenge === null || $challenge->expires_at->isPast() || $challenge->attempts >= 5) {
                $challenge?->delete();

                return 'expired';
            }

            if (! Hash::check($validated['code'], $challenge->code_hash)) {
                $challenge->increment('attempts');

                if ($challenge->attempts >= 5) {
                    $challenge->delete();
                }

                return 'invalid';
            }

            $userId = $challenge->user_id;
            $challenge->delete();

            return (string) $userId;
        });

        if (! ctype_digit($result)) {
            throw ValidationException::withMessages(['code' => $result === 'expired'
                ? 'This verification code has expired. Please sign in again.'
                : 'The verification code is incorrect.']);
        }

        Auth::login(User::query()->findOrFail((int) $result));
        $request->session()->regenerate();

        return $this->redirectToRelativeRoute('dashboard');
    }

    public function resend(Request $request, OtpAuthenticationService $otpAuthentication): RedirectResponse
    {
        $challenge = $this->challenge($request);

        if ($challenge === null) {
            return $this->redirectToRelativeRoute('login')->withErrors(['email' => 'Your verification session has expired. Please sign in again.']);
        }

        $canResend = DB::transaction(function () use ($request): bool {
            $lockedChallenge = LoginOtpChallenge::query()
                ->where('session_hash', hash('sha256', $request->session()->getId()))
                ->lockForUpdate()
                ->first();

            if ($lockedChallenge === null || $lockedChallenge->last_sent_at->addSeconds(60)->isFuture()) {
                return false;
            }

            $lockedChallenge->update(['last_sent_at' => now()]);

            return true;
        });

        if (! $canResend) {
            throw ValidationException::withMessages(['code' => 'Please wait before requesting another code.']);
        }

        $user = $challenge->user;

        if ($user === null) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $this->redirectToRelativeRoute('login')->withErrors(['email' => 'Your verification session has expired. Please sign in again.']);
        }

        try {
            $otpAuthentication->issue($user, $request->session()->getId());
        } catch (\RuntimeException $exception) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $this->redirectToRelativeRoute('login')->withErrors(['email' => $exception->getMessage()]);
        }

        return $this->redirectToRelativeRoute('otp.show')->with('status', 'A new verification code has been sent.');
    }

    private function challenge(Request $request): ?LoginOtpChallenge
    {
        return LoginOtpChallenge::query()->with('user')
            ->where('session_hash', hash('sha256', $request->session()->getId()))->first();
    }
}
