<?php

namespace App\Modules\Reimbursements\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Reimbursements\Http\Requests\OpenPayoutDisputeRequest;
use App\Modules\Reimbursements\Http\Requests\ResolvePayoutDisputeRequest;
use App\Modules\Reimbursements\Http\Requests\RevertPayoutToDisbursedRequest;
use App\Modules\Reimbursements\Http\Requests\UploadOfficialStatementRequest;
use App\Modules\Reimbursements\Services\PayoutDisputeService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class PayoutDisputeController extends Controller
{
    public function __construct(protected PayoutDisputeService $disputeService) {}

    /**
     * Employee opens a payout dispute ("Funds Not Received") on a disbursed or overdue payout.
     */
    public function open(OpenPayoutDisputeRequest $request, int $id): JsonResponse
    {
        return $this->executeAction(function () use ($request, $id): JsonResponse {
            $actualAmount = $request->validated('actual_amount_received');

            $dispute = $this->disputeService->openDispute(
                actor: $request->user(),
                reimbursementId: $id,
                proofFile: $request->file('proof'),
                reason: (string) ($request->validated('reason') ?? ''),
                ipAddress: (string) $request->ip(),
                reasonCategory: (string) $request->validated('reason_category'),
                actualAmountReceived: $actualAmount !== null ? (float) $actualAmount : null
            );

            return response()->json([
                'message' => 'Payout dispute submitted successfully. Your confirmation timer is paused while under review.',
                'data' => $dispute,
            ], 201);
        }, 'Reimbursement not found.');
    }

    /**
     * Side-by-side comparison payload with role-scoped signed proof URLs.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        return $this->executeAction(function () use ($request, $id): JsonResponse {
            $canManage = $this->disputeService->canManageDisputes($request->user());
            $payload = $this->disputeService->showDispute($request->user(), $id, $canManage);

            return response()->json([
                'data' => $payload,
            ]);
        }, 'Payout dispute not found.');
    }

    /**
     * Finance requests an official bank or e-wallet statement PDF from the employee.
     */
    public function requestOfficialPdf(Request $request, int $id): JsonResponse
    {
        return $this->executeAction(function () use ($request, $id): JsonResponse {
            if (!$this->disputeService->canManageDisputes($request->user())) {
                throw new AuthorizationException('Forbidden. You do not have permission to request official statements.');
            }

            $validated = $request->validate([
                'note' => ['nullable', 'string', 'max:1000'],
            ]);

            $dispute = $this->disputeService->requestOfficialPdf(
                actor: $request->user(),
                disputeId: $id,
                note: $validated['note'] ?? null,
                ipAddress: (string) $request->ip()
            );

            return response()->json([
                'message' => 'Official statement PDF requested from the employee.',
                'data' => $dispute,
            ]);
        }, 'Payout dispute not found.');
    }

    /**
     * Employee uploads an unedited official bank/e-wallet statement PDF.
     */
    public function uploadOfficialStatement(UploadOfficialStatementRequest $request, int $id): JsonResponse
    {
        return $this->executeAction(function () use ($request, $id): JsonResponse {
            $dispute = $this->disputeService->uploadOfficialStatement(
                actor: $request->user(),
                disputeId: $id,
                file: $request->file('proof'),
                ipAddress: (string) $request->ip()
            );

            return response()->json([
                'message' => 'Official statement PDF uploaded successfully.',
                'data' => $dispute,
            ]);
        }, 'Payout dispute not found.');
    }

    /**
     * Finance resolves an active payout dispute (re-disbursement, fee-only, confirmed, or tampered).
     */
    public function resolve(ResolvePayoutDisputeRequest $request, int $id): JsonResponse
    {
        return $this->executeAction(function () use ($request, $id): JsonResponse {
            $dispute = $this->disputeService->resolveDispute(
                actor: $request->user(),
                disputeId: $id,
                data: $request->validated(),
                proofFile: $request->file('proof'),
                ipAddress: (string) $request->ip(),
                requestContext: $request
            );

            return response()->json([
                'message' => 'Payout dispute resolved successfully.',
                'data' => $dispute,
            ]);
        }, 'Payout dispute not found.');
    }

    /**
     * Admin reverts a dispute-closed confirmed payout back to disbursed so the employee can confirm or dispute again.
     */
    public function revertToDisbursed(RevertPayoutToDisbursedRequest $request, int $id): JsonResponse
    {
        return $this->executeAction(function () use ($request, $id): JsonResponse {
            $payout = $this->disputeService->revertToDisbursed(
                actor: $request->user(),
                reimbursementId: $id,
                reason: (string) $request->validated('reason'),
                password: (string) ($request->validated('password') ?? ''),
                ipAddress: (string) $request->ip(),
                requestContext: $request
            );

            return response()->json([
                'message' => 'Payout reverted to disbursed with a fresh 3-business-day confirmation window.',
                'data' => $payout,
            ]);
        }, 'Reimbursement not found.');
    }

    /**
     * Map domain/boundary exceptions consistently to HTTP status codes without swallowing unexpected errors.
     */
    private function executeAction(callable $action, string $notFoundMessage): JsonResponse
    {
        try {
            return $action();
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (ModelNotFoundException|NotFoundHttpException) {
            return response()->json(['message' => $notFoundMessage], 404);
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
}
