<?php

namespace App\Modules\Penalties\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Penalties\Http\Requests\PenaltySettlementOcrCallbackRequest;
use App\Modules\Penalties\Services\PenaltySettlementService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;

/**
 * Receives OCR extraction results for penalty settlement proofs from ocr-pipeline.
 *
 * Route: POST /api/penalties/settlement-proofs/{id}/ocr-callback
 * Auth:  auth.ai-service-api
 */
class PenaltySettlementProofCallbackController extends Controller
{
    public function __construct(
        private readonly PenaltySettlementService $settlementService
    ) {}

    public function __invoke(PenaltySettlementOcrCallbackRequest $request, int $id): JsonResponse
    {
        try {
            $settlement = $this->settlementService->handleOcrCallback($id, $request->validated());

            return response()->json([
                'message' => 'Penalty settlement OCR results applied successfully.',
                'data' => [
                    'settlement_id' => $settlement->id,
                    'content_match_status' => $settlement->content_match_status,
                    'extracted_fields' => $settlement->extracted_fields_json,
                ],
            ]);
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'Penalty settlement not found.'], 404);
        }
    }
}
