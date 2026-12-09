<?php

namespace App\Modules\Shared\Services;

use App\Modules\AuditLogs\Services\AuditLogService;
use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\Liquidations\Models\Liquidation;
use App\Modules\Liquidations\Models\PenaltyRecord;
use App\Modules\Penalties\Models\PenaltyStrike;
use App\Modules\Penalties\Services\PenaltyStrikeService;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class EmployeeOverviewService
{
    public const VALID_PERIODS = ['all', 'month', 'quarter', 'year', 'custom'];
    public const VALID_STANDINGS = ['all', 'clear', 'penalized'];
    public const VALID_SORT_COLUMNS = [
        'name',
        'reimbursements_approved_total',
        'cash_advances_disbursed_total',
        'live_outstanding_balance',
        'liquidations_approved_total',
        'standing',
        'user_id',
    ];

    public const RMB_APPROVED_STATUSES = ['approved', 'granted', 'paid'];
    public const RMB_PENDING_STATUSES = ['pending', 'revise', 'submitted'];
    public const RMB_REJECTED_STATUSES = ['rejected', 'automatic-rejected', 'final-rejected'];

    public const CA_RELEASED_STATUSES = [
        'disbursed',
        'signed',
        'under-review',
        'incomplete',
        'overdue',
        'liquidated',
        'settled',
    ];
    public const CA_OUTSTANDING_STATUSES = ['disbursed', 'signed', 'under-review', 'incomplete', 'overdue'];
    public const CA_PENDING_STATUSES = ['pending', 'revise', 'approved'];
    public const CA_REJECTED_STATUSES = ['rejected', 'automatic-rejected', 'final-rejected'];

    public const LIQ_APPROVED_STATUSES = ['approved', 'liquidated'];
    public const LIQ_PENDING_STATUSES = ['pending', 'revise', 'processing'];
    public const LIQ_REJECTED_STATUSES = ['rejected', 'automatic-rejected', 'final-rejected'];

    public function __construct(
        private readonly PenaltySyncService $penaltySyncService
    ) {}

    public function resolvePeriodStart(string $period, ?Carbon $now = null): ?Carbon
    {
        $ref = ($now ?? Carbon::now())->copy();

        return match (strtolower(trim($period))) {
            'month' => $ref->startOfMonth(),
            'quarter' => $ref->firstOfQuarter()->startOfDay(),
            'year' => $ref->startOfYear(),
            default => null,
        };
    }

    /**
     * Resolve inclusive start/end Carbon bounds for preset or custom financial periods.
     *
     * @return array{start: ?Carbon, end: ?Carbon}
     */
    public function resolvePeriodBounds(
        string $period,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?Carbon $now = null
    ): array {
        $normalized = strtolower(trim($period));
        if ($normalized !== 'custom') {
            return [
                'start' => $this->resolvePeriodStart($normalized, $now),
                'end' => null,
            ];
        }

        $cleanFrom = $dateFrom !== null ? trim($dateFrom) : null;
        $cleanTo = $dateTo !== null ? trim($dateTo) : null;

        $start = ($cleanFrom !== null && $cleanFrom !== '')
            ? Carbon::createFromFormat('!Y-m-d', $cleanFrom)->startOfDay()
            : null;
        $end = ($cleanTo !== null && $cleanTo !== '')
            ? Carbon::createFromFormat('!Y-m-d', $cleanTo)->endOfDay()
            : null;

        if ($start !== null && $end !== null && $start->gt($end)) {
            throw new \InvalidArgumentException('Start date must be on or before end date.');
        }

        return [
            'start' => $start,
            'end' => $end,
        ];
    }

    /**
     * SQL-aggregated directory of all SERMS users with financial totals, live CA exposure, and penalty standing.
     */
    public function getDirectoryOverview(
        ?string $search = null,
        string $standing = 'all',
        string $department = 'all',
        string $period = 'all',
        int $page = 1,
        int $perPage = 10,
        ?string $sortBy = null,
        string $sortDir = 'asc',
        ?string $dateFrom = null,
        ?string $dateTo = null
    ): array {
        $this->syncDirectoryComplianceWithCooldown();

        $normalizedPeriod = in_array($period, self::VALID_PERIODS, true) ? $period : 'all';
        $bounds = $this->resolvePeriodBounds($normalizedPeriod, $dateFrom, $dateTo);
        $periodStartStr = $bounds['start']?->toDateTimeString();
        $periodEndStr = $bounds['end']?->toDateTimeString();

        $rmbSub = $this->buildReimbursementsSubquery($periodStartStr, $periodEndStr);
        $caPeriodSub = $this->buildCashAdvancesPeriodSubquery($periodStartStr, $periodEndStr);
        $caLiveSub = $this->buildCashAdvancesLiveSubquery();
        $liqSub = $this->buildLiquidationsSubquery($periodStartStr, $periodEndStr);
        $strikeSub = $this->buildStrikesSubquery();
        $monetarySub = $this->buildMonetaryPenaltiesSubquery();

        $query = User::query()
            ->leftJoinSub($rmbSub, 'rmb', fn ($join) => $join->on('rmb.user_id', '=', 'users.id'))
            ->leftJoinSub($caPeriodSub, 'ca_p', fn ($join) => $join->on('ca_p.user_id', '=', 'users.id'))
            ->leftJoinSub($caLiveSub, 'ca_l', fn ($join) => $join->on('ca_l.user_id', '=', 'users.id'))
            ->leftJoinSub($liqSub, 'liq', fn ($join) => $join->on('liq.user_id', '=', 'users.id'))
            ->leftJoinSub($strikeSub, 'st', fn ($join) => $join->on('st.user_id', '=', 'users.id'))
            ->leftJoinSub($monetarySub, 'mon', fn ($join) => $join->on('mon.user_id', '=', 'users.id'))
            ->selectRaw(
                'users.id, users.auth_id, users.name, users.email, users.department, users.role, users.grade, users.avatar, users.last_login_at, '
                . 'COALESCE(rmb.approved_total, 0) as reimbursements_approved_total, '
                . 'COALESCE(rmb.approved_count, 0) as reimbursements_approved_count, '
                . 'COALESCE(rmb.pending_count, 0) as reimbursements_pending_count, '
                . 'COALESCE(rmb.pending_total, 0) as reimbursements_pending_total, '
                . 'COALESCE(rmb.rejected_count, 0) as reimbursements_rejected_count, '
                . 'COALESCE(ca_p.disbursed_total, 0) as cash_advances_disbursed_total, '
                . 'COALESCE(ca_p.disbursed_count, 0) as cash_advances_disbursed_count, '
                . 'COALESCE(ca_p.pending_count, 0) as cash_advances_pending_count, '
                . 'COALESCE(ca_p.pending_total, 0) as cash_advances_pending_total, '
                . 'COALESCE(ca_p.rejected_count, 0) as cash_advances_rejected_count, '
                . 'COALESCE(ca_l.live_outstanding_balance, 0) as live_outstanding_balance, '
                . 'COALESCE(ca_l.active_unliquidated_count, 0) as active_unliquidated_count, '
                . 'COALESCE(liq.approved_total, 0) as liquidations_approved_total, '
                . 'COALESCE(liq.approved_count, 0) as liquidations_approved_count, '
                . 'COALESCE(liq.pending_count, 0) as liquidations_pending_count, '
                . 'COALESCE(liq.pending_total, 0) as liquidations_pending_total, '
                . 'COALESCE(liq.rejected_count, 0) as liquidations_rejected_count, '
                . 'COALESCE(st.active_strikes_count, 0) as active_strikes_count, '
                . 'COALESCE(st.total_strikes_count, 0) as total_strikes_count, '
                . 'COALESCE(mon.overdue_monetary_total, 0) as overdue_monetary_total, '
                . 'COALESCE(mon.overdue_monetary_count, 0) as overdue_monetary_count'
            );

        $cleanSearch = trim((string) ($search ?? ''));
        if ($cleanSearch !== '') {
            $likeTerm = '%' . self::escapeLike($cleanSearch) . '%';
            $numericId = $this->extractNumericEmployeeId($cleanSearch);

            $query->where(function ($q) use ($likeTerm, $numericId) {
                $q->whereRaw("users.name LIKE ? ESCAPE '!'", [$likeTerm])
                    ->orWhereRaw("users.email LIKE ? ESCAPE '!'", [$likeTerm])
                    ->orWhereRaw("COALESCE(users.department, '') LIKE ? ESCAPE '!'", [$likeTerm]);

                if ($numericId !== null) {
                    $q->orWhere('users.id', $numericId)
                        ->orWhere('users.auth_id', $numericId);
                }
            });
        }

        $cleanDept = trim($department);
        if ($cleanDept !== '' && strtolower($cleanDept) !== 'all') {
            $query->whereRaw('LOWER(COALESCE(users.department, "")) = ?', [strtolower($cleanDept)]);
        }

        $standingFilter = strtolower(trim($standing));
        if ($standingFilter === 'penalized') {
            $query->whereRaw('COALESCE(st.active_strikes_count, 0) >= ?', [PenaltyStrikeService::HOLD_THRESHOLD]);
        } elseif ($standingFilter === 'clear') {
            $query->whereRaw('COALESCE(st.active_strikes_count, 0) = 0');
        }

        $kpis = $this->buildFilteredDirectoryKpis(clone $query);

        $normalizedSortBy = in_array((string) $sortBy, self::VALID_SORT_COLUMNS, true)
            ? (string) $sortBy
            : null;
        $normalizedSortDir = strtolower((string) $sortDir) === 'desc' ? 'desc' : 'asc';

        match ($normalizedSortBy) {
            'name' => $query->orderByRaw("LOWER(COALESCE(users.name, '')) {$normalizedSortDir}"),
            'reimbursements_approved_total' => $query->orderByRaw("COALESCE(rmb.approved_total, 0) {$normalizedSortDir}"),
            'cash_advances_disbursed_total' => $query->orderByRaw("COALESCE(ca_p.disbursed_total, 0) {$normalizedSortDir}"),
            'live_outstanding_balance' => $query->orderByRaw("COALESCE(ca_l.live_outstanding_balance, 0) {$normalizedSortDir}"),
            'liquidations_approved_total' => $query->orderByRaw("COALESCE(liq.approved_total, 0) {$normalizedSortDir}"),
            'standing' => $query->orderByRaw(
                "CASE WHEN COALESCE(st.active_strikes_count, 0) >= ? THEN 'penalized' ELSE 'clear' END {$normalizedSortDir}",
                [PenaltyStrikeService::HOLD_THRESHOLD]
            ),
            'user_id' => $query->orderBy('users.id', $normalizedSortDir),
            default => $query->orderBy('users.name', 'asc'),
        };

        if ($normalizedSortBy !== 'user_id') {
            $query->orderBy('users.id', 'asc');
        }

        $resolvedPerPage = max(1, min($perPage, 100));
        $resolvedPage = max(1, $page);
        $paginator = $query->paginate($resolvedPerPage, ['*'], 'page', $resolvedPage);
        if ($paginator->isEmpty() && $paginator->total() > 0 && $resolvedPage > $paginator->lastPage()) {
            $resolvedPage = max(1, $paginator->lastPage());
            $paginator = $query->paginate($resolvedPerPage, ['*'], 'page', $resolvedPage);
        }
        $users = collect($paginator->items());

        $employees = $users->map(function (User $u): array {
            $activeStrikes = (int) $u->getAttribute('active_strikes_count');

            return [
                'id' => (int) $u->id,
                'user_id' => (int) $u->id,
                'employee_id' => $u->employee_id,
                'name' => $u->name,
                'email' => $u->email,
                'department' => $u->department,
                'role' => $u->role,
                'grade' => $u->grade,
                'avatar_url' => $u->avatar_url,
                'last_login_at' => $u->last_login_at?->toIso8601String(),
                'reimbursements_approved_total' => round((float) $u->getAttribute('reimbursements_approved_total'), 2),
                'reimbursements_approved_count' => (int) $u->getAttribute('reimbursements_approved_count'),
                'reimbursements_pending_count' => (int) $u->getAttribute('reimbursements_pending_count'),
                'reimbursements_pending_total' => round((float) $u->getAttribute('reimbursements_pending_total'), 2),
                'reimbursements_rejected_count' => (int) $u->getAttribute('reimbursements_rejected_count'),
                'cash_advances_disbursed_total' => round((float) $u->getAttribute('cash_advances_disbursed_total'), 2),
                'cash_advances_disbursed_count' => (int) $u->getAttribute('cash_advances_disbursed_count'),
                'cash_advances_pending_count' => (int) $u->getAttribute('cash_advances_pending_count'),
                'cash_advances_pending_total' => round((float) $u->getAttribute('cash_advances_pending_total'), 2),
                'cash_advances_rejected_count' => (int) $u->getAttribute('cash_advances_rejected_count'),
                'live_outstanding_balance' => round((float) $u->getAttribute('live_outstanding_balance'), 2),
                'active_unliquidated_count' => (int) $u->getAttribute('active_unliquidated_count'),
                'liquidations_approved_total' => round((float) $u->getAttribute('liquidations_approved_total'), 2),
                'liquidations_approved_count' => (int) $u->getAttribute('liquidations_approved_count'),
                'liquidations_pending_count' => (int) $u->getAttribute('liquidations_pending_count'),
                'liquidations_pending_total' => round((float) $u->getAttribute('liquidations_pending_total'), 2),
                'liquidations_rejected_count' => (int) $u->getAttribute('liquidations_rejected_count'),
                'active_strikes_count' => $activeStrikes,
                'total_strikes_count' => (int) $u->getAttribute('total_strikes_count'),
                'standing' => PenaltyStrikeService::resolveStanding($activeStrikes),
                'is_penalized' => $activeStrikes >= PenaltyStrikeService::HOLD_THRESHOLD,
                'overdue_monetary_total' => round((float) $u->getAttribute('overdue_monetary_total'), 2),
                'overdue_monetary_count' => (int) $u->getAttribute('overdue_monetary_count'),
            ];
        })->values()->all();

        $departments = User::query()
            ->whereNotNull('department')
            ->where('department', '!=', '')
            ->distinct()
            ->orderBy('department')
            ->pluck('department')
            ->values()
            ->all();

        return [
            'period' => $normalizedPeriod,
            'date_from' => $normalizedPeriod === 'custom' && $dateFrom ? trim($dateFrom) : null,
            'date_to' => $normalizedPeriod === 'custom' && $dateTo ? trim($dateTo) : null,
            'departments' => $departments,
            'kpis' => $kpis,
            'employees' => $employees,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem() ?? 0,
                'to' => $paginator->lastItem() ?? 0,
            ],
        ];
    }

    /**
     * Detailed cross-module financial and compliance profile for a single employee.
     */
    public function getEmployeeDetail(
        int $userId,
        string $period = 'all',
        ?string $dateFrom = null,
        ?string $dateTo = null
    ): array {
        $user = User::findOrFail($userId);

        $this->penaltySyncService->syncPendingOverdueAdvances((int) $user->id);
        app(PenaltyStrikeService::class)->syncUserStrikes((int) $user->id);

        $normalizedPeriod = in_array($period, self::VALID_PERIODS, true) ? $period : 'all';
        $bounds = $this->resolvePeriodBounds($normalizedPeriod, $dateFrom, $dateTo);
        $periodStartStr = $bounds['start']?->toDateTimeString();
        $periodEndStr = $bounds['end']?->toDateTimeString();

        $rmbSummary = $this->buildReimbursementsSubquery($periodStartStr, $periodEndStr)
            ->where('user_id', $user->id)
            ->first();
        $caPeriodSummary = $this->buildCashAdvancesPeriodSubquery($periodStartStr, $periodEndStr)
            ->where('user_id', $user->id)
            ->first();
        $caLiveSummary = $this->buildCashAdvancesLiveSubquery()
            ->where('user_id', $user->id)
            ->first();
        $liqSummary = $this->buildLiquidationsSubquery($periodStartStr, $periodEndStr)
            ->where('user_id', $user->id)
            ->first();

        $reimbursementsQuery = Reimbursement::where('user_id', $user->id);
        $cashAdvancesQuery = CashAdvance::where('user_id', $user->id);
        $liquidationsQuery = Liquidation::with('cashAdvance:id,user_id,created_at,purpose')
            ->where('user_id', $user->id);

        $this->applyDateBounds($reimbursementsQuery, $periodStartStr, $periodEndStr);
        $this->applyDateBounds($cashAdvancesQuery, $periodStartStr, $periodEndStr);
        $this->applyDateBounds($liquidationsQuery, $periodStartStr, $periodEndStr);

        $reimbursements = $reimbursementsQuery
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();

        $cashAdvances = $cashAdvancesQuery
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $liquidations = $liquidationsQuery
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $allStrikes = PenaltyStrike::where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
        $activeStrikesCount = $allStrikes->where('status', 'active')->count();

        $monetaryRecords = PenaltyRecord::with('cashAdvance:id,user_id,created_at')
            ->whereHas('cashAdvance', fn ($q) => $q->where('user_id', $user->id))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $allUserAdvanceIds = CashAdvance::where('user_id', $user->id)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $activityTrail = AuditLogService::buildUserOverviewTrail(
            user: $user,
            reimbursements: $reimbursements,
            cashAdvances: $cashAdvances,
            liquidations: $liquidations,
            strikes: $allStrikes,
            monetaryRecords: $monetaryRecords,
            canManage: true,
            allUserAdvanceIds: $allUserAdvanceIds
        );

        return [
            'period' => $normalizedPeriod,
            'date_from' => $normalizedPeriod === 'custom' && $dateFrom ? trim($dateFrom) : null,
            'date_to' => $normalizedPeriod === 'custom' && $dateTo ? trim($dateTo) : null,
            'user' => [
                'id' => (int) $user->id,
                'employee_id' => $user->employee_id,
                'name' => $user->name,
                'email' => $user->email,
                'department' => $user->department,
                'role' => $user->role,
                'grade' => $user->grade,
                'avatar_url' => $user->avatar_url,
                'last_login_at' => $user->last_login_at?->toIso8601String(),
            ],
            'financials' => [
                'reimbursements' => [
                    'accrued_total' => round((float) ($rmbSummary->approved_total ?? 0) + (float) ($rmbSummary->pending_total ?? 0), 2),
                    'accrued_count' => (int) ($rmbSummary->approved_count ?? 0) + (int) ($rmbSummary->pending_count ?? 0),
                    'approved_total' => round((float) ($rmbSummary->approved_total ?? 0), 2),
                    'approved_count' => (int) ($rmbSummary->approved_count ?? 0),
                    'pending_total' => round((float) ($rmbSummary->pending_total ?? 0), 2),
                    'pending_count' => (int) ($rmbSummary->pending_count ?? 0),
                    'rejected_total' => round((float) ($rmbSummary->rejected_total ?? 0), 2),
                    'rejected_count' => (int) ($rmbSummary->rejected_count ?? 0),
                ],
                'cash_advances' => [
                    'disbursed_total' => round((float) ($caPeriodSummary->disbursed_total ?? 0), 2),
                    'disbursed_count' => (int) ($caPeriodSummary->disbursed_count ?? 0),
                    'approved_total' => round((float) ($caPeriodSummary->approved_total ?? 0), 2),
                    'approved_count' => (int) ($caPeriodSummary->approved_count ?? 0),
                    'pending_review_total' => round((float) ($caPeriodSummary->pending_review_total ?? 0), 2),
                    'pending_review_count' => (int) ($caPeriodSummary->pending_review_count ?? 0),
                    'pending_total' => round((float) ($caPeriodSummary->pending_total ?? 0), 2),
                    'pending_count' => (int) ($caPeriodSummary->pending_count ?? 0),
                    'rejected_total' => round((float) ($caPeriodSummary->rejected_total ?? 0), 2),
                    'rejected_count' => (int) ($caPeriodSummary->rejected_count ?? 0),
                    'live_outstanding_balance' => round((float) ($caLiveSummary->live_outstanding_balance ?? 0), 2),
                    'active_unliquidated_count' => (int) ($caLiveSummary->active_unliquidated_count ?? 0),
                ],
                'liquidations' => [
                    'approved_total' => round((float) ($liqSummary->approved_total ?? 0), 2),
                    'approved_count' => (int) ($liqSummary->approved_count ?? 0),
                    'pending_total' => round((float) ($liqSummary->pending_total ?? 0), 2),
                    'pending_count' => (int) ($liqSummary->pending_count ?? 0),
                    'rejected_total' => round((float) ($liqSummary->rejected_total ?? 0), 2),
                    'rejected_count' => (int) ($liqSummary->rejected_count ?? 0),
                ],
            ],
            'compliance' => [
                'active_strikes_count' => $activeStrikesCount,
                'total_strikes_count' => $allStrikes->count(),
                'standing' => PenaltyStrikeService::resolveStanding($activeStrikesCount),
                'is_penalized' => $activeStrikesCount >= PenaltyStrikeService::HOLD_THRESHOLD,
                'overdue_monetary_total' => app(PenaltyPaymentService::class)->getUnpaidPenaltiesForUser((int) $user->id, false)['total_unpaid'],
                'overdue_monetary_count' => $monetaryRecords->count(),
                'penalty_redirect_path' => "/admin/penalties?user={$user->id}",
            ],
            'reimbursements' => $reimbursements->map(fn (Reimbursement $rmb): array => [
                'id' => (int) $rmb->id,
                'reference_no' => $rmb->reference_no,
                'description' => $rmb->description,
                'client_name' => $rmb->client_name,
                'amount' => round((float) $rmb->amount, 2),
                'date' => $rmb->date?->toDateString(),
                'status' => $rmb->status,
                'created_at' => $rmb->created_at?->toIso8601String(),
                'redirect_path' => "/reimbursements?view={$rmb->id}",
            ])->values()->all(),
            'cash_advances' => $cashAdvances->map(fn (CashAdvance $ca): array => [
                'id' => (int) $ca->id,
                'reference_no' => $ca->reference_no,
                'purpose' => $ca->purpose,
                'client_name' => $ca->client_name,
                'amount' => round((float) $ca->amount, 2),
                'outstanding_balance' => round((float) ($ca->outstanding_balance ?? 0), 2),
                'expected_disbursement_date' => $ca->expected_disbursement_date?->toDateString(),
                'expected_liquidation_date' => $ca->expected_liquidation_date?->toDateString(),
                'status' => $ca->status,
                'created_at' => $ca->created_at?->toIso8601String(),
                'redirect_path' => "/cash-advances?view={$ca->id}",
            ])->values()->all(),
            'liquidations' => $liquidations->map(fn (Liquidation $liq): array => [
                'id' => (int) $liq->id,
                'reference_no' => 'LIQ-' . str_pad((string) $liq->id, 5, '0', STR_PAD_LEFT),
                'cash_advance_id' => (int) $liq->cash_advance_id,
                'cash_advance_reference' => $liq->cashAdvance?->reference_no ?? ('CA-' . str_pad((string) $liq->cash_advance_id, 5, '0', STR_PAD_LEFT)),
                'cash_advance_purpose' => $liq->cashAdvance?->purpose,
                'total_expense_amount' => round((float) $liq->total_expense_amount, 2),
                'outstanding_balance' => round((float) ($liq->outstanding_balance ?? 0), 2),
                'status' => $liq->status,
                'created_at' => $liq->created_at?->toIso8601String(),
                'redirect_path' => "/liquidations?view={$liq->id}",
            ])->values()->all(),
            'activity_trail' => $activityTrail,
        ];
    }

    /**
     * Throttle org-wide penalty/strike write syncs so rapid search/sort/page requests do not lock cash_advances rows.
     */
    private function syncDirectoryComplianceWithCooldown(): void
    {
        $shouldSync = true;
        try {
            $shouldSync = Cache::add('serms:employee_overview:sync_cooldown', true, now()->addSeconds(30));
        } catch (\Throwable $e) {
            Log::warning('EmployeeOverviewService sync cooldown cache unavailable.', ['error' => $e->getMessage()]);
            $shouldSync = true;
        }

        if (!$shouldSync) {
            return;
        }

        $this->penaltySyncService->syncPendingOverdueAdvances();
        app(PenaltyStrikeService::class)->syncAllEligibleStrikes();
    }

    private function buildFilteredDirectoryKpis(Builder $filteredQuery): array
    {
        $row = DB::query()
            ->fromSub($filteredQuery->toBase(), 'filtered_overview')
            ->selectRaw(
                'COUNT(*) as total_employees, '
                . 'COALESCE(SUM(CASE WHEN active_strikes_count >= ? THEN 1 ELSE 0 END), 0) as penalized_count, '
                . 'COALESCE(SUM(reimbursements_approved_total), 0) as reimbursements_approved_total, '
                . 'COALESCE(SUM(reimbursements_approved_count), 0) as reimbursements_approved_count, '
                . 'COALESCE(SUM(reimbursements_pending_count), 0) as reimbursements_pending_count, '
                . 'COALESCE(SUM(reimbursements_pending_total), 0) as reimbursements_pending_total, '
                . 'COALESCE(SUM(cash_advances_disbursed_total), 0) as cash_advances_disbursed_total, '
                . 'COALESCE(SUM(cash_advances_disbursed_count), 0) as cash_advances_disbursed_count, '
                . 'COALESCE(SUM(cash_advances_pending_total), 0) as cash_advances_pending_total, '
                . 'COALESCE(SUM(cash_advances_pending_count), 0) as cash_advances_pending_count, '
                . 'COALESCE(SUM(live_outstanding_balance), 0) as live_outstanding_balance, '
                . 'COALESCE(SUM(liquidations_approved_total), 0) as liquidations_approved_total, '
                . 'COALESCE(SUM(liquidations_approved_count), 0) as liquidations_approved_count, '
                . 'COALESCE(SUM(liquidations_pending_total), 0) as liquidations_pending_total, '
                . 'COALESCE(SUM(liquidations_pending_count), 0) as liquidations_pending_count, '
                . 'COALESCE(SUM(overdue_monetary_total), 0) as overdue_monetary_total',
                [PenaltyStrikeService::HOLD_THRESHOLD]
            )
            ->first();

        return [
            'total_employees' => (int) ($row->total_employees ?? 0),
            'penalized_count' => (int) ($row->penalized_count ?? 0),
            'reimbursements_approved_total' => round((float) ($row->reimbursements_approved_total ?? 0), 2),
            'reimbursements_approved_count' => (int) ($row->reimbursements_approved_count ?? 0),
            'reimbursements_pending_count' => (int) ($row->reimbursements_pending_count ?? 0),
            'reimbursements_pending_total' => round((float) ($row->reimbursements_pending_total ?? 0), 2),
            'cash_advances_disbursed_total' => round((float) ($row->cash_advances_disbursed_total ?? 0), 2),
            'cash_advances_disbursed_count' => (int) ($row->cash_advances_disbursed_count ?? 0),
            'cash_advances_pending_total' => round((float) ($row->cash_advances_pending_total ?? 0), 2),
            'cash_advances_pending_count' => (int) ($row->cash_advances_pending_count ?? 0),
            'live_outstanding_balance' => round((float) ($row->live_outstanding_balance ?? 0), 2),
            'liquidations_approved_total' => round((float) ($row->liquidations_approved_total ?? 0), 2),
            'liquidations_approved_count' => (int) ($row->liquidations_approved_count ?? 0),
            'liquidations_pending_total' => round((float) ($row->liquidations_pending_total ?? 0), 2),
            'liquidations_pending_count' => (int) ($row->liquidations_pending_count ?? 0),
            'overdue_monetary_total' => round((float) ($row->overdue_monetary_total ?? 0), 2),
        ];
    }

    private function buildReimbursementsSubquery(?string $periodStartStr, ?string $periodEndStr = null)
    {
        return $this->buildReimbursementsAggregate($periodStartStr, $periodEndStr)
            ->addSelect('user_id')
            ->groupBy('user_id');
    }

    private function buildReimbursementsAggregate(?string $periodStartStr, ?string $periodEndStr = null)
    {
        $approved = self::inClauseList(self::RMB_APPROVED_STATUSES);
        $pending = self::inClauseList(self::RMB_PENDING_STATUSES);
        $rejected = self::inClauseList(self::RMB_REJECTED_STATUSES);

        $q = DB::table('reimbursements')->selectRaw(
            "COALESCE(SUM(CASE WHEN status IN ({$approved}) THEN amount ELSE 0 END), 0) as approved_total, "
            . "SUM(CASE WHEN status IN ({$approved}) THEN 1 ELSE 0 END) as approved_count, "
            . "COALESCE(SUM(CASE WHEN status IN ({$pending}) THEN amount ELSE 0 END), 0) as pending_total, "
            . "SUM(CASE WHEN status IN ({$pending}) THEN 1 ELSE 0 END) as pending_count, "
            . "COALESCE(SUM(CASE WHEN status IN ({$rejected}) THEN amount ELSE 0 END), 0) as rejected_total, "
            . "SUM(CASE WHEN status IN ({$rejected}) THEN 1 ELSE 0 END) as rejected_count"
        );

        $this->applyDateBounds($q, $periodStartStr, $periodEndStr);

        return $q;
    }

    private function buildCashAdvancesPeriodSubquery(?string $periodStartStr, ?string $periodEndStr = null)
    {
        return $this->buildCashAdvancesPeriodAggregate($periodStartStr, $periodEndStr)
            ->addSelect('user_id')
            ->groupBy('user_id');
    }

    private function buildCashAdvancesPeriodAggregate(?string $periodStartStr, ?string $periodEndStr = null)
    {
        $released = self::inClauseList(self::CA_RELEASED_STATUSES);
        $pending = self::inClauseList(self::CA_PENDING_STATUSES);
        $pendingReview = self::inClauseList(['pending', 'revise']);
        $rejected = self::inClauseList(self::CA_REJECTED_STATUSES);

        $q = DB::table('cash_advances')->selectRaw(
            "COALESCE(SUM(CASE WHEN status IN ({$released}) THEN amount ELSE 0 END), 0) as disbursed_total, "
            . "SUM(CASE WHEN status IN ({$released}) THEN 1 ELSE 0 END) as disbursed_count, "
            . "COALESCE(SUM(CASE WHEN status = 'approved' THEN amount ELSE 0 END), 0) as approved_total, "
            . "SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) as approved_count, "
            . "COALESCE(SUM(CASE WHEN status IN ({$pendingReview}) THEN amount ELSE 0 END), 0) as pending_review_total, "
            . "SUM(CASE WHEN status IN ({$pendingReview}) THEN 1 ELSE 0 END) as pending_review_count, "
            . "COALESCE(SUM(CASE WHEN status IN ({$pending}) THEN amount ELSE 0 END), 0) as pending_total, "
            . "SUM(CASE WHEN status IN ({$pending}) THEN 1 ELSE 0 END) as pending_count, "
            . "COALESCE(SUM(CASE WHEN status IN ({$rejected}) THEN amount ELSE 0 END), 0) as rejected_total, "
            . "SUM(CASE WHEN status IN ({$rejected}) THEN 1 ELSE 0 END) as rejected_count"
        );

        $this->applyDateBounds($q, $periodStartStr, $periodEndStr);

        return $q;
    }

    private function buildCashAdvancesLiveSubquery()
    {
        return $this->buildCashAdvancesLiveAggregate()
            ->addSelect('user_id')
            ->groupBy('user_id');
    }

    private function buildCashAdvancesLiveAggregate()
    {
        $outstanding = self::inClauseList(self::CA_OUTSTANDING_STATUSES);

        return DB::table('cash_advances')->selectRaw(
            "COALESCE(SUM(CASE WHEN status IN ({$outstanding}) AND COALESCE(outstanding_balance, 0) > 0 THEN outstanding_balance ELSE 0 END), 0) as live_outstanding_balance, "
            . "SUM(CASE WHEN status IN ({$outstanding}) AND COALESCE(outstanding_balance, 0) > 0 THEN 1 ELSE 0 END) as active_unliquidated_count"
        );
    }

    private function buildLiquidationsSubquery(?string $periodStartStr, ?string $periodEndStr = null)
    {
        return $this->buildLiquidationsAggregate($periodStartStr, $periodEndStr)
            ->addSelect('user_id')
            ->groupBy('user_id');
    }

    private function buildLiquidationsAggregate(?string $periodStartStr, ?string $periodEndStr = null)
    {
        $approved = self::inClauseList(self::LIQ_APPROVED_STATUSES);
        $pending = self::inClauseList(self::LIQ_PENDING_STATUSES);
        $rejected = self::inClauseList(self::LIQ_REJECTED_STATUSES);

        $q = DB::table('liquidations')->selectRaw(
            "COALESCE(SUM(CASE WHEN status IN ({$approved}) THEN total_expense_amount ELSE 0 END), 0) as approved_total, "
            . "SUM(CASE WHEN status IN ({$approved}) THEN 1 ELSE 0 END) as approved_count, "
            . "COALESCE(SUM(CASE WHEN status IN ({$pending}) THEN total_expense_amount ELSE 0 END), 0) as pending_total, "
            . "SUM(CASE WHEN status IN ({$pending}) THEN 1 ELSE 0 END) as pending_count, "
            . "COALESCE(SUM(CASE WHEN status IN ({$rejected}) THEN total_expense_amount ELSE 0 END), 0) as rejected_total, "
            . "SUM(CASE WHEN status IN ({$rejected}) THEN 1 ELSE 0 END) as rejected_count"
        );

        $this->applyDateBounds($q, $periodStartStr, $periodEndStr);

        return $q;
    }

    private function applyDateBounds($query, ?string $startStr, ?string $endStr, string $column = 'created_at'): void
    {
        if ($startStr !== null) {
            $query->where($column, '>=', $startStr);
        }
        if ($endStr !== null) {
            $query->where($column, '<=', $endStr);
        }
    }

    private function buildStrikesSubquery()
    {
        return DB::table('penalty_strikes')
            ->selectRaw(
                "user_id, "
                . "SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as active_strikes_count, "
                . "COUNT(*) as total_strikes_count"
            )
            ->groupBy('user_id');
    }

    private function buildMonetaryPenaltiesSubquery()
    {
        $penSub = DB::table('penalties')
            ->selectRaw('cash_advance_id, COALESCE(SUM(penalty_amount), 0) as accrued_total, COUNT(*) as penalty_count')
            ->groupBy('cash_advance_id');

        $paySub = DB::table('penalty_payments')
            ->selectRaw('cash_advance_id, COALESCE(SUM(amount), 0) as paid_total')
            ->groupBy('cash_advance_id');

        return DB::table('cash_advances')
            ->joinSub($penSub, 'pen', 'pen.cash_advance_id', '=', 'cash_advances.id')
            ->leftJoinSub($paySub, 'pay', 'pay.cash_advance_id', '=', 'cash_advances.id')
            ->selectRaw(
                "cash_advances.user_id, "
                . "COALESCE(SUM(CASE WHEN pen.accrued_total - COALESCE(pay.paid_total, 0) > 0 THEN pen.accrued_total - COALESCE(pay.paid_total, 0) ELSE 0 END), 0) as overdue_monetary_total, "
                . "COALESCE(SUM(pen.penalty_count), 0) as overdue_monetary_count"
            )
            ->groupBy('cash_advances.user_id');
    }

    private function extractNumericEmployeeId(string $search): ?int
    {
        if (preg_match('/^(?:emp-?)?0*(\d+)$/i', $search, $matches)) {
            if (strlen($matches[1]) > 18) {
                return null;
            }
            $num = (int) $matches[1];
            return $num > 0 ? $num : null;
        }

        return null;
    }

    private static function inClauseList(array $statuses): string
    {
        return implode(', ', array_map(fn (string $s) => "'" . str_replace("'", "''", $s) . "'", $statuses));
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
