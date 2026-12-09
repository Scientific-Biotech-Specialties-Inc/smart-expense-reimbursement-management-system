<?php

use Illuminate\Support\Facades\Route;
use App\Modules\Reimbursements\Http\Controllers\ReimbursementController;
use App\Modules\Reimbursements\Http\Controllers\ReceiptController;
use App\Modules\Reimbursements\Http\Controllers\ExpenseCategoryController;
use App\Modules\Reimbursements\Http\Controllers\PrsReimbursementRequestController;
use App\Modules\Reimbursements\Http\Controllers\PrsWebhookController;
use App\Modules\Reimbursements\Http\Controllers\OcrCallbackController;
use App\Modules\Reimbursements\Http\Controllers\PayoutController;
use App\Modules\Reimbursements\Http\Controllers\PayoutDisputeController;
use App\Modules\Reimbursements\Http\Controllers\PayoutProofCallbackController;

Route::post('/prs-requests', PrsReimbursementRequestController::class)->middleware('auth.prs-reimbursement-api');
Route::post('/webhooks/prs', PrsWebhookController::class)->middleware('throttle:serms-api');

// AI OCR service callback — authenticated by the AI service API key (bearer token).
// This route is outside auth.external because the caller is the AI service, not a user.
Route::post('/receipts/{id}/ocr-callback', OcrCallbackController::class)->middleware('auth.ai-service-api');
Route::post('/payout-proofs/{id}/ocr-callback', PayoutProofCallbackController::class)
    ->whereNumber('id')
    ->middleware('auth.ai-service-api');

Route::middleware(['auth.external', 'throttle:serms-api'])->group(function () {
    Route::get('/', [ReimbursementController::class, 'index']);
    Route::post('/', [ReimbursementController::class, 'store']);

    // Receipts
    Route::get('/receipts', [ReceiptController::class, 'index']);
    Route::get('/receipts/{id}', [ReceiptController::class, 'show']);
    Route::post('/receipts', [ReceiptController::class, 'store']);
    Route::post('/receipts/segmented', [ReceiptController::class, 'storeSegmented']);
    Route::post('/receipts/{id}/resubmit', [ReceiptController::class, 'resubmit']);
    Route::post('/receipts/{id}/retry-ocr', [ReceiptController::class, 'retryOcr'])->middleware('throttle:serms-exports-ocr');
    Route::patch('/receipts/{id}', [ReceiptController::class, 'update']);
    Route::delete('/receipts/{id}', [ReceiptController::class, 'destroy']);

    // Expense Categories
    Route::get('/categories', [ExpenseCategoryController::class, 'index']);

    // Specific actions must be BEFORE dynamic {id} routes
    Route::post('/{id}/approve', [ReimbursementController::class, 'approve'])->middleware('throttle:serms-password');
    Route::post('/{id}/reject', [ReimbursementController::class, 'reject'])->middleware('throttle:serms-password');
    Route::post('/{id}/grant', [ReimbursementController::class, 'grant'])->middleware('throttle:serms-password');
    Route::post('/{id}/revert', [ReimbursementController::class, 'revert'])->middleware('throttle:serms-password');
    Route::post('/{id}/acknowledge', [ReimbursementController::class, 'acknowledge']);

    // Payout verification, override, confirmation, dispute & role-scoped proof URL
    Route::post('/{id}/payout/pre-grant-proof', [PayoutController::class, 'uploadPreGrantProof'])->whereNumber('id');
    Route::post('/{id}/payout/proof', [PayoutController::class, 'uploadProof'])->whereNumber('id');
    Route::post('/{id}/payout/override', [PayoutController::class, 'overrideProof'])->whereNumber('id')->middleware('throttle:serms-password');
    Route::post('/{id}/payout/confirm', [PayoutController::class, 'confirmReceipt'])->whereNumber('id');
    Route::get('/{id}/payout/proof-url', [PayoutController::class, 'proofUrl'])->whereNumber('id');
    Route::post('/{id}/payout/dispute', [PayoutDisputeController::class, 'open'])->whereNumber('id');
    Route::post('/{id}/payout/revert-to-disbursed', [PayoutDisputeController::class, 'revertToDisbursed'])
        ->whereNumber('id')
        ->middleware('throttle:serms-password');

    // Payout Disputes (canonical /api/payout-disputes/* also registered in ReimbursementsServiceProvider; must remain BEFORE dynamic /{id} routes)
    require __DIR__ . '/payout_disputes.php';

    // Dynamic routes must be at the bottom
    Route::get('/{id}', [ReimbursementController::class, 'show']);
    Route::patch('/{id}', [ReimbursementController::class, 'update']);
    Route::delete('/{id}', [ReimbursementController::class, 'destroy'])->middleware('throttle:serms-password');
});
