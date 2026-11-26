<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Authentication\OtpAuthenticationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class LoginController extends Controller
{
    public function create(): Response|RedirectResponse
    {
        return Auth::check()
            ? $this->redirectToRelativeRoute('dashboard')
            : Inertia::render('Auth/Login');
    }

    public function store(Request $request, OtpAuthenticationService $otpAuthentication): RedirectResponse
    {
        $credentials = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);
        $user = User::query()->where('email', config('auth.admin_email'))->where('email', $credentials['email'])->first();

        if ($user === null || ! Auth::validate(['email' => $user->email, 'password' => $credentials['password']])) {
            throw ValidationException::withMessages(['email' => 'The provided credentials are incorrect.']);
        }

        $request->session()->regenerate();

        try {
            $otpAuthentication->issue($user, $request->session()->getId());
        } catch (\RuntimeException $exception) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $this->redirectToRelativeRoute('login')->withErrors(['email' => $exception->getMessage()]);
        }

        return $this->redirectToRelativeRoute('otp.show');
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return $this->redirectToRelativeRoute('login');
    }
}
