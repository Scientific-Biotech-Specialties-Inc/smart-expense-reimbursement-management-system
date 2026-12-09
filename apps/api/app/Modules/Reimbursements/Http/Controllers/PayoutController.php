<?php

namespace App\Modules\Reimbursements\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Reimbursements\Http\Requests\OverridePayoutProofRequest;
use App\Modules\Reimbursements\Http\Requests\UploadPayoutProofRequest;
use App\Modules\Reimbursements\Models\Payout;
use App\Modules\Reimbursements\Models\PayoutDispute;
use App\Modules\Reimbursements\Models\PayoutProof;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Reimbursements\Services\PayoutProofService;
use App\Modules\Reimbursements\Services\ReimbursementService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class PayoutController extends Controller
{
    public function __construct(
        protected ReimbursementService $reimbursementService,
        protected PayoutProofService $payoutProofService
    ) {}

    /**
     * Finance uploads & strictly auto-verifies disbursement proof prior to granting a reimbursement.
     */
    public function uploadPreGrantProof(UploadPayoutProofRequest $request, int $id): JsonResponse
    {
        try {
            $reimbursement = Reimbursement::with(['payout', 'user'])->findOrFail($id);

            $proof = $this->payoutProofService->submitPreGrantProof(
                actor: $request->user(),
                reimbursement: $reimbursement,
                file: $request->file('proof'),
                ipAddress: (string) $request->ip()
            );

            $message = match ($proof->content_match_status) {
                PayoutProof::MATCH_PASSED => 'Disbursement proof verified cleanly. You may proceed to sign and grant.',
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
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'Reimbursement not found.'], 404);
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

    /**
     * Finance uploads disbursement (or re-disbursement) proof for a granted payout.
     */
    public function uploadProof(UploadPayoutProofRequest $request, int $id): JsonResponse
    {
        try {
            $reimbursement = Reimbursement::with('payout')->findOrFail($id);

            if ($reimbursement->status !== 'granted' || !$reimbursement->payout) {
                return response()->json([
                    'message' => "Reimbursement #{$reimbursement->id} has not been granted a payout yet.",
                ], 409);
            }

            $payout = $reimbursement->payout;
            $proofStage = PayoutProof::STAGE_DISBURSEMENT;
            $expectedAmountOverride = null;

            if ((string) $payout->status === Payout::STATUS_PENDING_PROOF) {
                $latestDispute = $payout->disputes()->latest('id')->first();
                if ($latestDispute && $latestDispute->status === PayoutDispute::STATUS_RESOLVED_REDISBURSED) {
                    $proofStage = PayoutProof::STAGE_REDISBURSEMENT;
                    if ($latestDispute->difference_amount !== null) {
                        $expectedAmountOverride = (float) $latestDispute->difference_amount;
                    }
                }
            }

            $result = $this->payoutProofService->submitDisbursementProof(
                actor: $request->user(),
                payout: $payout,
                file: $request->file('proof'),
                ipAddress: (string) $request->ip(),
                proofStage: $proofStage,
                expectedAmountOverride: $expectedAmountOverride
            );

            $message = match ($result['proof']->content_match_status) {
                PayoutProof::MATCH_PASSED => 'Disbursement proof verified and payout disbursed.',
                PayoutProof::MATCH_NEEDS_OVERRIDE => 'Disbursement proof uploaded and requires Finance override.',
                default => 'Disbursement proof uploaded for automated verification.',
            };

            return response()->json([
                'message' => $message,
                'data' => [
                    'payout' => $result['payout'],
                    'proof' => $result['proof'],
                ],
            ]);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'Reimbursement not found.'], 404);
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

    /**
     * Finance overrides a soft-flagged (`needs_override`) disbursement proof with password re-verification.
     */
    public function overrideProof(OverridePayoutProofRequest $request, int $id): JsonResponse
    {
        try {
            $reimbursement = Reimbursement::with('payout')->findOrFail($id);
            $proofId = $request->validated('proof_id');

            $result = $this->payoutProofService->overrideProof(
                actor: $request->user(),
                reimbursement: $reimbursement,
                reason: (string) $request->validated('reason'),
                password: $request->validated('password'),
                ipAddress: (string) $request->ip(),
                requestContext: $request,
                proofId: $proofId !== null ? (int) $proofId : null
            );

            return response()->json([
                'message' => 'Payout proof overridden and queued for masked proof generation.',
                'data' => [
                    'payout' => $result['payout'],
                    'proof' => $result['proof'],
                ],
            ]);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (ModelNotFoundException|NotFoundHttpException $e) {
            return response()->json(['message' => $e->getMessage() ?: 'Payout proof not found.'], 404);
        } catch (ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => $e->errors(),
            ], 422);
        }
    }

    /**
     * Employee 1-click confirmation of payout receipt.
     */
    public function confirmReceipt(Request $request, int $id): JsonResponse
    {
        try {
            $reimbursement = $this->reimbursementService->confirmPayoutReceipt(
                user: $request->user(),
                id: $id,
                ipAddress: (string) $request->ip()
            );

            return response()->json([
                'message' => 'Payout receipt confirmed successfully.',
                'data' => $reimbursement,
            ]);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'Reimbursement not found.'], 404);
        } catch (ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    /**
     * Resolve a role-scoped signed proof URL (masked copy for employees, raw file for Finance/Admin).
     */
    public function proofUrl(Request $request, int $id): JsonResponse
    {
        try {
            $reimbursement = Reimbursement::with(['payout.latestDisbursementProof'])->findOrFail($id);
            $canManage = $request->user()?->can('serms.reimbursements.manage') ?? false;

            if (!$canManage && (int) $reimbursement->user_id !== (int) $request->user()?->id) {
                throw new AuthorizationException('Forbidden. You do not have permission to view this payout proof.');
            }

            $payout = $reimbursement->payout;
            if (!$payout) {
                throw new NotFoundHttpException('Payout record not found for this reimbursement.');
            }

            $proof = $request->filled('proof_id')
                ? $payout->proofs()->findOrFail((int) $request->query('proof_id'))
                : $payout->latestDisbursementProof;

            if (!$proof) {
                throw new NotFoundHttpException('Disbursement proof not found for this payout.');
            }

            $url = $this->payoutProofService->getSignedProofUrl($proof, $request->user(), $canManage);

            $resolvedMimeType = $proof->mime_type;
            if (!$canManage && is_string($proof->masked_file_path)) {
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
                    'payout_id' => $proof->payout_id,
                    'proof_stage' => $proof->proof_stage,
                    'mime_type' => $resolvedMimeType,
                    'visibility' => $canManage ? 'raw' : 'masked',
                    'url' => $url,
                    'expires_in_minutes' => 15,
                ],
            ]);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (ModelNotFoundException|NotFoundHttpException $e) {
            return response()->json(['message' => $e->getMessage() ?: 'Disbursement proof not found.'], 404);
        } catch (ServiceUnavailableHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }
}
