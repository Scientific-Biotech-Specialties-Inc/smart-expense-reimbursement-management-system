<?php

use App\Modules\Penalties\Http\Controllers\CompanyPaymentAccountController;
use App\Modules\Penalties\Http\Controllers\PenaltyController;
use App\Modules\Penalties\Http\Controllers\PenaltySettlementController;
use App\Modules\Penalties\Http\Controllers\PenaltySettlementProofCallbackController;
use Illuminate\Support\Facades\Route;

// AI OCR service callback (authenticated by AI_SERVICE_API_KEY)
Route::post('/settlement-proofs/{id}/ocr-callback', PenaltySettlementProofCallbackController::class)
    ->whereNumber('id')
    ->middleware('auth.ai-service-api');

Route::middleware(['auth.external', 'throttle:serms-api'])->group(function () {
    Route::get('/me', [PenaltyController::class, 'me']);
    Route::get('/me/strikes/{id}/audit-trail', [PenaltyController::class, 'myStrikeAuditTrail'])->whereNumber('id');
    Route::get('/payment-channels', [CompanyPaymentAccountController::class, 'index']);

    Route::get('/settlements', [PenaltySettlementController::class, 'index']);
    Route::post('/settlements', [PenaltySettlementController::class, 'store']);
    Route::post('/settlements/extract-proof', [PenaltySettlementController::class, 'extractProof']);
    Route::get('/settlements/{id}', [PenaltySettlementController::class, 'show'])->whereNumber('id');
    Route::post('/settlements/{id}/submit', [PenaltySettlementController::class, 'submitDraft'])->whereNumber('id');
    Route::get('/settlements/{id}/proof-url', [PenaltySettlementController::class, 'proofUrl'])->whereNumber('id');

    Route::prefix('admin')->group(function () {
        Route::get('/overview', [PenaltyController::class, 'adminOverview']);
        Route::get('/strikes', [PenaltyController::class, 'adminStrikes']);
        Route::get('/users/{userId}', [PenaltyController::class, 'adminUserDetail'])->whereNumber('userId');

        Route::get('/settlements', [PenaltySettlementController::class, 'adminIndex']);
        Route::post('/settlements/{id}/verify', [PenaltySettlementController::class, 'verify'])
            ->whereNumber('id')
            ->middleware('throttle:serms-password');
        Route::post('/settlements/{id}/reject', [PenaltySettlementController::class, 'reject'])
            ->whereNumber('id');

        Route::get('/payment-channels', [CompanyPaymentAccountController::class, 'adminIndex']);
        Route::post('/payment-channels', [CompanyPaymentAccountController::class, 'store']);
        Route::patch('/payment-channels/{id}', [CompanyPaymentAccountController::class, 'update'])->whereNumber('id');
    });
});
