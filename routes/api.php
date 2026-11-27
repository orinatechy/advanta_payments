<?php

use App\Http\Controllers\Api\V1\PaymentConfirmationController;
use App\Http\Controllers\Api\V1\PaymentQueryController;
use App\Http\Controllers\Api\V1\StkPushCallbackController;
use App\Http\Controllers\Api\V1\StkPushController;
use App\Http\Controllers\Api\V1\StkPushStatusController;
use App\Http\Middleware\AuthenticateShortcodeApi;
use App\Http\Middleware\PaymentQueryNoStore;
use App\Http\Middleware\RequireSecurePaymentQuery;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/payments', PaymentQueryController::class)
        ->middleware([
            RequireSecurePaymentQuery::class,
            PaymentQueryNoStore::class,
            AuthenticateShortcodeApi::class,
            'throttle:payment-query',
        ])
        ->name('api.v1.payments.query');

    Route::post('/payments/confirmation', PaymentConfirmationController::class)
        ->name('api.v1.payments.confirmation');

    Route::post('/payments/stk-push', StkPushController::class)
        ->middleware([
            RequireSecurePaymentQuery::class,
            PaymentQueryNoStore::class,
            AuthenticateShortcodeApi::class,
            'throttle:stk-push',
        ])
        ->name('api.v1.payments.stk-push');

    Route::get('/payments/stk-push/{request_id}', StkPushStatusController::class)
        ->middleware([
            RequireSecurePaymentQuery::class,
            PaymentQueryNoStore::class,
            AuthenticateShortcodeApi::class,
            'throttle:payment-query',
        ])
        ->name('api.v1.payments.stk-push.status');

    Route::post('/payments/stk-push/callback', StkPushCallbackController::class)
        ->middleware(PaymentQueryNoStore::class)
        ->name('api.v1.payments.stk-push.callback');
});
