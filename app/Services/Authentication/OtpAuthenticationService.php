<?php

namespace App\Services\Authentication;

use App\Mail\LoginVerificationCode;
use App\Models\LoginOtpChallenge;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

class OtpAuthenticationService
{
    public function issue(User $user, string $sessionId): LoginOtpChallenge
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $challenge = LoginOtpChallenge::updateOrCreate(
            ['session_hash' => hash('sha256', $sessionId)],
            [
                'user_id' => $user->id,
                'code_hash' => Hash::make($code),
                'attempts' => 0,
                'expires_at' => now()->addMinutes(5),
                'last_sent_at' => now(),
            ],
        );

        try {
            $defaultMailer = config('mail.default');
            $mailerConfig = config("mail.mailers.{$defaultMailer}", []);

            if (($mailerConfig['transport'] ?? null) === 'log' || in_array('log', $mailerConfig['mailers'] ?? [], true)) {
                throw new RuntimeException('Configure a delivery mailer before signing in.');
            }

            Mail::to(config('auth.admin_email'))->send(new LoginVerificationCode($code));
        } catch (Throwable) {
            $challenge->delete();
            throw new RuntimeException('The verification email could not be sent. Please try again.');
        }

        return $challenge;
    }
}
