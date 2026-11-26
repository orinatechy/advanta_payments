<?php

use App\Http\Controllers\Api\V1\PaymentConfirmationController;
use App\Http\Controllers\Api\V1\PaymentQueryController;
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
});
