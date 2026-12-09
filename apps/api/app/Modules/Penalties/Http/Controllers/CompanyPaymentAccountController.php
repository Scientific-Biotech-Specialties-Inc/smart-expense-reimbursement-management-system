<?php

namespace App\Modules\Penalties\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\AuditLogs\Services\AuditLogService;
use App\Modules\Penalties\Http\Requests\UpsertCompanyPaymentAccountRequest;
use App\Modules\Penalties\Models\CompanyPaymentAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CompanyPaymentAccountController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => CompanyPaymentAccount::active()->get(),
        ]);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        if (!$request->user()->hasAdminPrivileges()) {
            return response()->json(['message' => 'Forbidden. Administrator privileges required.'], 403);
        }

        return response()->json([
            'data' => CompanyPaymentAccount::orderBy('sort_order')->orderBy('id')->get(),
        ]);
    }

    public function store(UpsertCompanyPaymentAccountRequest $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validated();

        $account = DB::transaction(function () use ($user, $data, $request) {
            $created = CompanyPaymentAccount::create([
                'channel_type' => $data['channel_type'],
                'provider_name' => trim($data['provider_name']),
                'account_name' => trim($data['account_name']),
                'account_number' => trim($data['account_number']),
                'instructions' => $data['instructions'] ?? null,
                'is_active' => $data['is_active'] ?? true,
                'sort_order' => $data['sort_order'] ?? 0,
                'updated_by' => $user->id,
            ]);

            AuditLogService::log(
                actorId: (int) $user->id,
                actorRole: (string) ($user->role ?? 'admin'),
                actionType: 'COMPANY_PAYMENT_ACCOUNT_UPDATED',
                entityType: 'company_payment_account',
                entityId: (int) $created->id,
                beforeState: null,
                afterState: $created->toArray(),
                ipAddress: (string) $request->ip()
            );

            return $created;
        });

        return response()->json([
            'message' => 'Company payment account created.',
            'data' => $account,
        ], 201);
    }

    public function update(UpsertCompanyPaymentAccountRequest $request, int $id): JsonResponse
    {
        $user = $request->user();
        $data = $request->validated();

        $account = DB::transaction(function () use ($id, $user, $data, $request) {
            $record = CompanyPaymentAccount::where('id', $id)->lockForUpdate()->firstOrFail();
            $before = $record->toArray();

            $record->update([
                'channel_type' => $data['channel_type'],
                'provider_name' => trim($data['provider_name']),
                'account_name' => trim($data['account_name']),
                'account_number' => trim($data['account_number']),
                'instructions' => $data['instructions'] ?? null,
                'is_active' => $data['is_active'] ?? $record->is_active,
                'sort_order' => $data['sort_order'] ?? $record->sort_order,
                'updated_by' => $user->id,
            ]);

            AuditLogService::log(
                actorId: (int) $user->id,
                actorRole: (string) ($user->role ?? 'admin'),
                actionType: 'COMPANY_PAYMENT_ACCOUNT_UPDATED',
                entityType: 'company_payment_account',
                entityId: (int) $record->id,
                beforeState: $before,
                afterState: $record->fresh()->toArray(),
                ipAddress: (string) $request->ip()
            );

            return $record->fresh();
        });

        return response()->json([
            'message' => 'Company payment account updated.',
            'data' => $account,
        ]);
    }
}
