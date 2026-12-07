<?php

namespace App\Modules\Users\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Shared\Services\EmployeeOverviewService;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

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

    private function validatePeriodParams(Request $request, array $extraRules = []): array
    {
        $validated = $request->validate(array_merge([
            'period' => 'nullable|in:all,month,quarter,year,custom',
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => 'nullable|date_format:Y-m-d',
        ], $extraRules));

        $dateFrom = $validated['date_from'] ?? null;
        $dateTo = $validated['date_to'] ?? null;
        if ($dateFrom !== null && $dateTo !== null && $dateFrom > $dateTo) {
            throw ValidationException::withMessages([
                'date_to' => ['The end date must be on or after the start date.'],
            ]);
        }

        return $validated;
    }

    public function index(Request $request): JsonResponse
    {
        if ($forbidden = $this->authorizeAdmin($request->user())) {
            return $forbidden;
        }

        $validated = $this->validatePeriodParams($request, [
            'search' => 'nullable|string|max:100',
            'standing' => 'nullable|in:all,clear,warning,penalized,pending_appeal',
            'department' => 'nullable|string|max:100',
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
            sortDir: (string) ($validated['sort_dir'] ?? 'asc'),
            dateFrom: $validated['date_from'] ?? null,
            dateTo: $validated['date_to'] ?? null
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

        $validated = $this->validatePeriodParams($request);

        try {
            $detail = $this->overviewService->getEmployeeDetail(
                userId: $userId,
                period: (string) ($validated['period'] ?? 'all'),
                dateFrom: $validated['date_from'] ?? null,
                dateTo: $validated['date_to'] ?? null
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
