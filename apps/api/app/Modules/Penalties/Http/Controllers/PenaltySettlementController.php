<?php

namespace App\Modules\Penalties\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Penalties\Http\Requests\ExtractPenaltyProofRequest;
use App\Modules\Penalties\Http\Requests\RejectPenaltySettlementRequest;
use App\Modules\Penalties\Http\Requests\StorePenaltySettlementRequest;
use App\Modules\Penalties\Http\Requests\SubmitDraftPenaltySettlementRequest;
use App\Modules\Penalties\Http\Requests\VerifyPenaltySettlementRequest;
use App\Modules\Penalties\Models\PenaltySettlement;
use App\Modules\Penalties\Services\PenaltySettlementService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class PenaltySettlementController extends Controller
{
    public function __construct(
        private readonly PenaltySettlementService $settlementService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $settlements = PenaltySettlement::with(['cashAdvance:id,purpose,created_at', 'companyPaymentAccount', 'reviewer:id,name'])
            ->where('user_id', (int) $request->user()->id)
            ->where('status', '!=', PenaltySettlement::STATUS_DRAFT)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => $settlements,
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $settlement = PenaltySettlement::with(['cashAdvance:id,purpose,created_at', 'companyPaymentAccount', 'reviewer:id,name'])
                ->findOrFail($id);
            $user = $request->user();

            if (!$user->hasAdminPrivileges() && (int) $settlement->user_id !== (int) $user->id) {
                return response()->json(['message' => 'Forbidden.'], 403);
            }

            return response()->json([
                'data' => $settlement,
            ]);
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'Overdue settlement not found.'], 404);
        }
    }

    public function extractProof(ExtractPenaltyProofRequest $request): JsonResponse
    {
        try {
            $settlement = $this->settlementService->extractProofDraft(
                user: $request->user(),
                data: $request->validated(),
                file: $request->file('proof')
            );

            return response()->json([
                'message' => $settlement->content_match_status === PenaltySettlement::MATCH_EXTRACTED
                    ? 'Proof verified and payment reference extracted.'
                    : 'Proof uploaded for OCR field extraction.',
                'data' => $settlement,
            ], 201);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'Cash advance not found.'], 404);
        } catch (ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => $e->errors(),
            ], 422);
        } catch (ServiceUnavailableHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    public function submitDraft(SubmitDraftPenaltySettlementRequest $request, int $id): JsonResponse
    {
        try {
            $settlement = $this->settlementService->submitDraftSettlement(
                user: $request->user(),
                settlementId: $id,
                data: $request->validated(),
                ipAddress: (string) $request->ip()
            );

            return response()->json([
                'message' => 'Overdue payment proof submitted and queued for Finance verification.',
                'data' => $settlement,
            ]);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'Overdue settlement draft not found.'], 404);
        } catch (ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => $e->errors(),
            ], 422);
        }
    }

    public function store(StorePenaltySettlementRequest $request): JsonResponse
    {
        try {
            $settlement = $this->settlementService->submitSettlement(
                user: $request->user(),
                data: $request->validated(),
                file: $request->file('proof'),
                ipAddress: (string) $request->ip()
            );

            return response()->json([
                'message' => 'Penalty payment proof submitted and queued for verification.',
                'data' => $settlement,
            ], 201);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'Cash advance not found.'], 404);
        } catch (ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => $e->errors(),
            ], 422);
        } catch (ServiceUnavailableHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    public function proofUrl(Request $request, int $id): JsonResponse
    {
        try {
            $settlement = PenaltySettlement::findOrFail($id);
            $user = $request->user();

            if (!$user->hasAdminPrivileges() && (int) $settlement->user_id !== (int) $user->id) {
                return response()->json(['message' => 'Forbidden.'], 403);
            }

            $url = $this->settlementService->resolveProofUrl($settlement->proof_file_path, 30);

            return response()->json([
                'data' => [
                    'url' => $url,
                    'mime_type' => $settlement->proof_mime_type,
                ],
            ]);
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'Penalty settlement not found.'], 404);
        } catch (ServiceUnavailableHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    public function adminIndex(Request $request): JsonResponse
    {
        if (!$request->user()->hasAdminPrivileges()) {
            return response()->json(['message' => 'Forbidden. Administrator privileges required.'], 403);
        }

        $validated = $request->validate([
            'status' => 'nullable|in:all,pending_verification,verified,rejected',
            'search' => 'nullable|string|max:100',
        ]);

        $settlements = $this->settlementService->getAdminSettlements(
            $validated['status'] ?? 'all',
            $validated['search'] ?? null
        );

        return response()->json([
            'data' => $settlements,
        ]);
    }

    public function verify(VerifyPenaltySettlementRequest $request, int $id): JsonResponse
    {
        try {
            $settlement = $this->settlementService->verifySettlement(
                actor: $request->user(),
                settlementId: $id,
                password: $request->validated('password'),
                ipAddress: (string) $request->ip(),
                requestContext: $request
            );

            return response()->json([
                'message' => 'Penalty payment verified and recorded in the immutable ledger.',
                'data' => $settlement,
            ]);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'Penalty settlement not found.'], 404);
        } catch (ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => $e->errors(),
            ], 422);
        }
    }

    public function reject(RejectPenaltySettlementRequest $request, int $id): JsonResponse
    {
        try {
            $settlement = $this->settlementService->rejectSettlement(
                actor: $request->user(),
                settlementId: $id,
                reason: (string) $request->validated('reason'),
                ipAddress: (string) $request->ip()
            );

            return response()->json([
                'message' => 'Penalty settlement proof rejected and employee notified.',
                'data' => $settlement,
            ]);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'Penalty settlement not found.'], 404);
        } catch (ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => $e->errors(),
            ], 422);
        }
    }
}
