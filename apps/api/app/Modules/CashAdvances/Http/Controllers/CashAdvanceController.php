<?php

namespace App\Modules\CashAdvances\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\CashAdvances\Services\CashAdvanceService;
use App\Modules\CashAdvances\Http\Requests\StoreCashAdvanceRequest;
use App\Modules\CashAdvances\Http\Requests\UpdateCashAdvanceRequest;
use App\Modules\CashAdvances\Http\Requests\ApproveCashAdvanceRequest;
use App\Modules\CashAdvances\Http\Requests\RejectCashAdvanceRequest;
use App\Modules\CashAdvances\Http\Requests\DisburseCashAdvanceRequest;
use App\Modules\CashAdvances\Http\Requests\RevertCashAdvanceRequest;
use App\Modules\CashAdvances\Http\Requests\AcknowledgeCashAdvanceRequest;
use App\Modules\CashAdvances\Http\Requests\UploadCashAdvanceProofRequest;
use App\Modules\Reimbursements\Models\PayoutProof;
use App\Modules\Reimbursements\Services\PayoutProofService;
use App\Modules\Shared\Services\CashAdvanceEnrichmentService;
use App\Modules\Shared\Services\PenaltySyncService;
use Illuminate\Validation\ValidationException;
use Illuminate\Auth\Access\AuthorizationException;
use App\Modules\AuditLogs\Services\AuditLogService;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class CashAdvanceController extends Controller
{
    protected CashAdvanceService $service;
    protected CashAdvanceEnrichmentService $enrichmentService;
    protected PenaltySyncService $penaltySync;
    protected PayoutProofService $payoutProofService;

    public function __construct(
        CashAdvanceService $service,
        CashAdvanceEnrichmentService $enrichmentService,
        PenaltySyncService $penaltySync,
        PayoutProofService $payoutProofService
    ) {
        $this->service = $service;
        $this->enrichmentService = $enrichmentService;
        $this->penaltySync = $penaltySync;
        $this->payoutProofService = $payoutProofService;
    }

    private const ADVANCE_WITH = [
        'requester',
        'approvalActions.approver',
        'statusHistory.changedBy',
        'statusHistory.user',
        'disbursement.disbursedBy',
        'latestPreGrantProof',
        'activeDispute.initialProof',
        'activeDispute.officialPdfProof',
        'penalties',
        'liquidations',
        'document',
        'payoutAccount',
    ];

    /**
     * Enrich a single CashAdvance model with Unified Roadmap computed fields.
     * Keeps SQL aggregate for penalties_total but falls back to collection sum if not eager-summed.
     */
    private function enrichAdvance(CashAdvance $advance, ?bool $canManage = null): CashAdvance
    {
        $canManage ??= request()?->user()?->can('serms.cash_advances.manage') ?? false;
        $this->enrichmentService->enrich($advance, true, $canManage);

        if ($advance->getAttribute('audit_trail') === null) {
            AuditLogService::enrichCashAdvance($advance, $canManage);
        }

        return $advance;
    }

    /**
     * List all cash advances.
     */
    public function index(Request $request)
    {
        Gate::authorize('viewAny', CashAdvance::class);

        $user = $request->user();
        $canManage = $user->can('serms.cash_advances.manage');

        $this->penaltySync->syncPendingOverdueAdvances($canManage ? null : (int) $user->id);

        $query = CashAdvance::with(self::ADVANCE_WITH)
            ->withSum('penalties as penalties_total', 'penalty_amount')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (!$canManage) {
            $query->where('user_id', $user->id);
        }

        $advances = $query->get();
        AuditLogService::enrichCashAdvances($advances, $canManage);
        $enriched = $advances->map(fn (CashAdvance $a) => $this->enrichAdvance($a, $canManage));

        return response()->json($enriched);
    }

    /**
     * Request a new cash advance.
     */
    public function store(StoreCashAdvanceRequest $request)
    {
        Gate::authorize('create', CashAdvance::class);

        try {
            $advance = $this->service->createAdvance(
                $request->user(),
                $request->validated(),
                $request->file('documents', [])
            );
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        $advance->load(self::ADVANCE_WITH);
        $advance->loadSum('penalties as penalties_total', 'penalty_amount');
        $this->enrichAdvance($advance);

        return response()->json([
            'message' => 'Cash advance request created successfully.',
            'data' => $advance,
        ], 201);
    }

    /**
     * View detailed cash advance.
     */
    public function show(Request $request, $id)
    {
        $advance = CashAdvance::findOrFail($id);

        Gate::authorize('view', $advance);

        $this->penaltySync->syncAdvance($advance);

        $advance = CashAdvance::with(self::ADVANCE_WITH)
            ->withSum('penalties as penalties_total', 'penalty_amount')
            ->findOrFail($id);

        $this->enrichAdvance($advance);

        return response()->json($advance);
    }

    /**
     * Get the document for a cash advance.
     */
    public function document(Request $request, $id)
    {
        $advance = CashAdvance::findOrFail($id);

        Gate::authorize('view', $advance);

        return response()->json($advance->document);
    }

    /**
     * Approve a cash advance.
     */
    public function approve(ApproveCashAdvanceRequest $request, $id)
    {
        $advance = CashAdvance::findOrFail($id);

        Gate::authorize('approve', $advance);

        if ($advance->status !== 'pending') {
            return response()->json(['message' => 'Conflict. Cash advance is not pending.'], 409);
        }

        try {
            $advance = $this->service->approveAdvance(
                $advance,
                $request->user(),
                $request->validated('comment'),
                (string) ($request->validated('password') ?? ''),
                $request
            );

            $advance->load(self::ADVANCE_WITH);
            $advance->loadSum('penalties as penalties_total', 'penalty_amount');
            $this->enrichAdvance($advance);

            return response()->json([
                'message' => 'Cash advance approved successfully.',
                'data' => $advance,
            ]);
        } catch (ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => $e->errors(),
            ], 422);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Reject a cash advance.
     */
    public function reject(RejectCashAdvanceRequest $request, $id)
    {
        $advance = CashAdvance::findOrFail($id);

        Gate::authorize('reject', $advance);

        if (!in_array($advance->status, ['pending', 'revise'])) {
            return response()->json(['message' => 'Conflict. Cash advance is not pending or revise.'], 409);
        }

        try {
            $advance = $this->service->rejectAdvance(
                $advance,
                $request->user(),
                $request->validated('comment'),
                $request->validated('action', 'revise'),
                (string) ($request->validated('password') ?? ''),
                $request
            );

            $isRejected = $advance->status === 'rejected';
            $advance->load(self::ADVANCE_WITH);
            $advance->loadSum('penalties as penalties_total', 'penalty_amount');
            $this->enrichAdvance($advance);

            return response()->json([
                'message' => $isRejected ? 'Cash advance rejected (exceeded revision limit).' : 'Cash advance returned for revision.',
                'data' => $advance,
            ]);
        } catch (ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => $e->errors(),
            ], 422);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Finance uploads & strictly auto-verifies disbursement proof prior to disbursing a cash advance.
     */
    public function uploadPreGrantProof(UploadCashAdvanceProofRequest $request, $id)
    {
        try {
            $advance = CashAdvance::findOrFail($id);

            Gate::authorize('disburse', $advance);

            $proof = $this->payoutProofService->submitCashAdvancePreGrantProof(
                actor: $request->user(),
                advance: $advance,
                file: $request->file('proof'),
                ipAddress: (string) $request->ip()
            );

            $message = match ($proof->content_match_status) {
                PayoutProof::MATCH_PASSED => 'Disbursement proof verified cleanly. You may proceed to sign and disburse.',
                PayoutProof::MATCH_FAILED_HARD => 'Proof failed strict auto-verification. Please upload a valid matching proof.',
                default => 'Disbursement proof uploaded for automated verification.',
            };

            return response()->json([
                'message' => $message,
                'data' => [
                    'proof' => $proof,
                ],
            ]);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return response()->json(['message' => 'Cash advance not found.'], 404);
        } catch (ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /**
     * Resolve a role-scoped signed proof URL (masked copy for employees, raw file for Finance/Admin).
     */
    public function proofUrl(Request $request, int $id)
    {
        try {
            $advance = CashAdvance::with(['disbursement.payoutProof', 'latestPreGrantProof'])->findOrFail($id);
            $canManage = $request->user()?->can('serms.cash_advances.manage') ?? false;

            if (! $canManage && (int) $advance->user_id !== (int) $request->user()?->id) {
                throw new AuthorizationException('Forbidden. You do not have permission to view this payout proof.');
            }

            $proof = $advance->disbursement?->payoutProof ?? $advance->latestPreGrantProof;

            if (! $proof) {
                throw new NotFoundHttpException('Disbursement proof not found for this cash advance.');
            }

            $url = $this->payoutProofService->getSignedProofUrl($proof, $request->user(), $canManage);

            $resolvedMimeType = $proof->mime_type;
            if (! $canManage && is_string($proof->masked_file_path)) {
                $maskedExt = strtolower(pathinfo($proof->masked_file_path, PATHINFO_EXTENSION));
                $resolvedMimeType = match ($maskedExt) {
                    'pdf' => 'application/pdf',
                    'png' => 'image/png',
                    'jpg', 'jpeg' => 'image/jpeg',
                    default => $proof->mime_type,
                };
            }

            return response()->json([
                'data' => [
                    'proof_id' => $proof->id,
                    'cash_advance_id' => $advance->id,
                    'proof_stage' => $proof->proof_stage,
                    'mime_type' => $resolvedMimeType,
                    'visibility' => $canManage ? 'raw' : 'masked',
                    'url' => $url,
                    'expires_in_minutes' => 15,
                ],
            ]);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException|NotFoundHttpException $e) {
            return response()->json(['message' => $e->getMessage() ?: 'Disbursement proof not found.'], 404);
        } catch (ServiceUnavailableHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /**
     * Disburse an approved cash advance.
     */
    public function disburse(DisburseCashAdvanceRequest $request, $id)
    {
        $advance = CashAdvance::findOrFail($id);

        Gate::authorize('disburse', $advance);

        if ($advance->status !== 'approved' || $advance->disbursement()->exists()) {
            return response()->json(['message' => 'Conflict. Cash advance is not in an approved state.'], 409);
        }

        try {
            $validated = $request->validated();
            $password = (string) ($validated['password'] ?? '');
            unset($validated['password'], $validated['encryptedKey'], $validated['iv'], $validated['ciphertext']);

            $advance = $this->service->disburseAdvance(
                $advance,
                $request->user(),
                $validated,
                $password,
                $request
            );

            $advance->load(self::ADVANCE_WITH);
            $advance->loadSum('penalties as penalties_total', 'penalty_amount');
            $this->enrichAdvance($advance);

            return response()->json([
                'message' => 'Cash advance disbursed successfully.',
                'data' => $advance,
            ]);
        } catch (ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => $e->errors(),
            ], 422);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Revert an approved, revise, or rejected cash advance back to pending.
     */
    public function revert(RevertCashAdvanceRequest $request, $id)
    {
        $advance = CashAdvance::findOrFail($id);

        Gate::authorize('revert', $advance);

        try {
            $advance = $this->service->revertAdvance(
                $advance,
                $request->user(),
                $request->validated('reason'),
                (string) ($request->validated('password') ?? ''),
                $request
            );

            $advance->load(self::ADVANCE_WITH);
            $advance->loadSum('penalties as penalties_total', 'penalty_amount');
            $this->enrichAdvance($advance);

            return response()->json([
                'message' => 'Cash advance reverted to pending.',
                'data' => $advance,
            ]);
        } catch (ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => $e->errors(),
            ], 422);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Acknowledge cash advance receipt.
     */
    public function acknowledge(AcknowledgeCashAdvanceRequest $request, $id)
    {
        $advance = CashAdvance::findOrFail($id);

        Gate::authorize('acknowledge', $advance);

        if (!in_array($advance->status, ['approved', 'disbursed'])) {
            return response()->json(['message' => 'Conflict. Cash advance is not in a valid state for acknowledgement.'], 409);
        }

        if ($advance->acknowledged_at !== null) {
            return response()->json(['message' => 'Conflict. Cash advance has already been acknowledged.'], 409);
        }

        $advance = $this->service->acknowledgeAdvance(
            $advance,
            $request->validated()
        );

        $advance->load(self::ADVANCE_WITH);
        $advance->loadSum('penalties as penalties_total', 'penalty_amount');
        $this->enrichAdvance($advance);

        return response()->json([
            'message' => 'Cash advance acknowledged successfully.',
            'data' => $advance,
        ]);
    }

    /**
     * Update a pending or revise cash advance (employee self-edit).
     */
    public function update(UpdateCashAdvanceRequest $request, $id)
    {
        $advance = CashAdvance::findOrFail($id);

        // Only the owner can edit
        if ($advance->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Forbidden. You do not own this cash advance.'], 403);
        }

        if ($advance->status === 'rejected') {
            return response()->json(['message' => 'Rejected cash advances (exceeded revision limit) cannot be edited.'], 409);
        }

        if (!in_array($advance->status, ['pending', 'revise'])) {
            return response()->json(['message' => 'Only pending or revise cash advances can be edited.'], 409);
        }

        try {
            $advance = $this->service->updateAdvance(
                $advance,
                $request->user(),
                $request->validated(),
                $request->file('documents', [])
            );
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        $advance->load(self::ADVANCE_WITH);
        $advance->loadSum('penalties as penalties_total', 'penalty_amount');
        $this->enrichAdvance($advance);

        return response()->json([
            'message' => 'Cash advance updated successfully.',
            'data' => $advance,
        ]);
    }

    /**
     * Delete a pending cash advance request.
     */
    public function destroy(Request $request, $id)
    {
        $advance = CashAdvance::findOrFail($id);

        // Only the owner can delete
        if ($advance->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Forbidden. You do not own this cash advance.'], 403);
        }

        if ($advance->status !== 'pending') {
            return response()->json(['message' => 'Only pending cash advances can be deleted.'], 409);
        }

        try {
            $this->service->deleteAdvance(
                $advance,
                $request->user(),
                $request->input('password', ''),
                $request
            );

            return response()->json([
                'message' => 'Cash advance request deleted successfully.',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => $e->errors(),
            ], 422);
        }
    }
}
