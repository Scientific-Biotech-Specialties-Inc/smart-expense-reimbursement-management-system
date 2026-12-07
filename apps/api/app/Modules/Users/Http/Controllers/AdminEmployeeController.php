<?php

namespace App\Modules\Users\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Shared\Services\EmployeeOverviewService;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminEmployeeController extends Controller
{
    public function __construct(
        private readonly EmployeeOverviewService $overviewService
    ) {}

    private function authorizeAdmin(User $user): ?JsonResponse
    {
        if (!$user->hasAdminPrivileges()) {
            return response()->json([
                'message' => 'Forbidden. Administrator privileges required.',
            ], 403);
        }

        return null;
    }

    public function index(Request $request): JsonResponse
    {
        if ($forbidden = $this->authorizeAdmin($request->user())) {
            return $forbidden;
        }

        $validated = $request->validate([
            'search' => 'nullable|string|max:100',
            'standing' => 'nullable|in:all,clear,warning,penalized,pending_appeal',
            'department' => 'nullable|string|max:100',
            'period' => 'nullable|in:all,month,quarter,year',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
            'sort_by' => 'nullable|in:name,reimbursements_approved_total,cash_advances_disbursed_total,live_outstanding_balance,liquidations_approved_total,standing,user_id',
            'sort_dir' => 'nullable|in:asc,desc',
        ]);

        $overview = $this->overviewService->getDirectoryOverview(
            search: $validated['search'] ?? null,
            standing: (string) ($validated['standing'] ?? 'all'),
            department: (string) ($validated['department'] ?? 'all'),
            period: (string) ($validated['period'] ?? 'all'),
            page: (int) ($validated['page'] ?? 1),
            perPage: (int) ($validated['per_page'] ?? 10),
            sortBy: $validated['sort_by'] ?? null,
            sortDir: (string) ($validated['sort_dir'] ?? 'asc')
        );

        return response()->json([
            'data' => $overview,
            'meta' => $overview['pagination'],
        ]);
    }

    public function show(Request $request, int $userId): JsonResponse
    {
        if ($forbidden = $this->authorizeAdmin($request->user())) {
            return $forbidden;
        }

        $validated = $request->validate([
            'period' => 'nullable|in:all,month,quarter,year',
        ]);

        try {
            $detail = $this->overviewService->getEmployeeDetail(
                userId: $userId,
                period: (string) ($validated['period'] ?? 'all')
            );

            return response()->json([
                'data' => $detail,
            ]);
        } catch (ModelNotFoundException) {
            return response()->json([
                'message' => 'Employee not found.',
            ], 404);
        }
    }
}
