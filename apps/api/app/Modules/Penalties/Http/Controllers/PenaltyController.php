<?php

namespace App\Modules\Penalties\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Penalties\Services\PenaltyStrikeService;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PenaltyController extends Controller
{
    public function __construct(
        private readonly PenaltyStrikeService $strikeService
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

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->strikeService->getEmployeeSummary($request->user()),
        ]);
    }

    public function myStrikeAuditTrail(Request $request, int $id): JsonResponse
    {
        return response()->json([
            'data' => $this->strikeService->getMyStrikeAuditTrail($request->user(), $id),
        ]);
    }

    public function adminOverview(Request $request): JsonResponse
    {
        if ($forbidden = $this->authorizeAdmin($request->user())) {
            return $forbidden;
        }

        $validated = $request->validate([
            'standing' => 'nullable|in:all,penalized,clear',
            'search' => 'nullable|string|max:100',
        ]);

        $standing = (string) ($validated['standing'] ?? 'all');
        $search = $validated['search'] ?? null;

        return response()->json([
            'data' => $this->strikeService->getAdminOverview($search, $standing),
        ]);
    }

    public function adminStrikes(Request $request): JsonResponse
    {
        if ($forbidden = $this->authorizeAdmin($request->user())) {
            return $forbidden;
        }

        $validated = $request->validate([
            'status' => 'nullable|in:all,active,waived,reset',
            'module' => 'nullable|in:all,cash_advance,reimbursement',
            'search' => 'nullable|string|max:100',
        ]);

        $strikes = $this->strikeService->getAdminStrikes(
            $validated['status'] ?? null,
            $validated['module'] ?? null,
            $validated['search'] ?? null
        );

        return response()->json([
            'data' => $strikes,
        ]);
    }

    public function adminUserDetail(Request $request, int $userId): JsonResponse
    {
        if ($forbidden = $this->authorizeAdmin($request->user())) {
            return $forbidden;
        }

        return response()->json([
            'data' => $this->strikeService->getAdminEmployeeDetail($userId),
        ]);
    }
}
