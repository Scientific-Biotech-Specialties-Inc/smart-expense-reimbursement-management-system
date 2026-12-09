<?php

namespace App\Modules\Penalties\Services;

use App\Modules\AuditLogs\Services\AuditLogService;
use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Penalties\Jobs\DispatchPenaltyProofToAiService;
use App\Modules\Penalties\Models\CompanyPaymentAccount;
use App\Modules\Penalties\Models\PenaltyPayment;
use App\Modules\Penalties\Models\PenaltySettlement;
use App\Modules\Reimbursements\Models\PayoutProof;
use App\Modules\Shared\Services\PasswordVerificationService;
use App\Modules\Shared\Services\PdfTextExtractor;
use App\Modules\Shared\Services\PenaltyPaymentService;
use App\Modules\Shared\Services\ProofMetadataScanner;
use App\Modules\Users\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class PenaltySettlementService
{
    public function __construct(
        private readonly ProofMetadataScanner $metadataScanner,
        private readonly PdfTextExtractor $pdfTextExtractor,
        private readonly PenaltyProofContentMatcher $contentMatcher,
        private readonly PenaltyPaymentService $penaltyPaymentService
    ) {}

    /**
     * Submit an employee's overdue liquidation penalty payment + proof of payment.
     */
    public function submitSettlement(
        User $user,
        array $data,
        UploadedFile $file,
        string $ipAddress
    ): PenaltySettlement {
        $cashAdvanceId = (int) $data['cash_advance_id'];
        $cashAdvance = CashAdvance::findOrFail($cashAdvanceId);

        if ((int) $cashAdvance->user_id !== (int) $user->id) {
            throw new AuthorizationException('You may only settle penalties for your own cash advances.');
        }

        $channel = CompanyPaymentAccount::where('id', (int) $data['company_payment_account_id'])
            ->where('is_active', true)
            ->first();

        if (!$channel) {
            throw ValidationException::withMessages([
                'company_payment_account_id' => ['Selected payment channel is invalid or inactive.'],
            ]);
        }

        if (!empty($data['payment_method']) && $data['payment_method'] !== $channel->channel_type) {
            throw ValidationException::withMessages([
                'payment_method' => ['Payment method does not match the selected SBSI payment account.'],
            ]);
        }

        $unpaidSummary = $this->penaltyPaymentService->getUnpaidPenaltiesForUser((int) $user->id, false);
        $advanceSummary = collect($unpaidSummary['advances'])->firstWhere('cash_advance_id', $cashAdvanceId);

        if (!$advanceSummary || (float) $advanceSummary['unpaid_penalty'] <= 0.0) {
            throw new ConflictHttpException("Cash Advance {$cashAdvance->reference_no} has no unsettled penalty balance.");
        }

        $expectedUnpaid = round((float) $advanceSummary['unpaid_penalty'], 2);
        $amountPaid = round((float) $data['amount_paid'], 2);

        if (abs($amountPaid - $expectedUnpaid) > 0.01) {
            throw ValidationException::withMessages([
                'amount_paid' => [
                    'Full settlement is required for this cash advance. Expected amount: PHP ' . number_format($expectedUnpaid, 2) . '.',
                ],
            ]);
        }

        $hasPending = PenaltySettlement::where('cash_advance_id', $cashAdvanceId)
            ->where('status', PenaltySettlement::STATUS_PENDING_VERIFICATION)
            ->exists();

        if ($hasPending) {
            throw new ConflictHttpException("Cash Advance {$cashAdvance->reference_no} already has a penalty settlement pending Finance verification.");
        }

        $referenceNumber = trim((string) $data['reference_number']);
        if ($this->referenceNumberExists($referenceNumber)) {
            throw new ConflictHttpException("Duplicate reference number '{$referenceNumber}' has already been used on another payment proof.");
        }

        $binaryContent = $this->readFileBytes($file);
        $mimeType = $this->resolveMimeType($file);
        $scan = $this->metadataScanner->scan($binaryContent, $mimeType, 'penalty_settlement');

        if ($scan['status'] === ProofMetadataScanner::METADATA_FAILED_TAMPER) {
            throw ValidationException::withMessages([
                'proof' => [$scan['reason'] ?? 'Proof file failed metadata and tampering verification.'],
            ]);
        }

        if ($this->fileHashExists($scan['file_hash'])) {
            throw new ConflictHttpException('Duplicate proof file detected. This receipt image or PDF has already been used.');
        }

        $normalizedMime = (string) ($scan['flags']['mime_type'] ?? $mimeType);
        $ext = match ($normalizedMime) {
            'application/pdf' => 'pdf',
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            default => 'bin',
        };
        $storagePath = "penalty-proofs/{$user->id}/" . Str::uuid() . ".{$ext}";

        $contentMatchStatus = PenaltySettlement::MATCH_PENDING;
        $extractedFields = null;
        $dispatchAi = false;

        $draftSettlement = new PenaltySettlement([
            'amount_paid' => $amountPaid,
            'payment_date' => $data['payment_date'],
            'reference_number' => $referenceNumber,
            'recipient_account_name' => $channel->account_name,
            'recipient_account_number' => $channel->account_number,
        ]);

        $extractedText = $normalizedMime === 'application/pdf'
            ? $this->pdfTextExtractor->extractText($binaryContent)
            : null;

        if ($extractedText !== null) {
            $parsed = $this->pdfTextExtractor->parseFields($extractedText);
            $matchResult = $this->contentMatcher->match($parsed, $draftSettlement);
            $contentMatchStatus = $matchResult['status'];
            $extractedFields = array_merge($parsed, [
                'low_confidence' => $matchResult['low_confidence'],
                'flags' => $matchResult['flags'],
                'comparisons' => $matchResult['comparisons'],
            ]);
        } else {
            $dispatchAi = true;
        }

        $this->uploadToSupabase($storagePath, $binaryContent, $cashAdvanceId, (int) $user->id);

        $committed = false;

        try {
            $settlement = DB::transaction(function () use (
                $user,
                $cashAdvance,
                $channel,
                $amountPaid,
                $data,
                $referenceNumber,
                $storagePath,
                $normalizedMime,
                $scan,
                $contentMatchStatus,
                $extractedFields,
                $dispatchAi,
                $ipAddress,
                &$committed
            ) {
                // Re-check uniqueness & pending lock inside transaction
                CashAdvance::where('id', $cashAdvance->id)->lockForUpdate()->firstOrFail();

                if (PenaltySettlement::where('cash_advance_id', $cashAdvance->id)
                    ->where('status', PenaltySettlement::STATUS_PENDING_VERIFICATION)
                    ->exists()
                ) {
                    throw new ConflictHttpException("Cash Advance {$cashAdvance->reference_no} already has a penalty settlement pending verification.");
                }

                if ($this->fileHashExists($scan['file_hash'])) {
                    throw new ConflictHttpException('Duplicate proof file detected. This receipt image or PDF has already been used.');
                }

                if ($this->referenceNumberExists($referenceNumber)) {
                    throw new ConflictHttpException("Duplicate reference number '{$referenceNumber}' has already been used.");
                }

                $settlement = PenaltySettlement::create([
                    'settlement_reference' => 'PSET-TEMP-' . Str::upper(Str::random(10)),
                    'transfer_note_code' => PenaltySettlement::deriveTransferNote($cashAdvance),
                    'cash_advance_id' => $cashAdvance->id,
                    'user_id' => $user->id,
                    'company_payment_account_id' => $channel->id,
                    'payment_method' => $channel->channel_type,
                    'payment_provider' => $channel->provider_name,
                    'recipient_account_name' => $channel->account_name,
                    'recipient_account_number' => $channel->account_number,
                    'amount_paid' => $amountPaid,
                    'payment_date' => $data['payment_date'],
                    'reference_number' => $referenceNumber,
                    'proof_file_path' => $storagePath,
                    'proof_mime_type' => $normalizedMime,
                    'proof_file_hash' => $scan['file_hash'],
                    'metadata_status' => $scan['status'],
                    'metadata_flags_json' => $scan['flags'],
                    'content_match_status' => $contentMatchStatus,
                    'extracted_fields_json' => $extractedFields,
                    'status' => PenaltySettlement::STATUS_PENDING_VERIFICATION,
                ]);

                $year = $settlement->created_at ? $settlement->created_at->format('Y') : date('Y');
                $finalRef = 'PSET-' . $year . '-' . str_pad((string) $settlement->id, 5, '0', STR_PAD_LEFT);
                $settlement->update(['settlement_reference' => $finalRef]);

                AuditLogService::log(
                    actorId: (int) $user->id,
                    actorRole: (string) ($user->role ?? 'employee'),
                    actionType: 'PENALTY_SETTLEMENT_SUBMITTED',
                    entityType: 'penalty_settlement',
                    entityId: (int) $settlement->id,
                    beforeState: null,
                    afterState: [
                        'settlement_reference' => $finalRef,
                        'cash_advance_id' => $cashAdvance->id,
                        'cash_advance_reference_no' => $cashAdvance->reference_no,
                        'transfer_note_code' => $settlement->transfer_note_code,
                        'payment_method' => $channel->channel_type,
                        'payment_provider' => $channel->provider_name,
                        'amount' => $amountPaid,
                        'reference_number' => $referenceNumber,
                        'status' => PenaltySettlement::STATUS_PENDING_VERIFICATION,
                        'comment' => "Submitted {$channel->provider_name} penalty settlement {$finalRef} (Ref: {$referenceNumber}) for {$cashAdvance->reference_no}.",
                    ],
                    ipAddress: $ipAddress
                );

                if ($dispatchAi) {
                    $settlementId = (int) $settlement->id;
                    DB::afterCommit(static fn () => DispatchPenaltyProofToAiService::dispatch($settlementId));
                }

                $committed = true;

                return $settlement->fresh(['cashAdvance', 'companyPaymentAccount', 'user']);
            });
        } catch (\Throwable $e) {
            if (!$committed) {
                $this->cleanupStorageFile($storagePath);
            }
            throw $e;
        }

        $this->safeNotify(function () use ($user, $cashAdvance, $settlement, $channel, $amountPaid) {
            NotificationService::notifyAdmins(
                type: 'admin_penalty_settlement_submitted',
                module: 'Penalties',
                title: 'Overdue Settlement Pending Verification',
                message: "{$user->name} submitted a {$channel->provider_name} overdue settlement of " . NotificationService::formatPhp($amountPaid) . " ({$settlement->settlement_reference}) for {$cashAdvance->reference_no}.",
                recordLink: '/admin/penalties?tab=settlements',
                recordType: 'penalty_settlement',
                recordId: (int) $settlement->id
            );
        });

        return $settlement;
    }

    /**
     * Step 2 pre-submit upload: scan metadata, check duplicate file_hash, extract fields (sync PDF or async OCR),
     * and persist a draft settlement so the frontend auto-fills Reference Number and Payment Date.
     */
    public function extractProofDraft(
        User $user,
        array $data,
        UploadedFile $file
    ): PenaltySettlement {
        $cashAdvanceId = (int) $data['cash_advance_id'];
        $cashAdvance = CashAdvance::findOrFail($cashAdvanceId);

        if ((int) $cashAdvance->user_id !== (int) $user->id) {
            throw new AuthorizationException('You may only settle overdue charges for your own cash advances.');
        }

        $channel = CompanyPaymentAccount::where('id', (int) $data['company_payment_account_id'])
            ->where('is_active', true)
            ->first();

        if (!$channel) {
            throw ValidationException::withMessages([
                'company_payment_account_id' => ['Selected payment channel is invalid or inactive.'],
            ]);
        }

        if (!empty($data['payment_method']) && $data['payment_method'] !== $channel->channel_type) {
            throw ValidationException::withMessages([
                'payment_method' => ['Payment method does not match the selected SBSI payment account.'],
            ]);
        }

        $unpaidSummary = $this->penaltyPaymentService->getUnpaidPenaltiesForUser((int) $user->id, false);
        $advanceSummary = collect($unpaidSummary['advances'])->firstWhere('cash_advance_id', $cashAdvanceId);

        if (!$advanceSummary || (float) $advanceSummary['unpaid_penalty'] <= 0.0) {
            throw new ConflictHttpException("Cash Advance {$cashAdvance->reference_no} has no unsettled overdue balance.");
        }

        $expectedUnpaid = round((float) $advanceSummary['unpaid_penalty'], 2);
        $amountPaid = round((float) $data['amount_paid'], 2);

        if (abs($amountPaid - $expectedUnpaid) > 0.01) {
            throw ValidationException::withMessages([
                'amount_paid' => [
                    'Full settlement is required for this cash advance. Expected amount: PHP ' . number_format($expectedUnpaid, 2) . '.',
                ],
            ]);
        }

        $hasPending = PenaltySettlement::where('cash_advance_id', $cashAdvanceId)
            ->where('status', PenaltySettlement::STATUS_PENDING_VERIFICATION)
            ->exists();

        if ($hasPending) {
            throw new ConflictHttpException("Cash Advance {$cashAdvance->reference_no} already has an overdue settlement pending Finance verification.");
        }

        $binaryContent = $this->readFileBytes($file);
        $mimeType = $this->resolveMimeType($file);
        $scan = $this->metadataScanner->scan($binaryContent, $mimeType, 'penalty_settlement');

        if ($scan['status'] === ProofMetadataScanner::METADATA_FAILED_TAMPER) {
            throw ValidationException::withMessages([
                'proof' => [$scan['reason'] ?? 'Proof file failed metadata and tampering verification.'],
            ]);
        }

        if ($this->fileHashExists($scan['file_hash'])) {
            throw new ConflictHttpException('Duplicate proof file detected. This receipt image or PDF has already been used.');
        }

        $normalizedMime = (string) ($scan['flags']['mime_type'] ?? $mimeType);
        $ext = match ($normalizedMime) {
            'application/pdf' => 'pdf',
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            default => 'bin',
        };
        $storagePath = "penalty-proofs/{$user->id}/" . Str::uuid() . ".{$ext}";

        $contentMatchStatus = PenaltySettlement::MATCH_PENDING;
        $extractedFields = null;
        $dispatchAi = false;

        $extractedText = $normalizedMime === 'application/pdf'
            ? $this->pdfTextExtractor->extractText($binaryContent)
            : null;

        if ($extractedText !== null) {
            $parsed = $this->pdfTextExtractor->parseFields($extractedText);
            $contentMatchStatus = PenaltySettlement::MATCH_EXTRACTED;
            $extractedFields = $parsed;
        } else {
            $dispatchAi = true;
        }

        $this->uploadToSupabase($storagePath, $binaryContent, $cashAdvanceId, (int) $user->id);

        $staleDraftPaths = [];
        $committed = false;

        try {
            $settlement = DB::transaction(function () use (
                $user,
                $cashAdvance,
                $channel,
                $amountPaid,
                $storagePath,
                $normalizedMime,
                $scan,
                $contentMatchStatus,
                $extractedFields,
                $dispatchAi,
                &$staleDraftPaths,
                &$committed
            ) {
                $staleDrafts = PenaltySettlement::where('user_id', $user->id)
                    ->where('cash_advance_id', $cashAdvance->id)
                    ->where('status', PenaltySettlement::STATUS_DRAFT)
                    ->get();

                foreach ($staleDrafts as $stale) {
                    if ($stale->proof_file_path) {
                        $staleDraftPaths[] = $stale->proof_file_path;
                    }
                    $stale->delete();
                }

                $settlement = PenaltySettlement::create([
                    'settlement_reference' => 'PSET-DRAFT-' . Str::upper(Str::random(10)),
                    'transfer_note_code' => PenaltySettlement::deriveTransferNote($cashAdvance),
                    'cash_advance_id' => $cashAdvance->id,
                    'user_id' => $user->id,
                    'company_payment_account_id' => $channel->id,
                    'payment_method' => $channel->channel_type,
                    'payment_provider' => $channel->provider_name,
                    'recipient_account_name' => $channel->account_name,
                    'recipient_account_number' => $channel->account_number,
                    'amount_paid' => $amountPaid,
                    'payment_date' => now()->toDateString(),
                    'reference_number' => trim((string) ($extractedFields['reference_number'] ?? '')),
                    'proof_file_path' => $storagePath,
                    'proof_mime_type' => $normalizedMime,
                    'proof_file_hash' => $scan['file_hash'],
                    'metadata_status' => $scan['status'],
                    'metadata_flags_json' => $scan['flags'],
                    'content_match_status' => $contentMatchStatus,
                    'extracted_fields_json' => $extractedFields,
                    'status' => PenaltySettlement::STATUS_DRAFT,
                ]);

                if ($dispatchAi) {
                    $settlementId = (int) $settlement->id;
                    DB::afterCommit(static fn () => DispatchPenaltyProofToAiService::dispatch($settlementId));
                }

                $committed = true;

                return $settlement->fresh(['cashAdvance', 'companyPaymentAccount']);
            });
        } catch (\Throwable $e) {
            if (!$committed) {
                $this->cleanupStorageFile($storagePath);
            }
            throw $e;
        }

        foreach ($staleDraftPaths as $oldPath) {
            $this->cleanupStorageFile($oldPath);
        }

        return $settlement;
    }

    /**
     * Finalize a draft settlement after employee reviews auto-extracted Reference Number & Payment Date.
     */
    public function submitDraftSettlement(
        User $user,
        int $settlementId,
        array $data,
        string $ipAddress
    ): PenaltySettlement {
        $referenceNumber = trim((string) $data['reference_number']);
        if ($this->referenceNumberExists($referenceNumber)) {
            throw new ConflictHttpException("Duplicate reference number '{$referenceNumber}' has already been used on another payment proof.");
        }

        $settlement = DB::transaction(function () use ($user, $settlementId, $data, $referenceNumber, $ipAddress) {
            $settlement = PenaltySettlement::where('id', $settlementId)->lockForUpdate()->firstOrFail();

            if ((int) $settlement->user_id !== (int) $user->id) {
                throw new AuthorizationException('You may only submit your own overdue settlement.');
            }

            if ($settlement->status !== PenaltySettlement::STATUS_DRAFT) {
                throw new ConflictHttpException("Settlement is already '{$settlement->status}'.");
            }

            $cashAdvance = CashAdvance::where('id', $settlement->cash_advance_id)->lockForUpdate()->firstOrFail();

            if (PenaltySettlement::where('cash_advance_id', $cashAdvance->id)
                ->where('status', PenaltySettlement::STATUS_PENDING_VERIFICATION)
                ->exists()
            ) {
                throw new ConflictHttpException("Cash Advance {$cashAdvance->reference_no} already has an overdue settlement pending verification.");
            }

            if ($this->fileHashExists($settlement->proof_file_hash)) {
                throw new ConflictHttpException('Duplicate proof file detected. This receipt image or PDF has already been used.');
            }

            if ($this->referenceNumberExists($referenceNumber)) {
                throw new ConflictHttpException("Duplicate reference number '{$referenceNumber}' has already been used.");
            }

            $unpaidSummary = $this->penaltyPaymentService->getUnpaidPenaltiesForUser((int) $user->id, true);
            $advanceSummary = collect($unpaidSummary['advances'])->firstWhere('cash_advance_id', (int) $cashAdvance->id);
            $expectedUnpaid = round((float) ($advanceSummary['unpaid_penalty'] ?? 0.0), 2);
            $amountPaid = round((float) $data['amount_paid'], 2);

            if ($expectedUnpaid <= 0.0) {
                throw new ConflictHttpException("Cash Advance {$cashAdvance->reference_no} has no unsettled overdue balance.");
            }

            if (abs($amountPaid - $expectedUnpaid) > 0.01) {
                throw ValidationException::withMessages([
                    'amount_paid' => [
                        'Full settlement is required for this cash advance. Expected amount: PHP ' . number_format($expectedUnpaid, 2) . '.',
                    ],
                ]);
            }

            $settlement->amount_paid = $amountPaid;
            $settlement->payment_date = $data['payment_date'];
            $settlement->reference_number = $referenceNumber;

            $contentMatchStatus = $settlement->content_match_status;
            $extractedFields = is_array($settlement->extracted_fields_json) ? $settlement->extracted_fields_json : null;

            if ($extractedFields !== null && $contentMatchStatus !== PenaltySettlement::MATCH_VERIFICATION_ERROR) {
                $matchResult = $this->contentMatcher->match($extractedFields, $settlement);
                $contentMatchStatus = $matchResult['status'];
                $extractedFields = array_merge($extractedFields, [
                    'confidence' => $matchResult['confidence'],
                    'low_confidence' => $matchResult['low_confidence'],
                    'flags' => $matchResult['flags'],
                    'comparisons' => $matchResult['comparisons'],
                ]);
            }

            $year = $settlement->created_at ? $settlement->created_at->format('Y') : date('Y');
            $finalRef = 'PSET-' . $year . '-' . str_pad((string) $settlement->id, 5, '0', STR_PAD_LEFT);

            $settlement->update([
                'settlement_reference' => $finalRef,
                'amount_paid' => $amountPaid,
                'payment_date' => $data['payment_date'],
                'reference_number' => $referenceNumber,
                'content_match_status' => $contentMatchStatus,
                'extracted_fields_json' => $extractedFields,
                'status' => PenaltySettlement::STATUS_PENDING_VERIFICATION,
            ]);

            AuditLogService::log(
                actorId: (int) $user->id,
                actorRole: (string) ($user->role ?? 'employee'),
                actionType: 'PENALTY_SETTLEMENT_SUBMITTED',
                entityType: 'penalty_settlement',
                entityId: (int) $settlement->id,
                beforeState: null,
                afterState: [
                    'settlement_reference' => $finalRef,
                    'cash_advance_id' => $cashAdvance->id,
                    'cash_advance_reference_no' => $cashAdvance->reference_no,
                    'transfer_note_code' => $settlement->transfer_note_code,
                    'payment_method' => $settlement->payment_method,
                    'payment_provider' => $settlement->payment_provider,
                    'amount' => $amountPaid,
                    'reference_number' => $referenceNumber,
                    'status' => PenaltySettlement::STATUS_PENDING_VERIFICATION,
                    'comment' => "Submitted {$settlement->payment_provider} overdue settlement {$finalRef} (Ref: {$referenceNumber}) for {$cashAdvance->reference_no}.",
                ],
                ipAddress: $ipAddress
            );

            return $settlement->fresh(['cashAdvance', 'companyPaymentAccount', 'user']);
        });

        $this->safeNotify(function () use ($user, $settlement) {
            $caRef = $settlement->cashAdvance?->reference_no ?? "CA-#{$settlement->cash_advance_id}";
            NotificationService::notifyAdmins(
                type: 'admin_penalty_settlement_submitted',
                module: 'Penalties',
                title: 'Overdue Settlement Pending Verification',
                message: "{$user->name} submitted a {$settlement->payment_provider} overdue settlement of " . NotificationService::formatPhp($settlement->amount_paid) . " ({$settlement->settlement_reference}) for {$caRef}.",
                recordLink: '/admin/penalties?tab=settlements',
                recordType: 'penalty_settlement',
                recordId: (int) $settlement->id
            );
        });

        return $settlement;
    }

    /**
     * Apply async OCR callback payload for a penalty settlement proof (assistive only).
     */
    public function handleOcrCallback(int $settlementId, array $payload): PenaltySettlement
    {
        return DB::transaction(function () use ($settlementId, $payload) {
            $settlement = PenaltySettlement::where('id', $settlementId)->lockForUpdate()->firstOrFail();

            $normalized = array_merge($payload, [
                'reference_number' => $payload['reference_number'] ?? ($payload['invoice_number'] ?? null),
                'amount' => $payload['amount'] ?? ($payload['total_amount'] ?? null),
                'transfer_date' => $payload['transfer_date'] ?? ($payload['transaction_date'] ?? null),
                'recipient_name' => $payload['recipient_name'] ?? ($payload['vendor_name'] ?? null),
                'confidence' => $payload['confidence'] ?? ($payload['ocr_confidence_score'] ?? null),
            ]);

            if (($payload['status'] ?? null) === 'rejected' || !empty($payload['error'])) {
                $errorMsg = (string) ($payload['rejection_reason'] ?? $payload['error'] ?? 'OCR extraction could not read proof.');
                $settlement->update([
                    'content_match_status' => PenaltySettlement::MATCH_FLAGGED,
                    'extracted_fields_json' => array_merge($normalized, [
                        'low_confidence' => true,
                        'flags' => [$errorMsg],
                        'comparisons' => [],
                    ]),
                ]);

                return $settlement->fresh();
            }

            if ($settlement->status === PenaltySettlement::STATUS_DRAFT) {
                $settlement->update([
                    'content_match_status' => PenaltySettlement::MATCH_EXTRACTED,
                    'extracted_fields_json' => $normalized,
                ]);

                return $settlement->fresh();
            }

            $matchResult = $this->contentMatcher->match($normalized, $settlement);
            $settlement->update([
                'content_match_status' => $matchResult['status'],
                'extracted_fields_json' => array_merge($normalized, [
                    'confidence' => $matchResult['confidence'],
                    'low_confidence' => $matchResult['low_confidence'],
                    'flags' => $matchResult['flags'],
                    'comparisons' => $matchResult['comparisons'],
                ]),
            ]);

            return $settlement->fresh();
        });
    }

    /**
     * Mark automated OCR verification error when queue retries are exhausted.
     */
    public function markVerificationError(int $settlementId, string $errorMessage): void
    {
        DB::transaction(function () use ($settlementId, $errorMessage) {
            $settlement = PenaltySettlement::where('id', $settlementId)->lockForUpdate()->first();
            if (!$settlement || $settlement->content_match_status !== PenaltySettlement::MATCH_PENDING) {
                return;
            }

            $existing = is_array($settlement->extracted_fields_json) ? $settlement->extracted_fields_json : [];
            $settlement->update([
                'content_match_status' => PenaltySettlement::MATCH_VERIFICATION_ERROR,
                'extracted_fields_json' => array_merge($existing, [
                    'verification_error' => $errorMessage,
                    'flags' => ['Automated OCR timed out or encountered an error; manual Finance review required.'],
                ]),
            ]);
        });
    }

    /**
     * Finance verifies & records the penalty payment into the immutable penalty_payments ledger.
     */
    public function verifySettlement(
        User $actor,
        int $settlementId,
        ?string $password,
        string $ipAddress,
        ?Request $requestContext = null
    ): PenaltySettlement {
        if (!$actor->hasAdminPrivileges()) {
            throw new AuthorizationException('Forbidden. Finance or Administrator privileges required.');
        }

        $settlementCheck = PenaltySettlement::findOrFail($settlementId);
        if ((int) $settlementCheck->user_id === (int) $actor->id) {
            throw new AuthorizationException('Self-verification of your own penalty settlement is prohibited.');
        }

        $req = $requestContext ?? request();
        if (!PasswordVerificationService::verify($req, (string) ($password ?? ''))) {
            throw ValidationException::withMessages([
                'password' => ['Invalid password. Verification failed.'],
            ]);
        }

        $verified = DB::transaction(function () use ($actor, $settlementId, $ipAddress) {
            $settlement = PenaltySettlement::where('id', $settlementId)->lockForUpdate()->firstOrFail();

            if ($settlement->status !== PenaltySettlement::STATUS_PENDING_VERIFICATION) {
                throw new ConflictHttpException("Settlement {$settlement->settlement_reference} is already '{$settlement->status}'.");
            }

            $advance = CashAdvance::where('id', $settlement->cash_advance_id)->lockForUpdate()->firstOrFail();
            $unpaidSummary = $this->penaltyPaymentService->getUnpaidPenaltiesForUser((int) $settlement->user_id, true);
            $advanceRow = collect($unpaidSummary['advances'])->firstWhere('cash_advance_id', (int) $advance->id);
            $liveUnpaid = round((float) ($advanceRow['unpaid_penalty'] ?? 0.0), 2);
            $amountPaid = round((float) $settlement->amount_paid, 2);

            if ($liveUnpaid <= 0.0) {
                throw new ConflictHttpException("Cash Advance {$advance->reference_no} penalty balance is already PHP 0.00 (likely cleared via reimbursement auto-offset).");
            }

            if ($amountPaid > $liveUnpaid + 0.01) {
                throw new ConflictHttpException(
                    "Submitted settlement (PHP " . number_format($amountPaid, 2) . ") exceeds live unpaid penalty balance (PHP " . number_format($liveUnpaid, 2) . ")."
                );
            }

            $beforeBalance = (float) ($advance->outstanding_balance ?? 0);

            $payment = PenaltyPayment::create([
                'cash_advance_id' => $advance->id,
                'user_id' => $settlement->user_id,
                'reimbursement_id' => null,
                'penalty_settlement_id' => $settlement->id,
                'amount' => $amountPaid,
                'payment_method' => $settlement->payment_method,
                'reference_number' => $settlement->reference_number,
                'payment_date' => $settlement->payment_date,
                'recorded_by' => $actor->id,
                'notes' => "Verified {$settlement->payment_provider} settlement ({$settlement->settlement_reference}, Ref: {$settlement->reference_number})",
            ]);

            $newBalance = round(max(0.0, $beforeBalance - $amountPaid), 2);
            if ($newBalance !== round($beforeBalance, 2)) {
                $advance->outstanding_balance = $newBalance;
                $advance->save();
            }

            $beforeSettlement = $settlement->toArray();
            $settlement->update([
                'status' => PenaltySettlement::STATUS_VERIFIED,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
                'penalty_payment_id' => $payment->id,
            ]);

            AuditLogService::log(
                actorId: (int) $actor->id,
                actorRole: (string) ($actor->role ?? 'finance'),
                actionType: 'PENALTY_SETTLEMENT_VERIFIED',
                entityType: 'penalty_settlement',
                entityId: (int) $settlement->id,
                beforeState: $beforeSettlement,
                afterState: [
                    'status' => PenaltySettlement::STATUS_VERIFIED,
                    'penalty_payment_id' => $payment->id,
                    'cash_advance_id' => $advance->id,
                    'cash_advance_reference_no' => $advance->reference_no,
                    'amount' => $amountPaid,
                    'reference_number' => $settlement->reference_number,
                    'outstanding_balance' => $newBalance,
                    'comment' => "Verified {$settlement->payment_provider} payment of PHP " . number_format($amountPaid, 2) . " ({$settlement->settlement_reference}) for {$advance->reference_no}.",
                ],
                ipAddress: $ipAddress
            );

            return $settlement->fresh(['cashAdvance', 'companyPaymentAccount', 'user', 'reviewer', 'penaltyPayment']);
        });

        $remainingSummary = $this->penaltyPaymentService->getUnpaidPenaltiesForUser((int) $verified->user_id, false);
        $remainingTotal = round((float) ($remainingSummary['total_unpaid'] ?? 0.0), 2);

        $this->safeNotify(function () use ($verified, $remainingTotal) {
            $caRef = $verified->cashAdvance?->reference_no ?? "CA-#{$verified->cash_advance_id}";
            $holdLiftedMsg = $remainingTotal <= 0.0
                ? ' Your unsettled overdue balance is now PHP 0.00 and your Cash Advance account hold has been lifted.'
                : ' Remaining unsettled overdue balance across your account: ' . NotificationService::formatPhp($remainingTotal) . '.';

            NotificationService::notifyUser(
                userId: (int) $verified->user_id,
                type: 'penalty_settlement_verified',
                module: 'Penalties',
                title: $remainingTotal <= 0.0 ? 'Overdue Charge Settled — Account Hold Lifted' : 'Overdue Payment Verified',
                message: "Finance verified your {$verified->payment_provider} overdue payment of " . NotificationService::formatPhp($verified->amount_paid) . " ({$verified->settlement_reference}) for {$caRef}.{$holdLiftedMsg}",
                recordLink: '/penalties',
                recordType: 'penalty_settlement',
                recordId: (int) $verified->id
            );
        });

        return $verified;
    }

    /**
     * Finance rejects a penalty settlement proof with a mandatory reason so employee can re-upload.
     */
    public function rejectSettlement(
        User $actor,
        int $settlementId,
        string $reason,
        string $ipAddress
    ): PenaltySettlement {
        if (!$actor->hasAdminPrivileges()) {
            throw new AuthorizationException('Forbidden. Finance or Administrator privileges required.');
        }

        $trimmedReason = trim($reason);
        if (mb_strlen($trimmedReason) < 10) {
            throw ValidationException::withMessages([
                'reason' => ['Rejection reason must be at least 10 characters.'],
            ]);
        }

        $rejected = DB::transaction(function () use ($actor, $settlementId, $trimmedReason, $ipAddress) {
            $settlement = PenaltySettlement::where('id', $settlementId)->lockForUpdate()->firstOrFail();

            if ((int) $settlement->user_id === (int) $actor->id) {
                throw new AuthorizationException('Self-review of your own penalty settlement is prohibited.');
            }

            if ($settlement->status !== PenaltySettlement::STATUS_PENDING_VERIFICATION) {
                throw new ConflictHttpException("Settlement {$settlement->settlement_reference} is already '{$settlement->status}'.");
            }

            $beforeSettlement = $settlement->toArray();
            $settlement->update([
                'status' => PenaltySettlement::STATUS_REJECTED,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
                'rejection_reason' => $trimmedReason,
            ]);

            $caRef = $settlement->cashAdvance?->reference_no ?? "CA-#{$settlement->cash_advance_id}";
            AuditLogService::log(
                actorId: (int) $actor->id,
                actorRole: (string) ($actor->role ?? 'finance'),
                actionType: 'PENALTY_SETTLEMENT_REJECTED',
                entityType: 'penalty_settlement',
                entityId: (int) $settlement->id,
                beforeState: $beforeSettlement,
                afterState: [
                    'status' => PenaltySettlement::STATUS_REJECTED,
                    'rejection_reason' => $trimmedReason,
                    'cash_advance_id' => $settlement->cash_advance_id,
                    'cash_advance_reference_no' => $caRef,
                    'comment' => "Rejected penalty settlement {$settlement->settlement_reference}: {$trimmedReason}",
                ],
                ipAddress: $ipAddress
            );

            return $settlement->fresh(['cashAdvance', 'companyPaymentAccount', 'user', 'reviewer']);
        });

        $this->safeNotify(function () use ($rejected, $trimmedReason) {
            $caRef = $rejected->cashAdvance?->reference_no ?? "CA-#{$rejected->cash_advance_id}";
            NotificationService::notifyUser(
                userId: (int) $rejected->user_id,
                type: 'penalty_settlement_rejected',
                module: 'Penalties',
                title: 'Overdue Settlement Proof Rejected',
                message: "Your overdue payment proof ({$rejected->settlement_reference}) for {$caRef} was rejected. Reason: \"{$trimmedReason}\". Please re-upload a valid proof of payment.",
                recordLink: '/penalties',
                recordType: 'penalty_settlement',
                recordId: (int) $rejected->id
            );
        });

        return $rejected;
    }

    /**
     * List settlements for Finance verification queue.
     */
    public function getAdminSettlements(?string $status = null, ?string $search = null): Collection
    {
        $query = PenaltySettlement::with(['user:id,auth_id,name,email,department', 'cashAdvance:id,user_id,purpose,created_at', 'companyPaymentAccount', 'reviewer:id,name'])
            ->where('status', '!=', PenaltySettlement::STATUS_DRAFT)
            ->orderByRaw("CASE WHEN status = 'pending_verification' THEN 0 WHEN status = 'rejected' THEN 1 ELSE 2 END")
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($status && $status !== 'all') {
            $query->where('status', $status);
        }

        $cleanSearch = trim((string) ($search ?? ''));
        if ($cleanSearch !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $cleanSearch) . '%';
            $query->where(function ($q) use ($like) {
                $q->whereRaw("settlement_reference LIKE ? ESCAPE '\\'", [$like])
                    ->orWhereRaw("transfer_note_code LIKE ? ESCAPE '\\'", [$like])
                    ->orWhereRaw("reference_number LIKE ? ESCAPE '\\'", [$like])
                    ->orWhereRaw("payment_provider LIKE ? ESCAPE '\\'", [$like])
                    ->orWhereHas('user', function ($uq) use ($like) {
                        $uq->whereRaw("name LIKE ? ESCAPE '\\'", [$like])
                            ->orWhereRaw("email LIKE ? ESCAPE '\\'", [$like]);
                    });
            });
        }

        return $query->get();
    }

    public function resolveProofUrl(string $path, int $ttlMinutes = 30): string
    {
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
            Log::error('PenaltySettlementService: failed to resolve Supabase proof URL.', [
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

    private function fileHashExists(string $fileHash): bool
    {
        $inSettlements = PenaltySettlement::query()
            ->where('proof_file_hash', $fileHash)
            ->whereIn('status', [
                PenaltySettlement::STATUS_PENDING_VERIFICATION,
                PenaltySettlement::STATUS_VERIFIED,
            ])
            ->exists();

        if ($inSettlements) {
            return true;
        }

        return PayoutProof::query()
            ->where('file_hash', $fileHash)
            ->whereIn('proof_stage', [PayoutProof::STAGE_DISBURSEMENT, PayoutProof::STAGE_REDISBURSEMENT])
            ->whereIn('content_match_status', [
                PayoutProof::MATCH_PASSED,
                PayoutProof::MATCH_OVERRIDDEN,
                PayoutProof::MATCH_PENDING,
                PayoutProof::MATCH_NEEDS_OVERRIDE,
            ])
            ->exists();
    }

    private function referenceNumberExists(string $referenceNumber): bool
    {
        $inSettlements = PenaltySettlement::query()
            ->where('reference_number', $referenceNumber)
            ->whereIn('status', [
                PenaltySettlement::STATUS_PENDING_VERIFICATION,
                PenaltySettlement::STATUS_VERIFIED,
            ])
            ->exists();

        if ($inSettlements) {
            return true;
        }

        return PayoutProof::query()
            ->where('reference_number', $referenceNumber)
            ->whereIn('proof_stage', [PayoutProof::STAGE_DISBURSEMENT, PayoutProof::STAGE_REDISBURSEMENT])
            ->whereIn('content_match_status', [
                PayoutProof::MATCH_PASSED,
                PayoutProof::MATCH_OVERRIDDEN,
            ])
            ->exists();
    }

    private function readFileBytes(UploadedFile $file): string
    {
        try {
            $realPath = $file->getRealPath();
            $content = $realPath ? @file_get_contents($realPath) : $file->get();
            if ($content === false) {
                throw new \RuntimeException('Failed to read uploaded proof bytes.');
            }

            return $content;
        } catch (\Throwable $e) {
            Log::error('PenaltySettlementService: failed reading uploaded file.', ['error' => $e->getMessage()]);
            throw ValidationException::withMessages([
                'proof' => ['Could not read the uploaded proof file.'],
            ]);
        }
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

    private function uploadToSupabase(string $path, string $binaryContent, int $cashAdvanceId, int $userId): void
    {
        try {
            $stored = Storage::disk('supabase')->put($path, $binaryContent);
            if ($stored === false) {
                throw new \RuntimeException("Storage::disk('supabase')->put returned false.");
            }
        } catch (\Throwable $e) {
            Log::error('PenaltySettlementService: failed to upload proof to Supabase storage.', [
                'cash_advance_id' => $cashAdvanceId,
                'user_id' => $userId,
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
            Log::warning('PenaltySettlementService: failed to cleanup uploaded proof after rollback.', [
                'path' => $path,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function safeNotify(callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            Log::warning('PenaltySettlementService notification dispatch failed', [
                'error' => $e->getMessage(),
            ]);
        }
    }
}
