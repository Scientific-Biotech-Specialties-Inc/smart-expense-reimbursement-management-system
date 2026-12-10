<?php

namespace App\Modules\Reimbursements\Services;

use App\Modules\AuditLogs\Services\AuditLogService;
use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\CashAdvances\Models\CashAdvanceApprovalAction;
use App\Modules\CashAdvances\Models\CashAdvanceDisbursement;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Reimbursements\Jobs\DispatchPayoutProofToAiService;
use App\Modules\CashAdvances\Jobs\GenerateCashAdvanceMaskedProofJob;
use App\Modules\Reimbursements\Jobs\GenerateMaskedProofJob;
use App\Modules\Reimbursements\Models\Payout;
use App\Modules\Reimbursements\Models\PayoutDispute;
use App\Modules\CashAdvances\Services\CashAdvanceDisputeService;
use App\Modules\Reimbursements\Models\PayoutProof;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Shared\Services\PasswordVerificationService;
use App\Modules\Shared\Services\PenaltyPaymentService;
use App\Modules\Users\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class PayoutProofService
{
    public function __construct(
        protected ProofMetadataScanner $metadataScanner,
        protected PdfTextExtractor $pdfTextExtractor,
        protected ProofContentMatcher $contentMatcher
    ) {}

    /**
     * Handle pre-grant Finance upload of disbursement proof in Step 2 before Step 3 Sign & Grant.
     * Reuses Check #1 metadata scanning and Check #2 strict auto-verification without creating a Payout yet.
     * Soft flags (`needs_override`) are rejected as `failed_hard` under strict pre-grant rules.
     */
    public function submitPreGrantProof(
        User $actor,
        Reimbursement $reimbursement,
        UploadedFile $file,
        string $ipAddress
    ): PayoutProof {
        if ((int) $reimbursement->user_id === (int) $actor->id) {
            throw new AuthorizationException('Self-disbursement proof upload is prohibited.');
        }

        if ($reimbursement->status !== 'approved' || $reimbursement->payout()->exists()) {
            throw new ConflictHttpException("Reimbursement #{$reimbursement->id} is currently '{$reimbursement->status}' and cannot accept a pre-grant proof.");
        }

        $preview = app(PenaltyPaymentService::class)->previewDeduction(
            (int) $reimbursement->user_id,
            round((float) $reimbursement->amount, 2)
        );
        $expectedNetPayout = round((float) ($preview['estimated_net_payout'] ?? $reimbursement->amount), 2);
        if ($expectedNetPayout <= 0.0) {
            throw ValidationException::withMessages([
                'proof' => ['PHP 0.00 Penalty Offset payouts do not require disbursement proof upload.'],
            ]);
        }

        $rawMethod = strtolower(trim((string) (
            $reimbursement->payout_method
            ?: ($reimbursement->payout_channel_type === 'ewallet' ? 'e-wallet' : 'bank transfer')
        )));
        if (!in_array($rawMethod, ['bank transfer', 'e-wallet', 'bank', 'ewallet'], true)) {
            throw ValidationException::withMessages([
                'proof' => ['Pre-grant proof upload applies only to Bank Transfer and E-wallet reimbursements.'],
            ]);
        }

        [$binaryContent, $normalizedMime, $scan] = $this->readAndScanProofFile(
            actor: $actor,
            reimbursementId: (int) $reimbursement->id,
            payoutId: 0,
            file: $file,
            proofStage: PayoutProof::STAGE_DISBURSEMENT,
            ipAddress: $ipAddress
        );

        if ($this->fileHashExists($scan['file_hash'])) {
            $message = 'Duplicate proof file detected. This file has already been used for a disbursement proof.';
            $this->logProofRejected($actor, (int) $reimbursement->id, 0, $scan['file_hash'], [$message], $ipAddress);
            throw new ConflictHttpException($message);
        }

        $contentMatchStatus = PayoutProof::MATCH_PENDING;
        $referenceNumber = null;
        $storedFields = null;
        $dispatchAiJob = false;

        $extractedText = $normalizedMime === 'application/pdf'
            ? $this->pdfTextExtractor->extractText($binaryContent)
            : null;

        if ($extractedText !== null) {
            $extracted = $this->pdfTextExtractor->parseFields($extractedText);
            $parsedRef = trim((string) ($extracted['reference_number'] ?? ''));

            if ($parsedRef !== '' && $this->referenceNumberExists($parsedRef)) {
                $message = "Duplicate reference number '{$parsedRef}' has already been used on another verified payout proof.";
                $this->logProofRejected($actor, (int) $reimbursement->id, 0, $scan['file_hash'], [$message], $ipAddress);
                throw new ConflictHttpException($message);
            }

            $virtualPayout = new Payout([
                'amount' => $expectedNetPayout,
                'approved_at' => $reimbursement->approved_at,
            ]);
            $reimbursement->loadMissing('user');
            $matchResult = $this->contentMatcher->match($extracted, $virtualPayout, $reimbursement, false);

            $hardErrors = $matchResult['hard_errors'];
            $softFlags = $matchResult['soft_flags'];
            $strictFailed = $matchResult['status'] !== PayoutProof::MATCH_PASSED;
            $contentMatchStatus = $strictFailed ? PayoutProof::MATCH_FAILED_HARD : PayoutProof::MATCH_PASSED;
            $referenceNumber = !$strictFailed && $parsedRef !== '' ? $parsedRef : null;
            $storedFields = array_merge($extracted, [
                'hard_errors' => $strictFailed ? array_values(array_unique(array_merge($hardErrors, $softFlags))) : [],
                'soft_flags' => $softFlags,
            ]);
        } else {
            $dispatchAiJob = true;
        }

        $ext = match ($normalizedMime) {
            'application/pdf' => 'pdf',
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            default => 'bin',
        };
        $rawPath = "payout-proofs/pre-grant/{$reimbursement->id}/" . Str::uuid() . ".{$ext}";
        $this->uploadToSupabase($rawPath, $binaryContent, 0, (int) $reimbursement->id, PayoutProof::STAGE_DISBURSEMENT);

        $committed = false;

        try {
            $proof = DB::transaction(function () use (
                $actor,
                $reimbursement,
                $rawPath,
                $normalizedMime,
                $scan,
                $referenceNumber,
                $contentMatchStatus,
                $storedFields,
                $ipAddress,
                $dispatchAiJob,
                &$committed
            ) {
                $lockedReimbursement = Reimbursement::where('id', $reimbursement->id)->lockForUpdate()->firstOrFail();
                if ($lockedReimbursement->status !== 'approved' || $lockedReimbursement->payout()->exists()) {
                    throw new ConflictHttpException("Reimbursement #{$lockedReimbursement->id} status changed concurrently.");
                }

                if ($this->fileHashExists($scan['file_hash'])) {
                    throw new ConflictHttpException('Duplicate proof file detected. This file has already been used for a disbursement proof.');
                }

                if ($referenceNumber !== null && $this->referenceNumberExists($referenceNumber)) {
                    throw new ConflictHttpException("Duplicate reference number '{$referenceNumber}' has already been used on another verified payout proof.");
                }

                $createdProof = PayoutProof::create([
                    'reimbursement_id' => $lockedReimbursement->id,
                    'payout_id' => null,
                    'uploaded_by' => $actor->id,
                    'uploader_role' => PayoutProof::ROLE_FINANCE,
                    'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
                    'file_path' => $rawPath,
                    'mime_type' => $normalizedMime,
                    'file_hash' => $scan['file_hash'],
                    'reference_number' => $referenceNumber,
                    'metadata_status' => $scan['status'],
                    'metadata_flags_json' => $scan['flags'],
                    'content_match_status' => $contentMatchStatus,
                    'extracted_fields_json' => $storedFields,
                ]);

                $actionType = match ($contentMatchStatus) {
                    PayoutProof::MATCH_PASSED => 'PAYOUT_PROOF_VERIFIED',
                    PayoutProof::MATCH_FAILED_HARD => 'PAYOUT_PROOF_REJECTED',
                    default => 'PAYOUT_PROOF_UPLOADED',
                };

                AuditLogService::log(
                    actorId: (int) $actor->id,
                    actorRole: (string) ($actor->role ?? 'finance'),
                    actionType: $actionType,
                    entityType: 'reimbursement',
                    entityId: (int) $lockedReimbursement->id,
                    beforeState: null,
                    afterState: [
                        'proof_id' => $createdProof->id,
                        'pre_grant' => true,
                        'content_match_status' => $contentMatchStatus,
                        'reference_number' => $referenceNumber,
                    ],
                    ipAddress: $ipAddress
                );

                if ($dispatchAiJob) {
                    $proofId = (int) $createdProof->id;
                    DB::afterCommit(static fn () => DispatchPayoutProofToAiService::dispatch($proofId));
                }

                $committed = true;

                return $createdProof->fresh();
            });
        } catch (\Throwable $e) {
            if (!$committed) {
                $this->cleanupStorageFile($rawPath);
            }
            throw $e;
        }

        return $proof;
    }

    /**
     * Approval timestamp for a cash advance (latest approved action, falling back to last update).
     */
    public function cashAdvanceApprovedAt(CashAdvance $advance): mixed
    {
        if ($advance->relationLoaded('approvalActions')) {
            $action = $advance->approvalActions
                ->where('action', 'approved')
                ->sortByDesc(fn ($a) => [$a->actioned_at?->getTimestamp() ?? $a->created_at?->getTimestamp() ?? 0, (int) $a->id])
                ->first();

            return $action?->actioned_at ?? $action?->created_at ?? $advance->updated_at;
        }

        $action = CashAdvanceApprovalAction::where('cash_advance_id', $advance->id)
            ->where('action', 'approved')
            ->orderByDesc('actioned_at')
            ->orderByDesc('id')
            ->first();

        return $action?->actioned_at ?? $action?->created_at ?? $advance->updated_at;
    }

    /**
     * Expose requester as `user` and approved_at so the shared matcher can treat a
     * CashAdvance like a Reimbursement snapshot.
     */
    public function prepareCashAdvanceForMatching(CashAdvance $advance): CashAdvance
    {
        $advance->loadMissing('requester');
        $advance->setRelation('user', $advance->requester);
        $approvedAt = $this->cashAdvanceApprovedAt($advance);
        $advance->setAttribute('approved_at', $approvedAt ? \Illuminate\Support\Carbon::parse($approvedAt)->toIso8601String() : null);
        // approved_at is a computed snapshot attribute, not a column — keep it out of dirty attributes.
        $advance->syncOriginalAttribute('approved_at');

        return $advance;
    }

    /**
     * Handle pre-grant Finance upload of disbursement proof for a Cash Advance (Step 2 gate),
     * mirroring submitPreGrantProof() for reimbursements. Cash advances have no Payout row,
     * so the proof stays linked via cash_advance_id until disburseAdvance() links the disbursement.
     */
    public function submitCashAdvancePreGrantProof(
        User $actor,
        CashAdvance $advance,
        UploadedFile $file,
        string $ipAddress
    ): PayoutProof {
        if ((int) $advance->user_id === (int) $actor->id) {
            throw new AuthorizationException('Self-disbursement proof upload is prohibited.');
        }

        if ($advance->status !== 'approved' || $advance->disbursement()->exists()) {
            throw new ConflictHttpException("Cash Advance #{$advance->id} is currently '{$advance->status}' and cannot accept a pre-grant proof.");
        }

        $expectedAmount = round((float) $advance->amount, 2);
        if ($expectedAmount <= 0.0) {
            throw ValidationException::withMessages([
                'proof' => ['Cash advance amount must be greater than PHP 0.00 to upload disbursement proof.'],
            ]);
        }

        $rawMethod = strtolower(trim((string) (
            $advance->payout_method
            ?: ($advance->payout_channel_type === 'ewallet' ? 'e-wallet' : 'bank transfer')
        )));
        if (!in_array($rawMethod, ['bank transfer', 'e-wallet', 'bank', 'ewallet'], true)) {
            throw ValidationException::withMessages([
                'proof' => ['Pre-grant proof upload applies only to Bank Transfer and E-wallet cash advances.'],
            ]);
        }

        [$binaryContent, $normalizedMime, $scan] = $this->readAndScanProofFile(
            actor: $actor,
            reimbursementId: 0,
            payoutId: 0,
            file: $file,
            proofStage: PayoutProof::STAGE_DISBURSEMENT,
            ipAddress: $ipAddress,
            cashAdvanceId: (int) $advance->id
        );

        if ($this->fileHashExists($scan['file_hash'])) {
            $message = 'Duplicate proof file detected. This file has already been used for a disbursement proof.';
            $this->logCashAdvanceProofRejected($actor, (int) $advance->id, $scan['file_hash'], [$message], $ipAddress);
            throw new ConflictHttpException($message);
        }

        $contentMatchStatus = PayoutProof::MATCH_PENDING;
        $referenceNumber = null;
        $storedFields = null;
        $dispatchAiJob = false;

        $extractedText = $normalizedMime === 'application/pdf'
            ? $this->pdfTextExtractor->extractText($binaryContent)
            : null;

        if ($extractedText !== null) {
            $extracted = $this->pdfTextExtractor->parseFields($extractedText);
            $parsedRef = trim((string) ($extracted['reference_number'] ?? ''));

            if ($parsedRef !== '' && $this->referenceNumberExists($parsedRef)) {
                $message = "Duplicate reference number '{$parsedRef}' has already been used on another verified payout proof.";
                $this->logCashAdvanceProofRejected($actor, (int) $advance->id, $scan['file_hash'], [$message], $ipAddress);
                throw new ConflictHttpException($message);
            }

            $virtualPayout = new Payout([
                'amount' => $expectedAmount,
                'approved_at' => $this->cashAdvanceApprovedAt($advance),
            ]);
            $advance = $this->prepareCashAdvanceForMatching($advance);
            $matchResult = $this->contentMatcher->match($extracted, $virtualPayout, $advance, false);

            $hardErrors = $matchResult['hard_errors'];
            $softFlags = $matchResult['soft_flags'];
            $strictFailed = $matchResult['status'] !== PayoutProof::MATCH_PASSED;
            $contentMatchStatus = $strictFailed ? PayoutProof::MATCH_FAILED_HARD : PayoutProof::MATCH_PASSED;
            $referenceNumber = !$strictFailed && $parsedRef !== '' ? $parsedRef : null;
            $storedFields = array_merge($extracted, [
                'hard_errors' => $strictFailed ? array_values(array_unique(array_merge($hardErrors, $softFlags))) : [],
                'soft_flags' => $softFlags,
            ]);
        } else {
            $dispatchAiJob = true;
        }

        $ext = match ($normalizedMime) {
            'application/pdf' => 'pdf',
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            default => 'bin',
        };
        $rawPath = "payout-proofs/pre-grant/cash-advance/{$advance->id}/" . Str::uuid() . ".{$ext}";
        $this->uploadToSupabase($rawPath, $binaryContent, 0, 0, PayoutProof::STAGE_DISBURSEMENT);

        $committed = false;

        try {
            $proof = DB::transaction(function () use (
                $actor,
                $advance,
                $rawPath,
                $normalizedMime,
                $scan,
                $referenceNumber,
                $contentMatchStatus,
                $storedFields,
                $ipAddress,
                $dispatchAiJob,
                &$committed
            ) {
                $lockedAdvance = CashAdvance::where('id', $advance->id)->lockForUpdate()->firstOrFail();
                if ($lockedAdvance->status !== 'approved' || $lockedAdvance->disbursement()->exists()) {
                    throw new ConflictHttpException("Cash Advance #{$lockedAdvance->id} status changed concurrently.");
                }

                if ($this->fileHashExists($scan['file_hash'])) {
                    throw new ConflictHttpException('Duplicate proof file detected. This file has already been used for a disbursement proof.');
                }

                if ($referenceNumber !== null && $this->referenceNumberExists($referenceNumber)) {
                    throw new ConflictHttpException("Duplicate reference number '{$referenceNumber}' has already been used on another verified payout proof.");
                }

                $createdProof = PayoutProof::create([
                    'cash_advance_id' => $lockedAdvance->id,
                    'reimbursement_id' => null,
                    'payout_id' => null,
                    'uploaded_by' => $actor->id,
                    'uploader_role' => PayoutProof::ROLE_FINANCE,
                    'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
                    'file_path' => $rawPath,
                    'mime_type' => $normalizedMime,
                    'file_hash' => $scan['file_hash'],
                    'reference_number' => $referenceNumber,
                    'metadata_status' => $scan['status'],
                    'metadata_flags_json' => $scan['flags'],
                    'content_match_status' => $contentMatchStatus,
                    'extracted_fields_json' => $storedFields,
                ]);

                $actionType = match ($contentMatchStatus) {
                    PayoutProof::MATCH_PASSED => 'PAYOUT_PROOF_VERIFIED',
                    PayoutProof::MATCH_FAILED_HARD => 'PAYOUT_PROOF_REJECTED',
                    default => 'PAYOUT_PROOF_UPLOADED',
                };

                AuditLogService::log(
                    actorId: (int) $actor->id,
                    actorRole: (string) ($actor->role ?? 'finance'),
                    actionType: $actionType,
                    entityType: 'cash_advance',
                    entityId: (int) $lockedAdvance->id,
                    beforeState: null,
                    afterState: [
                        'proof_id' => $createdProof->id,
                        'pre_grant' => true,
                        'cash_advance_id' => (int) $lockedAdvance->id,
                        'content_match_status' => $contentMatchStatus,
                        'reference_number' => $referenceNumber,
                    ],
                    ipAddress: $ipAddress
                );

                if ($dispatchAiJob) {
                    $proofId = (int) $createdProof->id;
                    DB::afterCommit(static fn () => DispatchPayoutProofToAiService::dispatch($proofId));
                } elseif ($contentMatchStatus === PayoutProof::MATCH_PASSED) {
                    $proofId = (int) $createdProof->id;
                    DB::afterCommit(static fn () => GenerateCashAdvanceMaskedProofJob::dispatch($proofId));
                }

                $committed = true;

                return $createdProof->fresh();
            });
        } catch (\Throwable $e) {
            if (!$committed) {
                $this->cleanupStorageFile($rawPath);
            }
            throw $e;
        }

        return $proof;
    }

    /**
     * Gate for CashAdvanceService::disburseAdvance(): the linked proof must be a passed,
     * unlinked pre-grant proof for this advance and still match the advance amount.
     * Must be called inside the disbursement DB::transaction (locks the proof row).
     */
    public function assertVerifiedCashAdvancePreGrantProof(CashAdvance $advance, int $proofId): PayoutProof
    {
        $proof = PayoutProof::where('id', $proofId)->lockForUpdate()->first();

        if (
            !$proof
            || (int) $proof->cash_advance_id !== (int) $advance->id
            || $proof->payout_id !== null
            || $proof->reimbursement_id !== null
            || $proof->proof_stage !== PayoutProof::STAGE_DISBURSEMENT
            || $proof->content_match_status !== PayoutProof::MATCH_PASSED
        ) {
            throw ValidationException::withMessages([
                'payout_proof_id' => ['Disbursement proof must pass automated verification before disbursing.'],
            ]);
        }

        if (CashAdvanceDisbursement::where('payout_proof_id', $proofId)->exists()) {
            throw new ConflictHttpException('Disbursement proof has already been linked to a cash advance disbursement.');
        }

        if ($this->fileHashExists((string) $proof->file_hash, $proofId)) {
            throw new ConflictHttpException('Duplicate proof file detected. This file has already been used for a disbursement proof.');
        }

        $proofRef = trim((string) ($proof->reference_number ?? ''));
        if ($proofRef !== '' && $this->referenceNumberExists($proofRef, $proofId)) {
            throw new ConflictHttpException("Duplicate reference number '{$proofRef}' has already been used on another verified payout proof.");
        }

        $preparedAdvance = $this->prepareCashAdvanceForMatching($advance);
        $reCheck = $this->contentMatcher->match(
            is_array($proof->extracted_fields_json) ? $proof->extracted_fields_json : [],
            new Payout(['amount' => round((float) $advance->amount, 2), 'approved_at' => $this->cashAdvanceApprovedAt($advance)]),
            $preparedAdvance,
            false
        );
        if ($reCheck['status'] !== PayoutProof::MATCH_PASSED) {
            throw ValidationException::withMessages([
                'payout_proof_id' => ['Verified proof no longer matches the cash advance amount. Please upload an updated proof.'],
            ]);
        }

        return $proof;
    }

    /**
     * Validate/scan a Cash Advance re-disbursement proof before storage (dispute resolution).
     * Mirrors prepareDisbursementProof() for reimbursements with expectedAmountOverride:
     * native PDFs are strict-matched synchronously (soft flags hard-reject), images stay
     * pending for the async OCR callback which applies the re-disbursement.
     *
     * @return array{binary_content: string, normalized_mime: string, scan: array<string, mixed>, content_match_status: string, reference_number: ?string, extracted_fields: ?array<string, mixed>}
     */
    public function prepareCashAdvanceRedisbursementProof(
        User $actor,
        CashAdvance $advance,
        UploadedFile $file,
        string $ipAddress,
        float $expectedAmount
    ): array {
        if ((int) $advance->user_id === (int) $actor->id) {
            throw new AuthorizationException('Self re-disbursement proof upload is prohibited.');
        }

        if ($advance->status !== 'disputed') {
            throw new ConflictHttpException("Cash Advance #{$advance->id} is currently '{$advance->status}' and cannot accept a re-disbursement proof.");
        }

        [$binaryContent, $normalizedMime, $scan] = $this->readAndScanProofFile(
            actor: $actor,
            reimbursementId: 0,
            payoutId: 0,
            file: $file,
            proofStage: PayoutProof::STAGE_REDISBURSEMENT,
            ipAddress: $ipAddress,
            cashAdvanceId: (int) $advance->id
        );

        if ($this->fileHashExists($scan['file_hash'])) {
            $message = 'Duplicate proof file detected. This file has already been used for a disbursement proof.';
            $this->logCashAdvanceProofRejected($actor, (int) $advance->id, $scan['file_hash'], [$message], $ipAddress);
            throw new ConflictHttpException($message);
        }

        $extractedText = $normalizedMime === 'application/pdf'
            ? $this->pdfTextExtractor->extractText($binaryContent)
            : null;

        if ($extractedText !== null) {
            $extracted = $this->pdfTextExtractor->parseFields($extractedText);
            $referenceNumber = trim((string) ($extracted['reference_number'] ?? ''));

            if ($referenceNumber !== '' && $this->referenceNumberExists($referenceNumber)) {
                $message = "Duplicate reference number '{$referenceNumber}' has already been used on another verified payout proof.";
                $this->logCashAdvanceProofRejected($actor, (int) $advance->id, $scan['file_hash'], [$message], $ipAddress);
                throw new ConflictHttpException($message);
            }

            $virtualPayout = new Payout([
                'amount' => round($expectedAmount, 2),
                'approved_at' => $this->cashAdvanceApprovedAt($advance),
            ]);
            $preparedAdvance = $this->prepareCashAdvanceForMatching($advance);
            $matchResult = $this->contentMatcher->match($extracted, $virtualPayout, $preparedAdvance, false, round($expectedAmount, 2));

            if ($matchResult['status'] !== PayoutProof::MATCH_PASSED) {
                $reasons = array_values(array_unique(array_merge($matchResult['hard_errors'], $matchResult['soft_flags'])));
                if ($reasons === []) {
                    $reasons = ['Re-disbursement proof does not match the expected amount and recipient details.'];
                }
                $this->logCashAdvanceProofRejected($actor, (int) $advance->id, $scan['file_hash'], $reasons, $ipAddress);
                throw ValidationException::withMessages(['proof' => $reasons]);
            }

            return [
                'binary_content' => $binaryContent,
                'normalized_mime' => $normalizedMime,
                'scan' => $scan,
                'content_match_status' => PayoutProof::MATCH_PASSED,
                'reference_number' => $referenceNumber !== '' ? $referenceNumber : null,
                'extracted_fields' => array_merge($extracted, [
                    'hard_errors' => [],
                    'soft_flags' => $matchResult['soft_flags'],
                ]),
            ];
        }

        return [
            'binary_content' => $binaryContent,
            'normalized_mime' => $normalizedMime,
            'scan' => $scan,
            'content_match_status' => PayoutProof::MATCH_PENDING,
            'reference_number' => null,
            'extracted_fields' => null,
        ];
    }

    /**
     * Handle Finance upload of disbursement or re-disbursement proof:
     * Check #1 (Sync Metadata) -> Duplicate Hash/Ref Gate -> Native PDF Check #2 or Async OCR -> Masked Job.
     *
     * @return array{payout: Payout, proof: PayoutProof}
     */
    public function submitDisbursementProof(
        User $actor,
        Payout $payout,
        UploadedFile $file,
        string $ipAddress,
        string $proofStage = PayoutProof::STAGE_DISBURSEMENT,
        ?float $expectedAmountOverride = null,
        bool $rejectNeedsOverride = false
    ): array {
        $prepared = $this->prepareDisbursementProof(
            actor: $actor,
            payout: $payout,
            file: $file,
            ipAddress: $ipAddress,
            proofStage: $proofStage,
            expectedAmountOverride: $expectedAmountOverride,
            rejectNeedsOverride: $rejectNeedsOverride
        );

        $rawPath = $this->buildRawStoragePath($prepared['payout']->id, $prepared['normalized_mime']);
        $this->uploadToSupabase(
            $rawPath,
            $prepared['binary_content'],
            $prepared['payout']->id,
            $prepared['reimbursement']->id,
            $proofStage
        );

        $committed = false;

        try {
            /** @var array{payout: Payout, proof: PayoutProof} $persisted */
            $persisted = DB::transaction(function () use ($actor, $prepared, $rawPath, $ipAddress, &$committed) {
                $result = $this->commitPreparedDisbursementProof($actor, $prepared, $rawPath, $ipAddress);
                $committed = true;

                return $result;
            });
        } catch (\Throwable $e) {
            if (!$committed) {
                $this->cleanupStorageFile($rawPath);
            }
            throw $e;
        }

        return [
            'payout' => $persisted['payout']->fresh(),
            'proof' => $persisted['proof']->fresh(),
        ];
    }

    /**
     * Validate and scan an uploaded disbursement/re-disbursement proof before touching object storage or DB.
     *
     * @return array{
     *     payout: Payout,
     *     reimbursement: Reimbursement,
     *     binary_content: string,
     *     normalized_mime: string,
     *     scan: array<string, mixed>,
     *     proof_stage: string,
     *     content_match_status: string,
     *     reference_number: ?string,
     *     extracted_fields: ?array<string, mixed>,
     *     target_payout_status: string,
     *     post_commit_job_class: ?string,
     *     allowed_payout_statuses: array<int, string>
     * }
     */
    public function prepareDisbursementProof(
        User $actor,
        Payout $payout,
        UploadedFile $file,
        string $ipAddress,
        string $proofStage = PayoutProof::STAGE_DISBURSEMENT,
        ?float $expectedAmountOverride = null,
        bool $rejectNeedsOverride = false
    ): array {
        if (!in_array($proofStage, [PayoutProof::STAGE_DISBURSEMENT, PayoutProof::STAGE_REDISBURSEMENT], true)) {
            throw ValidationException::withMessages([
                'proof_stage' => ['Invalid disbursement proof stage supplied.'],
            ]);
        }

        $payout->refresh();
        $reimbursement = $payout->reimbursement()->firstOrFail();

        if ((int) $reimbursement->user_id === (int) $actor->id) {
            throw new AuthorizationException('Self-disbursement proof upload is prohibited.');
        }

        $allowedPayoutStatuses = $proofStage === PayoutProof::STAGE_REDISBURSEMENT
            ? [Payout::STATUS_DISPUTED, Payout::STATUS_PENDING_PROOF]
            : [Payout::STATUS_PENDING_PROOF];

        if (!in_array((string) $payout->status, $allowedPayoutStatuses, true)) {
            throw new ConflictHttpException("Payout #{$payout->id} is currently '{$payout->status}' and cannot accept a new proof upload.");
        }

        [$binaryContent, $normalizedMime, $scan] = $this->readAndScanProofFile(
            actor: $actor,
            reimbursementId: (int) $reimbursement->id,
            payoutId: (int) $payout->id,
            file: $file,
            proofStage: $proofStage,
            ipAddress: $ipAddress
        );

        if ($this->fileHashExists($scan['file_hash'])) {
            $message = 'Duplicate proof file detected. This file has already been used for a disbursement proof.';
            $this->logProofRejected($actor, $reimbursement->id, $payout->id, $scan['file_hash'], [$message], $ipAddress);

            throw new ConflictHttpException($message);
        }

        $extractedText = $normalizedMime === 'application/pdf'
            ? $this->pdfTextExtractor->extractText($binaryContent)
            : null;

        if ($extractedText !== null) {
            $extracted = $this->pdfTextExtractor->parseFields($extractedText);
            $referenceNumber = trim((string) ($extracted['reference_number'] ?? ''));

            if ($referenceNumber !== '' && $this->referenceNumberExists($referenceNumber)) {
                $message = "Duplicate reference number '{$referenceNumber}' has already been used on another verified payout proof.";
                $this->logProofRejected($actor, $reimbursement->id, $payout->id, $scan['file_hash'], [$message], $ipAddress);

                throw new ConflictHttpException($message);
            }

            $matchResult = $this->contentMatcher->match(
                $extracted,
                $payout,
                $reimbursement,
                false,
                $expectedAmountOverride
            );

            if ($matchResult['status'] === PayoutProof::MATCH_FAILED_HARD) {
                $this->logProofRejected($actor, $reimbursement->id, $payout->id, $scan['file_hash'], $matchResult['hard_errors'], $ipAddress);

                throw ValidationException::withMessages([
                    'proof' => $matchResult['hard_errors'],
                ]);
            }

            if ($rejectNeedsOverride && $matchResult['status'] === PayoutProof::MATCH_NEEDS_OVERRIDE) {
                $reasons = $matchResult['soft_flags'] !== []
                    ? $matchResult['soft_flags']
                    : ['Re-disbursement proof requires manual verification and cannot auto-pass dispute resolution.'];
                $this->logProofRejected($actor, $reimbursement->id, $payout->id, $scan['file_hash'], $reasons, $ipAddress);

                throw ValidationException::withMessages([
                    'proof' => $reasons,
                ]);
            }

            $storedPayload = array_merge($extracted, [
                'hard_errors' => $matchResult['hard_errors'],
                'soft_flags' => $matchResult['soft_flags'],
            ]);

            $isPassed = $matchResult['status'] === PayoutProof::MATCH_PASSED;

            return [
                'payout' => $payout,
                'reimbursement' => $reimbursement,
                'binary_content' => $binaryContent,
                'normalized_mime' => $normalizedMime,
                'scan' => $scan,
                'proof_stage' => $proofStage,
                'content_match_status' => $matchResult['status'],
                'reference_number' => $referenceNumber !== '' ? $referenceNumber : null,
                'extracted_fields' => $storedPayload,
                'target_payout_status' => $isPassed ? Payout::STATUS_VERIFYING : Payout::STATUS_PENDING_PROOF,
                'post_commit_job_class' => $isPassed ? GenerateMaskedProofJob::class : null,
                'allowed_payout_statuses' => $allowedPayoutStatuses,
            ];
        }

        return [
            'payout' => $payout,
            'reimbursement' => $reimbursement,
            'binary_content' => $binaryContent,
            'normalized_mime' => $normalizedMime,
            'scan' => $scan,
            'proof_stage' => $proofStage,
            'content_match_status' => PayoutProof::MATCH_PENDING,
            'reference_number' => null,
            'extracted_fields' => null,
            'target_payout_status' => Payout::STATUS_VERIFYING,
            'post_commit_job_class' => DispatchPayoutProofToAiService::class,
            'allowed_payout_statuses' => $allowedPayoutStatuses,
        ];
    }

    /**
     * Persist a prepared disbursement proof inside an active DB::transaction() and schedule post-commit jobs.
     *
     * @param array<string, mixed> $prepared
     * @return array{payout: Payout, proof: PayoutProof}
     */
    public function commitPreparedDisbursementProof(
        User $actor,
        array $prepared,
        string $rawPath,
        string $ipAddress
    ): array {
        /** @var Payout $payout */
        $payout = $prepared['payout'];
        /** @var Reimbursement $reimbursement */
        $reimbursement = $prepared['reimbursement'];
        $allowedPayoutStatuses = $prepared['allowed_payout_statuses'];
        $scan = $prepared['scan'];
        $referenceNumber = $prepared['reference_number'];

        $lockedPayout = Payout::where('id', $payout->id)->lockForUpdate()->firstOrFail();
        if (!in_array((string) $lockedPayout->status, $allowedPayoutStatuses, true)) {
            throw new ConflictHttpException("Payout #{$lockedPayout->id} status changed concurrently.");
        }

        if ($this->fileHashExists($scan['file_hash'])) {
            throw new ConflictHttpException('Duplicate proof file detected. This file has already been used for a disbursement proof.');
        }

        if ($referenceNumber !== null && $this->referenceNumberExists($referenceNumber)) {
            throw new ConflictHttpException("Duplicate reference number '{$referenceNumber}' has already been used on another verified payout proof.");
        }

        $beforePayout = $lockedPayout->toArray();

        $proof = PayoutProof::create([
            'payout_id' => $lockedPayout->id,
            'uploaded_by' => $actor->id,
            'uploader_role' => PayoutProof::ROLE_FINANCE,
            'proof_stage' => $prepared['proof_stage'],
            'file_path' => $rawPath,
            'mime_type' => $prepared['normalized_mime'],
            'file_hash' => $scan['file_hash'],
            'reference_number' => $referenceNumber,
            'metadata_status' => $scan['status'],
            'metadata_flags_json' => $scan['flags'],
            'content_match_status' => $prepared['content_match_status'],
            'extracted_fields_json' => $prepared['extracted_fields'],
        ]);

        if ((string) $lockedPayout->status !== $prepared['target_payout_status']) {
            $lockedPayout->update(['status' => $prepared['target_payout_status']]);
        }

        $afterState = $lockedPayout->fresh()->toArray();
        $afterState['proof_id'] = $proof->id;
        $afterState['content_match_status'] = $proof->content_match_status;

        AuditLogService::log(
            actorId: (int) $actor->id,
            actorRole: (string) ($actor->role ?? 'finance'),
            actionType: 'PAYOUT_PROOF_UPLOADED',
            entityType: 'reimbursement',
            entityId: (int) $reimbursement->id,
            beforeState: $beforePayout,
            afterState: $afterState,
            ipAddress: $ipAddress
        );

        $postCommitJobClass = $prepared['post_commit_job_class'];
        if ($postCommitJobClass !== null) {
            $proofId = (int) $proof->id;
            DB::afterCommit(static fn () => $postCommitJobClass::dispatch($proofId));
        }

        return [
            'payout' => $lockedPayout,
            'proof' => $proof,
        ];
    }

    /**
     * Read and run Check #1 metadata scanning on an uploaded file (with optional strict passed PDF check),
     * logging PAYOUT_PROOF_REJECTED and throwing 422 on failure.
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>}
     */
    public function readAndScanProofFile(
        User $actor,
        int $reimbursementId,
        int $payoutId,
        UploadedFile $file,
        string $proofStage,
        string $ipAddress,
        bool $requirePassedPdf = false,
        ?int $cashAdvanceId = null
    ): array {
        $realPath = $file->getRealPath();
        $binaryContent = $realPath ? @file_get_contents($realPath) : false;
        if (!is_string($binaryContent)) {
            throw ValidationException::withMessages([
                'proof' => ['Unable to read the uploaded proof file.'],
            ]);
        }

        $mimeType = $this->resolveMimeType($file);
        $scan = $this->metadataScanner->scan($binaryContent, $mimeType, $proofStage);
        $normalizedMime = (string) ($scan['flags']['mime_type'] ?? $mimeType);

        if ($scan['status'] === PayoutProof::METADATA_FAILED_TAMPER) {
            $reason = $scan['reason'] ?? 'Proof failed metadata tamper verification.';
            $this->logProofRejection($actor, $reimbursementId, $payoutId, $cashAdvanceId, $scan['file_hash'], [$reason], $ipAddress);

            throw ValidationException::withMessages([
                'proof' => [$reason],
            ]);
        }

        if ($requirePassedPdf && ($normalizedMime !== 'application/pdf' || $scan['status'] !== PayoutProof::METADATA_PASSED)) {
            $reason = $scan['reason'] ?? 'Official bank or e-wallet statement disputes strictly require an unedited PDF file.';
            $this->logProofRejection($actor, $reimbursementId, $payoutId, $cashAdvanceId, $scan['file_hash'], [$reason], $ipAddress);

            throw ValidationException::withMessages([
                'proof' => [$reason],
            ]);
        }

        return [$binaryContent, $normalizedMime, $scan];
    }

    /**
     * Upload raw proof bytes to Supabase under payout-proofs/raw/{payoutId}/ and return the storage path.
     */
    public function uploadRawProofBytes(
        int $payoutId,
        int $reimbursementId,
        string $normalizedMime,
        string $binaryContent,
        string $proofStage
    ): string {
        $rawPath = $this->buildRawStoragePath($payoutId, $normalizedMime);
        $this->uploadToSupabase($rawPath, $binaryContent, $payoutId, $reimbursementId, $proofStage);

        return $rawPath;
    }

    public function removeRawProofFile(string $path): void
    {
        $this->cleanupStorageFile($path);
    }

    /**
     * Extract embedded fields from a clean PDF when present (best-effort, never fails upload).
     *
     * @return array<string, mixed>|null
     */
    public function extractOptionalPdfFields(string $binaryContent, string $normalizedMime): ?array
    {
        if ($normalizedMime !== 'application/pdf') {
            return null;
        }

        $text = $this->pdfTextExtractor->extractText($binaryContent);
        if ($text === null) {
            return null;
        }

        return $this->pdfTextExtractor->parseFields($text);
    }

    /**
     * Apply async OCR results posted by ocr-pipeline (`mode: 'payout_proof'`).
     */
    public function handleAiCallback(int $proofId, array $payload): PayoutProof
    {
        $dispatchMaskingJob = false;

        $proof = DB::transaction(function () use ($proofId, $payload, &$dispatchMaskingJob) {
            $lockedProof = PayoutProof::where('id', $proofId)->lockForUpdate()->firstOrFail();

            if ($lockedProof->content_match_status !== PayoutProof::MATCH_PENDING) {
                Log::info('PayoutProofService: skipping AI callback replay for already-processed proof.', [
                    'proof_id' => $proofId,
                    'content_match_status' => $lockedProof->content_match_status,
                ]);

                return $lockedProof;
            }

            if ($lockedProof->payout_id === null && $lockedProof->reimbursement_id !== null) {
                return $this->handlePreGrantAiCallback($lockedProof, $payload);
            }

            if ($lockedProof->payout_id === null && $lockedProof->cash_advance_id !== null && $lockedProof->proof_stage === PayoutProof::STAGE_REDISBURSEMENT) {
                return $this->handleCashAdvanceRedisbursementAiCallback($lockedProof, $payload);
            }

            if ($lockedProof->payout_id === null && $lockedProof->cash_advance_id !== null) {
                return $this->handleCashAdvancePreGrantAiCallback($lockedProof, $payload);
            }

            $payout = Payout::where('id', $lockedProof->payout_id)->lockForUpdate()->firstOrFail();

            if ((string) $payout->status !== Payout::STATUS_VERIFYING) {
                Log::warning('PayoutProofService: ignoring AI callback because payout is not in verifying status.', [
                    'proof_id' => $proofId,
                    'payout_id' => $payout->id,
                    'payout_status' => $payout->status,
                ]);

                return $lockedProof;
            }

            $latestDisbursementProofId = PayoutProof::where('payout_id', $payout->id)
                ->whereIn('proof_stage', [PayoutProof::STAGE_DISBURSEMENT, PayoutProof::STAGE_REDISBURSEMENT])
                ->max('id');

            if ((int) $lockedProof->id !== (int) $latestDisbursementProofId) {
                Log::warning('PayoutProofService: ignoring AI callback for superseded payout proof.', [
                    'proof_id' => $proofId,
                    'latest_proof_id' => $latestDisbursementProofId,
                    'payout_id' => $payout->id,
                ]);

                return $lockedProof;
            }

            $reimbursement = Reimbursement::findOrFail($payout->reimbursement_id);
            $incomingStatus = strtolower(trim((string) ($payload['status'] ?? '')));

            if (in_array($incomingStatus, ['failed', 'error'], true)) {
                $errorMessage = (string) ($payload['error'] ?? $payload['rejection_reason'] ?? 'AI OCR service failed to extract payout proof fields.');
                $this->applyVerificationErrorLocked($lockedProof, $payout, $reimbursement, $errorMessage);

                return $lockedProof->fresh();
            }

            if ($incomingStatus === 'rejected') {
                $reason = (string) ($payload['rejection_reason'] ?? $payload['error'] ?? 'Proof rejected by AI OCR quality check.');
                $beforePayout = $payout->toArray();

                $lockedProof->update([
                    'content_match_status' => PayoutProof::MATCH_FAILED_HARD,
                    'extracted_fields_json' => array_merge($payload, [
                        'hard_errors' => [$reason],
                        'soft_flags' => [],
                    ]),
                ]);

                if ($payout->status === Payout::STATUS_VERIFYING) {
                    $payout->update(['status' => Payout::STATUS_PENDING_PROOF]);
                }

                $afterState = $payout->fresh()->toArray();
                $afterState['proof_id'] = $lockedProof->id;
                $afterState['comment'] = $reason;

                AuditLogService::log(
                    actorId: 0,
                    actorRole: 'system',
                    actionType: 'PAYOUT_PROOF_REJECTED',
                    entityType: 'reimbursement',
                    entityId: (int) $reimbursement->id,
                    beforeState: $beforePayout,
                    afterState: $afterState,
                    ipAddress: request()?->ip() ?? '127.0.0.1'
                );

                return $lockedProof->fresh();
            }

            $rawConfidence = $payload['confidence'] ?? $payload['ocr_confidence_score'] ?? null;
            $confidence = is_numeric($rawConfidence) ? (float) $rawConfidence : 0.0;
            $referenceNumber = isset($payload['reference_number']) ? trim((string) $payload['reference_number']) : '';

            $extracted = [
                'amount' => $payload['amount'] ?? $payload['total_amount'] ?? null,
                'transfer_fee' => $payload['transfer_fee'] ?? null,
                'transfer_date' => $payload['transfer_date'] ?? $payload['transaction_date'] ?? null,
                'reference_number' => $referenceNumber !== '' ? $referenceNumber : null,
                'recipient_name' => $payload['recipient_name'] ?? null,
                'account_last4' => $payload['account_last4'] ?? null,
                'confidence' => $confidence,
            ];

            if (!empty($payload['redaction_boxes'])) {
                $extracted['redaction_boxes'] = $payload['redaction_boxes'];
            }
            if (!empty($payload['bounding_boxes'])) {
                $extracted['bounding_boxes'] = $payload['bounding_boxes'];
            }

            $expectedAmountOverride = null;
            if ($lockedProof->proof_stage === PayoutProof::STAGE_REDISBURSEMENT) {
                $resolvedDispute = PayoutDispute::where('payout_id', $payout->id)
                    ->where('status', PayoutDispute::STATUS_RESOLVED_REDISBURSED)
                    ->latest('id')
                    ->first();

                if ($resolvedDispute && $resolvedDispute->difference_amount !== null) {
                    $expectedAmountOverride = (float) $resolvedDispute->difference_amount;
                }
            }

            $referenceExists = $referenceNumber !== '' && $this->referenceNumberExists($referenceNumber, $lockedProof->id);
            $matchResult = $this->contentMatcher->match(
                $extracted,
                $payout,
                $reimbursement,
                $referenceExists,
                $expectedAmountOverride
            );

            $storedFields = array_merge($extracted, [
                'hard_errors' => $matchResult['hard_errors'],
                'soft_flags' => $matchResult['soft_flags'],
            ]);

            if ($matchResult['status'] === PayoutProof::MATCH_PASSED) {
                $beforeProof = $lockedProof->toArray();

                $lockedProof->update([
                    'content_match_status' => PayoutProof::MATCH_PASSED,
                    'extracted_fields_json' => $storedFields,
                    'reference_number' => $referenceNumber !== '' ? $referenceNumber : null,
                ]);

                $afterProof = $lockedProof->fresh()->toArray();
                $afterProof['payout_id'] = $payout->id;
                $afterProof['proof_id'] = $lockedProof->id;

                AuditLogService::log(
                    actorId: 0,
                    actorRole: 'system',
                    actionType: 'PAYOUT_PROOF_VERIFIED',
                    entityType: 'reimbursement',
                    entityId: (int) $reimbursement->id,
                    beforeState: $beforeProof,
                    afterState: $afterProof,
                    ipAddress: request()?->ip() ?? '127.0.0.1'
                );

                $dispatchMaskingJob = true;
            } elseif ($matchResult['status'] === PayoutProof::MATCH_NEEDS_OVERRIDE) {
                $beforePayout = $payout->toArray();

                $lockedProof->update([
                    'content_match_status' => PayoutProof::MATCH_NEEDS_OVERRIDE,
                    'extracted_fields_json' => $storedFields,
                    'reference_number' => $referenceNumber !== '' ? $referenceNumber : null,
                ]);

                $payout->update(['status' => Payout::STATUS_PENDING_PROOF]);

                $afterState = $payout->fresh()->toArray();
                $afterState['proof_id'] = $lockedProof->id;
                $afterState['content_match_status'] = PayoutProof::MATCH_NEEDS_OVERRIDE;
                $afterState['soft_flags'] = $matchResult['soft_flags'];

                AuditLogService::log(
                    actorId: 0,
                    actorRole: 'system',
                    actionType: 'PAYOUT_PROOF_UPLOADED',
                    entityType: 'reimbursement',
                    entityId: (int) $reimbursement->id,
                    beforeState: $beforePayout,
                    afterState: $afterState,
                    ipAddress: request()?->ip() ?? '127.0.0.1'
                );
            } else {
                $beforePayout = $payout->toArray();

                $lockedProof->update([
                    'content_match_status' => PayoutProof::MATCH_FAILED_HARD,
                    'extracted_fields_json' => $storedFields,
                    'reference_number' => null,
                ]);

                $payout->update(['status' => Payout::STATUS_PENDING_PROOF]);

                $afterState = $payout->fresh()->toArray();
                $afterState['proof_id'] = $lockedProof->id;
                $afterState['comment'] = implode('; ', $matchResult['hard_errors']);

                AuditLogService::log(
                    actorId: 0,
                    actorRole: 'system',
                    actionType: 'PAYOUT_PROOF_REJECTED',
                    entityType: 'reimbursement',
                    entityId: (int) $reimbursement->id,
                    beforeState: $beforePayout,
                    afterState: $afterState,
                    ipAddress: request()?->ip() ?? '127.0.0.1'
                );
            }

            return $lockedProof->fresh();
        });

        if ($dispatchMaskingJob) {
            DB::afterCommit(static fn () => GenerateMaskedProofJob::dispatch($proof->id));
        }

        return $proof->fresh(['payout', 'reimbursement']);
    }

    /**
     * Process async OCR callback for a Step-2 pre-grant reimbursement proof (`payout_id === null`).
     */
    private function handlePreGrantAiCallback(PayoutProof $lockedProof, array $payload): PayoutProof
    {
        $reimbursement = Reimbursement::with('user')
            ->where('id', $lockedProof->reimbursement_id)
            ->lockForUpdate()
            ->firstOrFail();

        if ($reimbursement->status !== 'approved' || $reimbursement->payout()->exists()) {
            Log::warning('PayoutProofService: ignoring pre-grant AI callback because reimbursement is not in approved state.', [
                'proof_id' => $lockedProof->id,
                'reimbursement_id' => $reimbursement->id,
                'status' => $reimbursement->status,
            ]);

            return $lockedProof;
        }

        $latestPreGrantProofId = PayoutProof::where('reimbursement_id', $reimbursement->id)
            ->whereNull('payout_id')
            ->max('id');

        if ((int) $lockedProof->id !== (int) $latestPreGrantProofId) {
            Log::warning('PayoutProofService: ignoring AI callback for superseded pre-grant proof.', [
                'proof_id' => $lockedProof->id,
                'latest_proof_id' => $latestPreGrantProofId,
                'reimbursement_id' => $reimbursement->id,
            ]);

            return $lockedProof;
        }

        $incomingStatus = strtolower(trim((string) ($payload['status'] ?? '')));
        if (in_array($incomingStatus, ['failed', 'error'], true)) {
            $errorMessage = (string) ($payload['error'] ?? $payload['rejection_reason'] ?? 'AI OCR service failed to extract payout proof fields.');
            $existingFields = is_array($lockedProof->extracted_fields_json) ? $lockedProof->extracted_fields_json : [];
            $lockedProof->update([
                'content_match_status' => PayoutProof::MATCH_VERIFICATION_ERROR,
                'extracted_fields_json' => array_merge($existingFields, ['verification_error' => $errorMessage]),
            ]);

            AuditLogService::log(
                actorId: 0,
                actorRole: 'system',
                actionType: 'PAYOUT_PROOF_REJECTED',
                entityType: 'reimbursement',
                entityId: (int) $reimbursement->id,
                beforeState: null,
                afterState: ['proof_id' => $lockedProof->id, 'pre_grant' => true, 'comment' => $errorMessage],
                ipAddress: request()?->ip() ?? '127.0.0.1'
            );

            return $lockedProof->fresh();
        }

        if ($incomingStatus === 'rejected') {
            $reason = (string) ($payload['rejection_reason'] ?? $payload['error'] ?? 'Proof rejected by AI OCR quality check.');
            $lockedProof->update([
                'content_match_status' => PayoutProof::MATCH_FAILED_HARD,
                'extracted_fields_json' => array_merge($payload, [
                    'hard_errors' => [$reason],
                    'soft_flags' => [],
                ]),
            ]);

            AuditLogService::log(
                actorId: 0,
                actorRole: 'system',
                actionType: 'PAYOUT_PROOF_REJECTED',
                entityType: 'reimbursement',
                entityId: (int) $reimbursement->id,
                beforeState: null,
                afterState: ['proof_id' => $lockedProof->id, 'pre_grant' => true, 'comment' => $reason],
                ipAddress: request()?->ip() ?? '127.0.0.1'
            );

            return $lockedProof->fresh();
        }

        $rawConfidence = $payload['confidence'] ?? $payload['ocr_confidence_score'] ?? null;
        $confidence = is_numeric($rawConfidence) ? (float) $rawConfidence : 0.0;
        $referenceNumber = isset($payload['reference_number']) ? trim((string) $payload['reference_number']) : '';

        $extracted = [
            'amount' => $payload['amount'] ?? $payload['total_amount'] ?? null,
            'transfer_fee' => $payload['transfer_fee'] ?? null,
            'transfer_date' => $payload['transfer_date'] ?? $payload['transaction_date'] ?? null,
            'reference_number' => $referenceNumber !== '' ? $referenceNumber : null,
            'recipient_name' => $payload['recipient_name'] ?? null,
            'account_last4' => $payload['account_last4'] ?? null,
            'confidence' => $confidence,
        ];
        if (!empty($payload['redaction_boxes'])) {
            $extracted['redaction_boxes'] = $payload['redaction_boxes'];
        }
        if (!empty($payload['bounding_boxes'])) {
            $extracted['bounding_boxes'] = $payload['bounding_boxes'];
        }

        $preview = app(PenaltyPaymentService::class)->previewDeduction(
            (int) $reimbursement->user_id,
            round((float) $reimbursement->amount, 2)
        );
        $expectedNetPayout = round((float) ($preview['estimated_net_payout'] ?? $reimbursement->amount), 2);
        $virtualPayout = new Payout([
            'amount' => $expectedNetPayout,
            'approved_at' => $reimbursement->approved_at,
        ]);

        $referenceExists = $referenceNumber !== '' && $this->referenceNumberExists($referenceNumber, $lockedProof->id);
        $matchResult = $this->contentMatcher->match($extracted, $virtualPayout, $reimbursement, $referenceExists);
        $strictPassed = $matchResult['status'] === PayoutProof::MATCH_PASSED;

        $storedFields = array_merge($extracted, [
            'hard_errors' => $strictPassed ? [] : array_values(array_unique(array_merge($matchResult['hard_errors'], $matchResult['soft_flags']))),
            'soft_flags' => $matchResult['soft_flags'],
        ]);

        $lockedProof->update([
            'content_match_status' => $strictPassed ? PayoutProof::MATCH_PASSED : PayoutProof::MATCH_FAILED_HARD,
            'extracted_fields_json' => $storedFields,
            'reference_number' => $strictPassed && $referenceNumber !== '' ? $referenceNumber : null,
        ]);

        AuditLogService::log(
            actorId: 0,
            actorRole: 'system',
            actionType: $strictPassed ? 'PAYOUT_PROOF_VERIFIED' : 'PAYOUT_PROOF_REJECTED',
            entityType: 'reimbursement',
            entityId: (int) $reimbursement->id,
            beforeState: null,
            afterState: [
                'proof_id' => $lockedProof->id,
                'pre_grant' => true,
                'content_match_status' => $strictPassed ? PayoutProof::MATCH_PASSED : PayoutProof::MATCH_FAILED_HARD,
                'comment' => $strictPassed ? null : implode('; ', $storedFields['hard_errors']),
            ],
            ipAddress: request()?->ip() ?? '127.0.0.1'
        );

        return $lockedProof->fresh();
    }

    /**
     * Process async OCR callback for a Cash Advance dispute re-disbursement proof.
     * Strict pass applies the re-disbursement to the existing disbursement row;
     * any failure reopens the dispute for Finance.
     */
    private function handleCashAdvanceRedisbursementAiCallback(PayoutProof $lockedProof, array $payload): PayoutProof
    {
        $advance = CashAdvance::with('requester')
            ->where('id', $lockedProof->cash_advance_id)
            ->lockForUpdate()
            ->firstOrFail();

        if ($advance->status !== 'disputed') {
            Log::warning('PayoutProofService: ignoring cash advance re-disbursement AI callback because advance is not in disputed state.', [
                'proof_id' => $lockedProof->id,
                'cash_advance_id' => $advance->id,
                'status' => $advance->status,
            ]);

            return $lockedProof;
        }

        $latestRedisbursementProofId = PayoutProof::where('cash_advance_id', $advance->id)
            ->where('proof_stage', PayoutProof::STAGE_REDISBURSEMENT)
            ->max('id');

        if ((int) $lockedProof->id !== (int) $latestRedisbursementProofId) {
            Log::warning('PayoutProofService: ignoring AI callback for superseded cash advance re-disbursement proof.', [
                'proof_id' => $lockedProof->id,
                'latest_proof_id' => $latestRedisbursementProofId,
                'cash_advance_id' => $advance->id,
            ]);

            return $lockedProof;
        }

        $dispute = PayoutDispute::where('cash_advance_id', $advance->id)
            ->whereNull('payout_id')
            ->latest('id')
            ->first();

        $incomingStatus = strtolower(trim((string) ($payload['status'] ?? '')));
        if (in_array($incomingStatus, ['failed', 'error'], true)) {
            $errorMessage = (string) ($payload['error'] ?? $payload['rejection_reason'] ?? 'AI OCR service failed to extract payout proof fields.');
            $existingFields = is_array($lockedProof->extracted_fields_json) ? $lockedProof->extracted_fields_json : [];
            $lockedProof->update([
                'content_match_status' => PayoutProof::MATCH_VERIFICATION_ERROR,
                'extracted_fields_json' => array_merge($existingFields, ['verification_error' => $errorMessage]),
            ]);
            app(CashAdvanceDisputeService::class)->reopenDisputeAfterFailedRedisburseProof($lockedProof->fresh(), $errorMessage);

            return $lockedProof->fresh();
        }

        if ($incomingStatus === 'rejected') {
            $reason = (string) ($payload['rejection_reason'] ?? $payload['error'] ?? 'Proof rejected by AI OCR quality check.');
            $lockedProof->update([
                'content_match_status' => PayoutProof::MATCH_FAILED_HARD,
                'extracted_fields_json' => array_merge($payload, [
                    'hard_errors' => [$reason],
                    'soft_flags' => [],
                ]),
            ]);
            app(CashAdvanceDisputeService::class)->reopenDisputeAfterFailedRedisburseProof($lockedProof->fresh(), $reason);

            return $lockedProof->fresh();
        }

        $rawConfidence = $payload['confidence'] ?? $payload['ocr_confidence_score'] ?? null;
        $confidence = is_numeric($rawConfidence) ? (float) $rawConfidence : 0.0;
        $referenceNumber = isset($payload['reference_number']) ? trim((string) $payload['reference_number']) : '';

        $extracted = [
            'amount' => $payload['amount'] ?? $payload['total_amount'] ?? null,
            'transfer_fee' => $payload['transfer_fee'] ?? null,
            'transfer_date' => $payload['transfer_date'] ?? $payload['transaction_date'] ?? null,
            'reference_number' => $referenceNumber !== '' ? $referenceNumber : null,
            'recipient_name' => $payload['recipient_name'] ?? null,
            'account_last4' => $payload['account_last4'] ?? null,
            'confidence' => $confidence,
        ];
        if (!empty($payload['redaction_boxes'])) {
            $extracted['redaction_boxes'] = $payload['redaction_boxes'];
        }
        if (!empty($payload['bounding_boxes'])) {
            $extracted['bounding_boxes'] = $payload['bounding_boxes'];
        }

        $expectedAmount = $dispute?->difference_amount !== null
            ? (float) $dispute->difference_amount
            : round((float) $advance->amount, 2);
        $virtualPayout = new Payout([
            'amount' => $expectedAmount,
            'approved_at' => $this->cashAdvanceApprovedAt($advance),
        ]);
        $preparedAdvance = $this->prepareCashAdvanceForMatching($advance);

        $referenceExists = $referenceNumber !== '' && $this->referenceNumberExists($referenceNumber, $lockedProof->id);
        $matchResult = $this->contentMatcher->match($extracted, $virtualPayout, $preparedAdvance, $referenceExists, $expectedAmount);
        $strictPassed = $matchResult['status'] === PayoutProof::MATCH_PASSED;

        $storedFields = array_merge($extracted, [
            'hard_errors' => $strictPassed ? [] : array_values(array_unique(array_merge($matchResult['hard_errors'], $matchResult['soft_flags']))),
            'soft_flags' => $matchResult['soft_flags'],
        ]);

        $lockedProof->update([
            'content_match_status' => $strictPassed ? PayoutProof::MATCH_PASSED : PayoutProof::MATCH_FAILED_HARD,
            'extracted_fields_json' => $storedFields,
            'reference_number' => $strictPassed && $referenceNumber !== '' ? $referenceNumber : null,
        ]);

        if ($strictPassed) {
            $proofId = (int) $lockedProof->id;
            DB::afterCommit(static fn () => GenerateCashAdvanceMaskedProofJob::dispatch($proofId));
            app(CashAdvanceDisputeService::class)->applyVerifiedCashAdvanceRedisburse($lockedProof->fresh());
        } else {
            app(CashAdvanceDisputeService::class)->reopenDisputeAfterFailedRedisburseProof(
                $lockedProof->fresh(),
                implode('; ', $storedFields['hard_errors']) ?: 'Re-disbursement proof failed automated verification.'
            );
        }

        return $lockedProof->fresh();
    }

    /**
     * Process async OCR callback for a Step-2 pre-grant cash advance proof (`payout_id === null`).
     */
    private function handleCashAdvancePreGrantAiCallback(PayoutProof $lockedProof, array $payload): PayoutProof
    {
        $advance = CashAdvance::with('requester')
            ->where('id', $lockedProof->cash_advance_id)
            ->lockForUpdate()
            ->firstOrFail();

        if ($advance->status !== 'approved' || $advance->disbursement()->exists()) {
            Log::warning('PayoutProofService: ignoring cash advance pre-grant AI callback because advance is not in approved state.', [
                'proof_id' => $lockedProof->id,
                'cash_advance_id' => $advance->id,
                'status' => $advance->status,
            ]);

            return $lockedProof;
        }

        $latestPreGrantProofId = PayoutProof::where('cash_advance_id', $advance->id)
            ->whereNull('payout_id')
            ->max('id');

        if ((int) $lockedProof->id !== (int) $latestPreGrantProofId) {
            Log::warning('PayoutProofService: ignoring AI callback for superseded cash advance pre-grant proof.', [
                'proof_id' => $lockedProof->id,
                'latest_proof_id' => $latestPreGrantProofId,
                'cash_advance_id' => $advance->id,
            ]);

            return $lockedProof;
        }

        $incomingStatus = strtolower(trim((string) ($payload['status'] ?? '')));
        if (in_array($incomingStatus, ['failed', 'error'], true)) {
            $errorMessage = (string) ($payload['error'] ?? $payload['rejection_reason'] ?? 'AI OCR service failed to extract payout proof fields.');
            $existingFields = is_array($lockedProof->extracted_fields_json) ? $lockedProof->extracted_fields_json : [];
            $lockedProof->update([
                'content_match_status' => PayoutProof::MATCH_VERIFICATION_ERROR,
                'extracted_fields_json' => array_merge($existingFields, ['verification_error' => $errorMessage]),
            ]);

            AuditLogService::log(
                actorId: 0,
                actorRole: 'system',
                actionType: 'PAYOUT_PROOF_REJECTED',
                entityType: 'cash_advance',
                entityId: (int) $advance->id,
                beforeState: null,
                afterState: ['proof_id' => $lockedProof->id, 'pre_grant' => true, 'comment' => $errorMessage],
                ipAddress: request()?->ip() ?? '127.0.0.1'
            );

            return $lockedProof->fresh();
        }

        if ($incomingStatus === 'rejected') {
            $reason = (string) ($payload['rejection_reason'] ?? $payload['error'] ?? 'Proof rejected by AI OCR quality check.');
            $lockedProof->update([
                'content_match_status' => PayoutProof::MATCH_FAILED_HARD,
                'extracted_fields_json' => array_merge($payload, [
                    'hard_errors' => [$reason],
                    'soft_flags' => [],
                ]),
            ]);

            AuditLogService::log(
                actorId: 0,
                actorRole: 'system',
                actionType: 'PAYOUT_PROOF_REJECTED',
                entityType: 'cash_advance',
                entityId: (int) $advance->id,
                beforeState: null,
                afterState: ['proof_id' => $lockedProof->id, 'pre_grant' => true, 'comment' => $reason],
                ipAddress: request()?->ip() ?? '127.0.0.1'
            );

            return $lockedProof->fresh();
        }

        $rawConfidence = $payload['confidence'] ?? $payload['ocr_confidence_score'] ?? null;
        $confidence = is_numeric($rawConfidence) ? (float) $rawConfidence : 0.0;
        $referenceNumber = isset($payload['reference_number']) ? trim((string) $payload['reference_number']) : '';

        $extracted = [
            'amount' => $payload['amount'] ?? $payload['total_amount'] ?? null,
            'transfer_fee' => $payload['transfer_fee'] ?? null,
            'transfer_date' => $payload['transfer_date'] ?? $payload['transaction_date'] ?? null,
            'reference_number' => $referenceNumber !== '' ? $referenceNumber : null,
            'recipient_name' => $payload['recipient_name'] ?? null,
            'account_last4' => $payload['account_last4'] ?? null,
            'confidence' => $confidence,
        ];
        if (!empty($payload['redaction_boxes'])) {
            $extracted['redaction_boxes'] = $payload['redaction_boxes'];
        }
        if (!empty($payload['bounding_boxes'])) {
            $extracted['bounding_boxes'] = $payload['bounding_boxes'];
        }

        $advance = $this->prepareCashAdvanceForMatching($advance);
        $virtualPayout = new Payout([
            'amount' => round((float) $advance->amount, 2),
            'approved_at' => $this->cashAdvanceApprovedAt($advance),
        ]);

        $referenceExists = $referenceNumber !== '' && $this->referenceNumberExists($referenceNumber, $lockedProof->id);
        $matchResult = $this->contentMatcher->match($extracted, $virtualPayout, $advance, $referenceExists);
        $strictPassed = $matchResult['status'] === PayoutProof::MATCH_PASSED;

        $storedFields = array_merge($extracted, [
            'hard_errors' => $strictPassed ? [] : array_values(array_unique(array_merge($matchResult['hard_errors'], $matchResult['soft_flags']))),
            'soft_flags' => $matchResult['soft_flags'],
        ]);

        $lockedProof->update([
            'content_match_status' => $strictPassed ? PayoutProof::MATCH_PASSED : PayoutProof::MATCH_FAILED_HARD,
            'extracted_fields_json' => $storedFields,
            'reference_number' => $strictPassed && $referenceNumber !== '' ? $referenceNumber : null,
        ]);

        AuditLogService::log(
            actorId: 0,
            actorRole: 'system',
            actionType: $strictPassed ? 'PAYOUT_PROOF_VERIFIED' : 'PAYOUT_PROOF_REJECTED',
            entityType: 'cash_advance',
            entityId: (int) $advance->id,
            beforeState: null,
            afterState: [
                'proof_id' => $lockedProof->id,
                'pre_grant' => true,
                'content_match_status' => $strictPassed ? PayoutProof::MATCH_PASSED : PayoutProof::MATCH_FAILED_HARD,
                'comment' => $strictPassed ? null : implode('; ', $storedFields['hard_errors']),
            ],
            ipAddress: request()?->ip() ?? '127.0.0.1'
        );

        if ($strictPassed) {
            $proofId = (int) $lockedProof->id;
            DB::afterCommit(static fn () => GenerateCashAdvanceMaskedProofJob::dispatch($proofId));
        }

        return $lockedProof->fresh();
    }

    /**
     * Audited Finance override for a soft-flagged (`needs_override`) disbursement proof.
     *
     * @return array{payout: Payout, proof: PayoutProof}
     */
    public function overrideProof(
        User $actor,
        Reimbursement $reimbursement,
        string $reason,
        ?string $password,
        string $ipAddress,
        Request $requestContext,
        ?int $proofId = null
    ): array {
        if ((int) $reimbursement->user_id === (int) $actor->id) {
            throw new AuthorizationException('Forbidden. Self-override of payout proof is prohibited.');
        }

        $trimmedReason = trim($reason);
        if (mb_strlen($trimmedReason, 'UTF-8') < 20) {
            throw ValidationException::withMessages([
                'reason' => ['Override justification must be at least 20 characters.'],
            ]);
        }

        $payout = $reimbursement->payout()->first();
        if (!$payout) {
            throw new ConflictHttpException("Reimbursement #{$reimbursement->id} does not have a payout record.");
        }

        if ((string) $payout->status !== Payout::STATUS_PENDING_PROOF) {
            throw new ConflictHttpException("Payout #{$payout->id} cannot be overridden while in '{$payout->status}' status.");
        }

        $latestProof = $payout->latestDisbursementProof()->first();
        $proof = $proofId !== null
            ? $payout->proofs()
                ->whereIn('proof_stage', [PayoutProof::STAGE_DISBURSEMENT, PayoutProof::STAGE_REDISBURSEMENT])
                ->findOrFail($proofId)
            : $latestProof;

        if (!$proof) {
            throw ValidationException::withMessages([
                'proof' => ['No disbursement proof found for this payout.'],
            ]);
        }

        if ($proof->content_match_status !== PayoutProof::MATCH_NEEDS_OVERRIDE) {
            throw ValidationException::withMessages([
                'proof' => ["Only proofs with status 'needs_override' can be overridden (current status: '{$proof->content_match_status}')."],
            ]);
        }

        if ($latestProof === null || (int) $proof->id !== (int) $latestProof->id) {
            throw new ConflictHttpException("Proof #{$proof->id} is stale and cannot be overridden because a newer disbursement proof exists.");
        }

        if (!PasswordVerificationService::verify($requestContext, (string) ($password ?? ''))) {
            throw ValidationException::withMessages([
                'password' => ['Invalid password. Please try again.'],
            ]);
        }

        /** @var array{payout: Payout, proof: PayoutProof} $persisted */
        $persisted = DB::transaction(function () use (
            $actor,
            $reimbursement,
            $payout,
            $proof,
            $trimmedReason,
            $ipAddress
        ): array {
            $lockedPayout = Payout::where('id', $payout->id)->lockForUpdate()->firstOrFail();
            $lockedProof = PayoutProof::where('id', $proof->id)->lockForUpdate()->firstOrFail();

            if ($lockedProof->content_match_status !== PayoutProof::MATCH_NEEDS_OVERRIDE) {
                throw ValidationException::withMessages([
                    'proof' => ["Only proofs with status 'needs_override' can be overridden (current status: '{$lockedProof->content_match_status}')."],
                ]);
            }

            if ((string) $lockedPayout->status !== Payout::STATUS_PENDING_PROOF) {
                throw new ConflictHttpException("Payout #{$lockedPayout->id} cannot be overridden while in '{$lockedPayout->status}' status.");
            }

            $latestDisbursementProofId = PayoutProof::where('payout_id', $lockedPayout->id)
                ->whereIn('proof_stage', [PayoutProof::STAGE_DISBURSEMENT, PayoutProof::STAGE_REDISBURSEMENT])
                ->max('id');

            if ((int) $lockedProof->id !== (int) $latestDisbursementProofId) {
                throw new ConflictHttpException("Proof #{$lockedProof->id} is stale and cannot be overridden because a newer disbursement proof exists.");
            }

            if (!empty($lockedProof->reference_number) && $this->referenceNumberExists((string) $lockedProof->reference_number, (int) $lockedProof->id)) {
                throw new ConflictHttpException("Duplicate reference number '{$lockedProof->reference_number}' has already been used on another verified payout proof.");
            }

            $beforeProof = $lockedProof->toArray();

            $lockedProof->update([
                'content_match_status' => PayoutProof::MATCH_OVERRIDDEN,
                'override_by' => (int) $actor->id,
                'override_reason' => $trimmedReason,
            ]);

            $lockedPayout->update(['status' => Payout::STATUS_VERIFYING]);

            $afterProof = $lockedProof->fresh()->toArray();
            $afterProof['payout_id'] = $lockedPayout->id;
            $afterProof['proof_id'] = $lockedProof->id;
            $afterProof['comment'] = $trimmedReason;

            AuditLogService::log(
                actorId: (int) $actor->id,
                actorRole: (string) ($actor->role ?? 'finance'),
                actionType: 'PAYOUT_PROOF_OVERRIDDEN',
                entityType: 'reimbursement',
                entityId: (int) $reimbursement->id,
                beforeState: $beforeProof,
                afterState: $afterProof,
                ipAddress: $ipAddress
            );

            return [
                'payout' => $lockedPayout,
                'proof' => $lockedProof,
            ];
        });

        $overrideProofId = (int) $persisted['proof']->id;
        DB::afterCommit(static fn () => GenerateMaskedProofJob::dispatch($overrideProofId));

        return [
            'payout' => $persisted['payout']->fresh(),
            'proof' => $persisted['proof']->fresh(),
        ];
    }

    /**
     * Resolve a role-scoped storage URL for a payout proof.
     * Employees receive ONLY masked_file_path; Finance/Admin receive file_path.
     */
    public function getSignedProofUrl(PayoutProof $proof, User $viewer, bool $canManage): string
    {
        if (! $canManage && $proof->cash_advance_id) {
            $advance = $proof->relationLoaded('cashAdvance')
                ? $proof->cashAdvance
                : $proof->cashAdvance()->first();

            if (! $advance || (int) $advance->user_id !== (int) $viewer->id) {
                throw new AuthorizationException('Forbidden. You do not have permission to view this payout proof.');
            }

            $targetPath = $proof->masked_file_path;
            if (empty($targetPath)) {
                throw new NotFoundHttpException('Masked disbursement proof is not yet available.');
            }

            return $this->resolveStorageUrl($targetPath, 15);
        }

        $payout = $proof->relationLoaded('payout')
            ? $proof->payout
            : $proof->payout()->with('reimbursement')->first();

        $reimbursement = $payout?->relationLoaded('reimbursement')
            ? $payout->reimbursement
            : $payout?->reimbursement()->first();

        if (!$canManage) {
            if (!$reimbursement || (int) $reimbursement->user_id !== (int) $viewer->id) {
                throw new AuthorizationException('Forbidden. You do not have permission to view this payout proof.');
            }

            $targetPath = $proof->masked_file_path;
            if (empty($targetPath)) {
                throw new NotFoundHttpException('Masked disbursement proof is not yet available.');
            }
        } else {
            $targetPath = $proof->file_path;
            if (empty($targetPath)) {
                throw new NotFoundHttpException('Disbursement proof file is not available.');
            }
        }

        return $this->resolveStorageUrl($targetPath, 15);
    }

    /**
     * Resolve an s3 temporary URL when supported, or a clean local / fake-disk fallback URL.
     */
    public function resolveStorageUrl(string $path, int $ttlMinutes = 15): string
    {
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        try {
            $disk = Storage::disk('supabase');

            if (method_exists($disk, 'providesTemporaryUrls') && $disk->providesTemporaryUrls()) {
                return $disk->temporaryUrl($path, now()->addMinutes($ttlMinutes));
            }

            $resolved = $disk->url($path);
            if (str_starts_with($resolved, 'http://') || str_starts_with($resolved, 'https://')) {
                return $resolved;
            }

            $configuredBase = rtrim((string) config('filesystems.disks.supabase.url', ''), '/');
            if ($configuredBase !== '') {
                return $configuredBase . '/' . ltrim($path, '/');
            }

            return url($resolved);
        } catch (\Throwable $e) {
            Log::error('PayoutProofService: failed to resolve Supabase proof URL.', [
                'path' => $path,
                'error' => $e->getMessage(),
            ]);

            throw new ServiceUnavailableHttpException(
                null,
                'Proof storage service is temporarily unavailable.',
                $e
            );
        }
    }

    /**
     * Recover from exhausted async OCR or masking job failures by marking verification_error,
     * reverting payout.status to pending_proof, logging the failure, and alerting Admins.
     */
    public function markVerificationError(int $proofId, string $errorMessage): void
    {
        DB::transaction(function () use ($proofId, $errorMessage) {
            $proof = PayoutProof::where('id', $proofId)->lockForUpdate()->first();
            if (!$proof) {
                return;
            }

            if ($proof->payout_id === null) {
                $existingFields = is_array($proof->extracted_fields_json) ? $proof->extracted_fields_json : [];
                if ($proof->content_match_status !== PayoutProof::MATCH_VERIFICATION_ERROR) {
                    $proof->update([
                        'content_match_status' => PayoutProof::MATCH_VERIFICATION_ERROR,
                        'extracted_fields_json' => array_merge($existingFields, ['verification_error' => $errorMessage]),
                    ]);
                }

                if ($proof->reimbursement_id) {
                    AuditLogService::log(
                        actorId: 0,
                        actorRole: 'system',
                        actionType: 'PAYOUT_PROOF_REJECTED',
                        entityType: 'reimbursement',
                        entityId: (int) $proof->reimbursement_id,
                        beforeState: null,
                        afterState: [
                            'proof_id' => $proof->id,
                            'pre_grant' => true,
                            'comment' => $errorMessage,
                        ],
                        ipAddress: request()?->ip() ?? '127.0.0.1'
                    );
                } elseif ($proof->cash_advance_id) {
                    AuditLogService::log(
                        actorId: 0,
                        actorRole: 'system',
                        actionType: 'PAYOUT_PROOF_REJECTED',
                        entityType: 'cash_advance',
                        entityId: (int) $proof->cash_advance_id,
                        beforeState: null,
                        afterState: [
                            'proof_id' => $proof->id,
                            'pre_grant' => true,
                            'comment' => $errorMessage,
                        ],
                        ipAddress: request()?->ip() ?? '127.0.0.1'
                    );

                    if ($proof->proof_stage === PayoutProof::STAGE_REDISBURSEMENT) {
                        app(CashAdvanceDisputeService::class)->reopenDisputeAfterFailedRedisburseProof($proof->fresh(), $errorMessage);
                    }
                }

                return;
            }

            $payout = Payout::where('id', $proof->payout_id)->lockForUpdate()->first();
            if (!$payout) {
                return;
            }

            $reimbursement = Reimbursement::find($payout->reimbursement_id);
            $this->applyVerificationErrorLocked($proof, $payout, $reimbursement, $errorMessage);
        });
    }

    private function applyVerificationErrorLocked(
        PayoutProof $proof,
        Payout $payout,
        ?Reimbursement $reimbursement,
        string $errorMessage
    ): void {
        $beforePayout = $payout->toArray();

        if (empty($proof->masked_file_path) && $proof->content_match_status !== PayoutProof::MATCH_VERIFICATION_ERROR) {
            $existingFields = is_array($proof->extracted_fields_json) ? $proof->extracted_fields_json : [];
            $proof->update([
                'content_match_status' => PayoutProof::MATCH_VERIFICATION_ERROR,
                'extracted_fields_json' => array_merge($existingFields, ['verification_error' => $errorMessage]),
            ]);
        }

        if ($payout->status === Payout::STATUS_VERIFYING) {
            $payout->update(['status' => Payout::STATUS_PENDING_PROOF]);
        }

        if ($reimbursement) {
            $afterState = $payout->fresh()->toArray();
            $afterState['proof_id'] = $proof->id;
            $afterState['comment'] = $errorMessage;

            AuditLogService::log(
                actorId: 0,
                actorRole: 'system',
                actionType: 'PAYOUT_PROOF_REJECTED',
                entityType: 'reimbursement',
                entityId: (int) $reimbursement->id,
                beforeState: $beforePayout,
                afterState: $afterState,
                ipAddress: request()?->ip() ?? '127.0.0.1'
            );
        }

        $recordId = (int) ($reimbursement?->id ?? $payout->reimbursement_id);
        $claimRef = $reimbursement?->reference_no ?? "RMB-#{$recordId}";

        NotificationService::notifyAdmins(
            type: 'admin_payout_verification_error',
            module: 'Reimbursement',
            title: 'Payout Proof Verification Error',
            message: "Automated proof verification failed for {$claimRef} (Payout #{$payout->id}, Proof #{$proof->id}). Payout reverted to Pending Proof so you can re-upload.",
            recordLink: "/reimbursements?view={$recordId}",
            recordType: 'reimbursement',
            recordId: $recordId,
            metadata: [
                'payout_id' => $payout->id,
                'proof_id' => $proof->id,
                'error' => $errorMessage,
            ]
        );
    }

    private function uploadToSupabase(
        string $path,
        string $binaryContent,
        int $payoutId,
        int $reimbursementId,
        string $proofStage
    ): void {
        try {
            $stored = Storage::disk('supabase')->put($path, $binaryContent);
            if ($stored === false) {
                throw new \RuntimeException("Storage::disk('supabase')->put returned false.");
            }
        } catch (\Throwable $e) {
            Log::error('PayoutProofService: failed to upload proof to Supabase storage.', [
                'payout_id' => $payoutId,
                'reimbursement_id' => $reimbursementId,
                'proof_stage' => $proofStage,
                'path' => $path,
                'error' => $e->getMessage(),
            ]);

            throw new ServiceUnavailableHttpException(
                null,
                'Proof storage service is temporarily unavailable. Please try again shortly.',
                $e
            );
        }
    }

    private function cleanupStorageFile(string $path): void
    {
        try {
            Storage::disk('supabase')->delete($path);
        } catch (\Throwable $e) {
            Log::warning('PayoutProofService: failed to cleanup uploaded proof after transaction rollback.', [
                'path' => $path,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function buildRawStoragePath(int $payoutId, string $mimeType): string
    {
        $ext = match ($mimeType) {
            'application/pdf' => 'pdf',
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            default => 'bin',
        };

        return "payout-proofs/raw/{$payoutId}/" . Str::uuid() . ".{$ext}";
    }

    private function resolveMimeType(UploadedFile $file): string
    {
        $guessed = strtolower(trim((string) ($file->getMimeType() ?: '')));
        $client = strtolower(trim((string) ($file->getClientMimeType() ?: '')));

        $normGuessed = $guessed === 'image/jpg' ? 'image/jpeg' : $guessed;
        $normClient = $client === 'image/jpg' ? 'image/jpeg' : $client;

        if ($normGuessed !== '' && $normGuessed !== 'application/octet-stream') {
            return $normGuessed;
        }

        if ($normClient !== '' && $normClient !== 'application/octet-stream') {
            return $normClient;
        }

        $ext = strtolower(trim((string) $file->getClientOriginalExtension()));

        return match ($ext) {
            'pdf' => 'application/pdf',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            default => $normGuessed !== '' ? $normGuessed : ($normClient !== '' ? $normClient : 'application/octet-stream'),
        };
    }

    public function fileHashExists(string $fileHash, ?int $excludeProofId = null): bool
    {
        return PayoutProof::query()
            ->where('file_hash', $fileHash)
            ->whereIn('proof_stage', [PayoutProof::STAGE_DISBURSEMENT, PayoutProof::STAGE_REDISBURSEMENT])
            ->whereIn('content_match_status', [
                PayoutProof::MATCH_PASSED,
                PayoutProof::MATCH_OVERRIDDEN,
                PayoutProof::MATCH_PENDING,
                PayoutProof::MATCH_NEEDS_OVERRIDE,
            ])
            ->when($excludeProofId !== null, fn ($q) => $q->where('id', '!=', $excludeProofId))
            ->exists();
    }

    public function referenceNumberExists(string $referenceNumber, ?int $excludeProofId = null): bool
    {
        return PayoutProof::query()
            ->where('reference_number', $referenceNumber)
            ->whereIn('proof_stage', [PayoutProof::STAGE_DISBURSEMENT, PayoutProof::STAGE_REDISBURSEMENT])
            ->whereIn('content_match_status', [
                PayoutProof::MATCH_PASSED,
                PayoutProof::MATCH_OVERRIDDEN,
            ])
            ->when($excludeProofId !== null, fn ($q) => $q->where('id', '!=', $excludeProofId))
            ->exists();
    }

    /**
     * @param array<int, string> $reasons
     */
    private function logProofRejection(
        User $actor,
        int $reimbursementId,
        int $payoutId,
        ?int $cashAdvanceId,
        string $fileHash,
        array $reasons,
        string $ipAddress
    ): void {
        if ($cashAdvanceId !== null) {
            $this->logCashAdvanceProofRejected($actor, $cashAdvanceId, $fileHash, $reasons, $ipAddress);

            return;
        }

        $this->logProofRejected($actor, $reimbursementId, $payoutId, $fileHash, $reasons, $ipAddress);
    }

    /**
     * @param array<int, string> $reasons
     */
    private function logCashAdvanceProofRejected(
        User $actor,
        int $cashAdvanceId,
        string $fileHash,
        array $reasons,
        string $ipAddress
    ): void {
        DB::transaction(function () use ($actor, $cashAdvanceId, $fileHash, $reasons, $ipAddress) {
            AuditLogService::log(
                actorId: (int) $actor->id,
                actorRole: (string) ($actor->role ?? 'finance'),
                actionType: 'PAYOUT_PROOF_REJECTED',
                entityType: 'cash_advance',
                entityId: $cashAdvanceId,
                beforeState: null,
                afterState: [
                    'cash_advance_id' => $cashAdvanceId,
                    'pre_grant' => true,
                    'file_hash' => $fileHash,
                    'comment' => implode('; ', $reasons),
                ],
                ipAddress: $ipAddress
            );
        });
    }

    /**
     * @param array<int, string> $reasons
     */
    private function logProofRejected(
        User $actor,
        int $reimbursementId,
        int $payoutId,
        string $fileHash,
        array $reasons,
        string $ipAddress
    ): void {
        DB::transaction(function () use ($actor, $reimbursementId, $payoutId, $fileHash, $reasons, $ipAddress) {
            AuditLogService::log(
                actorId: (int) $actor->id,
                actorRole: (string) ($actor->role ?? 'finance'),
                actionType: 'PAYOUT_PROOF_REJECTED',
                entityType: 'reimbursement',
                entityId: $reimbursementId,
                beforeState: null,
                afterState: [
                    'payout_id' => $payoutId,
                    'file_hash' => $fileHash,
                    'comment' => implode('; ', $reasons),
                ],
                ipAddress: $ipAddress
            );
        });
    }
}
