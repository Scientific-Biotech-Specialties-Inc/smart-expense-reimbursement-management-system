<?php

namespace App\Modules\Reimbursements\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Reimbursements\Http\Requests\PayoutProofCallbackRequest;
use App\Modules\Reimbursements\Services\PayoutProofService;
use Illuminate\Http\JsonResponse;

/**
 * Receives OCR extraction results for payout proofs POSTed by the external AI service.
 *
 * Route: POST /api/reimbursements/payout-proofs/{id}/ocr-callback
 * Auth:  Bearer token via AuthenticateAiServiceApi middleware (AI_SERVICE_API_KEY)
 */
class PayoutProofCallbackController extends Controller
{
    public function __construct(protected PayoutProofService $service) {}

    public function __invoke(PayoutProofCallbackRequest $request, int $id): JsonResponse
    {
        $proof = $this->service->handleAiCallback($id, $request->validated());

        return response()->json([
            'message' => 'Payout proof OCR results applied successfully.',
            'data' => [
                'proof_id' => $proof->id,
                'payout_id' => $proof->payout_id,
                'content_match_status' => $proof->content_match_status,
                'payout_status' => $proof->payout?->status,
                'masked_file_path' => $proof->masked_file_path,
                'extracted_fields' => $proof->extracted_fields_json,
            ],
        ]);
    }
}
