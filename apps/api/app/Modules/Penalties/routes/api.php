<?php

use App\Modules\Penalties\Http\Controllers\PenaltyController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth.external', 'throttle:serms-api'])->group(function () {
    Route::get('/me', [PenaltyController::class, 'me']);
    Route::post('/appeals', [PenaltyController::class, 'submitAppeal']);

    Route::prefix('admin')->group(function () {
        Route::get('/overview', [PenaltyController::class, 'adminOverview']);
        Route::get('/strikes', [PenaltyController::class, 'adminStrikes']);
        Route::get('/users/{userId}', [PenaltyController::class, 'adminUserDetail'])->whereNumber('userId');
        Route::post('/appeals/{id}/review', [PenaltyController::class, 'reviewAppeal']);
    });
});
