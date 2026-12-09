<?php

use App\Modules\Reimbursements\Http\Controllers\PayoutDisputeController;
use Illuminate\Support\Facades\Route;

Route::get('/payout-disputes/{id}', [PayoutDisputeController::class, 'show'])->whereNumber('id');
Route::post('/payout-disputes/{id}/request-official-pdf', [PayoutDisputeController::class, 'requestOfficialPdf'])->whereNumber('id');
Route::post('/payout-disputes/{id}/official-statement', [PayoutDisputeController::class, 'uploadOfficialStatement'])->whereNumber('id');
Route::post('/payout-disputes/{id}/resolve', [PayoutDisputeController::class, 'resolve'])
    ->whereNumber('id')
    ->middleware('throttle:serms-password');
