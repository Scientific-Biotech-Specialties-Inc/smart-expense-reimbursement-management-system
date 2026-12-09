<?php

use App\Modules\Users\Http\Controllers\AdminEmployeeController;
use App\Modules\Users\Http\Controllers\PayoutAccountController;
use App\Modules\Users\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::prefix('api')->middleware(['auth.external', 'throttle:serms-api'])->group(function () {
    Route::get('/profile', [ProfileController::class, 'show']);
    Route::put('/profile', [ProfileController::class, 'update']);
    Route::post('/profile/photo', [ProfileController::class, 'uploadPhoto']);
    Route::delete('/profile/photo', [ProfileController::class, 'removePhoto']);
    Route::post('/profile/signature', [ProfileController::class, 'updateSignature']);
    Route::delete('/profile/signature', [ProfileController::class, 'removeSignature']);
    Route::post('/profile/password', [ProfileController::class, 'changePassword'])
        ->middleware('throttle:serms-password');
    Route::get('/profile/activity', [ProfileController::class, 'activity']);

    Route::prefix('profile/payout-accounts')->group(function () {
        Route::get('/', [PayoutAccountController::class, 'index']);
        Route::post('/', [PayoutAccountController::class, 'store']);
        Route::patch('/{id}/default', [PayoutAccountController::class, 'setDefault'])->whereNumber('id');
        Route::delete('/{id}', [PayoutAccountController::class, 'destroy'])->whereNumber('id');
    });

    Route::prefix('admin/employees')->group(function () {
        Route::get('/', [AdminEmployeeController::class, 'index']);
        Route::get('/{userId}', [AdminEmployeeController::class, 'show'])->whereNumber('userId');
    });
});
