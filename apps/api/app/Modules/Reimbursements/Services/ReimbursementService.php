<?php

namespace App\Modules\Reimbursements\Services;

use App\Modules\Users\Models\User;
use App\Modules\Users\Models\UserPayoutAccount;
use App\Modules\Liquidations\Models\Liquidation;
use App\Modules\Reimbursements\Models\Payout;
use App\Modules\Reimbursements\Models\PayoutProof;
use App\Modules\Reimbursements\Models\Receipt;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Reimbursements\Jobs\GenerateMaskedProofJob;
use App\Modules\AuditLogs\Services\AuditLogService;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Penalties\Services\PenaltyStrikeService;
use App\Modules\Reimbursements\Jobs\UpdatePrsReimbursementStatusJob;
use App\Modules\Reimbursements\Jobs\UpdateTsReimbursementStatusJob;
use App\Modules\Shared\Services\BusinessDayCalculator;
use App\Modules\Shared\Services\CurrencyConversionService;
use App\Modules\Shared\Services\PasswordVerificationService;
use App\Modules\Shared\Services\PayoutPreferenceResolver;
use App\Modules\Shared\Services\PenaltyPaymentService;
use App\Modules\Shared\Services\PenaltySyncService;
use App\Modules\Shared\Services\ReportGeneratorService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ReimbursementService
{
    private function updateReceiptStatuses(array $receiptIds, string $status, ?bool $isDraft = null): void
    {
        if (empty($receiptIds)) {
            return;
        }

        $data = ['status' => $status];
        if ($isDraft !== null) {
            $data['is_draft'] = $isDraft;
        }

        Receipt::whereIn('id', $receiptIds)->update($data);
    }

    /**
     * Validate liquidation overpayment eligibility and compute net reimbursable PHP amount
     * (gross receipts PHP total minus linked cash advance principal).
     */
    private function resolveLiquidationOverpaymentAmount(
        User $user,
        int $liquidationId,
        float $grossPhpTotal,
        ?int $excludeReimbursementId = null
    ): array {
        $liquidation = Liquidation::with('cashAdvance')
            ->where('id', $liquidationId)
            ->lockForUpdate()
            ->firstOrFail();

        if ((int) $liquidation->user_id !== (int) $user->id) {
            throw new AuthorizationException('Forbidden. You do not own this liquidation.');
        }

        $normalizedStatus = str_replace([' ', '/', '_'], '-', strtolower(trim((string) $liquidation->status)));
        $eligibleStatuses = ['pending', 'under-review', 'pending-under-review', 'approved', 'liquidated'];
        if (!in_array($normalizedStatus, $eligibleStatuses, true)) {
            throw ValidationException::withMessages([
                'liquidation_id' => ['Only submitted or liquidated settlements can forward overpayment to reimbursement.'],
            ]);
        }

        $duplicateQuery = Reimbursement::where('liquidation_id', $liquidation->id)
            ->where('status', '!=', 'rejected');
        if ($excludeReimbursementId !== null) {
            $duplicateQuery->where('id', '!=', $excludeReimbursementId);
        }
        if ($duplicateQuery->exists()) {
            throw ValidationException::withMessages([
                'liquidation_id' => ['An overpayment reimbursement for this liquidation has already been submitted.'],
            ]);
        }

        $cashAdvancePrincipal = round((float) ($liquidation->cashAdvance?->amount ?? 0), 2);
        $netAmount = round($grossPhpTotal - $cashAdvancePrincipal, 2);

        if ($netAmount <= 0.0) {
            throw ValidationException::withMessages([
                'amount' => ['Liquidation receipts total must exceed the cash advance amount to file an overpayment reimbursement.'],
            ]);
        }

        return [
            'liquidation' => $liquidation,
            'net_amount' => $netAmount,
        ];
    }

    /**
     * Persist inline receipt metadata edits and lock FX conversion snapshots.
     */
    private function syncInlineReceipts(User $user, array $receiptsData, bool $rejectIfRejectedStatus = false): void
    {
        $conversionService = app(CurrencyConversionService::class);

        foreach ($receiptsData as $receiptData) {
            $receipt = Receipt::find($receiptData['id']);
            if (!$receipt || $receipt->uploaded_by !== $user->id) {
                continue;
            }

            if ($rejectIfRejectedStatus && $receipt->isRejectedStatus()) {
                throw ValidationException::withMessages([
                    'receipts' => ['Rejected receipts cannot be edited or attached to a reimbursement.'],
                ]);
            }

            $updatePayload = $conversionService->enrichReceiptPayload([
                'expense_category_id' => $receiptData['expense_category_id'] ?? $receipt->expense_category_id,
                'event_type' => $receiptData['event_type'] ?? $receipt->event_type,
                'vendor_name' => $receiptData['vendor_name'] ?? $receipt->vendor_name,
                'transaction_date' => $receiptData['transaction_date'] ?? $receipt->transaction_date,
                'total_amount' => $receiptData['total_amount'] ?? $receipt->total_amount,
                'subtotal' => $receiptData['subtotal'] ?? $receipt->subtotal,
                'vat_amount' => $receiptData['vat_amount'] ?? $receipt->vat_amount,
                'vat_classification' => $receiptData['vat_classification'] ?? $receipt->vat_classification,
                'currency' => $receiptData['currency'] ?? $receipt->currency,
                'tin' => $receiptData['tin'] ?? $receipt->tin,
                'invoice_number' => $receiptData['invoice_number'] ?? $receipt->invoice_number,
                'location' => $receiptData['location'] ?? $receipt->location,
                'notes' => array_key_exists('notes', $receiptData) ? $receiptData['notes'] : $receipt->notes,
            ], $receipt);

            $receipt->update($updatePayload);

            if (isset($receiptData['items'])) {
                $receipt->items()->delete();
                $receipt->items()->createMany($receiptData['items']);
            }
        }
    }

    /**
     * List all reimbursements.
     */
    public function listReimbursements(User $user, bool $canManage)
    {
        $with = ['receipts.category', 'user', 'expenseCategory', 'payout.activeDispute', 'payout.latestResolvedDispute', 'payout.latestDisbursementProof', 'penaltyPayments.cashAdvance'];
        if ($canManage) {
            $with[] = 'payoutAccount';
            $with[] = 'latestPreGrantProof';
        }

        $query = Reimbursement::with($with)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (!$canManage) {
            $query->where('user_id', $user->id);
        }

        $reimbursements = $query->get()
            ->sortByDesc(function (Reimbursement $reimbursement) {
                $isPending = in_array(strtolower((string) $reimbursement->status), ['pending', 'submitted'], true);
                return ($isPending && $reimbursement->fast_track_eligible) ? 1 : 0;
            })
            ->values();

        $userIds = $reimbursements
            ->pluck('user_id')
            ->unique()
            ->values()
            ->all();

        $unpaidByUser = app(PenaltyPaymentService::class)->getUnpaidPenaltyTotalsByUser($userIds);

        foreach ($reimbursements as $reimbursement) {
            $this->attachPenaltyDetails($reimbursement, false, $unpaidByUser);
            $this->attachFinancePayoutAccountNumber($reimbursement, $canManage);
        }

        AuditLogService::enrichReimbursements($reimbursements, $canManage);
        return $reimbursements;
    }

    /**
     * Attach penalty deduction preview (pre-grant) or locked settlements (post-grant) to a reimbursement.
     *
     * @param array<int, float>|null $unpaidByUser
     */
    private function attachPenaltyDetails(
        Reimbursement $reimbursement,
        bool $includeAllocations = true,
        ?array $unpaidByUser = null
    ): void {
        $gross = round((float) $reimbursement->amount, 2);

        if ($reimbursement->status === 'granted') {
            $deducted = round((float) ($reimbursement->penalty_deduction_amount ?? 0), 2);
            $netPayout = $reimbursement->net_payout_amount !== null
                ? round((float) $reimbursement->net_payout_amount, 2)
                : round(max(0.0, $gross - $deducted), 2);

            $reimbursement->setAttribute('penalty_deduction_amount', $deducted);
            $reimbursement->setAttribute('net_payout_amount', $netPayout);

            $payments = $reimbursement->relationLoaded('penaltyPayments')
                ? $reimbursement->penaltyPayments
                : $reimbursement->penaltyPayments()->with('cashAdvance')->get();

            $reimbursement->setAttribute('penalty_settlements', $payments->map(fn ($p) => [
                'id' => (int) $p->id,
                'cash_advance_id' => (int) $p->cash_advance_id,
                'reference_no' => $p->cashAdvance?->reference_no ?? ('CA-' . $p->cash_advance_id),
                'purpose' => (string) ($p->cashAdvance?->purpose ?? ''),
                'amount' => round((float) $p->amount, 2),
                'payment_method' => (string) $p->payment_method,
                'created_at' => $p->created_at?->toIso8601String(),
            ])->values()->all());
            $reimbursement->setAttribute('penalty_deduction_preview', null);

            // Live overdue balance left after this deduction. Detail fetches run
            // one aggregate query; the list path reuses its bulk unpaid map.
            if ($includeAllocations) {
                $remaining = app(PenaltyPaymentService::class)
                    ->getUnpaidPenaltyTotalsByUser([(int) $reimbursement->user_id])[(int) $reimbursement->user_id] ?? 0.0;
                $reimbursement->setAttribute('remaining_penalty_after', round((float) $remaining, 2));
            } elseif ($unpaidByUser !== null) {
                $remaining = $unpaidByUser[(int) $reimbursement->user_id] ?? 0.0;
                $reimbursement->setAttribute('remaining_penalty_after', round((float) $remaining, 2));
            }

            return;
        }

        if ($includeAllocations) {
            $preview = app(PenaltyPaymentService::class)->previewDeduction((int) $reimbursement->user_id, $gross);
        } else {
            $unpaid = round((float) ($unpaidByUser[(int) $reimbursement->user_id] ?? 0.0), 2);
            $estimatedDeduction = round(min($gross, $unpaid), 2);
            $estimatedNet = round(max(0.0, $gross - $estimatedDeduction), 2);
            $preview = [
                'gross_amount' => $gross,
                'unpaid_penalty_total' => $unpaid,
                'estimated_deduction' => $estimatedDeduction,
                'estimated_net_payout' => $estimatedNet,
                'remaining_penalty_after' => round(max(0.0, $unpaid - $estimatedDeduction), 2),
                'is_full_offset' => $estimatedDeduction > 0.0 && $estimatedNet <= 0.0,
                'allocations' => [],
            ];
        }

        $reimbursement->setAttribute('penalty_deduction_preview', $preview);
        $reimbursement->setAttribute('penalty_settlements', []);
    }

    /**
     * Submit a new reimbursement request.
     */
    public function storeReimbursement(User $user, array $validated, $reportFile)
    {
        app(PenaltyStrikeService::class)->assertUserNotPenalized((int) $user->id);

        return DB::transaction(function () use ($user, $validated, $reportFile) {
            $receiptIds = array_values(array_unique($validated['receipt_ids']));
            $ownedReceipts = Receipt::whereIn('id', $receiptIds)
                ->where('uploaded_by', $user->id)
                ->get(['id', 'status']);

            if ($ownedReceipts->count() !== count($receiptIds)) {
                throw ValidationException::withMessages([
                    'receipt_ids' => ['You can only submit reimbursements for your own receipts.'],
                ]);
            }

            if ($ownedReceipts->contains(fn (Receipt $receipt) => $receipt->isRejectedStatus())) {
                throw ValidationException::withMessages([
                    'receipt_ids' => ['Rejected receipts cannot be submitted for reimbursement. Please delete them and upload clearer copies.'],
                ]);
            }

            $claimedReceiptIds = Receipt::whereIn('id', $receiptIds)
                ->whereHas('reimbursements')
                ->pluck('id')
                ->all();

            if (!empty($claimedReceiptIds)) {
                throw ValidationException::withMessages([
                    'receipt_ids' => ['One or more receipts are already attached to a reimbursement.'],
                ]);
            }

            $payoutSnapshot = $this->resolvePayoutSnapshot($user, $validated);

            if (!empty($validated['receipts'])) {
                $this->syncInlineReceipts($user, $validated['receipts']);
            }

            $authoritativeAmount = app(CurrencyConversionService::class)->resolveAuthoritativePhpTotal(
                $receiptIds,
                (float) $validated['amount'],
                backfillMissing: true
            );

            $linkedLiquidation = null;
            if (!empty($validated['liquidation_id'])) {
                $resolvedOverpayment = $this->resolveLiquidationOverpaymentAmount(
                    $user,
                    (int) $validated['liquidation_id'],
                    (float) $authoritativeAmount
                );
                $linkedLiquidation = $resolvedOverpayment['liquidation'];
                $authoritativeAmount = $resolvedOverpayment['net_amount'];
            }

            $expenseCategoryId = $validated['expense_category_id']
                ?? Receipt::whereIn('id', $receiptIds)->whereNotNull('expense_category_id')->value('expense_category_id');

            $reportPath = null;
            if ($reportFile) {
                $reportPath = $reportFile->store('reports', 'supabase');
            }

            $reimbursement = Reimbursement::create(array_merge([
                'user_id' => $user->id,
                'liquidation_id' => $linkedLiquidation?->id,
                'description' => $validated['description'],
                'user_comment' => $validated['user_comment'] ?? null,
                'expense_category_id' => $expenseCategoryId,
                'contract_id' => $validated['contract_id'] ?? null,
                'client_name' => $validated['client_name'] ?? null,
                'event_type' => $validated['event_type'] ?? null,
                'amount' => $authoritativeAmount,
                'date' => $validated['date'],
                'report_file_path' => $reportPath,
                'report_template_data' => $validated['report_template_data'] ?? null,
                'status' => 'pending',
                'submitted_by_name' => $user->name,
            ], $payoutSnapshot));

            $reimbursement->receipts()->attach($receiptIds);
            if ($linkedLiquidation === null) {
                $this->updateReceiptStatuses($receiptIds, 'pending', false);
            } else {
                Receipt::whereIn('id', $receiptIds)->update(['is_draft' => false]);
            }

            $formattedAmount = NotificationService::formatPeso($reimbursement->amount);
            $link = "/reimbursements?view={$reimbursement->id}";

            NotificationService::notifyUser(
                userId: $user->id,
                type: 'reimbursement_submitted',
                module: 'Reimbursement',
                title: 'Reimbursement Submitted',
                message: "Your reimbursement of {$formattedAmount} was submitted.",
                recordLink: $link,
                recordType: 'reimbursement',
                recordId: $reimbursement->id
            );

            NotificationService::notifyAdmins(
                type: 'admin_reimbursement_submitted',
                module: 'Reimbursement',
                title: 'New Reimbursement Request',
                message: "{$user->name} submitted a reimbursement request of {$formattedAmount}.",
                recordLink: $link,
                recordType: 'reimbursement',
                recordId: $reimbursement->id,
                excludeUserId: $user->id
            );

            if (!empty($reimbursement->user_comment)) {
                NotificationService::notifyAdmins(
                    type: 'admin_employee_note_added',
                    module: 'Reimbursement',
                    title: 'Employee Note on Reimbursement',
                    message: "{$user->name} left a note on Reimbursement #{$reimbursement->id}: \"{$reimbursement->user_comment}\"",
                    recordLink: $link,
                    recordType: 'reimbursement',
                    recordId: $reimbursement->id,
                    excludeUserId: $user->id
                );
            }

            AuditLogService::log(
                actorId: $user->id,
                actorRole: $user->role ?? 'employee',
                actionType: 'CLAIM_SUBMITTED',
                entityType: 'reimbursement',
                entityId: $reimbursement->id,
                beforeState: null,
                afterState: $reimbursement->toArray()
            );

            AuditLogService::enrichReimbursement($reimbursement, false);
            return $reimbursement->load('receipts');
        });
    }

    /**
     * View detailed claim.
     */
    public function showReimbursement(User $user, int $id, bool $canManage)
    {
        $with = [
            'receipts.items',
            'receipts.category',
            'liquidation.cashAdvance:id,amount,status',
            'user',
            'expenseCategory',
            'payout.activeDispute',
            'payout.latestResolvedDispute',
            'payout.latestDisbursementProof',
            'penaltyPayments.cashAdvance',
        ];
        if ($canManage) {
            $with[] = 'payoutAccount';
            $with[] = 'latestPreGrantProof';
        }

        $reimbursement = Reimbursement::with($with)->findOrFail($id);

        if (!$canManage && $reimbursement->user_id !== $user->id) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Forbidden.');
        }

        $this->attachPenaltyDetails($reimbursement, true);
        AuditLogService::enrichReimbursement($reimbursement, $canManage);
        $this->attachFinancePayoutAccountNumber($reimbursement, $canManage);
        return $reimbursement;
    }

    /**
     * Approve claim.
     */
    public function approveReimbursement(
        User $user,
        int $id,
        ?string $password,
        string $ipAddress,
        Request $requestContext,
        bool $secondaryAuditConfirmed = false,
        ?string $secondaryAuditNote = null
    )
    {
        return DB::transaction(function () use ($user, $id, $password, $ipAddress, $requestContext, $secondaryAuditConfirmed, $secondaryAuditNote) {
            // Verify password against external auth service if provided
            if ((!empty($password) || $requestContext->has(['encryptedKey', 'iv', 'ciphertext'])) && !PasswordVerificationService::verify($requestContext, (string) ($password ?? ''))) {
                throw ValidationException::withMessages([
                    'password' => ['Invalid password. Please try again.']
                ]);
            }

            $reimbursement = Reimbursement::with('receipts')->findOrFail($id);

            // Self-approval check
            if ($reimbursement->user_id === $user->id) {
                throw new \Illuminate\Auth\Access\AuthorizationException('Conflict. Self-approval is strictly prohibited.');
            }

            if (!in_array($reimbursement->status, ['pending', 'submitted'])) {
                throw new \Illuminate\Auth\Access\AuthorizationException('Only pending reimbursements can be approved.');
            }

            if ($reimbursement->vendor_audit_required && !$secondaryAuditConfirmed) {
                throw ValidationException::withMessages([
                    'secondary_audit_confirmed' => ['Secondary Accounting Audit confirmation is required before approving a claim with unverified or flagged vendors.'],
                ]);
            }

            $beforeState = $reimbursement->toArray();
            $updateFields = [
                'status' => 'approved',
                'approved_by' => $user->name,
                'approved_at' => now(),
            ];
            if ($reimbursement->vendor_audit_required) {
                $cleanNote = trim((string) $secondaryAuditNote);
                $updateFields['secondary_audit_confirmed_at'] = now();
                $updateFields['secondary_audit_by'] = $user->name;
                $updateFields['secondary_audit_note'] = $cleanNote !== '' ? $cleanNote : null;
            }
            $reimbursement->update($updateFields);
            $this->updateReceiptStatuses($reimbursement->receipts()->pluck('receipts.id')->all(), 'approved');
            $afterState = $reimbursement->toArray();

            // Immutable Audit Log
            AuditLogService::log(
                actorId: $user->id,
                actorRole: $user->role,
                actionType: 'CLAIM_APPROVED',
                entityType: 'reimbursement',
                entityId: $reimbursement->id,
                beforeState: $beforeState,
                afterState: $afterState,
                ipAddress: $ipAddress
            );

            $this->dispatchPrsStatusUpdateIfApplicable($reimbursement);
            $this->dispatchTsStatusUpdateIfApplicable($reimbursement);

            $formattedAmount = NotificationService::formatPeso($reimbursement->amount);
            NotificationService::notifyUser(
                userId: $reimbursement->user_id,
                type: 'reimbursement_approved',
                module: 'Reimbursement',
                title: 'Reimbursement Approved',
                message: "Your reimbursement of {$formattedAmount} was approved by {$user->name}.",
                recordLink: "/reimbursements?view={$reimbursement->id}",
                recordType: 'reimbursement',
                recordId: $reimbursement->id
            );

            AuditLogService::enrichReimbursement($reimbursement, true);
            $reimbursement->load(['receipts.category', 'user', 'expenseCategory', 'payout', 'payoutAccount', 'latestPreGrantProof']);
            $this->attachFinancePayoutAccountNumber($reimbursement, true);
            return $reimbursement;
        });
    }

    /**
     * Reject / Revise claim — 3-strike workflow (2 revises + 1 terminal = 3 total).
     *
     * Admin chooses `revise` or `reject` via dropdown. Both increment `revision_count`
     * and map to status `revise` until threshold (2 revises allowed (<=2 revise, >=3 rejected) — 1st/2nd = revise, 3rd = terminal rejected, 3 total) where system auto-flips to `rejected` (terminal).
     * `rejected` is never set directly; it is system-derived only. 2 revises allowed (<=2 revise, >=3 rejected) — 1st/2nd = revise, 3rd = terminal rejected, 3 total.
     */
    public function rejectReimbursement(User $user, int $id, string $comment, ?string $password, string $ipAddress, Request $requestContext, string $action = 'revise')
    {
        return DB::transaction(function () use ($user, $id, $comment, $password, $ipAddress, $requestContext, $action) {
            // Verify password against external auth service if provided
            if ((!empty($password) || $requestContext->has(['encryptedKey', 'iv', 'ciphertext'])) && !PasswordVerificationService::verify($requestContext, (string) ($password ?? ''))) {
                throw ValidationException::withMessages([
                    'password' => ['Invalid password. Please try again.']
                ]);
            }

            $reimbursement = Reimbursement::where('id', $id)->lockForUpdate()->firstOrFail();

            // Self-rejection check
            if ($reimbursement->user_id === $user->id) {
                throw new \Illuminate\Auth\Access\AuthorizationException('Conflict. Self-rejection/approval is prohibited.');
            }

            // Only pending, revise, or submitted can be returned; approved/granted/rejected are terminal for this action
            if (!in_array($reimbursement->status, ['pending', 'revise', 'submitted'])) {
                throw new \Illuminate\Auth\Access\AuthorizationException('Only pending, revise, or submitted reimbursements can be revised/rejected.');
            }

            $beforeState = $reimbursement->toArray();

            $currentCount = (int) ($reimbursement->revision_count ?? 0);
            $newCount = $currentCount + 1;
            // 2 revises allowed (<=2 revise, >=3 rejected) — 1st/2nd = revise, 3rd = terminal rejected, 3 total
            // If action is explicit 'reject', it transitions immediately to 'rejected'.
            $newStatus = ($action === 'reject' || $newCount > 2) ? 'rejected' : 'revise';
            $isTerminal = $newStatus === 'rejected';

            $reimbursement->update([
                'status' => $newStatus,
                'revision_count' => $newCount,
                'admin_notes' => $comment,
                'rejection_comment' => $comment,
            ]);
            $this->updateReceiptStatuses($reimbursement->receipts()->pluck('receipts.id')->all(), $newStatus);
            $afterState = $reimbursement->toArray();

            // Immutable Audit Log — distinguish revise vs terminal rejected
            $actionType = $isTerminal ? 'CLAIM_REJECTED' : ($action === 'revise' ? 'CLAIM_REVISED' : 'CLAIM_REJECTED');

            AuditLogService::log(
                actorId: $user->id,
                actorRole: $user->role,
                actionType: $actionType,
                entityType: 'reimbursement',
                entityId: $reimbursement->id,
                beforeState: $beforeState,
                afterState: $afterState,
                ipAddress: $ipAddress
            );

            $this->dispatchPrsStatusUpdateIfApplicable($reimbursement);
            $this->dispatchTsStatusUpdateIfApplicable($reimbursement);

            $formattedAmount = NotificationService::formatPeso($reimbursement->amount);
            $statusType = $isTerminal ? 'reimbursement_rejected' : 'reimbursement_revised';
            $statusTitle = $isTerminal ? 'Reimbursement Rejected' : 'Reimbursement Needs Revision';
            $statusVerb = $isTerminal ? 'rejected' : 'returned for revision';

            NotificationService::notifyUser(
                userId: $reimbursement->user_id,
                type: $statusType,
                module: 'Reimbursement',
                title: $statusTitle,
                message: "Your reimbursement of {$formattedAmount} was {$statusVerb}. Admin comment: \"{$comment}\"",
                recordLink: "/reimbursements?view={$reimbursement->id}",
                recordType: 'reimbursement',
                recordId: $reimbursement->id
            );

            AuditLogService::enrichReimbursement($reimbursement, true);
            return $reimbursement;
        });
    }

    /**
     * Grant (disburse) a previously approved claim.
     */
    public function grantReimbursement(User $user, int $id, ?string $password, string $ipAddress, Request $requestContext, array $payoutData = [])
    {
        $ownerId = Reimbursement::where('id', $id)->value('user_id');
        if ($ownerId) {
            app(PenaltySyncService::class)->syncPendingOverdueAdvances((int) $ownerId);
        }

        return DB::transaction(function () use ($user, $id, $password, $ipAddress, $requestContext, $payoutData) {
            // Verify password against external auth service if provided
            if ((!empty($password) || $requestContext->has(['encryptedKey', 'iv', 'ciphertext'])) && !PasswordVerificationService::verify($requestContext, (string) ($password ?? ''))) {
                throw ValidationException::withMessages([
                    'password' => ['Invalid password. Please try again.']
                ]);
            }

            $reimbursement = Reimbursement::with('payout')->where('id', $id)->lockForUpdate()->firstOrFail();

            // Status guard: only approved reimbursements can be granted and only once
            if ($reimbursement->status !== 'approved' || $reimbursement->payout()->exists()) {
                throw new AuthorizationException('Only approved reimbursements can be granted, and cannot be granted again.');
            }

            // Self-grant check
            if ($reimbursement->user_id === $user->id) {
                throw new \Illuminate\Auth\Access\AuthorizationException('Self-grant is prohibited.');
            }

            $beforeState = $reimbursement->toArray();

            $settlement = app(PenaltyPaymentService::class)->settleViaReimbursement($reimbursement, $user, $ipAddress);
            $grossAmount = $settlement['gross_amount'];
            $penaltyDeduction = $settlement['penalty_deduction_amount'];
            $netPayoutAmount = $settlement['net_payout_amount'];

            $reimbursement->update([
                'status' => 'granted',
                'penalty_deduction_amount' => $penaltyDeduction,
                'net_payout_amount' => $netPayoutAmount,
            ]);
            $this->updateReceiptStatuses($reimbursement->receipts()->pluck('receipts.id')->all(), 'granted');

            // Create linked Payout record
            $now = now();
            $requestDate = $reimbursement->date ?? $reimbursement->created_at;
            $approvedAt = $reimbursement->approved_at ?? $now;
            $approvedBy = $reimbursement->approved_by ?? ($payoutData['approved_by'] ?? 'Approver');
            $grantedBy = $user->name;
            $isFullPenaltyOffset = $penaltyDeduction > 0.0 && $netPayoutAmount <= 0.0;
            $payoutMethod = $isFullPenaltyOffset
                ? PenaltyPaymentService::PENALTY_OFFSET_PAYOUT_METHOD
                : ($payoutData['payout_method'] ?? null);
            if (!$isFullPenaltyOffset && (empty($payoutMethod) || strtolower(trim((string) $payoutMethod)) === 'cash')) {
                throw ValidationException::withMessages([
                    'payout_method' => ['A non-cash payout method is required.'],
                ]);
            }
            $payoutMethodOther = $isFullPenaltyOffset ? null : ($payoutData['payout_method_other'] ?? null);
            $granterSignature = $payoutData['granter_signature'] ?? null;

            $normalizedMethod = strtolower(trim((string) $payoutMethod));
            $requiresProof = !$isFullPenaltyOffset
                && $netPayoutAmount > 0.0
                && in_array($normalizedMethod, ['bank transfer', 'e-wallet', 'bank', 'ewallet'], true);

            $referenceNumber = (!$isFullPenaltyOffset && !$requiresProof)
                ? (trim((string) ($payoutData['reference_number'] ?? '')) ?: null)
                : null;
            if (!$isFullPenaltyOffset && !$requiresProof && $referenceNumber === null) {
                throw ValidationException::withMessages([
                    'reference_number' => ['Reference number is required for this payout method.'],
                ]);
            }

            $verifiedPreGrantProof = null;
            if ($requiresProof && !empty($payoutData['payout_proof_id'])) {
                $proofService = app(PayoutProofService::class);
                $verifiedPreGrantProof = PayoutProof::where('id', (int) $payoutData['payout_proof_id'])
                    ->lockForUpdate()
                    ->first();

                if (
                    !$verifiedPreGrantProof
                    || (int) $verifiedPreGrantProof->reimbursement_id !== (int) $reimbursement->id
                    || $verifiedPreGrantProof->payout_id !== null
                    || $verifiedPreGrantProof->proof_stage !== PayoutProof::STAGE_DISBURSEMENT
                    || $verifiedPreGrantProof->content_match_status !== PayoutProof::MATCH_PASSED
                ) {
                    throw ValidationException::withMessages([
                        'payout_proof_id' => ['Disbursement proof must pass automated verification before granting.'],
                    ]);
                }

                if ($proofService->fileHashExists((string) $verifiedPreGrantProof->file_hash, (int) $verifiedPreGrantProof->id)) {
                    throw new ConflictHttpException('Duplicate proof file detected. This file has already been used for a disbursement proof.');
                }

                $proofRef = trim((string) ($verifiedPreGrantProof->reference_number ?? ''));
                if ($proofRef !== '' && $proofService->referenceNumberExists($proofRef, (int) $verifiedPreGrantProof->id)) {
                    throw new ConflictHttpException("Duplicate reference number '{$proofRef}' has already been used on another verified payout proof.");
                }

                // Re-check extracted proof amount against locked net payout after penalty deduction
                $reimbursement->loadMissing('user');
                $reCheck = app(ProofContentMatcher::class)->match(
                    is_array($verifiedPreGrantProof->extracted_fields_json) ? $verifiedPreGrantProof->extracted_fields_json : [],
                    new Payout(['amount' => $netPayoutAmount, 'approved_at' => $approvedAt]),
                    $reimbursement,
                    false
                );
                if ($reCheck['status'] !== PayoutProof::MATCH_PASSED) {
                    throw ValidationException::withMessages([
                        'payout_proof_id' => ['Verified proof no longer matches the updated net payout amount. Please upload an updated proof.'],
                    ]);
                }

                $referenceNumber = $proofRef !== '' ? $proofRef : null;
            }

            $payoutStatus = $verifiedPreGrantProof
                ? Payout::STATUS_VERIFYING
                : ($requiresProof ? Payout::STATUS_PENDING_PROOF : Payout::STATUS_DISBURSED);
            $disbursedAt = ($requiresProof || $verifiedPreGrantProof) ? null : $now;
            $responseDueAt = ($requiresProof || $verifiedPreGrantProof)
                ? null
                : app(BusinessDayCalculator::class)->addBusinessDays($now->copy(), 3);

            $payout = Payout::create([
                'reimbursement_id' => $reimbursement->id,
                'request_date' => $requestDate,
                'approved_at' => $approvedAt,
                'granted_at' => $now,
                'approved_by' => $approvedBy,
                'granted_by' => $grantedBy,
                'payout_method' => $payoutMethod,
                'payout_method_other' => $payoutMethodOther,
                'reference_number' => $referenceNumber,
                'amount' => $netPayoutAmount,
                'gross_amount' => $grossAmount,
                'penalty_deduction_amount' => $penaltyDeduction,
                'granter_signature' => $granterSignature,
                'status' => $payoutStatus,
                'disbursed_at' => $disbursedAt,
                'response_due_at' => $responseDueAt,
            ]);

            if ($verifiedPreGrantProof) {
                $verifiedPreGrantProof->update(['payout_id' => $payout->id]);
                $verifiedProofId = (int) $verifiedPreGrantProof->id;
                DB::afterCommit(static fn () => GenerateMaskedProofJob::dispatch($verifiedProofId));
            }

            $afterState = $reimbursement->fresh()->toArray();
            $afterState['payout_status'] = $payoutStatus;
            $afterState['payout_method'] = $payoutMethod;
            if ($referenceNumber !== null) {
                $afterState['reference_number'] = $referenceNumber;
            }
            if ($penaltyDeduction > 0.0) {
                $afterState['comment'] = sprintf(
                    'Granted with PHP %s deducted toward overdue liquidation penalties (Net payout: PHP %s via %s).',
                    number_format($penaltyDeduction, 2),
                    number_format($netPayoutAmount, 2),
                    $payoutMethod
                );
            }

            // Immutable Audit Log
            AuditLogService::log(
                actorId: $user->id,
                actorRole: $user->role,
                actionType: 'CLAIM_GRANTED',
                entityType: 'reimbursement',
                entityId: $reimbursement->id,
                beforeState: $beforeState,
                afterState: $afterState,
                ipAddress: $ipAddress
            );

            $this->dispatchPrsStatusUpdateIfApplicable($reimbursement);
            $this->dispatchTsStatusUpdateIfApplicable($reimbursement);

            $reportGenerator = app(ReportGeneratorService::class);
            $formattedGross = $reportGenerator->formatPeso($grossAmount);
            $formattedNet = $reportGenerator->formatPeso($netPayoutAmount);
            $dueDateFormatted = null;
            $dueDateSuffix = '';
            if (!$requiresProof && $responseDueAt !== null) {
                $timezone = (string) config('serms_holidays.timezone', 'Asia/Manila');
                $dueDateFormatted = $reportGenerator->formatMediumDate($responseDueAt->copy()->setTimezone($timezone));
                $dueDateSuffix = " Please confirm receipt by {$dueDateFormatted}.";
            }

            if ($requiresProof && $verifiedPreGrantProof) {
                if ($penaltyDeduction > 0.0) {
                    $formattedDeduction = $reportGenerator->formatPeso($penaltyDeduction);
                    $notificationMessage = "Your reimbursement of {$formattedGross} has been granted with {$formattedDeduction} deducted toward overdue liquidation penalties (Net payout: {$formattedNet}, {$payoutMethod}). Proof is verified; your disbursement receipt will be available shortly.";
                } else {
                    $notificationMessage = "Your reimbursement of {$formattedGross} has been granted ({$payoutMethod}). Proof is verified; your disbursement receipt will be available shortly.";
                }
            } elseif ($requiresProof) {
                if ($penaltyDeduction > 0.0) {
                    $formattedDeduction = $reportGenerator->formatPeso($penaltyDeduction);
                    $notificationMessage = "Your reimbursement of {$formattedGross} has been granted with {$formattedDeduction} deducted toward overdue liquidation penalties (Net payout: {$formattedNet}, {$payoutMethod}). Disbursement proof verification is pending; you will be notified once verified.";
                } else {
                    $notificationMessage = "Your reimbursement of {$formattedGross} has been granted ({$payoutMethod}). Disbursement proof verification is pending; you will be notified once verified.";
                }
            } elseif ($penaltyDeduction > 0.0) {
                $formattedDeduction = $reportGenerator->formatPeso($penaltyDeduction);
                $notificationMessage = "Your reimbursement of {$formattedGross} has been granted with {$formattedDeduction} deducted toward overdue liquidation penalties (Net payout: {$formattedNet}, {$payoutMethod}).{$dueDateSuffix}";
            } else {
                $notificationMessage = "Your reimbursement of {$formattedGross} has been granted ({$payoutMethod}).{$dueDateSuffix}";
            }

            NotificationService::notifyUser(
                userId: $reimbursement->user_id,
                type: 'reimbursement_granted',
                module: 'Reimbursement',
                title: 'Reimbursement Granted',
                message: $notificationMessage,
                recordLink: "/reimbursements?view={$reimbursement->id}",
                recordType: 'reimbursement',
                recordId: $reimbursement->id,
                metadata: array_filter([
                    'amount' => $formattedNet,
                    'status' => $requiresProof ? 'Pending Proof' : 'Disbursed',
                    'response_due_at' => $dueDateFormatted,
                ], static fn ($value) => $value !== null && $value !== '')
            );

            $reimbursement->load(['receipts.category', 'user', 'expenseCategory', 'payout', 'payoutAccount', 'latestPreGrantProof', 'penaltyPayments.cashAdvance']);
            $this->attachPenaltyDetails($reimbursement, true);
            AuditLogService::enrichReimbursement($reimbursement, true);
            $this->attachFinancePayoutAccountNumber($reimbursement, true);
            return $reimbursement;
        });
    }

    /**
     * Revert an approved, revise, or rejected reimbursement back to pending status.
     */
    public function revertReimbursement(User $user, int $id, string $reason, ?string $password, string $ipAddress, Request $requestContext)
    {
        return DB::transaction(function () use ($user, $id, $reason, $password, $ipAddress, $requestContext) {
            $reimbursement = Reimbursement::with(['receipts', 'payout'])
                ->where('id', $id)
                ->lockForUpdate()
                ->firstOrFail();

            if (!$user->can('serms.reimbursements.manage')) {
                throw new AuthorizationException('Forbidden.');
            }

            if ((int) $reimbursement->user_id === (int) $user->id) {
                throw new AuthorizationException('Conflict. Self-revert is strictly prohibited.');
            }

            $fromStatus = strtolower((string) $reimbursement->status);
            if ($reimbursement->payout !== null || !in_array($fromStatus, ['approved', 'revise', 'rejected'], true)) {
                throw new ConflictHttpException('Only approved, revise, or rejected reimbursements (without a granted payout) can be reverted to pending.');
            }

            if ($fromStatus === 'rejected' && !empty($reimbursement->ticket_id)) {
                $hasActiveReplacement = Reimbursement::where('ticket_id', $reimbursement->ticket_id)
                    ->where('id', '!=', $reimbursement->id)
                    ->where('status', '!=', 'rejected')
                    ->lockForUpdate()
                    ->exists();

                if ($hasActiveReplacement) {
                    $ticketLabel = $reimbursement->ticket_number ?: ('#' . $reimbursement->ticket_id);
                    throw new ConflictHttpException("Cannot revert: a newer active reimbursement already exists for Ticket {$ticketLabel}.");
                }
            }

            if (!PasswordVerificationService::verify($requestContext, (string) ($password ?? ''))) {
                throw ValidationException::withMessages([
                    'password' => ['Invalid password. Please try again.'],
                ]);
            }

            $beforeState = $reimbursement->toArray();
            $currentCount = (int) ($reimbursement->revision_count ?? 0);
            $newCount = in_array($fromStatus, ['revise', 'rejected'], true)
                ? max(0, $currentCount - 1)
                : $currentCount;

            $reimbursement->update([
                'status' => 'pending',
                'revision_count' => $newCount,
                'approved_by' => null,
                'approved_at' => null,
                'secondary_audit_confirmed_at' => null,
                'secondary_audit_by' => null,
                'secondary_audit_note' => null,
                'rejection_comment' => null,
                'admin_notes' => $reason,
            ]);

            $receiptIds = $reimbursement->receipts()->pluck('receipts.id')->all();
            if ($reimbursement->receipt_id && !in_array((int) $reimbursement->receipt_id, array_map('intval', $receiptIds), true)) {
                $receiptIds[] = (int) $reimbursement->receipt_id;
            }
            $this->updateReceiptStatuses($receiptIds, 'pending', false);

            $afterState = array_merge($reimbursement->fresh()->toArray(), ['comment' => $reason]);

            AuditLogService::log(
                actorId: $user->id,
                actorRole: $user->role ?? 'admin',
                actionType: 'CLAIM_REVERTED',
                entityType: 'reimbursement',
                entityId: $reimbursement->id,
                beforeState: $beforeState,
                afterState: $afterState,
                ipAddress: $ipAddress
            );

            $formattedAmount = NotificationService::formatPeso($reimbursement->amount);
            NotificationService::notifyUser(
                userId: $reimbursement->user_id,
                type: 'reimbursement_reverted',
                module: 'Reimbursement',
                title: 'Reimbursement Reverted to Pending',
                message: "Your reimbursement of {$formattedAmount} was reverted to Pending by {$user->name}. Reason: \"{$reason}\"",
                recordLink: "/reimbursements?view={$reimbursement->id}",
                recordType: 'reimbursement',
                recordId: $reimbursement->id
            );

            $reimbursementId = (int) $reimbursement->id;
            $prsSourceSystem = $reimbursement->source_system;
            $prsActivityId = $reimbursement->prs_activity_id;
            $prsSubmissionId = $reimbursement->source_submission_id;
            $ticketId = $reimbursement->ticket_id;
            $ticketNumber = $reimbursement->ticket_number;
            $statusAfter = (string) $reimbursement->status;

            DB::afterCommit(function () use (
                $reimbursementId,
                $prsSourceSystem,
                $prsActivityId,
                $prsSubmissionId,
                $ticketId,
                $ticketNumber,
                $statusAfter
            ) {
                if ($prsSourceSystem === 'prs' || !empty($prsActivityId)) {
                    $activityId = $prsActivityId
                        ? (int) $prsActivityId
                        : (is_numeric($prsSubmissionId) ? (int) $prsSubmissionId : null);

                    UpdatePrsReimbursementStatusJob::dispatch(
                        $prsSubmissionId ?? ($activityId !== null ? (string) $activityId : null),
                        $reimbursementId,
                        $activityId,
                        $statusAfter,
                        null
                    );
                }

                if ($prsSourceSystem === 'ts' || !empty($ticketId)) {
                    $resolvedTicketId = $ticketId
                        ? (int) $ticketId
                        : (is_numeric($prsSubmissionId) ? (int) $prsSubmissionId : null);

                    UpdateTsReimbursementStatusJob::dispatch(
                        $reimbursementId,
                        $resolvedTicketId,
                        $ticketNumber,
                        $statusAfter,
                        null
                    );
                }
            });

            AuditLogService::enrichReimbursement($reimbursement, true);
            $reimbursement->load(['receipts.category', 'user', 'expenseCategory', 'payout', 'payoutAccount', 'latestPreGrantProof']);
            $this->attachFinancePayoutAccountNumber($reimbursement, true);
            return $reimbursement;
        });
    }

    /**
     * Employee signs to acknowledge their granted payout.
     */
    public function acknowledgePayout(User $user, int $id, string $employeeSignature, string $ipAddress)
    {
        return DB::transaction(function () use ($user, $id, $employeeSignature, $ipAddress) {
            $reimbursement = Reimbursement::with('payout')->findOrFail($id);

            if ($reimbursement->user_id !== $user->id) {
                throw new \Illuminate\Auth\Access\AuthorizationException('Forbidden. You do not own this reimbursement.');
            }

            if ($reimbursement->status !== 'granted' || !$reimbursement->payout) {
                throw new \Illuminate\Auth\Access\AuthorizationException('Only granted payouts can be acknowledged.');
            }

            $payout = $reimbursement->payout;
            if (!empty($payout->acknowledged_at) || !empty($payout->employee_signature)) {
                throw new \Illuminate\Auth\Access\AuthorizationException('Payout has already been acknowledged and is locked.');
            }

            $payoutStatus = (string) ($payout->status ?? '');
            $normalizedMethod = strtolower(trim((string) ($payout->payout_method ?? '')));
            $isLegacyExemptMethod = in_array($normalizedMethod, ['cash', 'penalty offset', 'card', 'visa', 'other'], true);
            $isLegacyUnsetOrExemptPending = $isLegacyExemptMethod
                && in_array($payoutStatus, ['', Payout::STATUS_PENDING_PROOF], true)
                && $payout->proofs()->doesntExist();

            if (
                !in_array($payoutStatus, [Payout::STATUS_DISBURSED, Payout::STATUS_OVERDUE], true)
                && !$isLegacyUnsetOrExemptPending
            ) {
                throw new ConflictHttpException("Payout #{$payout->id} cannot be acknowledged while in '{$payoutStatus}' status.");
            }

            $beforeState = $payout->toArray();
            $now = now();
            $payout->update([
                'employee_signature' => $employeeSignature,
                'acknowledged_at' => $now,
                'confirmed_at' => $payout->confirmed_at ?? $now,
                'status' => Payout::STATUS_CONFIRMED,
            ]);
            $afterState = $payout->toArray();

            AuditLogService::log(
                actorId: $user->id,
                actorRole: $user->role,
                actionType: 'PAYOUT_ACKNOWLEDGED',
                entityType: 'reimbursement',
                entityId: $reimbursement->id,
                beforeState: $beforeState,
                afterState: $afterState,
                ipAddress: $ipAddress
            );

            app(PenaltyStrikeService::class)->autoResolveStrikeForSource(
                userId: (int) $reimbursement->user_id,
                sourceModule: 'reimbursement',
                sourceId: (int) $reimbursement->id,
                actorId: (int) $user->id,
                sourceReference: $reimbursement->reference_no
            );

            $formattedAmount = NotificationService::formatPeso($reimbursement->amount);
            $payoutLink = "/payout?view={$reimbursement->id}";

            NotificationService::notifyUser(
                userId: $user->id,
                type: 'payout_acknowledged',
                module: 'Reimbursement',
                title: 'Payout Acknowledged',
                message: "You signed to acknowledge your payout of {$formattedAmount} for Reimbursement #{$reimbursement->id}.",
                recordLink: $payoutLink,
                recordType: 'reimbursement',
                recordId: $reimbursement->id
            );

            NotificationService::notifyAdmins(
                type: 'admin_payout_signed',
                module: 'Reimbursement',
                title: 'Employee Signed Payout',
                message: "{$user->name} signed to acknowledge payout of {$formattedAmount} for Reimbursement #{$reimbursement->id}.",
                recordLink: $payoutLink,
                recordType: 'reimbursement',
                recordId: $reimbursement->id,
                excludeUserId: $user->id
            );

            AuditLogService::enrichReimbursement($reimbursement, false);
            return $reimbursement->load(['receipts.category', 'user', 'expenseCategory', 'payout']);
        });
    }

    /**
     * Employee 1-click confirmation of disbursed or overdue reimbursement payout receipt.
     */
    public function confirmPayoutReceipt(User $user, int $id, string $ipAddress): Reimbursement
    {
        $confirmedReimbursement = DB::transaction(function () use ($user, $id, $ipAddress): Reimbursement {
            $reimbursement = Reimbursement::with('payout')->where('id', $id)->lockForUpdate()->firstOrFail();

            if ((int) $reimbursement->user_id !== (int) $user->id) {
                throw new AuthorizationException('Forbidden. You do not own this reimbursement.');
            }

            if ($reimbursement->status !== 'granted' || !$reimbursement->payout) {
                throw new ConflictHttpException('Only granted reimbursements with an active payout can be confirmed.');
            }

            $payout = Payout::where('id', $reimbursement->payout->id)->lockForUpdate()->firstOrFail();

            if (!in_array((string) $payout->status, [Payout::STATUS_DISBURSED, Payout::STATUS_OVERDUE], true)) {
                throw new ConflictHttpException("Payout #{$payout->id} cannot be confirmed while in '{$payout->status}' status.");
            }

            $beforeState = $payout->toArray();
            $now = now();

            $payout->update([
                'status' => Payout::STATUS_CONFIRMED,
                'confirmed_at' => $now,
                'acknowledged_at' => $now,
            ]);

            $afterState = $payout->fresh()->toArray();
            $afterState['payout_id'] = $payout->id;

            AuditLogService::log(
                actorId: (int) $user->id,
                actorRole: (string) ($user->role ?? 'employee'),
                actionType: 'PAYOUT_CONFIRMED',
                entityType: 'reimbursement',
                entityId: (int) $reimbursement->id,
                beforeState: $beforeState,
                afterState: $afterState,
                ipAddress: $ipAddress
            );

            app(PenaltyStrikeService::class)->autoResolveStrikeForSource(
                userId: (int) $reimbursement->user_id,
                sourceModule: 'reimbursement',
                sourceId: (int) $reimbursement->id,
                actorId: (int) $user->id,
                sourceReference: $reimbursement->reference_no
            );

            $formattedAmount = app(ReportGeneratorService::class)->formatPeso($payout->amount);
            $payoutLink = "/reimbursements?view={$reimbursement->id}";

            NotificationService::notifyUser(
                userId: (int) $user->id,
                type: 'payout_confirmed',
                module: 'Reimbursement',
                title: 'Payout Receipt Confirmed',
                message: "You confirmed receipt of your payout of {$formattedAmount} for Reimbursement {$reimbursement->reference_no}.",
                recordLink: $payoutLink,
                recordType: 'reimbursement',
                recordId: (int) $reimbursement->id,
                metadata: [
                    'amount' => $formattedAmount,
                    'status' => 'Confirmed',
                    'payout_id' => $payout->id,
                ]
            );

            NotificationService::notifyAdmins(
                type: 'admin_payout_confirmed',
                module: 'Reimbursement',
                title: 'Employee Confirmed Payout Receipt',
                message: "{$user->name} confirmed receipt of payout {$formattedAmount} for Reimbursement {$reimbursement->reference_no}.",
                recordLink: $payoutLink,
                recordType: 'reimbursement',
                recordId: (int) $reimbursement->id,
                metadata: [
                    'amount' => $formattedAmount,
                    'status' => 'Confirmed',
                    'payout_id' => $payout->id,
                ],
                excludeUserId: (int) $user->id
            );

            return $reimbursement;
        });

        DB::afterCommit(function () use ($confirmedReimbursement): void {
            $this->dispatchPrsStatusUpdateIfApplicable($confirmedReimbursement);
            $this->dispatchTsStatusUpdateIfApplicable($confirmedReimbursement);
        });

        $confirmedReimbursement->load(['receipts.category', 'user', 'expenseCategory', 'payout', 'penaltyPayments.cashAdvance']);
        $this->attachPenaltyDetails($confirmedReimbursement, true);
        AuditLogService::enrichReimbursement($confirmedReimbursement, false);

        return $confirmedReimbursement;
    }

    /**
     * Update reimbursement details.
     *
     * Supports two modes:
     * 1. Admin: update admin_notes / status (existing behaviour)
     * 2. Employee self-edit: update fields when status is pending or revise
     */
    public function updateReimbursement(User $user, int $id, array $data, bool $canManage, $reportFile = null)
    {
        $reimbursement = Reimbursement::findOrFail($id);

        if ($reimbursement->status === 'granted') {
            throw new \Illuminate\Auth\Access\AuthorizationException('Granted reimbursement records are locked and cannot be modified.');
        }

        // Admin mode — notes only; direct status changes require password-verified action endpoints
        if ($canManage && ($user->id !== $reimbursement->user_id)) {
            if (!empty($data['status'])) {
                throw new AuthorizationException('Direct status updates require dedicated action endpoints with password verification.');
            }
            if (array_key_exists('payout_account_id', $data) || array_key_exists('payout_channel_type', $data)) {
                throw new AuthorizationException('Only the claim owner can update the payout destination.');
            }
            $beforeAdmin = $reimbursement->toArray();
            $reimbursement->update($data);

            AuditLogService::log(
                actorId: $user->id,
                actorRole: $user->role ?? 'admin',
                actionType: 'CLAIM_UPDATED',
                entityType: 'reimbursement',
                entityId: $reimbursement->id,
                beforeState: $beforeAdmin,
                afterState: $reimbursement->fresh()->toArray()
            );

            if (!empty($data['admin_notes'])) {
                NotificationService::notifyUser(
                    userId: $reimbursement->user_id,
                    type: 'reimbursement_admin_note',
                    module: 'Reimbursement',
                    title: 'Admin Note on Reimbursement',
                    message: "Admin note added to Reimbursement #{$reimbursement->id}: \"{$data['admin_notes']}\"",
                    recordLink: "/reimbursements?view={$reimbursement->id}",
                    recordType: 'reimbursement',
                    recordId: $reimbursement->id
                );
            }

            AuditLogService::enrichReimbursement($reimbursement, true);
            return $reimbursement;
        }

         // Employee self-edit mode
        if ($reimbursement->user_id !== $user->id) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Forbidden. You do not own this reimbursement.');
        }

        if ($reimbursement->status === 'rejected') {
            throw new \Illuminate\Auth\Access\AuthorizationException('Rejected reimbursements (exceeded revision limit) cannot be edited.');
        }

        if (!in_array($reimbursement->status, ['pending', 'revise'])) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Only pending or revise reimbursements can be edited.');
        }

        return DB::transaction(function () use ($reimbursement, $user, $data, $reportFile) {
            $wasRevise = $reimbursement->status === 'revise';
            $previousComment = $reimbursement->user_comment;
            $beforeState = $reimbursement->toArray();

            $payoutSnapshot = $this->resolvePayoutSnapshot($user, $data, $reimbursement);

            // Update receipt data if provided
            if (!empty($data['receipts'])) {
                $this->syncInlineReceipts($user, $data['receipts'], true);
            }

            // Sync receipt associations if provided
            $newReceiptIds = null;
            if (!empty($data['receipt_ids'])) {
                $currentReceiptIds = $reimbursement->receipts()->pluck('receipts.id')->all();
                $newReceiptIds = array_values(array_unique($data['receipt_ids']));

                $hasRejected = Receipt::whereIn('id', $newReceiptIds)
                    ->get(['id', 'status'])
                    ->contains(fn (Receipt $receipt) => $receipt->isRejectedStatus());
                if ($hasRejected) {
                    throw ValidationException::withMessages([
                        'receipt_ids' => ['Rejected receipts cannot be attached to a reimbursement. Please delete them and upload clearer copies.'],
                    ]);
                }

                $detachedReceiptIds = array_values(array_diff($currentReceiptIds, $newReceiptIds));

                $reimbursement->receipts()->sync($newReceiptIds);
                $this->updateReceiptStatuses($newReceiptIds, 'pending');
                $this->updateReceiptStatuses($detachedReceiptIds, 'processed');
            }

            // Handle report file upload
            $reportPath = $reimbursement->report_file_path;
            if ($reportFile) {
                // Delete old file if exists
                if ($reportPath) {
                    Storage::disk('supabase')->delete($reportPath);
                }
                $reportPath = $reportFile->store('reports', 'supabase');
            }

            // Build update payload
            $updatePayload = array_filter([
                'description' => $data['description'] ?? null,
                'expense_category_id' => $data['expense_category_id'] ?? null,
                'event_type' => $data['event_type'] ?? null,
                'amount' => $data['amount'] ?? null,
                'date' => $data['date'] ?? null,
                'report_file_path' => $reportPath,
            ], fn($v) => $v !== null);

            if (!empty($data['receipts']) || !empty($data['receipt_ids']) || array_key_exists('amount', $data)) {
                $activeReceiptIds = $newReceiptIds ?? $reimbursement->receipts()->pluck('receipts.id')->all();
                $fallbackAmount = array_key_exists('amount', $data)
                    ? (float) $data['amount']
                    : (float) $reimbursement->amount;
                $authoritativeAmount = app(CurrencyConversionService::class)->resolveAuthoritativePhpTotal(
                    $activeReceiptIds,
                    $fallbackAmount,
                    backfillMissing: true
                );
                if ($authoritativeAmount !== null) {
                    if ($reimbursement->liquidation_id) {
                        $authoritativeAmount = $this->resolveLiquidationOverpaymentAmount(
                            $user,
                            (int) $reimbursement->liquidation_id,
                            (float) $authoritativeAmount,
                            (int) $reimbursement->id
                        )['net_amount'];
                    }
                    $updatePayload['amount'] = $authoritativeAmount;
                }
            }

            if (array_key_exists('user_comment', $data)) {
                $updatePayload['user_comment'] = $data['user_comment'];
            }

            if (array_key_exists('report_template_data', $data)) {
                $updatePayload['report_template_data'] = $data['report_template_data'];
            }

            if (array_key_exists('contract_id', $data)) {
                $updatePayload['contract_id'] = $data['contract_id'];
            }

            if (array_key_exists('client_name', $data)) {
                $updatePayload['client_name'] = $data['client_name'];
            }

            if ($payoutSnapshot !== []) {
                $updatePayload = array_merge($updatePayload, $payoutSnapshot);
            }

            // Reset revise → pending on re-submission (rejected terminal cannot be reset)
            if ($reimbursement->status === 'revise') {
                $updatePayload['status'] = 'pending';
                $updatePayload['rejection_comment'] = null;
                if (!$reimbursement->liquidation_id) {
                    $this->updateReceiptStatuses($reimbursement->receipts()->pluck('receipts.id')->all(), 'pending');
                }
            }

            $reimbursement->update($updatePayload);

            $actionType = $wasRevise ? 'CLAIM_RESUBMITTED' : 'CLAIM_UPDATED';
            AuditLogService::log(
                actorId: $user->id,
                actorRole: $user->role ?? 'employee',
                actionType: $actionType,
                entityType: 'reimbursement',
                entityId: $reimbursement->id,
                beforeState: $beforeState,
                afterState: $reimbursement->fresh()->toArray()
            );

            if ($wasRevise || $reportFile !== null) {
                $formattedAmount = NotificationService::formatPeso($reimbursement->amount);
                NotificationService::notifyAdmins(
                    type: 'admin_reimbursement_resubmitted',
                    module: 'Reimbursement',
                    title: 'Reimbursement Resubmitted',
                    message: "{$user->name} updated and resubmitted Reimbursement #{$reimbursement->id} ({$formattedAmount}).",
                    recordLink: "/reimbursements?view={$reimbursement->id}",
                    recordType: 'reimbursement',
                    recordId: $reimbursement->id,
                    excludeUserId: $user->id
                );
            }

            if (!empty($data['user_comment']) && $data['user_comment'] !== $previousComment) {
                NotificationService::notifyAdmins(
                    type: 'admin_employee_note_added',
                    module: 'Reimbursement',
                    title: 'Employee Note on Reimbursement',
                    message: "{$user->name} added a comment on Reimbursement #{$reimbursement->id}: \"{$data['user_comment']}\"",
                    recordLink: "/reimbursements?view={$reimbursement->id}",
                    recordType: 'reimbursement',
                    recordId: $reimbursement->id,
                    excludeUserId: $user->id
                );
            }

            AuditLogService::enrichReimbursement($reimbursement, false);
            return $reimbursement->load('receipts');
        });
    }

    /**
     * Delete a pending reimbursement request.
     *
     * Only the owner can delete, and only when status is pending.
     */
    public function deleteReimbursement(User $user, int $id, string $password, Request $requestContext)
    {
        $reimbursement = Reimbursement::findOrFail($id);

        if ($reimbursement->user_id !== $user->id) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Forbidden. You do not own this reimbursement.');
        }

        if ($reimbursement->status !== 'pending') {
            throw new \Illuminate\Auth\Access\AuthorizationException('Only pending reimbursements can be deleted.');
        }

        // Verify password against external auth service
        if (!PasswordVerificationService::verify($requestContext, $password)) {
            throw ValidationException::withMessages([
                'password' => ['Invalid password. Please try again.']
            ]);
        }

        return DB::transaction(function () use ($reimbursement) {
            $receiptIds = $reimbursement->receipts()->pluck('receipts.id')->all();

            // Detach receipt associations
            $reimbursement->receipts()->detach();
            $this->updateReceiptStatuses($receiptIds, 'processed');

            // Remove report file from storage
            if ($reimbursement->report_file_path) {
                Storage::disk('supabase')->delete($reimbursement->report_file_path);
            }

            $reimbursement->delete();

            return true;
        });
    }

    /**
     * Validate ownership of a selected UserPayoutAccount and capture an immutable destination snapshot.
     *
     * @return array<string, mixed>
     */
    private function resolvePayoutSnapshot(User $user, array $data, ?Reimbursement $existingRecord = null): array
    {
        return PayoutPreferenceResolver::resolve($user, $data, $existingRecord);
    }

    private function attachFinancePayoutAccountNumber(Reimbursement $reimbursement, bool $canManage): void
    {
        if ($canManage) {
            $reimbursement->setAttribute(
                'payout_account_number',
                PayoutPreferenceResolver::resolveFinanceAccountNumber($reimbursement)
            );
        }
    }

    /**
     * Dispatch outbound PRS/TS status sync jobs when the reimbursement links to external systems.
     */
    public function syncExternalStatusIfApplicable(Reimbursement $reimbursement): void
    {
        $this->dispatchPrsStatusUpdateIfApplicable($reimbursement);
        $this->dispatchTsStatusUpdateIfApplicable($reimbursement);
    }

    /**
     * Dispatch outbound status sync job to PRS when claim originated from or links to a PRS activity.
     */
    private function dispatchPrsStatusUpdateIfApplicable(Reimbursement $reimbursement): void
    {
        if ($reimbursement->source_system === 'prs' || !empty($reimbursement->prs_activity_id)) {
            $activityId = $reimbursement->prs_activity_id
                ? (int) $reimbursement->prs_activity_id
                : (is_numeric($reimbursement->source_submission_id) ? (int) $reimbursement->source_submission_id : null);

            UpdatePrsReimbursementStatusJob::dispatch(
                $reimbursement->source_submission_id ?? ($activityId !== null ? (string) $activityId : null),
                (int) $reimbursement->id,
                $activityId,
                (string) $reimbursement->status,
                $reimbursement->rejection_comment
            );
        }
    }

    /**
     * Dispatch outbound status sync job to Ticketing System (TS) when claim originated from or links to a ticket.
     */
    private function dispatchTsStatusUpdateIfApplicable(Reimbursement $reimbursement): void
    {
        if ($reimbursement->source_system === 'ts' || !empty($reimbursement->ticket_id)) {
            $ticketId = $reimbursement->ticket_id
                ? (int) $reimbursement->ticket_id
                : (is_numeric($reimbursement->source_submission_id) ? (int) $reimbursement->source_submission_id : null);

            UpdateTsReimbursementStatusJob::dispatch(
                (int) $reimbursement->id,
                $ticketId,
                $reimbursement->ticket_number,
                (string) $reimbursement->status,
                $reimbursement->rejection_comment
            );
        }
    }
}
