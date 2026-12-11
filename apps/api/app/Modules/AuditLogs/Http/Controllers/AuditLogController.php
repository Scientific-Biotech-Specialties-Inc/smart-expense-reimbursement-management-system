<?php

namespace App\Modules\AuditLogs\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\AuditLogs\Models\AuditLog;
use App\Modules\AuditLogs\Services\AuditLogService;
use App\Modules\Users\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AuditLogController extends Controller
{
    /**
     * Admin + Finance/Accounting access.
     *
     * SERMS middleware syncs Accounting-department users to local role "admin"
     * (is_admin) with fallback serms.*.manage gates; other finance users gain
     * access via auth-module Redis permissions. Role-string check mirrors
     * ReportController's precedent.
     */
    private function canViewAudit(User $user): bool
    {
        if ($user->is_admin) {
            return true;
        }

        if (in_array(strtolower((string) $user->role), ['admin', 'superadmin', 'finance', 'accounting'], true)) {
            return true;
        }

        return $user->can('serms.reimbursements.manage')
            || $user->can('serms.cash_advances.manage')
            || $user->can('serms.liquidations.manage');
    }

    private function forbidUnlessCanViewAudit(Request $request): ?\Illuminate\Http\JsonResponse
    {
        $user = $request->user();

        if (!$user || !$this->canViewAudit($user)) {
            return response()->json(['message' => 'Forbidden. Audit logs are restricted to administrators and finance/accounting.'], 403);
        }

        return null;
    }

    /**
     * Owner (request submitter) per entity, resolved in SQL across the three
     * request tables so employee filtering stays a database query.
     */
    private function ownersSubquery()
    {
        return DB::table('reimbursements')
            ->selectRaw("id AS entity_id, 'reimbursement' AS entity_type, user_id AS owner_id")
            ->unionAll(
                DB::table('cash_advances')
                    ->selectRaw("id AS entity_id, 'cash_advance' AS entity_type, user_id AS owner_id")
            )
            ->unionAll(
                DB::table('liquidations')
                    ->selectRaw("id AS entity_id, 'liquidation' AS entity_type, user_id AS owner_id")
            );
    }

    private function filteredQuery(Request $request)
    {
        $query = AuditLog::query()
            ->with('actor')
            ->leftJoinSub($this->ownersSubquery(), 'owners', function ($join) {
                $join->on('owners.entity_type', '=', 'audit_logs.entity_type')
                    ->on('owners.entity_id', '=', 'audit_logs.entity_id');
            })
            ->leftJoin('users AS owners_u', 'owners_u.id', '=', 'owners.owner_id')
            ->select('audit_logs.*', 'owners.owner_id AS owner_id', 'owners_u.name AS owner_name');

        $direction = $request->query('sort') === 'oldest' ? 'asc' : 'desc';
        $query->orderBy('audit_logs.created_at', $direction)
            ->orderBy('audit_logs.id', $direction);

        if ($employeeId = $request->query('employee_id')) {
            $query->where('owners.owner_id', (int) $employeeId);
        }

        if ($entityType = $request->query('entity_type')) {
            $query->where('audit_logs.entity_type', $entityType);
        }

        if ($actionType = $request->query('action_type')) {
            $query->where('audit_logs.action_type', $actionType);
        }

        if ($from = $request->query('from')) {
            $query->whereDate('audit_logs.created_at', '>=', $from);
        }

        if ($to = $request->query('to')) {
            $query->whereDate('audit_logs.created_at', '<=', $to);
        }

        if ($search = trim((string) $request->query('search', ''))) {
            $like = '%' . $search . '%';
            $query->where(function ($q) use ($like) {
                $q->where('audit_logs.action_type', 'like', $like)
                    ->orWhere('audit_logs.entity_type', 'like', $like)
                    ->orWhere('owners_u.name', 'like', $like);
            });
        }

        return $query;
    }

    private function formatRow(AuditLog $log): array
    {
        // Viewers are admins/finance, so IP exposure matches canManage=true.
        $entry = AuditLogService::formatLogEntry($log, true);

        return array_merge($entry, [
            'owner_id' => $log->getAttribute('owner_id') !== null ? (int) $log->getAttribute('owner_id') : null,
            'owner_name' => $log->getAttribute('owner_name'),
            'actor_id' => (int) $log->actor_id,
            'entity_type' => $log->entity_type,
            'entity_id' => (int) $log->entity_id,
        ]);
    }

    public function index(Request $request)
    {
        if ($forbidden = $this->forbidUnlessCanViewAudit($request)) {
            return $forbidden;
        }

        $perPage = min(max((int) $request->query('per_page', 25), 1), 100);
        $paginator = $this->filteredQuery($request)->paginate($perPage);
        $paginator->setCollection($paginator->getCollection()->map(fn (AuditLog $log) => $this->formatRow($log)));

        return response()->json($paginator);
    }

    public function employees(Request $request)
    {
        if ($forbidden = $this->forbidUnlessCanViewAudit($request)) {
            return $forbidden;
        }

        $employees = DB::query()
            ->fromSub($this->ownersSubquery(), 'owners')
            ->join('users', 'users.id', '=', 'owners.owner_id')
            ->select('users.id', 'users.name')
            ->distinct()
            ->orderBy('users.name')
            ->get()
            ->map(fn ($row) => ['id' => (int) $row->id, 'name' => $row->name]);

        return response()->json([
            'data' => $employees,
            'action_types' => AuditLog::query()->distinct()->orderBy('action_type')->pluck('action_type'),
        ]);
    }

    public function export(Request $request)
    {
        if ($forbidden = $this->forbidUnlessCanViewAudit($request)) {
            return $forbidden;
        }

        $user = $request->user();

        try {
            $rows = $this->filteredQuery($request)->get()
                ->map(fn (AuditLog $log) => $this->formatRow($log));

            AuditLogService::log(
                actorId: $user->id,
                actorRole: (string) $user->role,
                actionType: 'REPORT_EXPORTED',
                entityType: 'audit_log',
                entityId: 0,
                beforeState: null,
                afterState: [
                    'format' => 'csv',
                    'filters' => $request->only(['employee_id', 'entity_type', 'action_type', 'from', 'to', 'search']),
                    'exported_at' => now()->toIso8601String(),
                ],
                ipAddress: $request->ip(),
            );

            return response()->streamDownload(function () use ($rows) {
                $out = fopen('php://output', 'w');
                fputcsv($out, ['Date', 'Employee', 'Actor', 'Actor Role', 'Domain', 'Reference', 'Action', 'IP Address', 'Comment']);
                foreach ($rows as $row) {
                    fputcsv($out, [
                        $row['created_at'],
                        $row['owner_name'] ?? '',
                        $row['actor_name'],
                        $row['actor_role'],
                        $row['domain_label'],
                        $row['entity_id'],
                        $row['action_type'],
                        $row['ip_address'] ?? '',
                        $row['comment'] ?? '',
                    ]);
                }
                fclose($out);
            }, 'audit-log.csv', ['Content-Type' => 'text/csv']);
        } catch (\Throwable $e) {
            Log::error('Audit log CSV export failed.', ['error' => $e->getMessage(), 'actor_id' => $user->id]);
            throw $e;
        }
    }
}
