<?php

namespace App\Modules\Liquidations\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Modules\Liquidations\Http\Requests\RevertLiquidationRequest;
use App\Modules\Liquidations\Models\Liquidation;
use App\Modules\Liquidations\Models\PenaltyRecord;
use App\Modules\CashAdvances\Jobs\UpdatePrsCashAdvanceStatusJob;
use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\CashAdvances\Models\CashAdvanceStatusHistory;
use App\Modules\Reimbursements\Models\Receipt;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Reimbursements\Services\ReceiptService;
use Carbon\Carbon;
use App\Modules\Shared\Services\CashAdvanceEnrichmentService;
use App\Modules\Shared\Services\CurrencyConversionService;
use App\Modules\Shared\Services\PasswordVerificationService;
use App\Modules\Shared\Services\PenaltyPaymentService;
use App\Modules\Shared\Services\PenaltySyncService;
use App\Modules\AuditLogs\Services\AuditLogService;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Reimbursements\Jobs\DispatchReceiptToAiService;
use App\Modules\Shared\Traits\HandlesReportTemplateData;
use App\Modules\Shared\Traits\HydratesSplitReceipts;
use App\Modules\Shared\Traits\ValidatesReceiptDuplicates;
use App\Modules\Users\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class LiquidationController extends Controller
{
    use ValidatesReceiptDuplicates;
    use HandlesReportTemplateData;
    use HydratesSplitReceipts;

    public function __construct(
        private readonly CashAdvanceEnrichmentService $enrichmentService,
        private readonly PenaltySyncService $penaltySync
    ) {
    }

    /**
     * CashAdvance relations needed for Unified Roadmap when accessed via liquidation
     */
    private const CASH_ADVANCE_ROADMAP_WITH = [
        'requester',
        'approvalActions.approver',
        'statusHistory.changedBy',
        'statusHistory.user',
        'disbursement.disbursedBy',
        'penalties',
        'liquidations',
        'document',
    ];

    private function enrichCashAdvanceForRoadmap(?CashAdvance $advance): ?CashAdvance
    {
        return $advance ? $this->enrichmentService->enrich($advance, false) : null;
    }

    private function resolveReconcilableAdvanceStatus(CashAdvance $advance): string
    {
        $isPastDue = $advance->expected_liquidation_date
            && Carbon::parse($advance->expected_liquidation_date)->startOfDay()->lt(Carbon::now()->startOfDay());

        return ($isPastDue || $advance->penalties()->exists()) ? 'overdue' : 'signed';
    }

    /**
     * Hard-delete receipts attached to a deleted liquidation unless referenced elsewhere.
     *
     * @return int[]
     */
    private function deleteUnreferencedLiquidationReceipts(Liquidation $liquidation): array
    {
        $rawIds = is_array($liquidation->reimbursement_ids) ? $liquidation->reimbursement_ids : [];
        $receiptIds = array_values(array_unique(array_filter(array_map('intval', $rawIds), fn (int $id) => $id > 0)));

        if (empty($receiptIds)) {
            return [];
        }

        $referencedByReimbursement = Reimbursement::whereIn('receipt_id', $receiptIds)
            ->pluck('receipt_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $referencedByPivot = DB::table('reimbursement_receipts')
            ->whereIn('receipt_id', $receiptIds)
            ->pluck('receipt_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $referencedByOtherLiquidations = [];
        $otherLiquidations = Liquidation::where('id', '!=', $liquidation->id)
            ->get(['id', 'reimbursement_ids']);
        foreach ($otherLiquidations as $other) {
            $otherIds = is_array($other->reimbursement_ids) ? array_map('intval', $other->reimbursement_ids) : [];
            foreach (array_intersect($receiptIds, $otherIds) as $sharedId) {
                $referencedByOtherLiquidations[] = (int) $sharedId;
            }
        }

        $protectedIds = array_unique(array_merge(
            $referencedByReimbursement,
            $referencedByPivot,
            $referencedByOtherLiquidations
        ));
        $deletableIds = array_values(array_diff($receiptIds, $protectedIds));

        if (empty($deletableIds)) {
            return [];
        }

        $receiptService = app(ReceiptService::class);
        $receipts = Receipt::withTrashed()->whereIn('id', $deletableIds)->get();
        $deletedIds = [];

        foreach ($receipts as $receipt) {
            $receiptService->purgeReceiptArtifacts($receipt);
            $receipt->items()->delete();
            $receipt->forceDelete();
            $deletedIds[] = (int) $receipt->id;
        }

        return $deletedIds;
    }

    private function assertExpenseMeetsBalance(float $expenseAmount, float $outstandingBalance): void
    {
        $expenseCents = (int) round($expenseAmount * 100);
        $balanceCents = (int) round($outstandingBalance * 100);

        if ($expenseCents < $balanceCents) {
            throw ValidationException::withMessages([
                'total_expense_amount' => [
                    sprintf(
                        'Total expense amount (PHP %s) must be equal to or greater than the principal outstanding balance (PHP %s).',
                        number_format($expenseAmount, 2),
                        number_format($outstandingBalance, 2)
                    ),
                ],
            ]);
        }
    }

    private function unpaidPenaltyForAdvance(CashAdvance $advance): float
    {
        $accrued = (float) PenaltyRecord::where('cash_advance_id', $advance->id)->sum('penalty_amount');
        $paid = app(PenaltyPaymentService::class)->getPaidPenaltyTotalForAdvance((int) $advance->id);

        return round(max(0.0, $accrued - $paid), 2);
    }

    /**
     * Principal-only balance that receipts must cover. outstanding_balance is
     * penalty-inclusive; overdue penalties settle separately via penalty
     * payments and are never paid with receipts.
     */
    private function principalOutstandingBalance(CashAdvance $advance, ?float $unpaidPenalty = null, ?float $mixedBalance = null): float
    {
        $mixed = $mixedBalance ?? (float) ($advance->outstanding_balance ?? $advance->amount ?? 0);
        $unpaid = $unpaidPenalty ?? $this->unpaidPenaltyForAdvance($advance);

        return round(max(0.0, $mixed - $unpaid), 2);
    }

    /**
     * Update receipt metadata and replace line items for each liquidation receipt.
     *
     * @return int[]
     */
    private function syncLiquidationReceipts(array $receiptsData, User $user): array
    {
        $conversionService = app(CurrencyConversionService::class);
        $receiptIds = [];
        foreach ($receiptsData as $receiptData) {
            if (!isset($receiptData['id'])) {
                continue;
            }
            $receipt = Receipt::findOrFail($receiptData['id']);
            if ((int) $receipt->uploaded_by !== (int) $user->id) {
                throw new AuthorizationException('Forbidden. You do not own one or more selected receipts.');
            }
            if ($receipt->isRejectedStatus()) {
                throw ValidationException::withMessages([
                    'receipts' => ['Rejected receipts cannot be submitted in a liquidation. Please remove the rejected receipt and upload a clearer copy.'],
                ]);
            }

            $eventType = trim((string) ($receiptData['event_type'] ?? $receiptData['eventType'] ?? $receipt->event_type ?? ''));
            if ($eventType === '') {
                throw ValidationException::withMessages([
                    'receipts' => ['Type of event is required for every receipt in a liquidation.'],
                ]);
            }

            $updatePayload = $conversionService->enrichReceiptPayload([
                'vendor_name' => $receiptData['vendor_name'] ?? $receiptData['vendor'] ?? $receipt->vendor_name,
                'transaction_date' => $receiptData['transaction_date'] ?? $receiptData['date'] ?? $receipt->transaction_date,
                'total_amount' => $receiptData['total_amount'] ?? $receiptData['amount'] ?? $receipt->total_amount,
                'vat_amount' => $receiptData['vat_amount'] ?? $receiptData['vat'] ?? $receiptData['tax'] ?? $receipt->vat_amount,
                'tin' => $receiptData['tin'] ?? $receipt->tin,
                'invoice_number' => $receiptData['invoice_number'] ?? $receiptData['invoiceNumber'] ?? $receipt->invoice_number,
                'expense_category_id' => $receiptData['expense_category_id'] ?? $receiptData['categoryId'] ?? $receipt->expense_category_id ?? null,
                'event_type' => $eventType,
                'location' => $receiptData['location'] ?? $receipt->location ?? null,
                'currency' => $receiptData['currency'] ?? $receipt->currency ?? 'PHP',
                'vat_classification' => $receiptData['vat_classification'] ?? $receiptData['vatClassification'] ?? $receipt->vat_classification ?? 'vat',
                'notes' => array_key_exists('notes', $receiptData) ? $receiptData['notes'] : $receipt->notes,
                'status' => 'pending', // Awaiting admin audit
            ], $receipt);

            $receipt->update($updatePayload);

            if (isset($receiptData['items']) && is_array($receiptData['items'])) {
                $receipt->items()->delete();
                foreach ($receiptData['items'] as $item) {
                    if (!empty($item['name']) || isset($item['price'])) {
                        $receipt->items()->create([
                            'name' => $item['name'] ?? 'Item',
                            'qty' => $item['qty'] ?? 1,
                            'price' => $item['price'] ?? 0,
                        ]);
                    }
                }
            }

            $receiptIds[] = $receipt->id;
        }

        return $receiptIds;
    }

    private function hydrateLiquidation(Liquidation $liq): Liquidation
    {
        // Hydrate receipts
        $receiptIds = $liq->reimbursement_ids ?? [];
        if (is_array($receiptIds) && !empty($receiptIds)) {
            $liq->setAttribute('receipts', Receipt::whereIn('id', $receiptIds)->with('items')->get());
        } else {
            $liq->setAttribute('receipts', collect());
        }

        // Enrich nested cashAdvance for Unified Roadmap (no extra fetch)
        if ($liq->relationLoaded('cashAdvance') && $liq->cashAdvance) {
            $this->enrichCashAdvanceForRoadmap($liq->cashAdvance);
            // Also compute overpayment / aging on liquidation itself for frontend convenience
            $ca = $liq->cashAdvance;
            $overpayment = 0;
            $expense = (float) ($liq->total_expense_amount ?? 0);
            // Principal-only basis: penalties are excluded from liquidation math.
            // A liquidated row's stored balance is the post-audit residue, so
            // derive its submission-time principal from amount less other settlements.
            if (strtolower((string) $liq->status) === 'liquidated') {
                $otherSettled = (float) Liquidation::where('cash_advance_id', $ca->id)
                    ->where('id', '!=', $liq->id)
                    ->where('status', 'liquidated')
                    ->sum('total_expense_amount');
                $snapshot = round(max(0.0, (float) $ca->amount - $otherSettled), 2);
            } else {
                $snapshotMixed = (float) ($liq->outstanding_balance ?? $ca->outstanding_balance ?? $ca->amount ?? 0);
                $snapshot = round(max(0.0, $snapshotMixed - $this->unpaidPenaltyForAdvance($ca)), 2);
            }
            if ($expense > $snapshot) {
                $overpayment = $expense - $snapshot;
            }
            $liq->setAttribute('overpayment_amount', (float) $overpayment);
            $liq->setAttribute('overpaymentAmount', (float) $overpayment);
            $liq->setAttribute('penalties_total', (float) ($ca->penalties_total ?? 0));
            $liq->setAttribute('days_overdue', (int) ($ca->days_overdue ?? 0));
            // Ensure liquidation calc variance fields present
            $liq->setAttribute('variance', $snapshot - $expense);
        }

        $canManage = request()?->user()?->can('serms.liquidations.manage') ?? false;
        AuditLogService::enrichLiquidation($liq, $canManage);

        return $liq;
    }

    /**
     * List all liquidations.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $canManage = $user->can('serms.liquidations.manage');

        $this->penaltySync->syncPendingOverdueAdvances($canManage ? null : (int) $user->id);

        $with = array_merge(['user', 'cashAdvance'], array_map(fn($r) => "cashAdvance.$r", self::CASH_ADVANCE_ROADMAP_WITH));

        if (!$canManage) {
            $liquidations = Liquidation::where('user_id', $user->id)
                ->with($with)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get();
        } else {
            $liquidations = Liquidation::with($with)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get();
        }

        foreach ($liquidations as $liq) {
            $this->hydrateLiquidation($liq);
        }

        return response()->json($liquidations);
    }

    /**
     * Scan receipt image(s) and dispatch to the real async OCR pipeline.
     *
     * Mirrors Reimbursements\ReceiptService::storeReceipt — stores files on
     * Supabase, creates a Receipt in `processing` state, and dispatches
     * DispatchReceiptToAiService via AsyncOcrEngineInterface. The AI service
     * downloads from Supabase and POSTs results back to the OCR callback
     * endpoint (reimbursement or liquidation), where OcrCallbackService applies
     * vendor_name / total_amount / tin etc.
     */
    public function scan(Request $request)
    {
        $request->validate([
            'files' => 'required|array|min:1',
            'files.*' => 'required|file|mimes:jpeg,jpg,png|max:2048',
        ]);

        $files = $request->file('files');

        $filePaths = [];
        $fileHashes = [];
        $fileTypes = [];
        $fileSizes = [];

        foreach ($files as $file) {
            $fileType = $file->extension();
            if ($fileType === 'jpg') {
                $fileType = 'jpeg';
            }

            // Store on Supabase (same disk as reimbursements)
            try {
                $path = $file->store('receipts', 'supabase');
            } catch (\Throwable $e) {
                Log::error('LiquidationController@scan: Supabase store failed', [
                    'file' => $file->getClientOriginalName(),
                    'error' => $e->getMessage(),
                ]);
                throw $e;
            }
            $filePaths[] = $path;
            $fileHashes[] = hash_file('sha256', $file->getRealPath());
            $fileTypes[] = $fileType;
            $fileSizes[] = $file->getSize();
        }

        // Duplicate guard — same as ReceiptService::storeReceipt
        try {
            $this->validateUploadDuplicates($fileHashes);
        } catch (ValidationException $e) {
            // Best-effort cleanup of just-uploaded objects so duplicates don't orphan files
            foreach ($filePaths as $path) {
                try {
                    Storage::disk('supabase')->delete($path);
                } catch (\Throwable $ignored) {
                    Log::warning('LiquidationController@scan: failed to cleanup duplicate upload', ['path' => $path]);
                }
            }
            throw $e;
        }

        try {
            $receipt = Receipt::create([
                'uploaded_by' => $request->user()->id,
                'file_path' => $filePaths,
                'file_hash' => $fileHashes,
                'file_type' => $fileTypes,
                'file_size_bytes' => $fileSizes,
                'vendor_name' => null,
                'transaction_date' => null,
                'total_amount' => null,
                'vat_amount' => null,
                'tin' => null,
                'invoice_number' => null,
                'vat_classification' => null,
                'currency' => null,
                'location' => null,
                'ocr_confidence_score' => null,
                'ocr_flagged' => false,
                'is_draft' => true,
                'status' => 'processing',
            ]);
        } catch (\Throwable $e) {
            Log::error('LiquidationController@scan: failed to create receipt row', [
                'error' => $e->getMessage(),
            ]);
            // Cleanup storage on DB failure
            foreach ($filePaths as $path) {
                try { Storage::disk('supabase')->delete($path); } catch (\Throwable $ignored) {}
            }
            throw $e;
        }

        // Dispatch async OCR (sync connection runs inline if no worker, matching ReceiptService)
        $connection = config('services.ai_service.ocr_queue_connection', 'sync');
        try {
            $job = (new DispatchReceiptToAiService($receipt))->onConnection($connection);
            Bus::dispatch($job);
        } catch (\Throwable $e) {
            Log::error('LiquidationController@scan: failed to dispatch OCR job', [
                'receipt_id' => $receipt->id,
                'connection' => $connection,
                'error' => $e->getMessage(),
            ]);

            // Leave receipt in a clear `failed` state so the UI can offer Retry
            try {
                $receipt->update([
                    'status' => 'failed',
                    'ocr_flagged' => true,
                    'rejection_code' => 'ocr_failed',
                    'rejection_reason' => 'OCR could not be started. Please retry OCR.',
                ]);
            } catch (\Throwable $ignored) {}

            // Don't swallow — let caller see the failure via the row's failed status
            // but still return 201 so the frontend can poll/retry.
        }

        // Audit log — every DB mutation requires it
        try {
            AuditLogService::log(
                actorId: $request->user()->id,
                actorRole: $request->user()->role,
                actionType: 'RECEIPT_CREATED',
                entityType: 'receipt',
                entityId: $receipt->id,
                beforeState: null,
                afterState: $receipt->fresh()->load('items')->toArray(),
                ipAddress: $request->ip()
            );
        } catch (\Throwable $e) {
            Log::warning('LiquidationController@scan: audit log failed', ['receipt_id' => $receipt->id, 'error' => $e->getMessage()]);
        }

        $fresh = $receipt->fresh()->load('items');

        return response()->json([
            'message' => 'Receipt uploaded for OCR processing.',
            'data' => [
                'id' => $fresh->id,
                'status' => $fresh->status,
                'vendor_name' => $fresh->vendor_name,
                'transaction_date' => $fresh->transaction_date ? $fresh->transaction_date->format('Y-m-d') : null,
                'total_amount' => $fresh->total_amount,
                'vat_amount' => $fresh->vat_amount,
                'tin' => $fresh->tin,
                'invoice_number' => $fresh->invoice_number,
                'location' => $fresh->location,
                'currency' => $fresh->currency,
                'exchange_rate' => $fresh->exchange_rate,
                'converted_php_amount' => $fresh->converted_php_amount,
                'exchange_rate_date' => $fresh->exchange_rate_date?->format('Y-m-d'),
                'exchange_rate_source' => $fresh->exchange_rate_source,
                'vat_classification' => $fresh->vat_classification,
                'items' => $fresh->items->map(fn ($item) => [
                    'name' => $item->name,
                    'quantity' => $item->qty,
                    'qty' => $item->qty,
                    'price' => $item->price,
                ])->values()->all(),
                'ocr_confidence_score' => $fresh->ocr_confidence_score,
                'ocr_flagged' => (bool) $fresh->ocr_flagged,
                'rejection_code' => $fresh->rejection_code,
                'rejection_reason' => $fresh->rejection_reason,
                'file_path' => $filePaths,
                'file_hash' => $fileHashes,
                'file_type' => $fileTypes,
                'file_size_bytes' => $fileSizes,
            ],
        ], 201);
    }

    /**
     * Polling endpoint for a single liquidation receipt.
     * Mirrors ReceiptController@show but scoped to liquidations.
     */
    public function showReceipt(Request $request, $id)
    {
        $receipt = Receipt::with(['category', 'items', 'uploader'])->findOrFail($id);

        $canManage = $request->user()->can('serms.reimbursements.manage')
            || $request->user()->can('serms.liquidations.manage');

        if (!$canManage && (int) $receipt->uploaded_by !== (int) $request->user()->id) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return response()->json(['data' => $this->hydrateSplitMetadata($receipt)]);
    }

    /**
     * Retry OCR for a liquidation receipt.
     */
    public function retryOcr(Request $request, $id)
    {
        $receipt = Receipt::findOrFail($id);

        $canManage = $request->user()->can('serms.liquidations.manage')
            || $request->user()->can('serms.reimbursements.manage');

        if ((int) $receipt->uploaded_by !== (int) $request->user()->id && !$canManage) {
            return response()->json(['message' => 'Forbidden. You can only retry your own receipts.'], 403);
        }

        $beforeState = $receipt->toArray();

        $receipt->update([
            'status' => 'processing',
            'ocr_flagged' => false,
            'rejection_code' => null,
            'rejection_reason' => null,
        ]);

        try {
            DispatchReceiptToAiService::dispatch($receipt);
        } catch (\Throwable $e) {
            Log::error('LiquidationController@retryOcr: dispatch failed', ['receipt_id' => $receipt->id, 'error' => $e->getMessage()]);
            $receipt->update([
                'status' => 'failed',
                'ocr_flagged' => true,
                'rejection_code' => 'ocr_failed',
                'rejection_reason' => 'OCR retry could not be started. Please try again.',
            ]);
            return response()->json(['message' => 'OCR retry failed.', 'data' => $receipt->fresh()], 500);
        }

        AuditLogService::log(
            actorId: $request->user()->id,
            actorRole: $request->user()->role,
            actionType: 'RECEIPT_OCR_RETRY',
            entityType: 'receipt',
            entityId: $receipt->id,
            beforeState: $beforeState,
            afterState: $receipt->fresh()->toArray(),
            ipAddress: $request->ip()
        );

        return response()->json([
            'message' => 'OCR reprocessing started.',
            'data' => $receipt->fresh()->load(['category', 'items', 'uploader']),
        ]);
    }

    /**
     * Submit a cash advance liquidation.
     */
    public function store(Request $request)
    {
        $user = $request->user();

        $this->decodeReportTemplateData($request);

        try {
            return DB::transaction(function () use ($user, $request) {
            $validated = $request->validate([
                ...self::reportTemplateDataRules(),
                'cash_advance_id' => 'required|exists:cash_advances,id',
                'receipts' => 'required', // JSON string for multipart or array for json request
                'report_attachment' => 'nullable|file|mimes:jpeg,png,pdf,doc,docx|max:5120',
                'total_expense_amount' => 'required|numeric|min:0.00',
                'shortfall_explanation' => 'nullable|string',
            ]);

            // Decode receipts JSON string if it is not already an array
            $receiptsData = is_string($validated['receipts'])
                ? json_decode($validated['receipts'], true)
                : $validated['receipts'];

            if (!is_array($receiptsData)) {
                return response()->json(['message' => 'Invalid receipts data format.'], 422);
            }

            $advance = CashAdvance::findOrFail($validated['cash_advance_id']);

            if ($advance->user_id !== $user->id) {
                return response()->json(['message' => 'Forbidden. You do not own this cash advance.'], 403);
            }

            // Defense-in-depth: liquidation requires Phase 2 (acknowledged/signed).
            // Disbursed-but-not-acknowledged advances are Phase 1 preview-only.
            if ($advance->acknowledged_at === null) {
                return response()->json(['message' => 'Conflict. Cash advance must be acknowledged before liquidation.'], 409);
            }

            if (!in_array($advance->status, ['signed', 'overdue', 'incomplete'])) {
                return response()->json(['message' => 'Conflict. Cash advance is not in a reconcilable state.'], 409);
            }

            // Reconcile any unapplied overdue penalties into outstanding_balance before snapshotting
            $this->penaltySync->syncAdvance($advance, true);
            $advance->refresh();

            // Snapshot the cash advance's current outstanding balance (principal + accrued penalties)
            $currentOutstandingBalance = (float) ($advance->outstanding_balance ?? $advance->amount);

            // Sync receipts and lock FX snapshots first so balance validation uses converted PHP total
            $receiptIds = $this->syncLiquidationReceipts($receiptsData, $user);
            $effectiveExpense = (float) app(CurrencyConversionService::class)->resolveAuthoritativePhpTotal(
                $receiptIds,
                (float) $validated['total_expense_amount']
            );

            // Enforce: receipts must cover the principal only; overdue penalties settle separately
            $this->assertExpenseMeetsBalance($effectiveExpense, $this->principalOutstandingBalance($advance));

            // Handle Report Attachment Upload
            $reportFilePath = null;
            if ($request->hasFile('report_attachment')) {
                $file = $request->file('report_attachment');
                $reportFilePath = $file->store('report_letters', 'supabase');
            }

            $liquidation = Liquidation::create([
                'cash_advance_id' => $advance->id,
                'user_id' => $user->id,
                'status' => 'pending',
                'reimbursement_ids' => $receiptIds,
                'total_expense_amount' => $effectiveExpense,
                'outstanding_balance' => $currentOutstandingBalance,
                'shortfall_explanation' => $validated['shortfall_explanation'] ?? null,
                'report_file_path' => $reportFilePath,
                'report_template_data' => $validated['report_template_data'] ?? null,
            ]);

            // Commit receipts to user's expense history
            if (!empty($receiptIds)) {
                Receipt::whereIn('id', $receiptIds)->update(['is_draft' => false]);
            }

            // Change advance status to under-review while admin audits
            $previousAdvanceStatus = $advance->status;
            $advance->update(['status' => 'under-review']);

            // Create status history log for cash advance
            \App\Modules\CashAdvances\Models\CashAdvanceStatusHistory::create([
                'cash_advance_id' => $advance->id,
                'from_status' => $previousAdvanceStatus,
                'to_status' => 'under-review',
                'changed_by' => $user->id,
            ]);

            // Audit Log
            AuditLogService::log(
                actorId: $user->id,
                actorRole: $user->role,
                actionType: 'LIQUIDATION_SUBMITTED',
                entityType: 'liquidation',
                entityId: $liquidation->id,
                beforeState: null,
                afterState: $liquidation->toArray(),
                ipAddress: $request->ip()
            );

            NotificationService::notifyUser(
                userId: $user->id,
                type: 'liquidation_submitted',
                module: 'Liquidation',
                title: 'Liquidation Submitted',
                message: "Your liquidation of " . NotificationService::formatPeso($liquidation->total_expense_amount) . " for Cash Advance #{$advance->id} was submitted.",
                recordLink: "/liquidations?view={$liquidation->id}",
                recordType: 'liquidation',
                recordId: $liquidation->id
            );

            NotificationService::notifyAdmins(
                type: 'admin_liquidation_submitted',
                module: 'Liquidation',
                title: 'New Liquidation Settlement',
                message: "{$user->name} submitted a liquidation of " . NotificationService::formatPeso($liquidation->total_expense_amount) . " for Cash Advance #{$advance->id}.",
                recordLink: "/liquidations?view={$liquidation->id}",
                recordType: 'liquidation',
                recordId: $liquidation->id,
                excludeUserId: $user->id
            );

            if (!empty($liquidation->shortfall_explanation)) {
                NotificationService::notifyAdmins(
                    type: 'admin_employee_note_added',
                    module: 'Liquidation',
                    title: 'Employee Note on Liquidation',
                    message: "{$user->name} added a note on Liquidation #{$liquidation->id}: \"{$liquidation->shortfall_explanation}\"",
                    recordLink: "/liquidations?view={$liquidation->id}",
                    recordType: 'liquidation',
                    recordId: $liquidation->id,
                    excludeUserId: $user->id
                );
            }

            return response()->json([
                'message' => 'Liquidation settlement submitted for audit successfully.',
                'data' => $liquidation,
            ], 210);
            });
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Show detailed liquidation details.
     */
    public function show(Request $request, $id)
    {
        $user = $request->user();
        $liquidation = Liquidation::with('cashAdvance')->findOrFail($id);

        if (!$request->user()->can('serms.liquidations.manage') && $liquidation->user_id !== $user->id) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        if ($liquidation->cashAdvance) {
            $this->penaltySync->syncAdvance($liquidation->cashAdvance);
        }

        $with = array_merge(['user', 'cashAdvance'], array_map(fn($r) => "cashAdvance.$r", self::CASH_ADVANCE_ROADMAP_WITH));
        $liquidation = Liquidation::with($with)->findOrFail($id);

        $this->hydrateLiquidation($liquidation);

        return response()->json($liquidation);
    }

    /**
     * Audit and close a liquidation settlement.
     */
    public function audit(Request $request, $id)
    {
        $user = $request->user();

        if (!$request->user()->can('serms.liquidations.manage')) {
            return response()->json(['message' => 'Unauthorized. Only admins can audit liquidations.'], 403);
        }

        $validated = $request->validate([
            'status' => 'required|in:approved,revise',
            'password' => 'required_without_all:encryptedKey,iv,ciphertext|nullable|string',
            'encryptedKey' => 'nullable|string',
            'iv' => 'nullable|string',
            'ciphertext' => 'nullable|string',
            'admin_note' => 'nullable|string|min:10|required_if:status,revise',
        ]);

        return DB::transaction(function () use ($user, $id, $validated, $request) {
            // Verify password against external auth service
            if (!PasswordVerificationService::verify($request, (string) ($validated['password'] ?? ''))) {
                throw ValidationException::withMessages([
                    'password' => ['Invalid password. Please try again.']
                ]);
            }

            $liquidation = Liquidation::where('id', $id)->lockForUpdate()->firstOrFail();
            $advance = CashAdvance::where('id', $liquidation->cash_advance_id)->lockForUpdate()->firstOrFail();
            $receiptIds = is_array($liquidation->reimbursement_ids) ? $liquidation->reimbursement_ids : [];

            // Self-approval/self-rejection check
            if ($liquidation->user_id === $user->id) {
                throw new \Illuminate\Auth\Access\AuthorizationException('Conflict. Self-audit is prohibited.');
            }

            $beforeState = $liquidation->toArray();
            $previousAdvanceStatus = $advance->status;

            if ($validated['status'] === 'approved') {
                $approvedExpense = (float) $liquidation->total_expense_amount;
                $unpaidPenalty   = $this->unpaidPenaltyForAdvance($advance);
                // Receipts settle principal only; any unpaid penalty remains
                // outstanding and payable separately, untouched by overpayment.
                $newBalance      = round(
                    $unpaidPenalty + max(0.0, $this->principalOutstandingBalance($advance, $unpaidPenalty) - $approvedExpense),
                    2
                );

                $liquidation->update([
                    'status'              => 'liquidated',
                    'admin_note'          => $validated['admin_note'] ?? null,
                    'outstanding_balance' => $newBalance,
                ]);

                if (!empty($receiptIds)) {
                    Receipt::whereIn('id', $receiptIds)->update([
                        'status' => 'approved',
                        'admin_notes' => $validated['admin_note'] ?? null,
                    ]);
                }

                $advance->update([
                    'status'              => 'liquidated',
                    'outstanding_balance' => $newBalance,
                ]);

                $actionType = 'LIQUIDATION_APPROVED';
            } else {
                // Liquidations settle already-disbursed cash advances, so non-approval audits always return for revision.
                $newCount = (int) ($liquidation->revision_count ?? 0) + 1;

                $liquidation->update([
                    'status'         => 'revise',
                    'revision_count' => $newCount,
                    'admin_note'     => $validated['admin_note'],
                ]);

                if (!empty($receiptIds)) {
                    Receipt::whereIn('id', $receiptIds)->update([
                        'status' => 'revise',
                        'admin_notes' => $validated['admin_note'],
                    ]);
                }

                // Balance unchanged on revise — revert advance to signed (or overdue if past due).
                $advance->update(['status' => $this->resolveReconcilableAdvanceStatus($advance)]);

                $actionType = 'LIQUIDATION_REVISED';
            }

            // Record status history for cash advance
            \App\Modules\CashAdvances\Models\CashAdvanceStatusHistory::create([
                'cash_advance_id' => $advance->id,
                'from_status' => $previousAdvanceStatus,
                'to_status' => $advance->status,
                'changed_by' => $user->id,
            ]);

            // Audit Log
            AuditLogService::log(
                actorId: $user->id,
                actorRole: $user->role,
                actionType: $actionType,
                entityType: 'liquidation',
                entityId: $liquidation->id,
                beforeState: $beforeState,
                afterState: $liquidation->fresh()->toArray(),
                ipAddress: $request->ip()
            );

            $formattedAmount = NotificationService::formatPeso($liquidation->total_expense_amount);
            $noteText = !empty($validated['admin_note']) ? " Admin note: \"{$validated['admin_note']}\"" : '';
            if ($actionType === 'LIQUIDATION_APPROVED') {
                NotificationService::notifyUser(
                    userId: $liquidation->user_id,
                    type: 'liquidation_settled',
                    module: 'Liquidation',
                    title: 'Liquidation Settled',
                    message: "Your liquidation of {$formattedAmount} for Cash Advance #{$advance->id} was approved and settled.{$noteText}",
                    recordLink: "/liquidations?view={$liquidation->id}",
                    recordType: 'liquidation',
                    recordId: $liquidation->id
                );
            } else {
                NotificationService::notifyUser(
                    userId: $liquidation->user_id,
                    type: 'liquidation_revised',
                    module: 'Liquidation',
                    title: 'Liquidation Needs Revision',
                    message: "Your liquidation of {$formattedAmount} for Cash Advance #{$advance->id} was returned for revision.{$noteText}",
                    recordLink: "/liquidations?view={$liquidation->id}",
                    recordType: 'liquidation',
                    recordId: $liquidation->id
                );
            }

            if ($advance->source_system === 'prs' || !empty($advance->itinerary_id)) {
                $advanceId = (int) $advance->id;
                $itineraryId = $advance->itinerary_id ? (int) $advance->itinerary_id : null;
                $advanceStatus = (string) $advance->status;
                $rejectionComment = $validated['status'] !== 'approved' ? ($validated['admin_note'] ?? null) : null;

                DB::afterCommit(function () use ($advanceId, $itineraryId, $advanceStatus, $rejectionComment) {
                    UpdatePrsCashAdvanceStatusJob::dispatch(
                        cashAdvanceId: $advanceId,
                        itineraryId: $itineraryId,
                        status: $advanceStatus,
                        rejectionComment: $rejectionComment
                    );
                });
            }

            return response()->json([
                'message' => 'Liquidation settlement audit complete.',
                'data' => $liquidation,
            ]);
        });
    }

    /**
     * Revert a revise, rejected, or liquidated settlement back to pending status.
     */
    public function revert(RevertLiquidationRequest $request, $id)
    {
        $user = $request->user();

        if (!$user->can('serms.liquidations.manage')) {
            return response()->json(['message' => 'Unauthorized. Only admins can revert liquidations.'], 403);
        }

        try {
            $liquidation = DB::transaction(function () use ($user, $id, $request) {
                $liquidation = Liquidation::where('id', $id)->lockForUpdate()->firstOrFail();
                $advance = CashAdvance::where('id', $liquidation->cash_advance_id)->lockForUpdate()->firstOrFail();

                if ((int) $liquidation->user_id === (int) $user->id) {
                    throw new AuthorizationException('Conflict. Self-revert is prohibited.');
                }

                $fromStatus = strtolower((string) $liquidation->status);
                if (!in_array($fromStatus, ['revise', 'rejected', 'liquidated'], true)) {
                    throw new ConflictHttpException('Only revise, rejected, or liquidated settlements can be reverted to pending.');
                }

                $hasActiveSibling = Liquidation::where('cash_advance_id', $advance->id)
                    ->where('id', '!=', $liquidation->id)
                    ->where('status', '!=', 'rejected')
                    ->lockForUpdate()
                    ->exists();

                if ($hasActiveSibling) {
                    throw new ConflictHttpException('Cannot revert: another active liquidation settlement already exists for this cash advance.');
                }

                if (!PasswordVerificationService::verify($request, (string) ($request->validated('password') ?? ''))) {
                    throw ValidationException::withMessages([
                        'password' => ['Invalid password. Please try again.'],
                    ]);
                }

                $reason = $request->validated('reason');
                $beforeState = $liquidation->toArray();
                $previousAdvanceStatus = $advance->status;

                $penaltiesSum = (float) PenaltyRecord::where('cash_advance_id', $advance->id)->sum('penalty_amount');
                $paidPenaltiesSum = app(\App\Modules\Shared\Services\PenaltyPaymentService::class)
                    ->getPaidPenaltyTotalForAdvance((int) $advance->id);
                $otherSettledSum = (float) Liquidation::where('cash_advance_id', $advance->id)
                    ->where('id', '!=', $liquidation->id)
                    ->where('status', 'liquidated')
                    ->sum('total_expense_amount');
                $restoredBalance = round(max(0.0, (float) $advance->amount + $penaltiesSum - $paidPenaltiesSum - $otherSettledSum), 2);

                $currentCount = (int) ($liquidation->revision_count ?? 0);
                $newCount = in_array($fromStatus, ['revise', 'rejected'], true)
                    ? max(0, $currentCount - 1)
                    : $currentCount;

                $liquidation->update([
                    'status' => 'pending',
                    'revision_count' => $newCount,
                    'admin_note' => null,
                    'outstanding_balance' => $restoredBalance,
                ]);

                $advance->update([
                    'status' => 'under-review',
                    'outstanding_balance' => $restoredBalance,
                ]);

                $receiptIds = is_array($liquidation->reimbursement_ids) ? $liquidation->reimbursement_ids : [];
                if (!empty($receiptIds)) {
                    Receipt::whereIn('id', $receiptIds)->update([
                        'status' => 'pending',
                        'admin_notes' => null,
                    ]);
                }

                if ($previousAdvanceStatus !== 'under-review') {
                    CashAdvanceStatusHistory::create([
                        'cash_advance_id' => $advance->id,
                        'from_status' => $previousAdvanceStatus,
                        'to_status' => 'under-review',
                        'changed_by' => $user->id,
                    ]);
                }

                $afterState = array_merge($liquidation->fresh()->toArray(), ['comment' => $reason]);

                AuditLogService::log(
                    actorId: $user->id,
                    actorRole: $user->role ?? 'admin',
                    actionType: 'LIQUIDATION_REVERTED',
                    entityType: 'liquidation',
                    entityId: $liquidation->id,
                    beforeState: $beforeState,
                    afterState: $afterState,
                    ipAddress: $request->ip()
                );

                $formattedAmount = NotificationService::formatPeso($liquidation->total_expense_amount);
                NotificationService::notifyUser(
                    userId: $liquidation->user_id,
                    type: 'liquidation_reverted',
                    module: 'Liquidation',
                    title: 'Liquidation Reverted to Pending',
                    message: "Your liquidation of {$formattedAmount} for Cash Advance #{$advance->id} was reverted to Pending by {$user->name}. Reason: \"{$reason}\"",
                    recordLink: "/liquidations?view={$liquidation->id}",
                    recordType: 'liquidation',
                    recordId: $liquidation->id
                );

                if ($advance->source_system === 'prs' || !empty($advance->itinerary_id)) {
                    $advanceId = (int) $advance->id;
                    $itineraryId = $advance->itinerary_id ? (int) $advance->itinerary_id : null;

                    DB::afterCommit(function () use ($advanceId, $itineraryId, $reason) {
                        UpdatePrsCashAdvanceStatusJob::dispatch(
                            cashAdvanceId: $advanceId,
                            itineraryId: $itineraryId,
                            status: 'under-review',
                            rejectionComment: $reason
                        );
                    });
                }

                $with = array_merge(['user', 'cashAdvance'], array_map(fn ($r) => "cashAdvance.$r", self::CASH_ADVANCE_ROADMAP_WITH));
                $fresh = Liquidation::with($with)->findOrFail($liquidation->id);

                return $this->hydrateLiquidation($fresh);
            });

            return response()->json([
                'message' => 'Liquidation settlement reverted to pending.',
                'data' => $liquidation,
            ]);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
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
     * Update a pending liquidation settlement (employee self-edit).
     */
    public function update(Request $request, $id)
    {
        $user = $request->user();
        $liquidation = Liquidation::findOrFail($id);

        if ($liquidation->user_id !== $user->id) {
            return response()->json(['message' => 'Forbidden. You do not own this liquidation.'], 403);
        }

        if ($liquidation->status === 'rejected') {
            return response()->json(['message' => 'Rejected liquidations (exceeded revision limit) cannot be edited.'], 409);
        }

        if (!in_array($liquidation->status, ['pending', 'revise'])) {
            return response()->json(['message' => 'Only pending or revise liquidations can be edited.'], 409);
        }

        $this->decodeReportTemplateData($request);

        $validated = $request->validate([
            ...self::reportTemplateDataRules(),
            'receipts' => 'sometimes',
            'report_attachment' => 'nullable|file|mimes:jpeg,png,pdf,doc,docx|max:5120',
            'total_expense_amount' => 'sometimes|numeric|min:0.00',
            'shortfall_explanation' => 'nullable|string',
        ]);

        try {
            return DB::transaction(function () use ($user, $liquidation, $validated, $request) {
            $wasRevise = $liquidation->status === 'revise';
            $beforeState = $liquidation->toArray();

            $advance = CashAdvance::find($liquidation->cash_advance_id);
            if ($wasRevise && $advance) {
                $this->penaltySync->syncAdvance($advance, true);
                $advance->refresh();
                $liquidation->outstanding_balance = $advance->outstanding_balance ?? $advance->amount;
            }

            // Receipts must cover the principal only; overdue penalties settle separately.
            // Basis is the liquidation snapshot (kept in sync with the advance via
            // CashAdvance::booted, and refreshed above on revise).
            $requiredBalance = $advance
                ? $this->principalOutstandingBalance(
                    $advance,
                    null,
                    (float) ($liquidation->outstanding_balance ?? $advance->outstanding_balance ?? $advance->amount ?? 0)
                )
                : (float) ($liquidation->outstanding_balance ?? 0);
            $effectiveExpense = (float) ($validated['total_expense_amount'] ?? $liquidation->total_expense_amount);

            // Handle receipts update before validating balance so foreign receipts convert to PHP
            if (isset($validated['receipts'])) {
                $receiptsData = is_string($validated['receipts'])
                    ? json_decode($validated['receipts'], true)
                    : $validated['receipts'];

                if (!is_array($receiptsData)) {
                    return response()->json(['message' => 'Invalid receipts data format.'], 422);
                }

                $receiptIds = $this->syncLiquidationReceipts($receiptsData, $user);
                $liquidation->reimbursement_ids = $receiptIds;
                $effectiveExpense = (float) app(CurrencyConversionService::class)->resolveAuthoritativePhpTotal(
                    $receiptIds,
                    $effectiveExpense
                );
            } elseif (isset($validated['total_expense_amount'])) {
                $existingIds = is_array($liquidation->reimbursement_ids) ? $liquidation->reimbursement_ids : [];
                $effectiveExpense = (float) app(CurrencyConversionService::class)->resolveAuthoritativePhpTotal(
                    $existingIds,
                    $effectiveExpense,
                    backfillMissing: true
                );
            }

            $this->assertExpenseMeetsBalance($effectiveExpense, $requiredBalance);

            // Handle report attachment
            if ($request->hasFile('report_attachment')) {
                if ($liquidation->report_file_path) {
                    Storage::disk('supabase')->delete($liquidation->report_file_path);
                }
                $liquidation->report_file_path = $request->file('report_attachment')->store('report_letters', 'supabase');
            }

            if (isset($validated['receipts']) || isset($validated['total_expense_amount'])) {
                $liquidation->total_expense_amount = $effectiveExpense;
            }

            if (array_key_exists('shortfall_explanation', $validated)) {
                $liquidation->shortfall_explanation = $validated['shortfall_explanation'];
            }

            if (array_key_exists('report_template_data', $validated)) {
                $liquidation->report_template_data = $validated['report_template_data'];
            }

            // Reset revise → pending on re-submission (rejected terminal stays rejected)
            if ($wasRevise) {
                $liquidation->status = 'pending';
            }

            $liquidation->save();

            $actionType = $wasRevise ? 'LIQUIDATION_RESUBMITTED' : 'LIQUIDATION_UPDATED';
            AuditLogService::log(
                actorId: $user->id,
                actorRole: $user->role ?? 'employee',
                actionType: $actionType,
                entityType: 'liquidation',
                entityId: $liquidation->id,
                beforeState: $beforeState,
                afterState: $liquidation->fresh()->toArray(),
                ipAddress: $request->ip()
            );

            NotificationService::notifyAdmins(
                type: 'admin_liquidation_resubmitted',
                module: 'Liquidation',
                title: 'Liquidation Resubmitted',
                message: "{$user->name} updated/resubmitted Liquidation #{$liquidation->id} (" . NotificationService::formatPeso($liquidation->total_expense_amount) . ").",
                recordLink: "/liquidations?view={$liquidation->id}",
                recordType: 'liquidation',
                recordId: $liquidation->id,
                excludeUserId: $user->id
            );

            return response()->json([
                'message' => 'Liquidation updated successfully.',
                'data' => $liquidation,
            ]);
            });
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Delete a pending liquidation settlement.
     */
    public function destroy(Request $request, $id)
    {
        $user = $request->user();
        $liquidation = Liquidation::find($id);

        if (!$liquidation) {
            return response()->json(['message' => 'Liquidation not found or has already been deleted.'], 404);
        }

        if ($liquidation->user_id !== $user->id) {
            return response()->json(['message' => 'Forbidden. You do not own this liquidation.'], 403);
        }

        if ($liquidation->status !== 'pending') {
            return response()->json(['message' => 'Only pending liquidations can be deleted.'], 409);
        }

        $validated = $request->validate([
            'password' => 'required_without_all:encryptedKey,iv,ciphertext|nullable|string',
            'encryptedKey' => 'nullable|string',
            'iv' => 'nullable|string',
            'ciphertext' => 'nullable|string',
        ]);

        // Verify password
        if (!PasswordVerificationService::verify($request, (string) ($validated['password'] ?? ''))) {
            throw ValidationException::withMessages([
                'password' => ['Invalid password. Please try again.']
            ]);
        }

        return DB::transaction(function () use ($liquidation, $user, $request) {
            // Re-fetch with row lock so concurrent delete requests cannot double-delete or duplicate audit/history rows.
            $lockedLiquidation = Liquidation::whereKey($liquidation->id)->lockForUpdate()->first();
            if (!$lockedLiquidation) {
                return response()->json(['message' => 'Liquidation not found or has already been deleted.'], 404);
            }

            if ($lockedLiquidation->status !== 'pending') {
                return response()->json(['message' => 'Only pending liquidations can be deleted.'], 409);
            }

            $advance = CashAdvance::whereKey($lockedLiquidation->cash_advance_id)->lockForUpdate()->firstOrFail();
            $previousAdvanceStatus = $advance->status;

            // Remove report file from storage
            if ($lockedLiquidation->report_file_path) {
                try {
                    Storage::disk('supabase')->delete($lockedLiquidation->report_file_path);
                } catch (\Throwable $e) {
                    Log::warning('LiquidationController@destroy: failed to delete report file from storage', [
                        'liquidation_id' => $lockedLiquidation->id,
                        'report_file_path' => $lockedLiquidation->report_file_path,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $deletedReceiptIds = $this->deleteUnreferencedLiquidationReceipts($lockedLiquidation);

            // Revert cash advance status back to signed (or overdue if past due)
            $revertedStatus = $this->resolveReconcilableAdvanceStatus($advance);
            $advance->update(['status' => $revertedStatus]);

            \App\Modules\CashAdvances\Models\CashAdvanceStatusHistory::create([
                'cash_advance_id' => $advance->id,
                'from_status' => $previousAdvanceStatus,
                'to_status' => $revertedStatus,
                'changed_by' => auth()->id() ?? $user->id,
            ]);

            $beforeState = array_merge($lockedLiquidation->toArray(), [
                'deleted_receipt_ids' => $deletedReceiptIds,
            ]);
            $liquidationId = $lockedLiquidation->id;
            $lockedLiquidation->delete();

            AuditLogService::log(
                actorId: $user->id,
                actorRole: $user->role ?? 'employee',
                actionType: 'LIQUIDATION_DELETED',
                entityType: 'liquidation',
                entityId: $liquidationId,
                beforeState: $beforeState,
                afterState: null,
                ipAddress: $request->ip()
            );

            return response()->json([
                'message' => 'Liquidation deleted successfully.',
            ]);
        });
    }
}
