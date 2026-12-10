<?php

namespace App\Modules\CashAdvances\Services;

use App\Modules\AuditLogs\Models\AuditLog;
use App\Modules\AuditLogs\Services\AuditLogService;
use App\Modules\CashAdvances\Jobs\UpdatePrsCashAdvanceStatusJob;
use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\CashAdvances\Models\CashAdvanceDisbursement;
use App\Modules\CashAdvances\Models\CashAdvanceStatusHistory;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Penalties\Services\PenaltyStrikeService;
use App\Modules\Reimbursements\Models\PayoutDispute;
use App\Modules\Reimbursements\Models\PayoutProof;
use App\Modules\Reimbursements\Services\PayoutProofService;
use App\Modules\Shared\Services\PasswordVerificationService;
use App\Modules\Users\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * "Funds Not Received" dispute workflow for Cash Advances, mirroring the
 * reimbursement PayoutDisputeService. Cash advances have no Payout row:
 * the dispute lives on payout_disputes.cash_advance_id and resolution
 * outcomes move the advance between disbursed/disputed (employee signature
 * acknowledgement remains the employee's action).
 */
class CashAdvanceDisputeService
{
    public function __construct(
        protected PayoutProofService $payoutProofService,
        protected PenaltyStrikeService $penaltyStrikeService
    ) {}

    /**
     * Employee opens a dispute from disbursed (unsigned) status only.
     */
    public function openDispute(
        User $actor,
        int $advanceId,
        UploadedFile $proofFile,
        string $reason,
        string $ipAddress,
        string $reasonCategory = PayoutDispute::REASON_NOT_CREDITED,
        ?float $actualAmountReceived = null
    ): PayoutDispute {
        $advance = CashAdvance::with('disbursement')->findOrFail($advanceId);

        if ((int) $advance->user_id !== (int) $actor->id) {
            throw new AuthorizationException('Forbidden. You do not own this cash advance.');
        }

        if ($advance->status !== 'disbursed' || !$advance->disbursement || $advance->acknowledged_at !== null) {
            throw new ConflictHttpException("Cash Advance #{$advance->id} cannot be disputed while in '{$advance->status}' status.");
        }

        if ($this->activeDisputeFor($advance->id) !== null) {
            throw new ConflictHttpException("Cash Advance #{$advance->id} already has an active dispute.");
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
            $expectedAmount = round((float) $advance->amount, 2);
            if ($actualAmountReceived === null || $actualAmountReceived < 0.0 || round($actualAmountReceived, 2) >= $expectedAmount) {
                throw ValidationException::withMessages([
                    'actual_amount_received' => [
                        'Actual amount received must be at least PHP 0.00 and less than the expected cash advance amount (' . NotificationService::formatPhp($expectedAmount) . ').',
                    ],
                ]);
            }
            $normalizedActualAmount = round($actualAmountReceived, 2);
            $shortfallAmount = round(max(0.0, $expectedAmount - $normalizedActualAmount), 2);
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
            reimbursementId: 0,
            payoutId: 0,
            file: $proofFile,
            proofStage: PayoutProof::STAGE_DISPUTE_INITIAL,
            ipAddress: $ipAddress,
            cashAdvanceId: (int) $advance->id
        );

        // payoutId path segment is only an organisational prefix for cash advances.
        $rawPath = $this->payoutProofService->uploadRawProofBytes(
            payoutId: (int) $advance->id,
            reimbursementId: 0,
            normalizedMime: $normalizedMime,
            binaryContent: $binaryContent,
            proofStage: PayoutProof::STAGE_DISPUTE_INITIAL
        );

        $committed = false;

        try {
            /** @var PayoutDispute $dispute */
            $dispute = DB::transaction(function () use (
                $actor,
                $advance,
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
                $lockedAdvance = CashAdvance::where('id', $advance->id)->lockForUpdate()->firstOrFail();

                if ($lockedAdvance->status !== 'disbursed' || $lockedAdvance->acknowledged_at !== null) {
                    throw new ConflictHttpException("Cash Advance #{$lockedAdvance->id} cannot be disputed while in '{$lockedAdvance->status}' status.");
                }

                if (PayoutDispute::where('cash_advance_id', $lockedAdvance->id)
                    ->whereIn('status', PayoutDispute::ACTIVE_STATUSES)
                    ->exists()) {
                    throw new ConflictHttpException("Cash Advance #{$lockedAdvance->id} already has an active dispute.");
                }

                $initialProof = PayoutProof::create([
                    'cash_advance_id' => $lockedAdvance->id,
                    'payout_id' => null,
                    'reimbursement_id' => null,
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
                    'cash_advance_id' => $lockedAdvance->id,
                    'payout_id' => null,
                    'opened_by' => (int) $actor->id,
                    'initial_proof_id' => $initialProof->id,
                    'reason_category' => $normalizedCategory,
                    'actual_amount_received' => $normalizedActualAmount,
                    'reason' => $storedReason,
                    'status' => PayoutDispute::STATUS_OPEN,
                ]);

                $beforeState = ['status' => 'disbursed'];

                $lockedAdvance->update(['status' => 'disputed']);
                $this->recordStatusHistory($lockedAdvance, 'disbursed', 'disputed', (int) $actor->id);

                $afterState = [
                    'status' => 'disputed',
                    'cash_advance_id' => (int) $lockedAdvance->id,
                    'dispute_id' => $dispute->id,
                    'initial_proof_id' => $initialProof->id,
                    'reason_category' => $normalizedCategory,
                    'reason_category_label' => $categoryLabel,
                    'comment' => $auditComment,
                ];
                if ($normalizedActualAmount !== null) {
                    $afterState['actual_amount_received'] = number_format($normalizedActualAmount, 2, '.', '');
                    $afterState['shortfall_amount'] = number_format((float) $shortfallAmount, 2, '.', '');
                }

                AuditLogService::log(
                    actorId: (int) $actor->id,
                    actorRole: (string) ($actor->role ?? 'employee'),
                    actionType: 'CASH_ADVANCE_DISPUTE_OPENED',
                    entityType: 'cash_advance',
                    entityId: (int) $lockedAdvance->id,
                    beforeState: $beforeState,
                    afterState: $afterState,
                    ipAddress: $ipAddress
                );

                NotificationService::notifyUser(
                    userId: (int) $actor->id,
                    type: 'cash_advance_dispute_opened',
                    module: 'Cash Advance',
                    title: 'Cash Advance Dispute Submitted',
                    message: "Your Funds Not Received dispute for cash advance {$lockedAdvance->reference_no} ({$categoryLabel}) was submitted and is under Finance review. Your signing clock is paused while disputed.",
                    recordLink: "/cash-advances?view={$lockedAdvance->id}",
                    recordType: 'cash_advance',
                    recordId: (int) $lockedAdvance->id
                );
                NotificationService::notifyAdmins(
                    type: 'cash_advance_dispute_opened',
                    module: 'Cash Advance',
                    title: 'Cash Advance Funds Not Received Dispute',
                    message: "{$actor->name} reported funds not received for cash advance {$lockedAdvance->reference_no} ({$categoryLabel}).",
                    recordLink: "/cash-advances?view={$lockedAdvance->id}",
                    recordType: 'cash_advance',
                    recordId: (int) $lockedAdvance->id,
                    excludeUserId: (int) $actor->id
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

        $this->dispatchPrsStatusUpdate($advance->fresh());

        return $dispute->fresh(['cashAdvance.requester', 'cashAdvance.disbursement', 'opener', 'initialProof', 'officialPdfProof', 'decider']);
    }

    /**
     * Role-scoped dispute comparison payload (company proof vs employee proofs).
     *
     * @return array<string, mixed>
     */
    public function showDispute(User $viewer, int $disputeId, bool $canManage): array
    {
        $dispute = PayoutDispute::with([
            'cashAdvance.requester',
            'cashAdvance.disbursement.payoutProof',
            'opener',
            'initialProof',
            'officialPdfProof',
            'decider',
        ])->findOrFail($disputeId);

        $advance = $dispute->cashAdvance;
        $isOwner = $advance && (int) $advance->user_id === (int) $viewer->id;

        if (!$canManage && !$isOwner) {
            throw new AuthorizationException('Forbidden. You do not have permission to view this cash advance dispute.');
        }

        $disbursement = $advance?->disbursement;
        $companyProof = $disbursement?->payoutProof;
        $companyProofPayload = $companyProof
            ? $this->formatCompanyProofForViewer($companyProof, $canManage)
            : null;

        $segregationBlocked = false;
        $segregationReason = null;
        if ($canManage && $advance) {
            if ((int) $advance->user_id === (int) $viewer->id) {
                $segregationBlocked = true;
                $segregationReason = 'You cannot resolve a dispute on your own cash advance.';
            } elseif (
                $this->isOriginalDisburser($viewer, $advance, $disbursement)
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
            && $advance
        ) {
            $shortfallAmount = number_format(
                max(0.0, round((float) $advance->amount - (float) $dispute->actual_amount_received, 2)),
                2,
                '.',
                ''
            );
        }

        return [
            'id' => (int) $dispute->id,
            'payout_id' => null,
            'cash_advance_id' => $advance ? (int) $advance->id : (int) $dispute->cash_advance_id,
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
            'payout' => $advance ? [
                'id' => $disbursement ? (int) $disbursement->id : (int) $advance->id,
                'cash_advance_id' => (int) $advance->id,
                'reimbursement_id' => null,
                'status' => $advance->status,
                'payout_method' => $disbursement?->payout_method ?: $disbursement?->channel ?: $advance->payout_method,
                'amount' => $advance->amount,
                'granted_by' => $disbursement?->granted_by,
                'granted_at' => $disbursement?->created_at?->toIso8601String(),
                'disbursed_at' => $disbursement?->created_at?->toIso8601String() ?? $disbursement?->disbursement_date?->toIso8601String(),
                'confirmed_at' => $advance->acknowledged_at?->toIso8601String(),
            ] : null,
            'cash_advance' => $advance ? [
                'id' => (int) $advance->id,
                'reference_no' => $advance->reference_no,
                'purpose' => $advance->purpose,
                'amount' => $advance->amount,
                'status' => $advance->status,
                'payout_method' => $advance->payout_method,
                'payout_provider' => $advance->payout_provider,
                'payout_account_name' => $advance->payout_account_name,
                'payout_account_last4' => $advance->payout_account_last4,
                'employee_name' => $advance->requester?->name,
            ] : null,
            'company_proof' => $companyProofPayload,
            'initial_proof' => $dispute->initialProof ? $this->formatEmployeeProofForViewer($dispute->initialProof) : null,
            'official_pdf_proof' => $dispute->officialPdfProof ? $this->formatEmployeeProofForViewer($dispute->officialPdfProof) : null,
            'can_resolve' => $canManage
                && in_array((string) $dispute->status, PayoutDispute::ACTIVE_STATUSES, true)
                && !$segregationBlocked,
            'segregation_blocked_reason' => $segregationReason,
        ];
    }

    /**
     * Finance requests an official bank or e-wallet statement PDF from the employee.
     */
    public function requestOfficialPdf(User $actor, int $disputeId, ?string $note, string $ipAddress): PayoutDispute
    {
        if (!$this->canManageDisputes($actor)) {
            throw new AuthorizationException('Forbidden. You do not have permission to manage cash advance disputes.');
        }

        $cleanNote = $note !== null ? trim($note) : null;
        if ($cleanNote === '') {
            $cleanNote = null;
        }

        $dispute = DB::transaction(function () use ($actor, $disputeId, $cleanNote, $ipAddress): PayoutDispute {
            $lockedDispute = PayoutDispute::where('id', $disputeId)->lockForUpdate()->firstOrFail();
            $advance = CashAdvance::where('id', $lockedDispute->cash_advance_id)->lockForUpdate()->firstOrFail();

            if ((int) $advance->user_id === (int) $actor->id) {
                throw new AuthorizationException('Forbidden. You cannot manage a dispute on your own cash advance.');
            }

            if ($advance->status !== 'disputed') {
                throw new ConflictHttpException("Cash Advance #{$advance->id} is no longer in 'disputed' status.");
            }

            if ((string) $lockedDispute->status !== PayoutDispute::STATUS_OPEN) {
                throw new ConflictHttpException("Dispute #{$lockedDispute->id} cannot request an official PDF while in '{$lockedDispute->status}' status.");
            }

            $beforeDispute = $lockedDispute->toArray();

            $lockedDispute->update(['status' => PayoutDispute::STATUS_AWAITING_OFFICIAL_PDF]);

            $afterDispute = $lockedDispute->fresh()->toArray();
            $afterDispute['cash_advance_id'] = (int) $advance->id;
            $afterDispute['dispute_id'] = $lockedDispute->id;
            if ($cleanNote !== null) {
                $afterDispute['comment'] = $cleanNote;
            }

            AuditLogService::log(
                actorId: (int) $actor->id,
                actorRole: (string) ($actor->role ?? 'finance'),
                actionType: 'CASH_ADVANCE_DISPUTE_PDF_REQUESTED',
                entityType: 'cash_advance',
                entityId: (int) $advance->id,
                beforeState: $beforeDispute,
                afterState: $afterDispute,
                ipAddress: $ipAddress
            );

            NotificationService::notifyUser(
                userId: (int) $advance->user_id,
                type: 'cash_advance_dispute_awaiting_pdf',
                module: 'Cash Advance',
                title: 'Official Statement PDF Requested',
                message: "Finance requested an official bank/e-wallet statement PDF for your disputed cash advance {$advance->reference_no}." . ($cleanNote !== null ? " Note: {$cleanNote}" : ''),
                recordLink: "/cash-advances?view={$advance->id}",
                recordType: 'cash_advance',
                recordId: (int) $advance->id
            );

            return $lockedDispute;
        });

        return $dispute->fresh(['cashAdvance.requester', 'cashAdvance.disbursement', 'opener', 'initialProof', 'officialPdfProof', 'decider']);
    }

    /**
     * Employee uploads an unedited official bank/e-wallet statement PDF.
     */
    public function uploadOfficialStatement(User $actor, int $disputeId, UploadedFile $file, string $ipAddress): PayoutDispute
    {
        $dispute = PayoutDispute::with('cashAdvance')->findOrFail($disputeId);
        $advance = $dispute->cashAdvance;

        if (!$advance) {
            throw new ConflictHttpException("Dispute #{$dispute->id} is missing its linked cash advance.");
        }

        if ((int) $advance->user_id !== (int) $actor->id) {
            throw new AuthorizationException('Forbidden. Only the advance owner can upload the official statement PDF.');
        }

        if ($advance->status !== 'disputed') {
            throw new ConflictHttpException("Cash Advance #{$advance->id} is currently '{$advance->status}' and cannot accept a dispute statement.");
        }

        if (!in_array((string) $dispute->status, PayoutDispute::ACTIVE_STATUSES, true)) {
            throw new ConflictHttpException("Dispute #{$dispute->id} is already resolved.");
        }

        [$binaryContent, $normalizedMime, $scan] = $this->payoutProofService->readAndScanProofFile(
            actor: $actor,
            reimbursementId: 0,
            payoutId: 0,
            file: $file,
            proofStage: PayoutProof::STAGE_DISPUTE_OFFICIAL_PDF,
            ipAddress: $ipAddress,
            requirePassedPdf: true,
            cashAdvanceId: (int) $advance->id
        );

        $extractedFields = $this->payoutProofService->extractOptionalPdfFields($binaryContent, $normalizedMime);

        $rawPath = $this->payoutProofService->uploadRawProofBytes(
            payoutId: (int) $advance->id,
            reimbursementId: 0,
            normalizedMime: $normalizedMime,
            binaryContent: $binaryContent,
            proofStage: PayoutProof::STAGE_DISPUTE_OFFICIAL_PDF
        );

        $committed = false;

        try {
            $updatedDispute = DB::transaction(function () use ($actor, $dispute, $advance, $rawPath, $normalizedMime, $scan, $extractedFields, $ipAddress, &$committed): PayoutDispute {
                $lockedDispute = PayoutDispute::where('id', $dispute->id)->lockForUpdate()->firstOrFail();
                $lockedAdvance = CashAdvance::where('id', $advance->id)->lockForUpdate()->firstOrFail();

                if ($lockedAdvance->status !== 'disputed') {
                    throw new ConflictHttpException("Cash Advance #{$lockedAdvance->id} status changed concurrently.");
                }

                if (!in_array((string) $lockedDispute->status, PayoutDispute::ACTIVE_STATUSES, true)) {
                    throw new ConflictHttpException("Dispute #{$lockedDispute->id} is already resolved.");
                }

                $beforeDispute = $lockedDispute->toArray();

                $officialProof = PayoutProof::create([
                    'cash_advance_id' => $lockedAdvance->id,
                    'payout_id' => null,
                    'reimbursement_id' => null,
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
                $afterDispute['cash_advance_id'] = (int) $lockedAdvance->id;
                $afterDispute['dispute_id'] = $lockedDispute->id;
                $afterDispute['official_pdf_proof_id'] = $officialProof->id;

                AuditLogService::log(
                    actorId: (int) $actor->id,
                    actorRole: (string) ($actor->role ?? 'employee'),
                    actionType: 'CASH_ADVANCE_DISPUTE_PDF_UPLOADED',
                    entityType: 'cash_advance',
                    entityId: (int) $lockedAdvance->id,
                    beforeState: $beforeDispute,
                    afterState: $afterDispute,
                    ipAddress: $ipAddress
                );

                $formattedAmount = NotificationService::formatPhp($lockedAdvance->amount);
                NotificationService::notifyAdmins(
                    type: 'cash_advance_dispute_official_pdf_uploaded',
                    module: 'Cash Advance',
                    title: 'Official Statement PDF Uploaded for Cash Advance Dispute',
                    message: "{$actor->name} uploaded an official bank/e-wallet statement PDF for disputed cash advance {$lockedAdvance->reference_no} ({$formattedAmount}).",
                    recordLink: "/cash-advances?view={$lockedAdvance->id}",
                    recordType: 'cash_advance',
                    recordId: (int) $lockedAdvance->id,
                    metadata: [
                        'amount' => $formattedAmount,
                        'status' => 'Open',
                        'cash_advance_id' => (int) $lockedAdvance->id,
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

        return $updatedDispute->fresh(['cashAdvance.requester', 'cashAdvance.disbursement', 'opener', 'initialProof', 'officialPdfProof', 'decider']);
    }

    /**
     * Finance resolves an active cash advance dispute with segregation of duties,
     * password re-verification, and the official-PDF gate for re-disbursements.
     *
     * @param  array<string, mixed>  $data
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
            throw new AuthorizationException('Forbidden. You do not have permission to resolve cash advance disputes.');
        }

        $dispute = PayoutDispute::with(['cashAdvance.disbursement', 'officialPdfProof'])->findOrFail($disputeId);
        $advance = $dispute->cashAdvance;
        $disbursement = $advance?->disbursement;

        if (!$advance || !$disbursement) {
            throw new ConflictHttpException("Dispute #{$dispute->id} is missing its linked cash advance or disbursement.");
        }

        if ((int) $advance->user_id === (int) $actor->id) {
            throw new AuthorizationException('Forbidden. Self-resolution of your own cash advance dispute is prohibited.');
        }

        if (
            $this->isOriginalDisburser($actor, $advance, $disbursement)
            && !$this->qualifiesForSegregationFallback($actor)
        ) {
            throw new AuthorizationException(
                'Forbidden. Segregation of duties prohibits the original disburser from resolving this dispute without Finance Manager (L4+) or Super Admin authority.'
            );
        }

        if (!in_array((string) $dispute->status, PayoutDispute::ACTIVE_STATUSES, true)) {
            throw new ConflictHttpException("Dispute #{$dispute->id} has already been resolved.");
        }

        if ($advance->status !== 'disputed') {
            throw new ConflictHttpException("Cash Advance #{$advance->id} cannot be resolved while in '{$advance->status}' status.");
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

            $advanceAmount = round((float) $advance->amount, 2);
            $rawDiff = $data['difference_amount'] ?? null;
            if ($rawDiff !== null && $rawDiff !== '') {
                if (!is_numeric($rawDiff)) {
                    throw ValidationException::withMessages([
                        'difference_amount' => ['Difference amount must be a valid monetary value.'],
                    ]);
                }
                $differenceAmount = round((float) $rawDiff, 2);
                if ($differenceAmount <= 0.0 || $differenceAmount > $advanceAmount) {
                    throw ValidationException::withMessages([
                        'difference_amount' => ['Difference amount must be greater than PHP 0.00 and at most the cash advance amount.'],
                    ]);
                }
            } else {
                if ($advanceAmount <= 0.0) {
                    throw ValidationException::withMessages([
                        'difference_amount' => ['Re-disbursement amount must be greater than PHP 0.00.'],
                    ]);
                }
                $differenceAmount = $advanceAmount;
            }

            $preparedProof = $this->payoutProofService->prepareCashAdvanceRedisbursementProof(
                actor: $actor,
                advance: $advance,
                file: $proofFile,
                ipAddress: $ipAddress,
                expectedAmount: $differenceAmount
            );

            $rawPath = $this->payoutProofService->uploadRawProofBytes(
                payoutId: (int) $advance->id,
                reimbursementId: 0,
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
                $advance,
                $outcome,
                $resolutionNotes,
                $differenceAmount,
                $preparedProof,
                $rawPath,
                $ipAddress,
                &$committed
            ): PayoutDispute {
                $lockedDispute = PayoutDispute::where('id', $dispute->id)->lockForUpdate()->firstOrFail();
                $lockedAdvance = CashAdvance::where('id', $advance->id)->lockForUpdate()->firstOrFail();
                $lockedDisbursement = CashAdvanceDisbursement::where('cash_advance_id', $lockedAdvance->id)->lockForUpdate()->firstOrFail();

                if (!in_array((string) $lockedDispute->status, PayoutDispute::ACTIVE_STATUSES, true)) {
                    throw new ConflictHttpException("Dispute #{$lockedDispute->id} has already been resolved.");
                }

                if ($lockedAdvance->status !== 'disputed') {
                    throw new ConflictHttpException("Cash Advance #{$lockedAdvance->id} status changed concurrently.");
                }

                $now = now();
                $beforeState = [
                    'dispute' => $lockedDispute->toArray(),
                    'status' => 'disputed',
                ];

                $redisbursementProofId = null;
                $redisbursementPending = false;

                if ($outcome === PayoutDispute::STATUS_RESOLVED_REDISBURSED) {
                    $proof = PayoutProof::create([
                        'cash_advance_id' => $lockedAdvance->id,
                        'payout_id' => null,
                        'reimbursement_id' => null,
                        'uploaded_by' => (int) $actor->id,
                        'uploader_role' => PayoutProof::ROLE_FINANCE,
                        'proof_stage' => PayoutProof::STAGE_REDISBURSEMENT,
                        'file_path' => (string) $rawPath,
                        'mime_type' => $preparedProof['normalized_mime'],
                        'file_hash' => $preparedProof['scan']['file_hash'],
                        'reference_number' => $preparedProof['reference_number'],
                        'metadata_status' => $preparedProof['scan']['status'],
                        'metadata_flags_json' => $preparedProof['scan']['flags'],
                        'content_match_status' => $preparedProof['content_match_status'],
                        'extracted_fields_json' => $preparedProof['extracted_fields'],
                    ]);
                    $redisbursementProofId = (int) $proof->id;

                    if ($preparedProof['content_match_status'] === PayoutProof::MATCH_PASSED) {
                        $redisburseProofId = (int) $proof->id;
                        DB::afterCommit(static fn () => \App\Modules\CashAdvances\Jobs\GenerateCashAdvanceMaskedProofJob::dispatch($redisburseProofId));
                        $this->applyRedisburseToDisbursement($lockedAdvance, $lockedDisbursement, $proof, (int) $actor->id, $now);
                        $lockedAdvance->update(['status' => 'disbursed']);
                        $this->recordStatusHistory($lockedAdvance, 'disputed', 'disbursed', (int) $actor->id);
                        $this->penaltyStrikeService->autoResolveStrikeForSource(
                            userId: (int) $lockedAdvance->user_id,
                            sourceModule: 'cash_advance',
                            sourceId: (int) $lockedAdvance->id,
                            actorId: (int) $actor->id,
                            sourceReference: $lockedAdvance->reference_no
                        );
                    } else {
                        // Async OCR pending: advance stays disputed until the callback applies the re-disbursement.
                        $redisbursementPending = true;
                        $proofId = (int) $proof->id;
                        DB::afterCommit(static fn () => \App\Modules\Reimbursements\Jobs\DispatchPayoutProofToAiService::dispatch($proofId));
                    }
                } else {
                    // Employee was paid (or claim invalid): back to disbursed, awaiting employee signature.
                    $lockedAdvance->update(['status' => 'disbursed']);
                    $this->recordStatusHistory($lockedAdvance, 'disputed', 'disbursed', (int) $actor->id);
                }

                $lockedDispute->update([
                    'status' => $outcome,
                    'decided_by' => (int) $actor->id,
                    'resolution_notes' => $resolutionNotes,
                    'difference_amount' => $outcome === PayoutDispute::STATUS_RESOLVED_REDISBURSED ? $differenceAmount : null,
                    'decided_at' => $now,
                ]);

                $afterState = $lockedDispute->fresh()->toArray();
                $afterState['cash_advance_id'] = (int) $lockedAdvance->id;
                $afterState['dispute_id'] = $lockedDispute->id;
                $afterState['advance_status'] = $lockedAdvance->fresh()->status;
                $afterState['comment'] = $resolutionNotes;
                if ($redisbursementProofId !== null) {
                    $afterState['payout_proof_id'] = $redisbursementProofId;
                    $afterState['redisbursement_pending'] = $redisbursementPending;
                }

                AuditLogService::log(
                    actorId: (int) $actor->id,
                    actorRole: (string) ($actor->role ?? 'finance'),
                    actionType: 'CASH_ADVANCE_DISPUTE_RESOLVED',
                    entityType: 'cash_advance',
                    entityId: (int) $lockedAdvance->id,
                    beforeState: $beforeState,
                    afterState: $afterState,
                    ipAddress: $ipAddress
                );

                $outcomeLabel = match ($outcome) {
                    PayoutDispute::STATUS_RESOLVED_REDISBURSED => 're-disbursed',
                    PayoutDispute::STATUS_RESOLVED_FEE_ONLY => 'closed as fee-only',
                    PayoutDispute::STATUS_RESOLVED_CONFIRMED => 'confirmed received',
                    default => 'rejected as tampered',
                };
                NotificationService::notifyUser(
                    userId: (int) $lockedAdvance->user_id,
                    type: 'cash_advance_dispute_resolved',
                    module: 'Cash Advance',
                    title: 'Cash Advance Dispute Resolved',
                    message: "Your cash advance dispute for {$lockedAdvance->reference_no} was {$outcomeLabel}. Resolution: {$resolutionNotes}"
                        . ($outcome === PayoutDispute::STATUS_RESOLVED_REDISBURSED && $differenceAmount !== null
                            ? ' Re-disbursed amount: ' . NotificationService::formatPhp($differenceAmount) . '.'
                            : ''),
                    recordLink: "/cash-advances?view={$lockedAdvance->id}",
                    recordType: 'cash_advance',
                    recordId: (int) $lockedAdvance->id
                );

                $committed = true;

                return $lockedDispute;
            });
        } catch (\Throwable $e) {
            if (!$committed && $rawPath !== null) {
                $this->payoutProofService->removeRawProofFile($rawPath);
            }
            throw $e;
        }

        if ($outcome !== PayoutDispute::STATUS_RESOLVED_REDISBURSED || $preparedProof['content_match_status'] === PayoutProof::MATCH_PASSED) {
            $this->dispatchPrsStatusUpdate($advance->fresh());
        }

        return $resolvedDispute->fresh(['cashAdvance.requester', 'cashAdvance.disbursement', 'opener', 'initialProof', 'officialPdfProof', 'decider']);
    }

    /**
     * Apply a verified (sync PDF or async OCR) re-disbursement to the existing
     * disbursement row and return the advance to disbursed (awaiting signature).
     */
    public function applyVerifiedCashAdvanceRedisburse(PayoutProof $proof): void
    {
        DB::transaction(function () use ($proof) {
            $advance = CashAdvance::where('id', $proof->cash_advance_id)->lockForUpdate()->first();
            if (!$advance || $advance->status !== 'disputed') {
                return;
            }

            $disbursement = CashAdvanceDisbursement::where('cash_advance_id', $advance->id)->lockForUpdate()->first();
            if (!$disbursement) {
                return;
            }

            $uploaderId = (int) $proof->uploaded_by;
            $uploader = User::find($uploaderId);
            $this->applyRedisburseToDisbursement($advance, $disbursement, $proof, $uploaderId, now(), $uploader?->name);

            $advance->update(['status' => 'disbursed']);
            $this->recordStatusHistory($advance, 'disputed', 'disbursed', $uploaderId);

            $this->penaltyStrikeService->autoResolveStrikeForSource(
                userId: (int) $advance->user_id,
                sourceModule: 'cash_advance',
                sourceId: (int) $advance->id,
                actorId: $uploaderId,
                sourceReference: $advance->reference_no
            );

            $dispute = PayoutDispute::where('cash_advance_id', $advance->id)
                ->where('status', PayoutDispute::STATUS_RESOLVED_REDISBURSED)
                ->latest('id')
                ->first();

            $freshDisbursement = $disbursement->fresh();
            AuditLogService::log(
                actorId: $uploaderId,
                actorRole: (string) ($uploader?->role ?? 'finance'),
                actionType: 'CASH_ADVANCE_DISBURSED',
                entityType: 'cash_advance',
                entityId: (int) $advance->id,
                beforeState: ['status' => 'disputed'],
                afterState: [
                    'status' => 'disbursed',
                    'channel' => $freshDisbursement->channel,
                    'reference' => $freshDisbursement->reference_number,
                    'payout_method' => $freshDisbursement->payout_method,
                    'payout_method_other' => $freshDisbursement->payout_method_other,
                    'payout_proof_id' => (int) $proof->id,
                    'dispute_id' => $dispute?->id,
                    'granted_by' => $freshDisbursement->granted_by,
                ],
                ipAddress: request()?->ip() ?? '127.0.0.1'
            );

            NotificationService::notifyUser(
                userId: (int) $advance->user_id,
                type: 'cash_advance_disbursed',
                module: 'Cash Advance',
                title: 'Cash Advance Re-Disbursed',
                message: "Your disputed cash advance {$advance->reference_no} was re-disbursed (Ref: {$freshDisbursement->reference_number}). Please sign to acknowledge receipt.",
                recordLink: "/cash-advances?view={$advance->id}",
                recordType: 'cash_advance',
                recordId: (int) $advance->id
            );

            $this->dispatchPrsStatusUpdate($advance->fresh());
        });
    }

    /**
     * Reopen the dispute when its re-disbursement proof fails verification.
     * Called from the async OCR callback paths (inside their transactions).
     */
    public function reopenDisputeAfterFailedRedisburseProof(PayoutProof $proof, string $reason): void
    {
        $dispute = PayoutDispute::where('cash_advance_id', $proof->cash_advance_id)
            ->where('status', PayoutDispute::STATUS_RESOLVED_REDISBURSED)
            ->latest('id')
            ->first();

        if (!$dispute) {
            return;
        }

        $dispute->update([
            'status' => PayoutDispute::STATUS_OPEN,
            'decided_by' => null,
            'resolution_notes' => null,
            'difference_amount' => null,
            'decided_at' => null,
        ]);

        $advance = CashAdvance::find($proof->cash_advance_id);

        AuditLogService::log(
            actorId: 0,
            actorRole: 'system',
            actionType: 'CASH_ADVANCE_DISPUTE_REOPENED',
            entityType: 'cash_advance',
            entityId: (int) $proof->cash_advance_id,
            beforeState: ['status' => PayoutDispute::STATUS_RESOLVED_REDISBURSED],
            afterState: [
                'status' => PayoutDispute::STATUS_OPEN,
                'dispute_id' => $dispute->id,
                'payout_proof_id' => (int) $proof->id,
                'comment' => $reason,
            ],
            ipAddress: request()?->ip() ?? '127.0.0.1'
        );

        if ($advance) {
            NotificationService::notifyAdmins(
                type: 'cash_advance_dispute_reopened',
                module: 'Cash Advance',
                title: 'Cash Advance Dispute Reopened',
                message: "Re-disbursement proof verification failed for disputed cash advance {$advance->reference_no}; the dispute was reopened for another resolution attempt. Reason: {$reason}",
                recordLink: "/cash-advances?view={$advance->id}",
                recordType: 'cash_advance',
                recordId: (int) $advance->id,
                excludeUserId: (int) $proof->uploaded_by
            );
        }
    }

    public function canManageDisputes(?User $actor): bool
    {
        if ($actor === null) {
            return false;
        }

        if ($this->isSuperAdminRole($actor) || $this->isFinanceManagerFallback($actor)) {
            return true;
        }

        if (Gate::has('serms.cash_advances.manage')) {
            return $actor->can('serms.cash_advances.manage');
        }

        return $actor->hasAdminPrivileges();
    }

    private function activeDisputeFor(int $advanceId): ?PayoutDispute
    {
        return PayoutDispute::where('cash_advance_id', $advanceId)
            ->whereIn('status', PayoutDispute::ACTIVE_STATUSES)
            ->latest('id')
            ->first();
    }

    private function applyRedisburseToDisbursement(CashAdvance $advance, CashAdvanceDisbursement $disbursement, PayoutProof $proof, int $actorId, $now, ?string $grantedByName = null): void
    {
        $reference = trim((string) ($proof->reference_number ?? ''));
        $disbursement->update([
            'disbursed_by_id' => $actorId,
            'granted_by' => $grantedByName ?? User::find($actorId)?->name ?? $disbursement->granted_by,
            'disbursement_date' => $now->toDateString(),
            'reference_number' => $reference !== '' ? $reference : $disbursement->reference_number,
            'payout_proof_id' => (int) $proof->id,
        ]);
    }

    private function recordStatusHistory(CashAdvance $advance, string $fromStatus, string $toStatus, int $actorId): void
    {
        CashAdvanceStatusHistory::create([
            'cash_advance_id' => $advance->id,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'changed_by' => $actorId,
        ]);
    }

    private function dispatchPrsStatusUpdate(CashAdvance $advance): void
    {
        if ($advance->source_system !== 'prs' && empty($advance->itinerary_id)) {
            return;
        }

        $advanceId = (int) $advance->id;
        $itineraryId = $advance->itinerary_id ? (int) $advance->itinerary_id : null;
        $status = (string) $advance->status;

        DB::afterCommit(function () use ($advanceId, $itineraryId, $status) {
            UpdatePrsCashAdvanceStatusJob::dispatch(
                cashAdvanceId: $advanceId,
                itineraryId: $itineraryId,
                status: $status,
            );
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function formatCompanyProofForViewer(PayoutProof $proof, bool $canManage): array
    {
        if (!$canManage) {
            // Cash advance disbursements have no masked-copy job; never expose the raw company file to employees.
            $maskedUrl = !empty($proof->masked_file_path)
                ? $this->payoutProofService->resolveStorageUrl($proof->masked_file_path, 15)
                : null;

            return [
                'id' => (int) $proof->id,
                'proof_stage' => $proof->proof_stage,
                'mime_type' => $this->resolveMaskedMimeType($proof),
                'visibility' => 'masked',
                'metadata_status' => $proof->metadata_status,
                'content_match_status' => $proof->content_match_status,
                'reference_number' => $proof->reference_number,
                'url' => $maskedUrl,
                'created_at' => $proof->created_at?->toIso8601String(),
            ];
        }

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
            'url' => !empty($proof->file_path) ? $this->payoutProofService->resolveStorageUrl($proof->file_path, 15) : null,
            'created_at' => $proof->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatEmployeeProofForViewer(PayoutProof $proof): array
    {
        return [
            'id' => (int) $proof->id,
            'proof_stage' => $proof->proof_stage,
            'uploader_role' => $proof->uploader_role,
            'mime_type' => $proof->mime_type,
            'metadata_status' => $proof->metadata_status,
            'metadata_flags' => $proof->metadata_flags_json,
            'content_match_status' => $proof->content_match_status,
            'extracted_fields' => $proof->extracted_fields_json,
            'url' => !empty($proof->file_path) ? $this->payoutProofService->resolveStorageUrl($proof->file_path, 15) : null,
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

    private function isOriginalDisburser(User $actor, CashAdvance $advance, ?CashAdvanceDisbursement $disbursement): bool
    {
        if ($disbursement && (int) $disbursement->disbursed_by_id === (int) $actor->id) {
            return true;
        }

        $grantedBy = trim((string) ($disbursement?->granted_by ?? ''));
        $actorName = trim((string) ($actor->name ?? ''));
        if ($grantedBy !== '' && $actorName !== '' && strcasecmp($grantedBy, $actorName) === 0) {
            return true;
        }

        return AuditLog::query()
            ->where('entity_type', 'cash_advance')
            ->where('entity_id', (int) $advance->id)
            ->where('action_type', 'CASH_ADVANCE_DISBURSED')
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
