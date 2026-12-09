<?php

namespace App\Modules\Reimbursements\Services;

use App\Modules\AuditLogs\Models\AuditLog;
use App\Modules\AuditLogs\Services\AuditLogService;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Penalties\Services\PenaltyStrikeService;
use App\Modules\Reimbursements\Models\Payout;
use App\Modules\Reimbursements\Models\PayoutDispute;
use App\Modules\Reimbursements\Models\PayoutProof;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Shared\Services\BusinessDayCalculator;
use App\Modules\Shared\Services\PasswordVerificationService;
use App\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class PayoutDisputeService
{
    public function __construct(
        protected PayoutProofService $payoutProofService,
        protected BusinessDayCalculator $businessDayCalculator,
        protected PenaltyStrikeService $penaltyStrikeService,
        protected ReimbursementService $reimbursementService
    ) {}

    /**
     * Employee opens a payout dispute ("Funds Not Received") from disbursed or overdue status.
     * Freezes remaining business seconds, retains any prior overdue strike hold, logs audit, and alerts Finance.
     */
    public function openDispute(
        User $actor,
        int $reimbursementId,
        UploadedFile $proofFile,
        string $reason,
        string $ipAddress,
        string $reasonCategory = PayoutDispute::REASON_NOT_CREDITED,
        ?float $actualAmountReceived = null
    ): PayoutDispute {
        $reimbursement = Reimbursement::with('payout')->findOrFail($reimbursementId);

        if ((int) $reimbursement->user_id !== (int) $actor->id) {
            throw new AuthorizationException('Forbidden. You do not own this reimbursement.');
        }

        $payout = $reimbursement->payout;
        if ($reimbursement->status !== 'granted' || !$payout) {
            throw new ConflictHttpException("Reimbursement #{$reimbursement->id} does not have a granted payout.");
        }

        if (strcasecmp((string) $payout->payout_method, 'Penalty Offset') === 0) {
            throw new ConflictHttpException('Penalty Offset payouts do not disburse funds and cannot be disputed.');
        }

        if (!in_array((string) $payout->status, [Payout::STATUS_DISBURSED, Payout::STATUS_OVERDUE], true)) {
            throw new ConflictHttpException("Payout #{$payout->id} cannot be disputed while in '{$payout->status}' status.");
        }

        if ($payout->activeDispute()->exists()) {
            throw new ConflictHttpException("Payout #{$payout->id} already has an active dispute.");
        }

        $normalizedCategory = trim($reasonCategory);
        if (!in_array($normalizedCategory, PayoutDispute::REASON_CATEGORIES, true)) {
            throw ValidationException::withMessages([
                'reason_category' => ['Please select a valid dispute reason (Not Credited, Wrong Account, or Wrong Amount).'],
            ]);
        }

        $normalizedActualAmount = null;
        $shortfallAmount = null;
        if ($normalizedCategory === PayoutDispute::REASON_WRONG_AMOUNT) {
            $expectedNet = round((float) $payout->amount, 2);
            if ($actualAmountReceived === null || $actualAmountReceived < 0.0 || round($actualAmountReceived, 2) >= $expectedNet) {
                throw ValidationException::withMessages([
                    'actual_amount_received' => [
                        'Actual amount received must be at least PHP 0.00 and less than the expected net payout (' . NotificationService::formatPhp($expectedNet) . ').',
                    ],
                ]);
            }
            $normalizedActualAmount = round($actualAmountReceived, 2);
            $shortfallAmount = round(max(0.0, $expectedNet - $normalizedActualAmount), 2);
        }

        $categoryLabel = PayoutDispute::labelForCategory($normalizedCategory) ?? 'Not Credited';
        $trimmedDetails = trim($reason);
        $storedReason = $trimmedDetails !== '' ? $trimmedDetails : $categoryLabel;
        $auditComment = "[{$categoryLabel}]";
        if ($shortfallAmount !== null && $normalizedActualAmount !== null) {
            $auditComment .= ' Received ' . NotificationService::formatPhp($normalizedActualAmount)
                . ' (Shortfall ' . NotificationService::formatPhp($shortfallAmount) . ')';
        }
        if ($trimmedDetails !== '') {
            $auditComment .= ': ' . $trimmedDetails;
        }

        [$binaryContent, $normalizedMime, $scan] = $this->payoutProofService->readAndScanProofFile(
            actor: $actor,
            reimbursementId: (int) $reimbursement->id,
            payoutId: (int) $payout->id,
            file: $proofFile,
            proofStage: PayoutProof::STAGE_DISPUTE_INITIAL,
            ipAddress: $ipAddress
        );

        $rawPath = $this->payoutProofService->uploadRawProofBytes(
            payoutId: (int) $payout->id,
            reimbursementId: (int) $reimbursement->id,
            normalizedMime: $normalizedMime,
            binaryContent: $binaryContent,
            proofStage: PayoutProof::STAGE_DISPUTE_INITIAL
        );

        $committed = false;

        try {
            /** @var PayoutDispute $dispute */
            $dispute = DB::transaction(function () use (
                $actor,
                $reimbursement,
                $payout,
                $rawPath,
                $normalizedMime,
                $scan,
                $normalizedCategory,
                $normalizedActualAmount,
                $shortfallAmount,
                $categoryLabel,
                $storedReason,
                $auditComment,
                $ipAddress,
                &$committed
            ): PayoutDispute {
                $lockedPayout = Payout::where('id', $payout->id)->lockForUpdate()->firstOrFail();

                if (!in_array((string) $lockedPayout->status, [Payout::STATUS_DISBURSED, Payout::STATUS_OVERDUE], true)) {
                    throw new ConflictHttpException("Payout #{$lockedPayout->id} cannot be disputed while in '{$lockedPayout->status}' status.");
                }

                if ($lockedPayout->activeDispute()->exists()) {
                    throw new ConflictHttpException("Payout #{$lockedPayout->id} already has an active dispute.");
                }

                $now = now();
                $remainingBusinessSeconds = 0;
                if ($lockedPayout->response_due_at !== null) {
                    $dueAt = Carbon::instance($lockedPayout->response_due_at);
                    if ($dueAt->gt($now)) {
                        $remainingBusinessSeconds = $this->businessDayCalculator->remainingBusinessSeconds($now->copy(), $dueAt);
                    }
                }

                $initialProof = PayoutProof::create([
                    'payout_id' => $lockedPayout->id,
                    'uploaded_by' => (int) $actor->id,
                    'uploader_role' => PayoutProof::ROLE_EMPLOYEE,
                    'proof_stage' => PayoutProof::STAGE_DISPUTE_INITIAL,
                    'file_path' => $rawPath,
                    'mime_type' => $normalizedMime,
                    'file_hash' => $scan['file_hash'],
                    'metadata_status' => $scan['status'],
                    'metadata_flags_json' => $scan['flags'],
                    'content_match_status' => PayoutProof::MATCH_PENDING,
                ]);

                $dispute = PayoutDispute::create([
                    'payout_id' => $lockedPayout->id,
                    'opened_by' => (int) $actor->id,
                    'initial_proof_id' => $initialProof->id,
                    'reason_category' => $normalizedCategory,
                    'actual_amount_received' => $normalizedActualAmount,
                    'reason' => $storedReason,
                    'status' => PayoutDispute::STATUS_OPEN,
                ]);

                $beforePayout = $lockedPayout->toArray();

                $lockedPayout->update([
                    'status' => Payout::STATUS_DISPUTED,
                    'timer_paused_at' => $now,
                    'remaining_business_seconds' => $remainingBusinessSeconds,
                ]);

                $afterState = $lockedPayout->fresh()->toArray();
                $afterState['payout_id'] = $lockedPayout->id;
                $afterState['dispute_id'] = $dispute->id;
                $afterState['initial_proof_id'] = $initialProof->id;
                $afterState['reason_category'] = $normalizedCategory;
                $afterState['reason_category_label'] = $categoryLabel;
                if ($normalizedActualAmount !== null) {
                    $afterState['actual_amount_received'] = number_format($normalizedActualAmount, 2, '.', '');
                    $afterState['shortfall_amount'] = number_format((float) $shortfallAmount, 2, '.', '');
                }
                $afterState['comment'] = $auditComment;

                AuditLogService::log(
                    actorId: (int) $actor->id,
                    actorRole: (string) ($actor->role ?? 'employee'),
                    actionType: 'PAYOUT_DISPUTE_OPENED',
                    entityType: 'reimbursement',
                    entityId: (int) $reimbursement->id,
                    beforeState: $beforePayout,
                    afterState: $afterState,
                    ipAddress: $ipAddress
                );

                NotificationService::notifyPayoutDisputed(
                    employeeId: (int) $actor->id,
                    reimbursementId: (int) $reimbursement->id,
                    referenceNo: (string) $reimbursement->reference_no,
                    employeeName: (string) $actor->name,
                    amount: $lockedPayout->amount,
                    reason: $auditComment,
                    payoutId: (int) $lockedPayout->id,
                    disputeId: (int) $dispute->id,
                    reasonCategory: $normalizedCategory,
                    reasonCategoryLabel: $categoryLabel
                );

                $committed = true;

                return $dispute;
            });
        } catch (\Throwable $e) {
            if (!$committed) {
                $this->payoutProofService->removeRawProofFile($rawPath);
            }
            throw $e;
        }

        return $dispute->fresh(['payout.reimbursement', 'opener', 'initialProof', 'officialPdfProof', 'decider']);
    }

    /**
     * Build the role-scoped side-by-side dispute comparison payload.
     * Finance/Admin receives raw company proof URL + Check #1/#2 metadata; Employee receives masked company proof URL.
     *
     * @return array<string, mixed>
     */
    public function showDispute(User $viewer, int $disputeId, bool $canManage): array
    {
        $dispute = PayoutDispute::with([
            'payout.reimbursement.user',
            'payout.latestDisbursementProof',
            'opener',
            'initialProof',
            'officialPdfProof',
            'decider',
        ])->findOrFail($disputeId);

        $payout = $dispute->payout;
        $reimbursement = $payout?->reimbursement;
        $isOwner = $reimbursement && (int) $reimbursement->user_id === (int) $viewer->id;

        if (!$canManage && !$isOwner) {
            throw new AuthorizationException('Forbidden. You do not have permission to view this payout dispute.');
        }

        $companyProof = $payout?->latestDisbursementProof;
        $companyProofPayload = $companyProof
            ? $this->formatCompanyProofForViewer($companyProof, $viewer, $canManage)
            : null;

        $initialProofPayload = $dispute->initialProof
            ? $this->formatEmployeeProofForViewer($dispute->initialProof)
            : null;

        $officialPdfPayload = $dispute->officialPdfProof
            ? $this->formatEmployeeProofForViewer($dispute->officialPdfProof)
            : null;

        $segregationBlocked = false;
        $segregationReason = null;
        if ($canManage && $payout && $reimbursement) {
            if ((int) $reimbursement->user_id === (int) $viewer->id) {
                $segregationBlocked = true;
                $segregationReason = 'You cannot resolve a dispute on your own reimbursement.';
            } elseif (
                $this->isOriginalDisburser($viewer, $payout, $reimbursement)
                && !$this->qualifiesForSegregationFallback($viewer)
            ) {
                $segregationBlocked = true;
                $segregationReason = 'Segregation of duties prevents the original disburser from resolving this dispute unless holding Finance Manager (L4+) or Super Admin authority.';
            }
        }

        $shortfallAmount = null;
        if (
            $dispute->reason_category === PayoutDispute::REASON_WRONG_AMOUNT
            && $dispute->actual_amount_received !== null
            && $payout
        ) {
            $shortfallAmount = number_format(
                max(0.0, round((float) $payout->amount - (float) $dispute->actual_amount_received, 2)),
                2,
                '.',
                ''
            );
        }

        return [
            'id' => (int) $dispute->id,
            'payout_id' => (int) $dispute->payout_id,
            'opened_by' => (int) $dispute->opened_by,
            'initial_proof_id' => (int) $dispute->initial_proof_id,
            'official_pdf_proof_id' => $dispute->official_pdf_proof_id ? (int) $dispute->official_pdf_proof_id : null,
            'reason_category' => $dispute->reason_category,
            'reason_category_label' => PayoutDispute::labelForCategory($dispute->reason_category),
            'actual_amount_received' => $dispute->actual_amount_received,
            'shortfall_amount' => $shortfallAmount,
            'reason' => $dispute->reason,
            'status' => $dispute->status,
            'decided_by' => $dispute->decided_by ? (int) $dispute->decided_by : null,
            'resolution_notes' => $dispute->resolution_notes,
            'difference_amount' => $dispute->difference_amount,
            'decided_at' => $dispute->decided_at?->toIso8601String(),
            'created_at' => $dispute->created_at?->toIso8601String(),
            'updated_at' => $dispute->updated_at?->toIso8601String(),
            'opener' => $dispute->opener ? [
                'id' => (int) $dispute->opener->id,
                'name' => $dispute->opener->name,
                'email' => $dispute->opener->email,
            ] : null,
            'decider' => $dispute->decider ? [
                'id' => (int) $dispute->decider->id,
                'name' => $dispute->decider->name,
                'email' => $dispute->decider->email,
            ] : null,
            'payout' => $payout ? [
                'id' => (int) $payout->id,
                'reimbursement_id' => (int) $payout->reimbursement_id,
                'status' => $payout->status,
                'payout_method' => $payout->payout_method,
                'amount' => $payout->amount,
                'gross_amount' => $payout->gross_amount,
                'penalty_deduction_amount' => $payout->penalty_deduction_amount,
                'granted_by' => $payout->granted_by,
                'granted_at' => $payout->granted_at?->toIso8601String(),
                'disbursed_at' => $payout->disbursed_at?->toIso8601String(),
                'response_due_at' => $payout->response_due_at?->toIso8601String(),
                'timer_paused_at' => $payout->timer_paused_at?->toIso8601String(),
                'remaining_business_seconds' => $payout->remaining_business_seconds,
                'confirmed_at' => $payout->confirmed_at?->toIso8601String(),
            ] : null,
            'reimbursement' => $reimbursement ? [
                'id' => (int) $reimbursement->id,
                'reference_no' => $reimbursement->reference_no,
                'description' => $reimbursement->description,
                'amount' => $reimbursement->amount,
                'net_payout_amount' => $reimbursement->net_payout_amount,
                'payout_channel_type' => $reimbursement->payout_channel_type,
                'payout_provider' => $reimbursement->payout_provider,
                'payout_account_name' => $reimbursement->payout_account_name,
                'payout_account_last4' => $reimbursement->payout_account_last4,
                'approved_at' => $reimbursement->approved_at?->toIso8601String(),
                'employee_name' => $reimbursement->user?->name ?? $reimbursement->submitted_by_name,
            ] : null,
            'company_proof' => $companyProofPayload,
            'initial_proof' => $initialProofPayload,
            'official_pdf_proof' => $officialPdfPayload,
            'can_resolve' => $canManage
                && in_array((string) $dispute->status, PayoutDispute::ACTIVE_STATUSES, true)
                && !$segregationBlocked,
            'segregation_blocked_reason' => $segregationReason,
        ];
    }

    /**
     * Finance requests an official bank or e-wallet statement PDF from the employee.
     */
    public function requestOfficialPdf(
        User $actor,
        int $disputeId,
        ?string $note,
        string $ipAddress
    ): PayoutDispute {
        if (!$this->canManageDisputes($actor)) {
            throw new AuthorizationException('Forbidden. You do not have permission to manage payout disputes.');
        }

        $cleanNote = $note !== null ? trim($note) : null;
        if ($cleanNote === '') {
            $cleanNote = null;
        }

        $dispute = DB::transaction(function () use ($actor, $disputeId, $cleanNote, $ipAddress): PayoutDispute {
            $lockedDispute = PayoutDispute::where('id', $disputeId)->lockForUpdate()->firstOrFail();
            $payout = Payout::with('reimbursement')->where('id', $lockedDispute->payout_id)->lockForUpdate()->firstOrFail();
            $reimbursement = $payout->reimbursement;

            if ((int) $reimbursement->user_id === (int) $actor->id) {
                throw new AuthorizationException('Forbidden. You cannot manage a dispute on your own reimbursement.');
            }

            if ((string) $payout->status !== Payout::STATUS_DISPUTED) {
                throw new ConflictHttpException("Payout #{$payout->id} is no longer in 'disputed' status.");
            }

            if ((string) $lockedDispute->status !== PayoutDispute::STATUS_OPEN) {
                throw new ConflictHttpException("Dispute #{$lockedDispute->id} cannot request an official PDF while in '{$lockedDispute->status}' status.");
            }

            $beforeDispute = $lockedDispute->toArray();

            $lockedDispute->update([
                'status' => PayoutDispute::STATUS_AWAITING_OFFICIAL_PDF,
            ]);

            $afterDispute = $lockedDispute->fresh()->toArray();
            $afterDispute['payout_id'] = $payout->id;
            $afterDispute['dispute_id'] = $lockedDispute->id;
            if ($cleanNote !== null) {
                $afterDispute['comment'] = $cleanNote;
            }

            AuditLogService::log(
                actorId: (int) $actor->id,
                actorRole: (string) ($actor->role ?? 'finance'),
                actionType: 'PAYOUT_DISPUTE_PDF_REQUESTED',
                entityType: 'reimbursement',
                entityId: (int) $reimbursement->id,
                beforeState: $beforeDispute,
                afterState: $afterDispute,
                ipAddress: $ipAddress
            );

            NotificationService::notifyPayoutDisputeAwaitingPdf(
                userId: (int) $reimbursement->user_id,
                reimbursementId: (int) $reimbursement->id,
                referenceNo: (string) $reimbursement->reference_no,
                amount: $payout->amount,
                payoutId: (int) $payout->id,
                disputeId: (int) $lockedDispute->id,
                note: $cleanNote
            );

            return $lockedDispute;
        });

        return $dispute->fresh(['payout.reimbursement', 'opener', 'initialProof', 'officialPdfProof', 'decider']);
    }

    /**
     * Employee uploads an unedited official bank/e-wallet statement PDF (`metadata_status = passed`, `application/pdf`).
     */
    public function uploadOfficialStatement(
        User $actor,
        int $disputeId,
        UploadedFile $file,
        string $ipAddress
    ): PayoutDispute {
        $dispute = PayoutDispute::with('payout.reimbursement')->findOrFail($disputeId);
        $payout = $dispute->payout;
        $reimbursement = $payout?->reimbursement;

        if (!$payout || !$reimbursement) {
            throw new ConflictHttpException("Dispute #{$dispute->id} is missing its linked payout or reimbursement.");
        }

        if ((int) $reimbursement->user_id !== (int) $actor->id) {
            throw new AuthorizationException('Forbidden. Only the claim owner can upload the official statement PDF.');
        }

        if ((string) $payout->status !== Payout::STATUS_DISPUTED) {
            throw new ConflictHttpException("Payout #{$payout->id} is currently '{$payout->status}' and cannot accept a dispute statement.");
        }

        if (!in_array((string) $dispute->status, PayoutDispute::ACTIVE_STATUSES, true)) {
            throw new ConflictHttpException("Dispute #{$dispute->id} is already resolved.");
        }

        [$binaryContent, $normalizedMime, $scan] = $this->payoutProofService->readAndScanProofFile(
            actor: $actor,
            reimbursementId: (int) $reimbursement->id,
            payoutId: (int) $payout->id,
            file: $file,
            proofStage: PayoutProof::STAGE_DISPUTE_OFFICIAL_PDF,
            ipAddress: $ipAddress,
            requirePassedPdf: true
        );

        $extractedFields = $this->payoutProofService->extractOptionalPdfFields($binaryContent, $normalizedMime);

        $rawPath = $this->payoutProofService->uploadRawProofBytes(
            payoutId: (int) $payout->id,
            reimbursementId: (int) $reimbursement->id,
            normalizedMime: $normalizedMime,
            binaryContent: $binaryContent,
            proofStage: PayoutProof::STAGE_DISPUTE_OFFICIAL_PDF
        );

        $committed = false;

        try {
            /** @var PayoutDispute $updatedDispute */
            $updatedDispute = DB::transaction(function () use (
                $actor,
                $dispute,
                $payout,
                $reimbursement,
                $rawPath,
                $normalizedMime,
                $scan,
                $extractedFields,
                $ipAddress,
                &$committed
            ): PayoutDispute {
                $lockedDispute = PayoutDispute::where('id', $dispute->id)->lockForUpdate()->firstOrFail();
                $lockedPayout = Payout::where('id', $payout->id)->lockForUpdate()->firstOrFail();

                if ((string) $lockedPayout->status !== Payout::STATUS_DISPUTED) {
                    throw new ConflictHttpException("Payout #{$lockedPayout->id} status changed concurrently.");
                }

                if (!in_array((string) $lockedDispute->status, PayoutDispute::ACTIVE_STATUSES, true)) {
                    throw new ConflictHttpException("Dispute #{$lockedDispute->id} is already resolved.");
                }

                $beforeDispute = $lockedDispute->toArray();

                $officialProof = PayoutProof::create([
                    'payout_id' => $lockedPayout->id,
                    'uploaded_by' => (int) $actor->id,
                    'uploader_role' => PayoutProof::ROLE_EMPLOYEE,
                    'proof_stage' => PayoutProof::STAGE_DISPUTE_OFFICIAL_PDF,
                    'file_path' => $rawPath,
                    'mime_type' => $normalizedMime,
                    'file_hash' => $scan['file_hash'],
                    'metadata_status' => $scan['status'],
                    'metadata_flags_json' => $scan['flags'],
                    'content_match_status' => PayoutProof::MATCH_PENDING,
                    'extracted_fields_json' => $extractedFields,
                ]);

                $lockedDispute->update([
                    'official_pdf_proof_id' => $officialProof->id,
                    'status' => PayoutDispute::STATUS_OPEN,
                ]);

                $afterDispute = $lockedDispute->fresh()->toArray();
                $afterDispute['payout_id'] = $lockedPayout->id;
                $afterDispute['dispute_id'] = $lockedDispute->id;
                $afterDispute['official_pdf_proof_id'] = $officialProof->id;

                AuditLogService::log(
                    actorId: (int) $actor->id,
                    actorRole: (string) ($actor->role ?? 'employee'),
                    actionType: 'PAYOUT_DISPUTE_PDF_UPLOADED',
                    entityType: 'reimbursement',
                    entityId: (int) $reimbursement->id,
                    beforeState: $beforeDispute,
                    afterState: $afterDispute,
                    ipAddress: $ipAddress
                );

                $formattedAmount = NotificationService::formatPhp($lockedPayout->amount);
                NotificationService::notifyAdmins(
                    type: NotificationService::ADMIN_PAYOUT_OFFICIAL_PDF_UPLOADED,
                    module: 'Reimbursement',
                    title: 'Official Statement PDF Uploaded for Dispute',
                    message: "{$actor->name} uploaded an official bank/e-wallet statement PDF for disputed reimbursement {$reimbursement->reference_no} ({$formattedAmount}).",
                    recordLink: "/reimbursements?view={$reimbursement->id}",
                    recordType: 'reimbursement',
                    recordId: (int) $reimbursement->id,
                    metadata: [
                        'amount' => $formattedAmount,
                        'status' => 'Open',
                        'payout_id' => $lockedPayout->id,
                        'dispute_id' => $lockedDispute->id,
                        'proof_id' => $officialProof->id,
                    ],
                    excludeUserId: (int) $actor->id
                );

                $committed = true;

                return $lockedDispute;
            });
        } catch (\Throwable $e) {
            if (!$committed) {
                $this->payoutProofService->removeRawProofFile($rawPath);
            }
            throw $e;
        }

        return $updatedDispute->fresh(['payout.reimbursement', 'opener', 'initialProof', 'officialPdfProof', 'decider']);
    }

    /**
     * Finance resolves an active payout dispute with Segregation of Duties, password re-verification,
     * Official PDF gate for re-disbursements, and PenaltyStrike / PRS / TS reconciliation.
     *
     * @param array<string, mixed> $data
     */
    public function resolveDispute(
        User $actor,
        int $disputeId,
        array $data,
        ?UploadedFile $proofFile,
        string $ipAddress,
        Request $requestContext
    ): PayoutDispute {
        if (!$this->canManageDisputes($actor)) {
            throw new AuthorizationException('Forbidden. You do not have permission to resolve payout disputes.');
        }

        $dispute = PayoutDispute::with(['payout.reimbursement', 'officialPdfProof'])->findOrFail($disputeId);
        $payout = $dispute->payout;
        $reimbursement = $payout?->reimbursement;

        if (!$payout || !$reimbursement) {
            throw new ConflictHttpException("Dispute #{$dispute->id} is missing its linked payout or reimbursement.");
        }

        if ((int) $reimbursement->user_id === (int) $actor->id) {
            throw new AuthorizationException('Forbidden. Self-resolution of your own payout dispute is prohibited.');
        }

        if (
            $this->isOriginalDisburser($actor, $payout, $reimbursement)
            && !$this->qualifiesForSegregationFallback($actor)
        ) {
            throw new AuthorizationException(
                'Forbidden. Segregation of duties prohibits the original disburser from resolving this dispute without Finance Manager (L4+) or Super Admin authority.'
            );
        }

        if (!in_array((string) $dispute->status, PayoutDispute::ACTIVE_STATUSES, true)) {
            throw new ConflictHttpException("Dispute #{$dispute->id} has already been resolved.");
        }

        if ((string) $payout->status !== Payout::STATUS_DISPUTED) {
            throw new ConflictHttpException("Payout #{$payout->id} cannot be resolved while in '{$payout->status}' status.");
        }

        $outcome = (string) ($data['outcome'] ?? $data['status'] ?? '');
        if (!in_array($outcome, PayoutDispute::RESOLVED_STATUSES, true)) {
            throw ValidationException::withMessages([
                'outcome' => ['Invalid dispute resolution outcome supplied.'],
            ]);
        }

        $resolutionNotes = trim((string) ($data['resolution_notes'] ?? ''));
        if ($resolutionNotes === '') {
            throw ValidationException::withMessages([
                'resolution_notes' => ['Resolution notes are required.'],
            ]);
        }

        if (!PasswordVerificationService::verify($requestContext, (string) ($data['password'] ?? ''))) {
            throw ValidationException::withMessages([
                'password' => ['Invalid password. Please try again.'],
            ]);
        }

        $preparedProof = null;
        $rawPath = null;
        $differenceAmount = null;

        if ($outcome === PayoutDispute::STATUS_RESOLVED_REDISBURSED) {
            $officialPdf = $dispute->officialPdfProof;
            if (
                !$dispute->official_pdf_proof_id
                || !$officialPdf
                || $officialPdf->proof_stage !== PayoutProof::STAGE_DISPUTE_OFFICIAL_PDF
                || $officialPdf->mime_type !== 'application/pdf'
                || $officialPdf->metadata_status !== PayoutProof::METADATA_PASSED
            ) {
                throw ValidationException::withMessages([
                    'official_pdf_proof_id' => ['An unedited official bank or e-wallet statement PDF uploaded by the employee is required before ruling for re-disbursement.'],
                ]);
            }

            if (!$proofFile) {
                throw ValidationException::withMessages([
                    'proof' => ['A new re-disbursement proof file is required for resolved_redisbursed.'],
                ]);
            }

            $payoutAmount = round((float) $payout->amount, 2);
            $rawDiff = $data['difference_amount'] ?? null;
            if ($rawDiff !== null && $rawDiff !== '') {
                if (!is_numeric($rawDiff)) {
                    throw ValidationException::withMessages([
                        'difference_amount' => ['Difference amount must be a valid monetary value.'],
                    ]);
                }
                $differenceAmount = round((float) $rawDiff, 2);
                if ($differenceAmount <= 0.0 || $differenceAmount > $payoutAmount) {
                    throw ValidationException::withMessages([
                        'difference_amount' => ['Difference amount must be greater than PHP 0.00 and at most the net payout amount.'],
                    ]);
                }
            } else {
                if ($payoutAmount <= 0.0) {
                    throw ValidationException::withMessages([
                        'difference_amount' => ['Re-disbursement amount must be greater than PHP 0.00.'],
                    ]);
                }
                $differenceAmount = $payoutAmount;
            }

            $preparedProof = $this->payoutProofService->prepareDisbursementProof(
                actor: $actor,
                payout: $payout,
                file: $proofFile,
                ipAddress: $ipAddress,
                proofStage: PayoutProof::STAGE_REDISBURSEMENT,
                expectedAmountOverride: $differenceAmount,
                rejectNeedsOverride: true
            );

            $rawPath = $this->payoutProofService->uploadRawProofBytes(
                payoutId: (int) $payout->id,
                reimbursementId: (int) $reimbursement->id,
                normalizedMime: $preparedProof['normalized_mime'],
                binaryContent: $preparedProof['binary_content'],
                proofStage: PayoutProof::STAGE_REDISBURSEMENT
            );
        }

        $committed = false;

        try {
            /** @var PayoutDispute $resolvedDispute */
            $resolvedDispute = DB::transaction(function () use (
                $actor,
                $dispute,
                $payout,
                $reimbursement,
                $outcome,
                $resolutionNotes,
                $differenceAmount,
                $preparedProof,
                $rawPath,
                $ipAddress,
                &$committed
            ): PayoutDispute {
                $lockedDispute = PayoutDispute::where('id', $dispute->id)->lockForUpdate()->firstOrFail();
                $lockedPayout = Payout::where('id', $payout->id)->lockForUpdate()->firstOrFail();

                if (!in_array((string) $lockedDispute->status, PayoutDispute::ACTIVE_STATUSES, true)) {
                    throw new ConflictHttpException("Dispute #{$lockedDispute->id} has already been resolved.");
                }

                if ((string) $lockedPayout->status !== Payout::STATUS_DISPUTED) {
                    throw new ConflictHttpException("Payout #{$lockedPayout->id} status changed concurrently.");
                }

                $now = now();
                $beforeState = [
                    'dispute' => $lockedDispute->toArray(),
                    'payout' => $lockedPayout->toArray(),
                    'status' => $lockedDispute->status,
                    'resolution_notes' => $lockedDispute->resolution_notes,
                    'difference_amount' => $lockedDispute->difference_amount,
                ];

                if ($outcome === PayoutDispute::STATUS_RESOLVED_REDISBURSED) {
                    /** @var array<string, mixed> $prepared */
                    $prepared = $preparedProof;
                    $this->payoutProofService->commitPreparedDisbursementProof(
                        actor: $actor,
                        prepared: $prepared,
                        rawPath: (string) $rawPath,
                        ipAddress: $ipAddress
                    );

                    $lockedPayout->update([
                        'timer_paused_at' => null,
                        'remaining_business_seconds' => null,
                        'day1_reminder_sent_at' => null,
                        'day3_reminder_sent_at' => null,
                    ]);
                } else {
                    $lockedPayout->update([
                        'status' => Payout::STATUS_CONFIRMED,
                        'confirmed_at' => $lockedPayout->confirmed_at ?? $now,
                        'acknowledged_at' => $lockedPayout->acknowledged_at ?? $now,
                        'timer_paused_at' => null,
                        'remaining_business_seconds' => null,
                    ]);
                }

                $lockedDispute->update([
                    'status' => $outcome,
                    'decided_by' => (int) $actor->id,
                    'resolution_notes' => $resolutionNotes,
                    'difference_amount' => $outcome === PayoutDispute::STATUS_RESOLVED_REDISBURSED ? $differenceAmount : null,
                    'decided_at' => $now,
                ]);

                if ($outcome !== PayoutDispute::STATUS_RESOLVED_REDISBURSED) {
                    $this->penaltyStrikeService->autoResolveStrikeForSource(
                        userId: (int) $reimbursement->user_id,
                        sourceModule: 'reimbursement',
                        sourceId: (int) $reimbursement->id,
                        actorId: (int) $actor->id,
                        sourceReference: $reimbursement->reference_no
                    );
                }

                $freshDispute = $lockedDispute->fresh();
                $freshPayout = $lockedPayout->fresh();

                $afterState = $freshDispute->toArray();
                $afterState['payout_id'] = $freshPayout->id;
                $afterState['dispute_id'] = $freshDispute->id;
                $afterState['payout_status'] = $freshPayout->status;
                $afterState['comment'] = $resolutionNotes;

                AuditLogService::log(
                    actorId: (int) $actor->id,
                    actorRole: (string) ($actor->role ?? 'finance'),
                    actionType: 'PAYOUT_DISPUTE_RESOLVED',
                    entityType: 'reimbursement',
                    entityId: (int) $reimbursement->id,
                    beforeState: $beforeState,
                    afterState: $afterState,
                    ipAddress: $ipAddress
                );

                NotificationService::notifyPayoutDisputeResolved(
                    userId: (int) $reimbursement->user_id,
                    reimbursementId: (int) $reimbursement->id,
                    referenceNo: (string) $reimbursement->reference_no,
                    outcome: $outcome,
                    resolutionNotes: $resolutionNotes,
                    amount: $freshPayout->amount,
                    payoutId: (int) $freshPayout->id,
                    disputeId: (int) $freshDispute->id,
                    differenceAmount: $outcome === PayoutDispute::STATUS_RESOLVED_REDISBURSED ? $differenceAmount : null
                );

                if ($outcome !== PayoutDispute::STATUS_RESOLVED_REDISBURSED) {
                    $reimbursementId = (int) $reimbursement->id;
                    DB::afterCommit(function () use ($reimbursementId): void {
                        $freshReimbursement = Reimbursement::find($reimbursementId);
                        if ($freshReimbursement) {
                            $this->reimbursementService->syncExternalStatusIfApplicable($freshReimbursement);
                        }
                    });
                }

                $committed = true;

                return $freshDispute;
            });
        } catch (\Throwable $e) {
            if (!$committed && $rawPath !== null) {
                $this->payoutProofService->removeRawProofFile($rawPath);
            }
            throw $e;
        }

        return $resolvedDispute->fresh(['payout.reimbursement', 'opener', 'initialProof', 'officialPdfProof', 'decider']);
    }

    /**
     * Admin reverts a dispute-closed confirmed payout back to disbursed with a fresh 3-business-day timer.
     */
    public function revertToDisbursed(
        User $actor,
        int $reimbursementId,
        string $reason,
        string $password,
        string $ipAddress,
        Request $requestContext
    ): Payout {
        if (!$this->canManageDisputes($actor)) {
            throw new AuthorizationException('Forbidden. You do not have permission to revert payouts.');
        }

        $reimbursement = Reimbursement::with('payout')->findOrFail($reimbursementId);

        if ((int) $reimbursement->user_id === (int) $actor->id) {
            throw new AuthorizationException('Forbidden. You cannot revert your own payout.');
        }

        $trimmedReason = trim($reason);
        if (mb_strlen($trimmedReason) < 10 || mb_strlen($trimmedReason) > 255) {
            throw ValidationException::withMessages([
                'reason' => ['A revert reason between 10 and 255 characters is required.'],
            ]);
        }

        $revertibleStatuses = [
            PayoutDispute::STATUS_RESOLVED_CONFIRMED,
            PayoutDispute::STATUS_RESOLVED_FEE_ONLY,
            PayoutDispute::STATUS_RESOLVED_TAMPERED,
        ];

        $payout = $reimbursement->payout;
        if ($reimbursement->status !== 'granted' || !$payout) {
            throw new ConflictHttpException("Reimbursement #{$reimbursement->id} does not have a granted payout.");
        }
        if ((string) $payout->status !== Payout::STATUS_CONFIRMED) {
            throw new ConflictHttpException("Only confirmed payouts closed via dispute resolution can be reverted to disbursed.");
        }
        if ($payout->activeDispute()->exists()) {
            throw new ConflictHttpException("Payout #{$payout->id} already has an active dispute.");
        }
        $preLatestDispute = PayoutDispute::where('payout_id', $payout->id)->latest('id')->first();
        if (!$preLatestDispute || !in_array((string) $preLatestDispute->status, $revertibleStatuses, true)) {
            throw new ConflictHttpException(
                "Only payouts closed via a confirmed, fee-only, or tampered dispute resolution can be reverted to disbursed."
            );
        }

        if (!PasswordVerificationService::verify($requestContext, $password)) {
            throw ValidationException::withMessages([
                'password' => ['Invalid password. Please try again.'],
            ]);
        }

        $revertedPayout = DB::transaction(function () use (
            $actor,
            $reimbursement,
            $trimmedReason,
            $ipAddress,
            $revertibleStatuses
        ): Payout {
            $lockedReimbursement = Reimbursement::where('id', $reimbursement->id)->lockForUpdate()->firstOrFail();
            $lockedPayout = Payout::where('reimbursement_id', $lockedReimbursement->id)->lockForUpdate()->first();

            if ($lockedReimbursement->status !== 'granted' || !$lockedPayout) {
                throw new ConflictHttpException("Reimbursement #{$lockedReimbursement->id} does not have a granted payout.");
            }

            if ((string) $lockedPayout->status !== Payout::STATUS_CONFIRMED) {
                throw new ConflictHttpException("Only confirmed payouts closed via dispute resolution can be reverted to disbursed.");
            }

            if ($lockedPayout->activeDispute()->exists()) {
                throw new ConflictHttpException("Payout #{$lockedPayout->id} already has an active dispute.");
            }

            $latestDispute = PayoutDispute::where('payout_id', $lockedPayout->id)
                ->latest('id')
                ->first();

            if (
                !$latestDispute
                || !in_array((string) $latestDispute->status, $revertibleStatuses, true)
            ) {
                throw new ConflictHttpException(
                    "Only payouts closed via a confirmed, fee-only, or tampered dispute resolution can be reverted to disbursed."
                );
            }

            $now = now();
            $freshDueAt = $this->businessDayCalculator->addBusinessDays($now->copy(), 3);
            $beforeState = $lockedPayout->toArray();

            $lockedPayout->update([
                'status' => Payout::STATUS_DISBURSED,
                'confirmed_at' => null,
                'acknowledged_at' => null,
                'response_due_at' => $freshDueAt,
                'timer_paused_at' => null,
                'remaining_business_seconds' => null,
                'day1_reminder_sent_at' => null,
                'day3_reminder_sent_at' => null,
            ]);

            $freshPayout = $lockedPayout->fresh();
            $afterState = $freshPayout->toArray();
            $afterState['payout_id'] = $freshPayout->id;
            $afterState['reverted_from_dispute_id'] = $latestDispute->id;
            $afterState['reverted_from_dispute_status'] = $latestDispute->status;
            $afterState['comment'] = $trimmedReason;

            AuditLogService::log(
                actorId: (int) $actor->id,
                actorRole: (string) ($actor->role ?? 'admin'),
                actionType: 'PAYOUT_REVERTED_TO_DISBURSED',
                entityType: 'reimbursement',
                entityId: (int) $lockedReimbursement->id,
                beforeState: $beforeState,
                afterState: $afterState,
                ipAddress: $ipAddress
            );

            NotificationService::notifyPayoutRevertedToDisbursed(
                userId: (int) $lockedReimbursement->user_id,
                reimbursementId: (int) $lockedReimbursement->id,
                referenceNo: (string) $lockedReimbursement->reference_no,
                amount: $freshPayout->amount,
                payoutId: (int) $freshPayout->id,
                disputeId: (int) $latestDispute->id,
                reason: $trimmedReason,
                dueAt: $freshDueAt
            );

            $targetReimbursementId = (int) $lockedReimbursement->id;
            DB::afterCommit(function () use ($targetReimbursementId): void {
                $freshClaim = Reimbursement::find($targetReimbursementId);
                if ($freshClaim) {
                    $this->reimbursementService->syncExternalStatusIfApplicable($freshClaim);
                }
            });

            return $freshPayout;
        });

        return $revertedPayout->fresh(['activeDispute', 'latestResolvedDispute', 'latestDisbursementProof']);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatCompanyProofForViewer(PayoutProof $proof, User $viewer, bool $canManage): array
    {
        if (!$canManage) {
            $url = !empty($proof->masked_file_path)
                ? $this->payoutProofService->getSignedProofUrl($proof, $viewer, false)
                : null;

            return [
                'id' => (int) $proof->id,
                'proof_stage' => $proof->proof_stage,
                'mime_type' => $this->resolveMaskedMimeType($proof),
                'visibility' => 'masked',
                'metadata_status' => $proof->metadata_status,
                'content_match_status' => $proof->content_match_status,
                'reference_number' => $proof->reference_number,
                'url' => $url,
                'created_at' => $proof->created_at?->toIso8601String(),
            ];
        }

        $url = !empty($proof->file_path)
            ? $this->payoutProofService->getSignedProofUrl($proof, $viewer, true)
            : null;

        return [
            'id' => (int) $proof->id,
            'proof_stage' => $proof->proof_stage,
            'mime_type' => $proof->mime_type,
            'visibility' => 'raw',
            'metadata_status' => $proof->metadata_status,
            'metadata_flags' => $proof->metadata_flags_json,
            'content_match_status' => $proof->content_match_status,
            'extracted_fields' => $proof->extracted_fields_json,
            'reference_number' => $proof->reference_number,
            'override_by' => $proof->override_by ? (int) $proof->override_by : null,
            'override_reason' => $proof->override_reason,
            'url' => $url,
            'created_at' => $proof->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatEmployeeProofForViewer(PayoutProof $proof): array
    {
        $url = !empty($proof->file_path)
            ? $this->payoutProofService->resolveStorageUrl($proof->file_path, 15)
            : null;

        return [
            'id' => (int) $proof->id,
            'proof_stage' => $proof->proof_stage,
            'uploader_role' => $proof->uploader_role,
            'mime_type' => $proof->mime_type,
            'metadata_status' => $proof->metadata_status,
            'metadata_flags' => $proof->metadata_flags_json,
            'content_match_status' => $proof->content_match_status,
            'extracted_fields' => $proof->extracted_fields_json,
            'url' => $url,
            'created_at' => $proof->created_at?->toIso8601String(),
        ];
    }

    private function resolveMaskedMimeType(PayoutProof $proof): string
    {
        if (is_string($proof->masked_file_path) && $proof->masked_file_path !== '') {
            $ext = strtolower(pathinfo($proof->masked_file_path, PATHINFO_EXTENSION));

            return match ($ext) {
                'pdf' => 'application/pdf',
                'png' => 'image/png',
                'jpg', 'jpeg' => 'image/jpeg',
                default => (string) $proof->mime_type,
            };
        }

        return (string) $proof->mime_type;
    }

    public function canManageDisputes(?User $actor): bool
    {
        if ($actor === null) {
            return false;
        }

        if ($this->isSuperAdminRole($actor) || $this->isFinanceManagerFallback($actor)) {
            return true;
        }

        if (Gate::has('serms.reimbursements.manage')) {
            return $actor->can('serms.reimbursements.manage');
        }

        return $actor->hasAdminPrivileges();
    }

    private function isFinanceManagerFallback(User $actor): bool
    {
        if (!$this->qualifiesForSegregationFallback($actor)) {
            return false;
        }

        $department = strtolower(trim((string) ($actor->department ?? '')));
        if (in_array($department, ['accounting', 'finance'], true)) {
            return true;
        }

        $role = strtolower(trim((string) ($actor->role ?? '')));

        return in_array($role, ['admin', 'approver', 'finance', 'accounting'], true)
            || str_contains($role, 'finance')
            || str_contains($role, 'accounting');
    }

    private function isOriginalDisburser(User $actor, Payout $payout, Reimbursement $reimbursement): bool
    {
        $grantedBy = trim((string) ($payout->granted_by ?? ''));
        $actorName = trim((string) ($actor->name ?? ''));
        if ($grantedBy !== '' && $actorName !== '' && strcasecmp($grantedBy, $actorName) === 0) {
            return true;
        }

        return AuditLog::query()
            ->where('entity_type', 'reimbursement')
            ->where('entity_id', (int) $reimbursement->id)
            ->whereIn('action_type', ['CLAIM_GRANTED', 'PAYOUT_PROOF_UPLOADED'])
            ->where('actor_id', (int) $actor->id)
            ->exists();
    }

    private function qualifiesForSegregationFallback(User $actor): bool
    {
        $grade = strtoupper(trim((string) ($actor->grade ?? '')));
        if (in_array($grade, ['L4', 'L5', 'EXEC'], true)) {
            return true;
        }
        if (preg_match('/^L(\d+)$/', $grade, $m) === 1 && (int) $m[1] >= 4) {
            return true;
        }

        $lowerGrade = strtolower($grade);
        if (
            str_contains($lowerGrade, 'manager')
            || str_contains($lowerGrade, 'super_admin')
            || str_contains($lowerGrade, 'superadmin')
            || str_contains($lowerGrade, 'super admin')
        ) {
            return true;
        }

        $role = strtolower(trim((string) ($actor->role ?? '')));

        return str_contains($role, 'manager') || $this->isSuperAdminRole($actor);
    }

    private function isSuperAdminRole(User $actor): bool
    {
        $role = strtolower(trim((string) ($actor->role ?? '')));
        $grade = strtolower(trim((string) ($actor->grade ?? '')));

        return str_contains($role, 'super_admin')
            || str_contains($role, 'superadmin')
            || str_contains($role, 'super admin')
            || str_contains($grade, 'super_admin')
            || str_contains($grade, 'superadmin')
            || str_contains($grade, 'super admin');
    }
}
