<?php

namespace App\Modules\Penalties\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Penalties\Services\PenaltyStrikeService;
use App\Modules\Users\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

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

    public function submitAppeal(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'explanation' => 'required|string|min:10|max:2000',
            'letter_file' => 'required|file|mimes:pdf,jpg,jpeg,png|max:2048',
        ]);

        try {
            $appeal = $this->strikeService->submitAppeal(
                $request->user(),
                $validated['explanation'],
                $request->file('letter_file')
            );

            return response()->json([
                'message' => 'Appeal submitted successfully.',
                'data' => $appeal,
            ], 201);
        } catch (ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    public function adminOverview(Request $request): JsonResponse
    {
        if ($forbidden = $this->authorizeAdmin($request->user())) {
            return $forbidden;
        }

        $validated = $request->validate([
            'standing' => 'nullable|in:all,pending_appeal,penalized,warning,clear',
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
            'module' => 'nullable|in:all,cash_advance,liquidation,reimbursement',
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

    public function reviewAppeal(Request $request, int $id): JsonResponse
    {
        if ($forbidden = $this->authorizeAdmin($request->user())) {
            return $forbidden;
        }

        $validated = $request->validate([
            'decision' => 'required|in:approve,reject',
            'comment' => 'nullable|string|max:2000',
        ]);

        try {
            $appeal = $this->strikeService->reviewAppeal(
                $request->user(),
                $id,
                $validated['decision'],
                $validated['comment'] ?? null
            );

            return response()->json([
                'message' => $validated['decision'] === 'approve'
                    ? 'Appeal approved and active strikes reset to 0/3.'
                    : 'Appeal rejected.',
                'data' => $appeal,
            ]);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }
}
