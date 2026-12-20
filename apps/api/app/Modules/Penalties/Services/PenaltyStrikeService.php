<?php

namespace App\Modules\Penalties\Services;

use App\Modules\AuditLogs\Services\AuditLogService;
use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\Liquidations\Models\PenaltyRecord;
use App\Modules\Penalties\Models\CompanyPaymentAccount;
use App\Modules\Penalties\Models\PenaltyPayment;
use App\Modules\Penalties\Models\PenaltySettlement;
use App\Modules\Shared\Services\PenaltyPaymentService;
use App\Modules\Shared\Services\PenaltySyncService;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Penalties\Exceptions\PenaltyHoldException;
use App\Modules\Penalties\Models\PenaltyStrike;
use App\Modules\Reimbursements\Models\Payout;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Users\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PenaltyStrikeService
{
    public const HOLD_THRESHOLD = 1;
    public const CA_SIGNING_GRACE_DAYS = 3;
    public const RMB_SIGNING_GRACE_DAYS = 3;

    /**
     * Derive standing label from an active strike count.
     */
    public static function resolveStanding(int $activeStrikesCount): string
    {
        return $activeStrikesCount >= self::HOLD_THRESHOLD ? 'penalized' : 'clear';
    }

    /**
     * Return the user's strike cycle number (1-indexed).
     */
    public function getCurrentCycle(int $userId): int
    {
        $maxCycle = (int) (PenaltyStrike::where('user_id', $userId)->max('cycle_number') ?? 1);

        return max(1, $maxCycle);
    }

    /**
     * Synchronize automatic compliance strikes for a single user:
     * 1) Auto-clear active strikes whose underlying payout was already signed (or legacy liquidation strikes).
     * 2) Issue strikes for Cash Advances / Reimbursements remaining unsigned > 3 days.
     *
     * @return array{created: int, cleared: int}
     */
    public function syncUserStrikes(int $userId, ?Carbon $today = null): array
    {
        $appTimezone = (string) (config('app.timezone') ?: 'UTC');
        $referenceNow = ($today ?? Carbon::now($appTimezone))->copy();
        $referenceDay = $this->toNormalizedDay($referenceNow, $appTimezone);
        $cycle = $this->getCurrentCycle($userId);

        $cleared = $this->reconcileSignedActiveStrikes($userId);

        // Automatic triggers fire once per (user, source_module, source_id, trigger_type)
        // so waived or auto-cleared strikes do not re-trigger for the same incident.
        $existingAutoKeys = PenaltyStrike::where('user_id', $userId)
            ->whereIn('trigger_type', PenaltyStrike::ALLOWED_TRIGGER_TYPES)
            ->get(['source_module', 'source_id', 'trigger_type'])
            ->mapWithKeys(fn (PenaltyStrike $s) => ["{$s->source_module}:{$s->source_id}:{$s->trigger_type}" => true])
            ->all();

        $created = 0;

        // 1. Unsigned disbursed Cash Advances strictly > 3 days after disbursement date
        $unsignedAdvances = CashAdvance::with('disbursement')
            ->where('user_id', $userId)
            ->where('status', 'disbursed')
            ->whereNull('acknowledged_at')
            ->get();

        $signingCutoff = $referenceDay->copy()->subDays(self::CA_SIGNING_GRACE_DAYS);

        foreach ($unsignedAdvances as $advance) {
            $rawDate = $advance->disbursement?->disbursement_date ?? $advance->disbursement?->created_at;
            if (!$rawDate) {
                continue;
            }

            $disbursedDay = $this->toNormalizedDay($rawDate, $appTimezone);
            if (!$disbursedDay->lt($signingCutoff)) {
                continue;
            }

            $key = "cash_advance:{$advance->id}:ca_unsigned_overdue";
            if (isset($existingAutoKeys[$key])) {
                continue;
            }

            $daysUnsigned = (int) $disbursedDay->diffInDays($referenceDay, false);
            $strike = $this->recordAutomaticStrike(
                userId: $userId,
                cycle: $cycle,
                sourceModule: 'cash_advance',
                sourceId: (int) $advance->id,
                sourceReference: $advance->reference_no,
                triggerType: 'ca_unsigned_overdue',
                reason: "Cash Advance {$advance->reference_no} remained unsigned {$daysUnsigned} days after disbursement (limit: 3 days)."
            );
            $existingAutoKeys[$key] = true;
            if ($strike !== null) {
                $created++;
            }
        }

        // 2. Unsigned/unconfirmed disbursed or overdue Reimbursements past response_due_at (or legacy > 3 days)
        $unsignedReimbursements = Reimbursement::with('payout')
            ->where('user_id', $userId)
            ->where('status', 'granted')
            ->whereHas('payout', fn ($q) => $this->applyEligibleUnsignedPayoutFilter($q))
            ->get();

        $rmbSigningCutoff = $referenceDay->copy()->subDays(self::RMB_SIGNING_GRACE_DAYS);
        $timezone = (string) (config('serms_holidays.timezone') ?: 'Asia/Manila');

        foreach ($unsignedReimbursements as $reimbursement) {
            $payout = $reimbursement->payout;
            if (!$payout) {
                continue;
            }

            $payoutStatus = (string) ($payout->status ?? '');
            if (in_array($payoutStatus, [
                Payout::STATUS_PENDING_PROOF,
                Payout::STATUS_VERIFYING,
                Payout::STATUS_DISPUTED,
                Payout::STATUS_CONFIRMED,
            ], true)) {
                continue;
            }

            if (!empty($payout->acknowledged_at) || !empty($payout->confirmed_at)) {
                continue;
            }

            if ($payout->response_due_at !== null) {
                $dueAt = $payout->response_due_at instanceof CarbonInterface
                    ? Carbon::instance($payout->response_due_at)->copy()
                    : Carbon::parse((string) $payout->response_due_at, $appTimezone);
                if (!$referenceNow->gt($dueAt)) {
                    continue;
                }

                $dueFormatted = $dueAt->copy()->setTimezone($timezone)->format('M j, Y');
                $reason = "Reimbursement {$reimbursement->reference_no} payout remained unconfirmed past its due date ({$dueFormatted}).";
            } else {
                $rawDate = $payout->disbursed_at ?? $payout->granted_at ?? $payout->created_at;
                if (!$rawDate) {
                    continue;
                }

                $grantedDay = $this->toNormalizedDay($rawDate, $appTimezone);
                if (!$grantedDay->lt($rmbSigningCutoff)) {
                    continue;
                }

                $daysUnsigned = (int) $grantedDay->diffInDays($referenceDay, false);
                $reason = "Reimbursement {$reimbursement->reference_no} payout remained unsigned {$daysUnsigned} days after being granted (limit: 3 days).";
            }

            $key = "reimbursement:{$reimbursement->id}:rmb_unsigned_overdue";
            if (isset($existingAutoKeys[$key])) {
                continue;
            }

            $strike = $this->recordAutomaticStrike(
                userId: $userId,
                cycle: $cycle,
                sourceModule: 'reimbursement',
                sourceId: (int) $reimbursement->id,
                sourceReference: $reimbursement->reference_no,
                triggerType: 'rmb_unsigned_overdue',
                reason: $reason
            );
            $existingAutoKeys[$key] = true;
            if ($strike !== null) {
                $created++;
            }
        }

        return [
            'created' => $created,
            'cleared' => $cleared,
        ];
    }

    /**
     * Reconcile any active strikes whose underlying payout has already been signed,
     * and clear any legacy active liquidation_overdue strikes.
     */
    private function reconcileSignedActiveStrikes(int $userId): int
    {
        $activeStrikes = PenaltyStrike::where('user_id', $userId)
            ->where('status', 'active')
            ->get();

        if ($activeStrikes->isEmpty()) {
            return 0;
        }

        $cleared = 0;

        // Clear any legacy active liquidation_overdue strikes cleanly.
        $legacyLiquidationIds = $activeStrikes
            ->where('trigger_type', 'liquidation_overdue')
            ->pluck('id')
            ->all();

        if (!empty($legacyLiquidationIds)) {
            $cleared += DB::transaction(function () use ($legacyLiquidationIds) {
                $rows = PenaltyStrike::whereIn('id', $legacyLiquidationIds)
                    ->where('status', 'active')
                    ->lockForUpdate()
                    ->get();

                $count = 0;
                foreach ($rows as $row) {
                    $before = $row->toArray();
                    $row->update([
                        'status' => 'reset',
                        'resolved_by_id' => null,
                        'resolved_at' => now(),
                        'resolution_note' => 'Automatically cleared: overdue liquidations are governed by daily monetary penalties only.',
                    ]);
                    AuditLogService::log(
                        actorId: 0,
                        actorRole: 'system',
                        actionType: 'PENALTY_STRIKE_AUTO_CLEARED',
                        entityType: 'penalty_strike',
                        entityId: (int) $row->id,
                        beforeState: $before,
                        afterState: $row->fresh()->toArray(),
                        ipAddress: '127.0.0.1'
                    );
                    $count++;
                }

                return $count;
            });
        }

        // Reconcile signed Cash Advances
        $caStrikes = $activeStrikes->where('source_module', 'cash_advance');
        if ($caStrikes->isNotEmpty()) {
            $signedAdvances = CashAdvance::whereIn('id', $caStrikes->pluck('source_id')->unique()->all())
                ->whereNotNull('acknowledged_at')
                ->get(['id', 'user_id', 'created_at'])
                ->keyBy('id');

            foreach ($caStrikes as $strike) {
                $advance = $signedAdvances->get($strike->source_id);
                if ($advance) {
                    $cleared += $this->autoResolveStrikeForSource(
                        userId: $userId,
                        sourceModule: 'cash_advance',
                        sourceId: (int) $advance->id,
                        actorId: $userId,
                        sourceReference: $strike->source_reference ?: $advance->reference_no
                    );
                }
            }
        }

        // Reconcile signed/confirmed Reimbursement payouts
        $rmbStrikes = $activeStrikes->where('source_module', 'reimbursement');
        if ($rmbStrikes->isNotEmpty()) {
            $signedReimbursements = Reimbursement::whereIn('id', $rmbStrikes->pluck('source_id')->unique()->all())
                ->whereHas('payout', fn ($q) => $q->where(function ($pq) {
                    $pq->whereNotNull('acknowledged_at')
                        ->orWhereNotNull('confirmed_at')
                        ->orWhere('status', Payout::STATUS_CONFIRMED);
                }))
                ->get(['id', 'user_id', 'created_at'])
                ->keyBy('id');

            foreach ($rmbStrikes as $strike) {
                $rmb = $signedReimbursements->get($strike->source_id);
                if ($rmb) {
                    $cleared += $this->autoResolveStrikeForSource(
                        userId: $userId,
                        sourceModule: 'reimbursement',
                        sourceId: (int) $rmb->id,
                        actorId: $userId,
                        sourceReference: $strike->source_reference ?: $rmb->reference_no
                    );
                }
            }
        }

        return $cleared;
    }

    /**
     * Automatically clear active strike(s) for a specific signed Cash Advance or Reimbursement payout.
     */
    public function autoResolveStrikeForSource(
        int $userId,
        string $sourceModule,
        int $sourceId,
        ?int $actorId = null,
        ?string $sourceReference = null
    ): int {
        $result = DB::transaction(function () use ($userId, $sourceModule, $sourceId, $actorId, $sourceReference) {
            $activeStrikes = PenaltyStrike::where('user_id', $userId)
                ->where('source_module', $sourceModule)
                ->where('source_id', $sourceId)
                ->where('status', 'active')
                ->lockForUpdate()
                ->get();

            if ($activeStrikes->isEmpty()) {
                return ['cleared' => 0, 'refs' => []];
            }

            $refs = [];
            foreach ($activeStrikes as $strike) {
                $beforeState = $strike->toArray();
                $ref = $sourceReference ?: $strike->source_reference ?: "#{$sourceId}";
                $refs[] = $ref;

                $strike->update([
                    'status' => 'reset',
                    'resolved_by_id' => $actorId,
                    'resolved_at' => now(),
                    'resolution_note' => "Automatically cleared after employee signed and acknowledged {$ref}.",
                ]);

                AuditLogService::log(
                    actorId: $actorId ?? 0,
                    actorRole: $actorId ? 'employee' : 'system',
                    actionType: 'PENALTY_STRIKE_AUTO_CLEARED',
                    entityType: 'penalty_strike',
                    entityId: (int) $strike->id,
                    beforeState: $beforeState,
                    afterState: $strike->fresh()->toArray(),
                    ipAddress: $actorId ? null : '127.0.0.1'
                );
            }

            return [
                'cleared' => $activeStrikes->count(),
                'refs' => array_values(array_unique($refs)),
            ];
        });

        if ($result['cleared'] > 0) {
            $remaining = PenaltyStrike::where('user_id', $userId)
                ->where('status', 'active')
                ->count();
            $refLabel = implode(', ', $result['refs']);

            $this->safeNotify(function () use ($userId, $refLabel, $remaining, $sourceModule, $sourceId) {
                $message = $remaining === 0
                    ? "Your strike for {$refLabel} was automatically cleared after signing. You now have 0 active strikes and your submission hold has been lifted."
                    : "Your strike for {$refLabel} was automatically cleared after signing. {$remaining} active " . ($remaining === 1 ? 'strike remains' : 'strikes remain') . '; sign your remaining overdue payout(s) to lift your submission hold.';

                NotificationService::notifyUser(
                    userId: $userId,
                    type: 'penalty_strike_cleared',
                    module: 'Penalties',
                    title: $remaining === 0 ? 'Submission Hold Lifted' : 'Compliance Strike Auto-Cleared',
                    message: $message,
                    recordLink: $sourceModule === 'reimbursement' ? "/reimbursements?view={$sourceId}" : "/cash-advances?view={$sourceId}",
                    recordType: $sourceModule,
                    recordId: $sourceId
                );
            });
        }

        return $result['cleared'];
    }

    /**
     * Synchronize automatic compliance strikes across all users with eligible unsigned payouts or active strikes.
     *
     * @return array{users_checked: int, strikes_created: int, strikes_cleared: int}
     */
    public function syncAllEligibleStrikes(?Carbon $today = null): array
    {
        $referenceNow = ($today ?? Carbon::now())->copy();

        $unsignedUserIds = CashAdvance::where('status', 'disbursed')
            ->whereNull('acknowledged_at')
            ->pluck('user_id');

        $unsignedReimbursementUserIds = Reimbursement::where('status', 'granted')
            ->whereHas('payout', fn ($q) => $this->applyEligibleUnsignedPayoutFilter($q))
            ->pluck('user_id');

        $activeStrikeUserIds = PenaltyStrike::where('status', 'active')
            ->pluck('user_id');

        $userIds = $unsignedUserIds
            ->merge($unsignedReimbursementUserIds)
            ->merge($activeStrikeUserIds)
            ->filter()
            ->unique()
            ->values();

        $strikesCreated = 0;
        $strikesCleared = 0;
        foreach ($userIds as $userId) {
            $result = $this->syncUserStrikes((int) $userId, $referenceNow);
            $strikesCreated += $result['created'];
            $strikesCleared += $result['cleared'];
        }

        return [
            'users_checked' => $userIds->count(),
            'strikes_created' => $strikesCreated,
            'strikes_cleared' => $strikesCleared,
        ];
    }

    /**
     * Assert that the user has zero active strikes; otherwise throw PenaltyHoldException (403).
     */
    public function assertUserNotPenalized(int $userId): void
    {
        $this->syncUserStrikes($userId);

        $activeCount = PenaltyStrike::where('user_id', $userId)
            ->where('status', 'active')
            ->count();

        if ($activeCount >= self::HOLD_THRESHOLD) {
            $unit = $activeCount === 1 ? 'strike' : 'strikes';
            throw new PenaltyHoldException(
                "Your account is on a penalty hold due to {$activeCount} active unsigned payout {$unit}. Sign your overdue payout(s) to automatically clear each strike and lift the hold.",
                $activeCount
            );
        }
    }

    /**
     * Assert that an employee identified by email (if present in SERMS) has zero active strikes.
     */
    public function assertEmailNotPenalized(?string $email): void
    {
        $normalized = strtolower(trim((string) $email));
        if ($normalized === '') {
            return;
        }

        $userId = User::whereRaw('LOWER(email) = ?', [$normalized])->value('id');
        if ($userId !== null) {
            $this->assertUserNotPenalized((int) $userId);
        }
    }

    /**
     * Assert that a user may submit a new Cash Advance (blocks on active strikes OR unpaid monetary penalties).
     */
    public function assertUserCanRequestCashAdvance(int $userId): void
    {
        // Accrue any past-grace penalties first so this hold cannot be bypassed
        // before the nightly penalties:calculate run.
        app(PenaltySyncService::class)->syncPendingOverdueAdvances($userId);
        $this->assertUserNotPenalized($userId);

        $unpaidSummary = app(PenaltyPaymentService::class)->getUnpaidPenaltiesForUser($userId, false);
        $unpaidTotal = round((float) ($unpaidSummary['total_unpaid'] ?? 0.0), 2);

        if ($unpaidTotal > 0.0) {
            throw new PenaltyHoldException(
                message: 'Your account has an unsettled overdue liquidation balance of PHP '
                    . number_format($unpaidTotal, 2)
                    . '. Settle your overdue charges in Compliance & Overdue Charges to lift this Cash Advance hold.',
                activeStrikesCount: 0,
                errorCode: 'MONETARY_PENALTY_HOLD_ACTIVE',
                unpaidPenaltyTotal: $unpaidTotal,
            );
        }
    }

    /**
     * Assert that an employee identified by email may submit a new Cash Advance.
     */
    public function assertEmailCanRequestCashAdvance(?string $email): void
    {
        $normalized = strtolower(trim((string) $email));
        if ($normalized === '') {
            return;
        }

        $userId = User::whereRaw('LOWER(email) = ?', [$normalized])->value('id');
        if ($userId !== null) {
            $this->assertUserCanRequestCashAdvance((int) $userId);
        }
    }

    /**
     * Assert that an external system's submitting account is eligible to create a request.
     * Rejects missing/blank emails, active unsigned payout strikes, and unpaid overdue penalties;
     * allows unknown emails so external auto-provisioning continues to work.
     */
    public function assertExternalAccountEligible(?string $email): void
    {
        $normalized = strtolower(trim((string) $email));
        if ($normalized === '') {
            throw new PenaltyHoldException(
                message: 'An account email is required for external requests so penalty and overdue standing can be verified.',
                activeStrikesCount: 0,
                errorCode: 'MISSING_ACCOUNT_EMAIL',
                unpaidPenaltyTotal: 0.0,
            );
        }

        $userId = User::whereRaw('LOWER(email) = ?', [$normalized])->value('id');
        if ($userId !== null) {
            $this->assertUserCanRequestCashAdvance((int) $userId);
        }
    }

    /**
     * Build the audit trail for one of the authenticated user's own strikes.
     * Reuses the admin trail builder (real audit_logs + synthesized fallback
     * for seeded strikes) filtered to this strike's events.
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException when the
     *         strike does not belong to the user (rendered as 404).
     */
    public function getMyStrikeAuditTrail(User $user, int $strikeId): array
    {
        $strike = PenaltyStrike::where('user_id', (int) $user->id)->findOrFail($strikeId);

        $entries = AuditLogService::buildUserPenaltyTrail(
            $user,
            collect([$strike]),
            collect(),
            [],
            false
        );

        return array_values(array_filter(
            $entries,
            fn (array $entry) => str_starts_with((string) ($entry['action_type'] ?? ''), 'PENALTY_STRIKE_')
        ));
    }

    /**
     * Build the authenticated user's full penalty & strike summary.
     */
    public function getEmployeeSummary(User $user): array
    {
        app(PenaltySyncService::class)->syncPendingOverdueAdvances((int) $user->id);
        $this->syncUserStrikes((int) $user->id);

        $activeStrikes = PenaltyStrike::where('user_id', $user->id)
            ->where('status', 'active')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $historyStrikes = PenaltyStrike::where('user_id', $user->id)
            ->whereIn('status', ['waived', 'reset'])
            ->orderByDesc('resolved_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $monetaryRecords = PenaltyRecord::with('cashAdvance:id,user_id,purpose,expected_liquidation_date,status,created_at')
            ->whereHas('cashAdvance', fn ($q) => $q->where('user_id', $user->id))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $activeCount = $activeStrikes->count();
        $formattedMonetary = $this->formatMonetaryRecords($monetaryRecords, (int) $user->id);
        $hasMonetaryHold = round((float) ($formattedMonetary['unpaid_total'] ?? 0), 2) > 0.0;

        return [
            'active_strikes_count' => $activeCount,
            'standing' => self::resolveStanding($activeCount),
            'is_penalized' => $activeCount >= self::HOLD_THRESHOLD,
            'has_monetary_hold' => $hasMonetaryHold,
            'is_cash_advance_blocked' => $activeCount >= self::HOLD_THRESHOLD || $hasMonetaryHold,
            'current_cycle' => $this->getCurrentCycle((int) $user->id),
            'active_strikes' => $activeStrikes->values(),
            'history_strikes' => $historyStrikes->values(),
            'overdue_monetary_penalties' => $formattedMonetary,
            'payment_channels' => CompanyPaymentAccount::active()->get()->values(),
        ];
    }

    /**
     * Format overdue monetary PenaltyRecord rows consistently across employee & admin summaries,
     * including settled penalty payments and remaining unpaid balance.
     *
     * @return array{
     *   total_amount: float,
     *   accrued_total: float,
     *   paid_total: float,
     *   unpaid_total: float,
     *   count: int,
     *   records: array<int, array<string, mixed>>,
     *   payments: array<int, array<string, mixed>>,
     *   unpaid_advances: array<int, array<string, mixed>>
     * }
     */
    private function formatMonetaryRecords(Collection $monetaryRecords, int $userId): array
    {
        $accruedTotal = round((float) $monetaryRecords->sum('penalty_amount'), 2);
        $paymentRows = PenaltyPayment::with(['cashAdvance:id,purpose,created_at', 'reimbursement:id,created_at', 'settlement:id,settlement_reference,payment_provider'])
            ->where('user_id', $userId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $settlementRows = PenaltySettlement::with(['cashAdvance:id,purpose,created_at', 'reviewer:id,name'])
            ->where('user_id', $userId)
            ->where('status', '!=', PenaltySettlement::STATUS_DRAFT)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $paidTotal = round((float) $paymentRows->sum('amount'), 2);
        $unpaidSummary = app(PenaltyPaymentService::class)->getUnpaidPenaltiesForUser($userId, false);
        $unpaidTotal = $unpaidSummary['total_unpaid'];

        $paidByCa = $paymentRows
            ->groupBy('cash_advance_id')
            ->map(fn (Collection $rows) => round((float) $rows->sum('amount'), 2));

        $latestSettlementByCa = $settlementRows->groupBy('cash_advance_id')->map(fn (Collection $rows) => $rows->first());

        $overdueRequests = $monetaryRecords
            ->groupBy('cash_advance_id')
            ->map(function (Collection $records, $cashAdvanceId) use ($paidByCa, $latestSettlementByCa) {
                $first = $records->first();
                $advance = $first?->cashAdvance;
                $caId = (int) $cashAdvanceId;
                $accrued = round((float) $records->sum('penalty_amount'), 2);
                $paid = round((float) ($paidByCa->get($caId) ?? 0.0), 2);
                $unpaid = round(max(0.0, $accrued - $paid), 2);
                $maxDays = (int) ($records->max('days_overdue') ?? $records->count());
                /** @var PenaltySettlement|null $latestSettlement */
                $latestSettlement = $latestSettlementByCa->get($caId);

                if ($unpaid <= 0.0) {
                    $settlementStatus = 'settled';
                } elseif ($latestSettlement && $latestSettlement->status === PenaltySettlement::STATUS_PENDING_VERIFICATION) {
                    $settlementStatus = PenaltySettlement::STATUS_PENDING_VERIFICATION;
                } elseif ($latestSettlement && $latestSettlement->status === PenaltySettlement::STATUS_REJECTED) {
                    $settlementStatus = PenaltySettlement::STATUS_REJECTED;
                } else {
                    $settlementStatus = 'unsettled';
                }

                return [
                    'cash_advance_id' => $caId,
                    'reference_no' => $advance?->reference_no ?? ('CA-' . $caId),
                    'transfer_note_code' => $advance ? PenaltySettlement::deriveTransferNote($advance) : ('PEN-' . date('Y') . '-' . str_pad((string) $caId, 5, '0', STR_PAD_LEFT)),
                    'purpose' => (string) ($advance?->purpose ?? ''),
                    'expected_liquidation_date' => $advance?->expected_liquidation_date?->toDateString(),
                    'cash_advance_status' => (string) ($advance?->status ?? ''),
                    'redirect_path' => "/cash-advances?view={$caId}",
                    'days_overdue' => $maxDays,
                    'accrued_penalty' => $accrued,
                    'paid_penalty' => $paid,
                    'unpaid_penalty' => $unpaid,
                    'settlement_status' => $settlementStatus,
                    'latest_settlement' => $latestSettlement ? [
                        'id' => (int) $latestSettlement->id,
                        'settlement_reference' => $latestSettlement->settlement_reference,
                        'status' => $latestSettlement->status,
                        'payment_method' => $latestSettlement->payment_method,
                        'payment_provider' => $latestSettlement->payment_provider,
                        'amount_paid' => round((float) $latestSettlement->amount_paid, 2),
                        'payment_date' => $latestSettlement->payment_date?->toDateString(),
                        'reference_number' => $latestSettlement->reference_number,
                        'content_match_status' => $latestSettlement->content_match_status,
                        'rejection_reason' => $latestSettlement->rejection_reason,
                        'created_at' => $latestSettlement->created_at?->toIso8601String(),
                    ] : null,
                ];
            })
            ->sortByDesc('unpaid_penalty')
            ->values()
            ->all();

        $overdueRequestsCount = count($overdueRequests);
        $unsettledRequestsCount = count(array_filter($overdueRequests, fn (array $r) => $r['unpaid_penalty'] > 0.0));

        return [
            'total_amount' => $unpaidTotal,
            'accrued_total' => $accruedTotal,
            'paid_total' => $paidTotal,
            'unpaid_total' => $unpaidTotal,
            'overdue_requests_count' => $overdueRequestsCount,
            'unsettled_requests_count' => $unsettledRequestsCount,
            'count' => $monetaryRecords->count(),
            'overdue_requests' => $overdueRequests,
            'records' => $monetaryRecords->map(fn (PenaltyRecord $rec) => [
                'id' => (int) $rec->id,
                'cash_advance_id' => (int) $rec->cash_advance_id,
                'reference_no' => $rec->cashAdvance?->reference_no ?? ('CA-' . $rec->cash_advance_id),
                'redirect_path' => "/cash-advances?view={$rec->cash_advance_id}",
                'days_overdue' => (int) $rec->days_overdue,
                'penalty_amount' => round((float) $rec->penalty_amount, 2),
                'created_at' => $rec->created_at?->toIso8601String(),
            ])->values()->all(),
            'payments' => $paymentRows->map(fn (PenaltyPayment $payment) => [
                'id' => (int) $payment->id,
                'cash_advance_id' => (int) $payment->cash_advance_id,
                'cash_advance_reference_no' => $payment->cashAdvance?->reference_no ?? ('CA-' . $payment->cash_advance_id),
                'cash_advance_purpose' => (string) ($payment->cashAdvance?->purpose ?? ''),
                'reimbursement_id' => $payment->reimbursement_id ? (int) $payment->reimbursement_id : null,
                'reimbursement_reference_no' => $payment->reimbursement?->reference_no,
                'reimbursement_redirect_path' => $payment->reimbursement_id ? "/reimbursements?view={$payment->reimbursement_id}" : null,
                'penalty_settlement_id' => $payment->penalty_settlement_id ? (int) $payment->penalty_settlement_id : null,
                'settlement_reference' => $payment->settlement?->settlement_reference,
                'payment_provider' => $payment->settlement?->payment_provider,
                'reference_number' => $payment->reference_number,
                'payment_date' => $payment->payment_date?->toDateString(),
                'amount' => round((float) $payment->amount, 2),
                'payment_method' => (string) $payment->payment_method,
                'notes' => $payment->notes,
                'created_at' => $payment->created_at?->toIso8601String(),
            ])->values()->all(),
            'settlements' => $settlementRows->map(fn (PenaltySettlement $s) => [
                'id' => (int) $s->id,
                'settlement_reference' => $s->settlement_reference,
                'transfer_note_code' => $s->transfer_note_code,
                'cash_advance_id' => (int) $s->cash_advance_id,
                'cash_advance_reference_no' => $s->cashAdvance?->reference_no ?? ('CA-' . $s->cash_advance_id),
                'payment_method' => $s->payment_method,
                'payment_provider' => $s->payment_provider,
                'amount_paid' => round((float) $s->amount_paid, 2),
                'payment_date' => $s->payment_date?->toDateString(),
                'reference_number' => $s->reference_number,
                'metadata_status' => $s->metadata_status,
                'content_match_status' => $s->content_match_status,
                'status' => $s->status,
                'rejection_reason' => $s->rejection_reason,
                'reviewed_by_name' => $s->reviewer?->name,
                'reviewed_at' => $s->reviewed_at?->toIso8601String(),
                'created_at' => $s->created_at?->toIso8601String(),
            ])->values()->all(),
            'unpaid_advances' => array_map(fn (array $row) => [
                'cash_advance_id' => $row['cash_advance_id'],
                'reference_no' => $row['reference_no'],
                'purpose' => $row['purpose'],
                'expected_liquidation_date' => $row['expected_liquidation_date'],
                'status' => $row['status'],
                'accrued_penalty' => $row['accrued_penalty'],
                'paid_penalty' => $row['paid_penalty'],
                'unpaid_penalty' => $row['unpaid_penalty'],
            ], $unpaidSummary['advances']),
        ];
    }

    /**
     * Escape SQL LIKE wildcard characters so user search input matches literally.
     */
    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * Admin overview with SQL-aggregated KPIs and employee standings.
     */
    public function getAdminOverview(?string $search = null, string $standing = 'all'): array
    {
        $this->syncAllEligibleStrikes();

        $penalizedCount = (int) DB::query()->fromSub(
            PenaltyStrike::select('user_id')
                ->where('status', 'active')
                ->groupBy('user_id')
                ->havingRaw('COUNT(*) >= ?', [self::HOLD_THRESHOLD]),
            'penalized_users'
        )->count();

        $activeStrikesTotal = (int) PenaltyStrike::where('status', 'active')->count();
        $autoClearedCount = (int) PenaltyStrike::where('status', 'reset')->count();
        $unpaidByUserAll = app(PenaltyPaymentService::class)->getUnpaidPenaltyTotalsByUser();
        $overdueMonetaryTotalAll = round(array_sum($unpaidByUserAll), 2);

        $activeCountSql = "(SELECT COUNT(*) FROM penalty_strikes WHERE penalty_strikes.user_id = users.id AND penalty_strikes.status = 'active')";
        $waivedCountSql = "(SELECT COUNT(*) FROM penalty_strikes WHERE penalty_strikes.user_id = users.id AND penalty_strikes.status = 'waived')";
        $resetCountSql = "(SELECT COUNT(*) FROM penalty_strikes WHERE penalty_strikes.user_id = users.id AND penalty_strikes.status = 'reset')";
        $totalStrikesCountSql = "(SELECT COUNT(*) FROM penalty_strikes WHERE penalty_strikes.user_id = users.id)";
        $monetaryTotalSql = "(SELECT COALESCE(SUM(CASE WHEN pen.accrued - COALESCE(pay.paid, 0) > 0 THEN pen.accrued - COALESCE(pay.paid, 0) ELSE 0 END), 0) FROM cash_advances ca INNER JOIN (SELECT cash_advance_id, COALESCE(SUM(penalty_amount), 0) AS accrued FROM penalties GROUP BY cash_advance_id) pen ON pen.cash_advance_id = ca.id LEFT JOIN (SELECT cash_advance_id, COALESCE(SUM(amount), 0) AS paid FROM penalty_payments GROUP BY cash_advance_id) pay ON pay.cash_advance_id = ca.id WHERE ca.user_id = users.id)";
        $monetaryCountSql = "(SELECT COUNT(*) FROM penalties INNER JOIN cash_advances ON cash_advances.id = penalties.cash_advance_id WHERE cash_advances.user_id = users.id)";

        $usersQuery = User::query()
            ->selectRaw(
                "users.id, users.auth_id, users.name, users.email, users.department, users.role, users.grade, users.avatar, "
                . "{$activeCountSql} as active_strikes_count, "
                . "{$waivedCountSql} as waived_strikes_count, "
                . "{$resetCountSql} as reset_strikes_count, "
                . "{$totalStrikesCountSql} as total_strikes_count, "
                . "{$monetaryTotalSql} as overdue_monetary_total, "
                . "{$monetaryCountSql} as overdue_monetary_count"
            )
            ->where(function ($q) {
                $q->whereExists(function ($sub) {
                    $sub->selectRaw('1')->from('penalty_strikes')->whereColumn('penalty_strikes.user_id', 'users.id');
                })->orWhereExists(function ($sub) {
                    $sub->selectRaw('1')
                        ->from('penalties')
                        ->join('cash_advances', 'cash_advances.id', '=', 'penalties.cash_advance_id')
                        ->whereColumn('cash_advances.user_id', 'users.id');
                });
            });

        $cleanSearch = trim((string) ($search ?? ''));
        if ($cleanSearch !== '') {
            $likeTerm = '%' . self::escapeLike($cleanSearch) . '%';
            $usersQuery->where(function ($q) use ($likeTerm) {
                $q->whereRaw("users.name LIKE ? ESCAPE '\\'", [$likeTerm])
                    ->orWhereRaw("users.email LIKE ? ESCAPE '\\'", [$likeTerm])
                    ->orWhereRaw("users.department LIKE ? ESCAPE '\\'", [$likeTerm]);
            });
        }

        $standingFilter = strtolower(trim($standing));
        if ($standingFilter === 'penalized') {
            $usersQuery->whereRaw("{$activeCountSql} >= ?", [self::HOLD_THRESHOLD]);
        } elseif ($standingFilter === 'clear') {
            $usersQuery->whereRaw("{$activeCountSql} = 0");
        }

        $standingUsers = $usersQuery
            ->orderByDesc('active_strikes_count')
            ->orderBy('users.name')
            ->get();

        $standingUserIds = $standingUsers->pluck('id')->all();
        $strikesByUser = empty($standingUserIds)
            ? collect()
            : PenaltyStrike::whereIn('user_id', $standingUserIds)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get()
                ->groupBy('user_id');

        $standings = $standingUsers->map(function (User $u) use ($strikesByUser) {
            $activeCount = (int) $u->getAttribute('active_strikes_count');
            $userStrikes = $strikesByUser->get($u->id, collect());
            $currentCycle = max(1, (int) ($userStrikes->max('cycle_number') ?? 1));

            return [
                'id' => (int) $u->id,
                'user_id' => (int) $u->id,
                'employee_id' => $u->employee_id,
                'name' => $u->name,
                'email' => $u->email,
                'department' => $u->department,
                'role' => $u->role,
                'avatar_url' => $u->avatar_url,
                'current_cycle' => $currentCycle,
                'active_strikes_count' => $activeCount,
                'standing' => self::resolveStanding($activeCount),
                'is_penalized' => $activeCount >= self::HOLD_THRESHOLD,
                'waived_strikes_count' => (int) $u->getAttribute('waived_strikes_count'),
                'reset_strikes_count' => (int) $u->getAttribute('reset_strikes_count'),
                'total_strikes_count' => (int) $u->getAttribute('total_strikes_count'),
                'overdue_monetary_total' => round((float) $u->getAttribute('overdue_monetary_total'), 2),
                'overdue_monetary_count' => (int) $u->getAttribute('overdue_monetary_count'),
                'active_strikes' => $userStrikes->where('status', 'active')->values()->all(),
                'history_strikes' => $userStrikes->whereIn('status', ['waived', 'reset'])->values()->all(),
            ];
        })->values()->all();

        return [
            'kpis' => [
                'penalized_count' => $penalizedCount,
                'active_strikes_total' => $activeStrikesTotal,
                'auto_cleared_count' => $autoClearedCount,
                'overdue_monetary_total' => $overdueMonetaryTotalAll,
                'pending_settlements_count' => PenaltySettlement::where('status', PenaltySettlement::STATUS_PENDING_VERIFICATION)->count(),
            ],
            'standings' => $standings,
        ];
    }

    /**
     * Filterable list of all strikes for Admin audit/review.
     */
    public function getAdminStrikes(?string $status = null, ?string $module = null, ?string $search = null): Collection
    {
        $query = PenaltyStrike::with(['user:id,auth_id,name,email,department'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($status && $status !== 'all') {
            $query->where('status', $status);
        }

        if ($module && $module !== 'all') {
            $query->where('source_module', $module);
        }

        $cleanSearch = trim((string) ($search ?? ''));
        if ($cleanSearch !== '') {
            $likeTerm = '%' . self::escapeLike($cleanSearch) . '%';
            $query->where(function ($q) use ($likeTerm) {
                $q->whereRaw("source_reference LIKE ? ESCAPE '\\'", [$likeTerm])
                    ->orWhereRaw("reason LIKE ? ESCAPE '\\'", [$likeTerm])
                    ->orWhereRaw("issued_by_name LIKE ? ESCAPE '\\'", [$likeTerm])
                    ->orWhereHas('user', function ($uq) use ($likeTerm) {
                        $uq->whereRaw("name LIKE ? ESCAPE '\\'", [$likeTerm])
                            ->orWhereRaw("email LIKE ? ESCAPE '\\'", [$likeTerm]);
                    });
            });
        }

        return $query->get();
    }

    /**
     * Build the full admin penalty breakdown for a specific employee, including deduplicated audit trail.
     */
    public function getAdminEmployeeDetail(int $userId): array
    {
        $user = User::findOrFail($userId);

        $this->syncUserStrikes((int) $user->id);

        $allStrikes = PenaltyStrike::where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $activeStrikes = $allStrikes->where('status', 'active')->values();
        $historyStrikes = $allStrikes->whereIn('status', ['waived', 'reset'])->values();

        $currentCycle = max(1, (int) ($allStrikes->max('cycle_number') ?? 1));

        $monetaryRecords = PenaltyRecord::with('cashAdvance:id,user_id,created_at')
            ->whereHas('cashAdvance', fn ($q) => $q->where('user_id', $user->id))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $userAdvanceIds = CashAdvance::where('user_id', $user->id)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $formattedMonetary = $this->formatMonetaryRecords($monetaryRecords, (int) $user->id);
        $activeCount = $activeStrikes->count();

        $auditTrail = AuditLogService::buildUserPenaltyTrail(
            user: $user,
            strikes: $allStrikes,
            monetaryRecords: $monetaryRecords,
            userAdvanceIds: $userAdvanceIds,
            canManage: true
        );

        return [
            'user' => [
                'id' => (int) $user->id,
                'employee_id' => $user->employee_id,
                'name' => $user->name,
                'email' => $user->email,
                'department' => $user->department,
                'role' => $user->role,
                'grade' => $user->grade,
                'avatar_url' => $user->avatar_url,
            ],
            'active_strikes_count' => $activeCount,
            'standing' => self::resolveStanding($activeCount),
            'is_penalized' => $activeCount >= self::HOLD_THRESHOLD,
            'current_cycle' => $currentCycle,
            'totals' => [
                'active_strikes_count' => $activeCount,
                'waived_strikes_count' => $allStrikes->where('status', 'waived')->count(),
                'reset_strikes_count' => $allStrikes->where('status', 'reset')->count(),
                'total_strikes_count' => $allStrikes->count(),
                'overdue_monetary_total' => $formattedMonetary['total_amount'],
                'overdue_monetary_count' => $formattedMonetary['count'],
            ],
            'active_strikes' => $activeStrikes->all(),
            'history_strikes' => $historyStrikes->all(),
            'all_strikes' => $allStrikes->values()->all(),
            'overdue_monetary_penalties' => $formattedMonetary,
            'audit_trail' => $auditTrail,
        ];
    }

    private function applyEligibleUnsignedPayoutFilter($query): void
    {
        $query->whereNull('acknowledged_at')
            ->whereNull('confirmed_at')
            ->where(function ($statusQuery) {
                $statusQuery->whereIn('status', [Payout::STATUS_DISBURSED, Payout::STATUS_OVERDUE])
                    ->orWhereNull('status')
                    ->orWhere('status', '');
            });
    }

    private function toNormalizedDay(mixed $date, string $timezone): Carbon
    {
        $parsed = $date instanceof CarbonInterface
            ? Carbon::instance($date)
            : Carbon::parse((string) $date, $timezone);

        return $parsed->copy()->setTimezone($timezone)->startOfDay();
    }

    private function recordAutomaticStrike(
        int $userId,
        int $cycle,
        string $sourceModule,
        int $sourceId,
        string $sourceReference,
        string $triggerType,
        string $reason
    ): ?PenaltyStrike {
        return DB::transaction(function () use ($userId, $cycle, $sourceModule, $sourceId, $sourceReference, $triggerType, $reason) {
            User::where('id', $userId)->lockForUpdate()->first();

            $existing = PenaltyStrike::where('user_id', $userId)
                ->where('source_module', $sourceModule)
                ->where('source_id', $sourceId)
                ->where('trigger_type', $triggerType)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                return null;
            }

            $strike = PenaltyStrike::create([
                'user_id' => $userId,
                'cycle_number' => $cycle,
                'source_module' => $sourceModule,
                'source_id' => $sourceId,
                'source_reference' => $sourceReference,
                'trigger_type' => $triggerType,
                'reason' => $reason,
                'status' => 'active',
                'issued_by_id' => null,
                'issued_by_name' => 'System',
            ]);

            AuditLogService::log(
                actorId: 0,
                actorRole: 'system',
                actionType: 'PENALTY_STRIKE_ISSUED',
                entityType: 'penalty_strike',
                entityId: (int) $strike->id,
                beforeState: null,
                afterState: $strike->toArray(),
                ipAddress: '127.0.0.1'
            );

            $this->safeNotify(function () use ($userId, $strike) {
                $activeCount = PenaltyStrike::where('user_id', $userId)->where('status', 'active')->count();
                NotificationService::notifyUser(
                    userId: $userId,
                    type: 'penalty_strike_issued',
                    module: 'Penalties',
                    title: "Compliance Strike Recorded ({$activeCount} Active)",
                    message: $strike->reason,
                    recordLink: '/penalties',
                    recordType: 'penalty_strike',
                    recordId: (int) $strike->id
                );
            });

            return $strike;
        });
    }

    private function safeNotify(callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            Log::warning('PenaltyStrikeService notification dispatch failed', [
                'error' => $e->getMessage(),
            ]);
        }
    }
}
