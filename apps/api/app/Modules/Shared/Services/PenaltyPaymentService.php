<?php

namespace App\Modules\Shared\Services;

use App\Modules\AuditLogs\Services\AuditLogService;
use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\Liquidations\Models\PenaltyRecord;
use App\Modules\Penalties\Models\PenaltyPayment;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Computes unpaid liquidation monetary penalties and settles them FIFO via reimbursement payouts.
 */
class PenaltyPaymentService
{
    public const PENALTY_OFFSET_PAYOUT_METHOD = 'Penalty Offset';

    /**
     * Return unpaid monetary penalties across all cash advances for a user in FIFO order
     * (oldest expected_liquidation_date first, then lowest cash_advance id).
     *
     * @return array{total_unpaid: float, advances: array<int, array<string, mixed>>}
     */
    public function getUnpaidPenaltiesForUser(int $userId, bool $lockForUpdate = false): array
    {
        $query = CashAdvance::query()
            ->where('user_id', $userId)
            ->whereHas('penalties')
            ->orderByRaw('CASE WHEN expected_liquidation_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('expected_liquidation_date')
            ->orderBy('id');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $advances = $query->get();
        if ($advances->isEmpty()) {
            return [
                'total_unpaid' => 0.0,
                'advances' => [],
            ];
        }

        $advanceIds = $advances->pluck('id')->all();

        $accruedByAdvance = PenaltyRecord::query()
            ->whereIn('cash_advance_id', $advanceIds)
            ->selectRaw('cash_advance_id, COALESCE(SUM(penalty_amount), 0) as total')
            ->groupBy('cash_advance_id')
            ->pluck('total', 'cash_advance_id');

        $paidByAdvance = PenaltyPayment::query()
            ->whereIn('cash_advance_id', $advanceIds)
            ->selectRaw('cash_advance_id, COALESCE(SUM(amount), 0) as total')
            ->groupBy('cash_advance_id')
            ->pluck('total', 'cash_advance_id');

        $items = [];
        $totalUnpaid = 0.0;

        foreach ($advances as $advance) {
            $accrued = round((float) ($accruedByAdvance[$advance->id] ?? 0), 2);
            $paid = round((float) ($paidByAdvance[$advance->id] ?? 0), 2);
            $unpaid = round(max(0.0, $accrued - $paid), 2);

            if ($unpaid <= 0.0) {
                continue;
            }

            $totalUnpaid = round($totalUnpaid + $unpaid, 2);
            $items[] = [
                'cash_advance_id' => (int) $advance->id,
                'reference_no' => $advance->reference_no,
                'purpose' => (string) ($advance->purpose ?? ''),
                'expected_liquidation_date' => $advance->expected_liquidation_date?->toDateString(),
                'status' => (string) $advance->status,
                'accrued_penalty' => $accrued,
                'paid_penalty' => $paid,
                'unpaid_penalty' => $unpaid,
                '_model' => $advance,
            ];
        }

        return [
            'total_unpaid' => $totalUnpaid,
            'advances' => $items,
        ];
    }

    /**
     * Preview FIFO monetary penalty deduction for a given user and gross reimbursement amount.
     *
     * @return array<string, mixed>
     */
    public function previewDeduction(int $userId, float $grossAmount): array
    {
        $gross = round(max(0.0, $grossAmount), 2);
        $summary = $this->getUnpaidPenaltiesForUser($userId, false);
        $unpaidTotal = $summary['total_unpaid'];
        $remaining = $gross;
        $allocations = [];
        $deductedTotal = 0.0;

        foreach ($summary['advances'] as $row) {
            if ($remaining <= 0.0) {
                break;
            }

            $allocated = round(min($remaining, $row['unpaid_penalty']), 2);
            if ($allocated <= 0.0) {
                continue;
            }

            $deductedTotal = round($deductedTotal + $allocated, 2);
            $remaining = round(max(0.0, $remaining - $allocated), 2);

            $allocations[] = [
                'cash_advance_id' => $row['cash_advance_id'],
                'reference_no' => $row['reference_no'],
                'purpose' => $row['purpose'],
                'expected_liquidation_date' => $row['expected_liquidation_date'],
                'allocated_amount' => $allocated,
                'unpaid_before' => $row['unpaid_penalty'],
                'unpaid_after' => round(max(0.0, $row['unpaid_penalty'] - $allocated), 2),
            ];
        }

        $netPayout = round(max(0.0, $gross - $deductedTotal), 2);
        $remainingPenaltyAfter = round(max(0.0, $unpaidTotal - $deductedTotal), 2);

        return [
            'gross_amount' => $gross,
            'unpaid_penalty_total' => $unpaidTotal,
            'estimated_deduction' => $deductedTotal,
            'estimated_net_payout' => $netPayout,
            'remaining_penalty_after' => $remainingPenaltyAfter,
            'is_full_offset' => $deductedTotal > 0.0 && $netPayout <= 0.0,
            'allocations' => $allocations,
        ];
    }

    /**
     * Atomically settle unpaid monetary penalties FIFO against a granted reimbursement.
     * Must be invoked inside an active DB::transaction().
     *
     * @return array{
     *   gross_amount: float,
     *   penalty_deduction_amount: float,
     *   net_payout_amount: float,
     *   remaining_unpaid_penalty: float,
     *   allocations: array<int, array<string, mixed>>
     * }
     */
    public function settleViaReimbursement(Reimbursement $reimbursement, User $actor, string $ipAddress): array
    {
        $gross = round(max(0.0, (float) $reimbursement->amount), 2);
        $summary = $this->getUnpaidPenaltiesForUser((int) $reimbursement->user_id, true);
        $unpaidTotal = $summary['total_unpaid'];

        $remaining = $gross;
        $deductedTotal = 0.0;
        $allocations = [];

        foreach ($summary['advances'] as $row) {
            if ($remaining <= 0.0) {
                break;
            }

            /** @var CashAdvance $advance */
            $advance = $row['_model'];
            $allocated = round(min($remaining, $row['unpaid_penalty']), 2);
            if ($allocated <= 0.0) {
                continue;
            }

            $beforeState = [
                'outstanding_balance' => (float) ($advance->outstanding_balance ?? 0),
                'unpaid_penalty' => $row['unpaid_penalty'],
                'status' => $advance->status,
            ];

            $payment = PenaltyPayment::create([
                'cash_advance_id' => $advance->id,
                'user_id' => $reimbursement->user_id,
                'reimbursement_id' => $reimbursement->id,
                'amount' => $allocated,
                'payment_method' => PenaltyPayment::METHOD_REIMBURSEMENT_DEDUCTION,
                'recorded_by' => $actor->id,
                'notes' => "Automatically deducted from {$reimbursement->reference_no}",
            ]);

            $currentBalance = (float) ($advance->outstanding_balance ?? 0);
            $newBalance = round(max(0.0, $currentBalance - $allocated), 2);
            if ($newBalance !== round($currentBalance, 2)) {
                $advance->outstanding_balance = $newBalance;
                $advance->save();
            }

            $unpaidAfter = round(max(0.0, $row['unpaid_penalty'] - $allocated), 2);

            AuditLogService::log(
                actorId: $actor->id,
                actorRole: $actor->role,
                actionType: 'PENALTY_SETTLED_VIA_REIMBURSEMENT',
                entityType: 'cash_advance',
                entityId: $advance->id,
                beforeState: $beforeState,
                afterState: [
                    'outstanding_balance' => $newBalance,
                    'unpaid_penalty' => $unpaidAfter,
                    'status' => $advance->status,
                    'penalty_payment_id' => $payment->id,
                    'reimbursement_id' => $reimbursement->id,
                    'reimbursement_reference_no' => $reimbursement->reference_no,
                    'deducted_amount' => $allocated,
                    'comment' => "Settled PHP " . number_format($allocated, 2) . " overdue penalty via {$reimbursement->reference_no}.",
                ],
                ipAddress: $ipAddress
            );

            $deductedTotal = round($deductedTotal + $allocated, 2);
            $remaining = round(max(0.0, $remaining - $allocated), 2);

            $allocations[] = [
                'penalty_payment_id' => (int) $payment->id,
                'cash_advance_id' => (int) $advance->id,
                'reference_no' => $advance->reference_no,
                'purpose' => (string) ($advance->purpose ?? ''),
                'allocated_amount' => $allocated,
                'unpaid_before' => $row['unpaid_penalty'],
                'unpaid_after' => $unpaidAfter,
            ];
        }

        $netPayout = round(max(0.0, $gross - $deductedTotal), 2);

        return [
            'gross_amount' => $gross,
            'penalty_deduction_amount' => $deductedTotal,
            'net_payout_amount' => $netPayout,
            'remaining_unpaid_penalty' => round(max(0.0, $unpaidTotal - $deductedTotal), 2),
            'allocations' => $allocations,
        ];
    }

    /**
     * Sum of all settled penalty payments for a single cash advance.
     */
    public function getPaidPenaltyTotalForAdvance(int $cashAdvanceId): float
    {
        return round((float) PenaltyPayment::query()
            ->where('cash_advance_id', $cashAdvanceId)
            ->sum('amount'), 2);
    }

    /**
     * Return per-user unpaid monetary penalty totals keyed by user_id (SQL-aggregated).
     *
     * @param array<int, int>|null $userIds
     * @return array<int, float>
     */
    public function getUnpaidPenaltyTotalsByUser(?array $userIds = null): array
    {
        $paidSub = DB::table('penalty_payments')
            ->selectRaw('cash_advance_id, COALESCE(SUM(amount), 0) as paid_total')
            ->groupBy('cash_advance_id');

        $penSub = DB::table('penalties')
            ->selectRaw('cash_advance_id, COALESCE(SUM(penalty_amount), 0) as accrued_total')
            ->groupBy('cash_advance_id');

        $query = DB::table('cash_advances')
            ->joinSub($penSub, 'pen', 'pen.cash_advance_id', '=', 'cash_advances.id')
            ->leftJoinSub($paidSub, 'pay', 'pay.cash_advance_id', '=', 'cash_advances.id')
            ->selectRaw('cash_advances.user_id, SUM(CASE WHEN pen.accrued_total - COALESCE(pay.paid_total, 0) > 0 THEN pen.accrued_total - COALESCE(pay.paid_total, 0) ELSE 0 END) as unpaid_total')
            ->groupBy('cash_advances.user_id');

        if ($userIds !== null) {
            if (empty($userIds)) {
                return [];
            }
            $query->whereIn('cash_advances.user_id', $userIds);
        }

        $result = [];
        foreach ($query->get() as $row) {
            $result[(int) $row->user_id] = round((float) $row->unpaid_total, 2);
        }

        return $result;
    }
}
