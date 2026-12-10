<?php

use Illuminate\Support\Facades\Route;
use App\Modules\CashAdvances\Http\Controllers\CashAdvanceController;
use App\Modules\CashAdvances\Http\Controllers\CashAdvanceDisputeController;

Route::middleware(['auth.external', 'throttle:serms-api'])->group(function () {
    Route::get('/', [CashAdvanceController::class, 'index']);
    Route::post('/', [CashAdvanceController::class, 'store']);
    Route::get('/{id}', [CashAdvanceController::class, 'show']);
    Route::get('/{id}/document', [CashAdvanceController::class, 'document']);
    Route::post('/{id}/approve', [CashAdvanceController::class, 'approve'])->middleware('throttle:serms-password');
    Route::post('/{id}/reject', [CashAdvanceController::class, 'reject'])->middleware('throttle:serms-password');
    Route::post('/{id}/payout/pre-grant-proof', [CashAdvanceController::class, 'uploadPreGrantProof'])->whereNumber('id');
    Route::get('/{id}/payout/proof-url', [CashAdvanceController::class, 'proofUrl'])->whereNumber('id');
    Route::post('/{id}/disburse', [CashAdvanceController::class, 'disburse'])->middleware('throttle:serms-password');
    Route::post('/{id}/revert', [CashAdvanceController::class, 'revert'])->middleware('throttle:serms-password');
    Route::post('/{id}/acknowledge', [CashAdvanceController::class, 'acknowledge']);
    Route::post('/{id}/payout/dispute', [CashAdvanceDisputeController::class, 'open'])->whereNumber('id');
    Route::get('/disputes/{id}', [CashAdvanceDisputeController::class, 'show'])->whereNumber('id');
    Route::post('/disputes/{id}/request-official-pdf', [CashAdvanceDisputeController::class, 'requestOfficialPdf'])->whereNumber('id');
    Route::post('/disputes/{id}/official-statement', [CashAdvanceDisputeController::class, 'uploadOfficialStatement'])->whereNumber('id');
    Route::post('/disputes/{id}/resolve', [CashAdvanceDisputeController::class, 'resolve'])
        ->whereNumber('id')
        ->middleware('throttle:serms-password');
    Route::put('/{id}', [CashAdvanceController::class, 'update']);
    Route::delete('/{id}', [CashAdvanceController::class, 'destroy'])->middleware('throttle:serms-password');
});
