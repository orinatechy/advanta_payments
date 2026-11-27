<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\OtpVerificationController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ShortcodeController;
use App\Http\Controllers\StkPushAdminController;
use App\Http\Controllers\TransactionController;
use App\Http\Middleware\PreventShortcodeCaching;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function (): void {
    Route::get('/', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:login')->name('login.store');
    Route::get('/verify-email', [OtpVerificationController::class, 'show'])->name('otp.show');
    Route::post('/verify-email', [OtpVerificationController::class, 'verify'])->middleware('throttle:otp-verify')->name('otp.verify');
    Route::post('/verify-email/resend', [OtpVerificationController::class, 'resend'])->middleware('throttle:otp-resend')->name('otp.resend');
});

Route::middleware('auth')->group(function (): void {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    Route::middleware(PreventShortcodeCaching::class)->group(function (): void {
        Route::get('/shortcodes', [ShortcodeController::class, 'index'])->name('shortcodes.index');
        Route::post('/shortcodes', [ShortcodeController::class, 'store'])->name('shortcodes.store');
        Route::patch('/shortcodes/{shortcode}', [ShortcodeController::class, 'update'])->name('shortcodes.update');
        Route::patch('/shortcodes/{shortcode}/status', [ShortcodeController::class, 'updateStatus'])->name('shortcodes.status');
        Route::post('/shortcodes/{shortcode}/regenerate-password', [ShortcodeController::class, 'regeneratePassword'])->name('shortcodes.regenerate-password');
    });

    Route::get('/transactions', [TransactionController::class, 'index'])->name('transactions.index');
    Route::get('/transactions/{paymentTransaction}', [TransactionController::class, 'show'])->name('transactions.show');

    Route::middleware(PreventShortcodeCaching::class)->group(function (): void {
        Route::get('/stk-push', [StkPushAdminController::class, 'index'])->name('stk-push.index');
        Route::post('/stk-push/initiate', [StkPushAdminController::class, 'initiate'])->name('stk-push.initiate');
        Route::get('/stk-push/{stkPushAttempt}/details', [StkPushAdminController::class, 'details'])->name('stk-push.details');
        Route::post('/stk-push/{stkPushAttempt}/verify', [StkPushAdminController::class, 'verify'])->name('stk-push.verify');
    });
});
