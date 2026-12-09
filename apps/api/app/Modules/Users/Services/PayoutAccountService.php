<?php

namespace App\Modules\Users\Services;

use App\Modules\AuditLogs\Services\AuditLogService;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\UserPayoutAccount;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class PayoutAccountService
{
    public function listForUser(User $user): Collection
    {
        return UserPayoutAccount::query()
            ->where('user_id', $user->id)
            ->orderByDesc('is_default')
            ->orderByDesc('id')
            ->get();
    }

    public function createForUser(User $user, array $validated, ?string $ipAddress): UserPayoutAccount
    {
        $accountNumber = trim((string) $validated['account_number']);
        $last4 = $this->extractLast4($accountNumber);
        $isDefault = (bool) ($validated['is_default'] ?? false);

        return DB::transaction(function () use ($user, $validated, $accountNumber, $last4, $isDefault, $ipAddress) {
            if ($isDefault) {
                UserPayoutAccount::query()
                    ->where('user_id', $user->id)
                    ->where('is_default', true)
                    ->update(['is_default' => false]);
            }

            $account = UserPayoutAccount::create([
                'user_id' => $user->id,
                'channel_type' => $validated['channel_type'],
                'provider_name' => trim((string) $validated['provider_name']),
                'account_name' => trim((string) $validated['account_name']),
                'account_number_encrypted' => $accountNumber,
                'account_last4' => $last4,
                'is_default' => $isDefault,
            ]);

            AuditLogService::log(
                $user->id,
                $user->role ?? 'employee',
                'PAYOUT_ACCOUNT_SAVED',
                'user_payout_account',
                $account->id,
                null,
                $this->auditSnapshot($account),
                $ipAddress
            );

            return $account->fresh();
        });
    }

    public function setDefault(User $user, int $id, ?string $ipAddress): UserPayoutAccount
    {
        $account = UserPayoutAccount::findOrFail($id);

        if ((int) $account->user_id !== (int) $user->id) {
            throw new AuthorizationException('You are not authorized to modify this payout account.');
        }

        return DB::transaction(function () use ($user, $account, $ipAddress) {
            $beforeState = $this->auditSnapshot($account);

            UserPayoutAccount::query()
                ->where('user_id', $user->id)
                ->where('id', '!=', $account->id)
                ->where('is_default', true)
                ->update(['is_default' => false]);

            $account->update(['is_default' => true]);
            $fresh = $account->fresh();

            AuditLogService::log(
                $user->id,
                $user->role ?? 'employee',
                'PAYOUT_ACCOUNT_SAVED',
                'user_payout_account',
                $fresh->id,
                $beforeState,
                $this->auditSnapshot($fresh),
                $ipAddress
            );

            return $fresh;
        });
    }

    public function deleteForUser(User $user, int $id, ?string $ipAddress): void
    {
        $account = UserPayoutAccount::findOrFail($id);

        if ((int) $account->user_id !== (int) $user->id) {
            throw new AuthorizationException('You are not authorized to delete this payout account.');
        }

        DB::transaction(function () use ($user, $account, $ipAddress) {
            $beforeState = $this->auditSnapshot($account);

            $account->delete();

            AuditLogService::log(
                $user->id,
                $user->role ?? 'employee',
                'PAYOUT_ACCOUNT_DELETED',
                'user_payout_account',
                $account->id,
                $beforeState,
                null,
                $ipAddress
            );
        });
    }

    private function extractLast4(string $accountNumber): string
    {
        $digitsOnly = preg_replace('/\D+/', '', $accountNumber);
        if (strlen($digitsOnly) >= 4) {
            return substr($digitsOnly, -4);
        }

        $compact = preg_replace('/[^A-Za-z0-9]/', '', $accountNumber);
        return substr($compact, -4);
    }

    /**
     * Redacted audit payload — never exposes plaintext account_number or ciphertext.
     *
     * @return array<string, mixed>
     */
    private function auditSnapshot(UserPayoutAccount $account): array
    {
        return [
            'channel_type' => $account->channel_type,
            'provider_name' => $account->provider_name,
            'account_name' => $account->account_name,
            'account_last4' => $account->account_last4,
            'is_default' => (bool) $account->is_default,
        ];
    }
}
