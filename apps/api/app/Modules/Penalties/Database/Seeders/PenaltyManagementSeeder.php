<?php

namespace App\Modules\Penalties\Database\Seeders;

use App\Modules\AuditLogs\Services\AuditLogService;
use App\Modules\Penalties\Models\PenaltyStrike;
use App\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Seeds realistic unsigned-payout penalty strikes across standing tiers
 * (Penalized with 2 active strikes, Penalized with 1 active strike + auto-cleared history,
 * and Clear with auto-cleared strikes) for testing the Penalty Management module.
 *
 * Run via Docker:
 *   docker exec serms_php php artisan db:seed --class=PenaltyManagementSeeder
 */
class PenaltyManagementSeeder extends Seeder
{
    public const ADMIN_EMAIL = 'sum@sbsi.com';
    public const PENALIZED_MULTI_EMAIL = 'employee@example.com';
    public const PENALIZED_SINGLE_EMAIL = 'sales.employee1@sbsi.com';
    public const MIXED_HISTORY_EMAIL = 'slosinada@gmail.com';
    public const RESOLVED_EMAIL = 'admin@example.com';

    public function run(): void
    {
        $admin = User::firstOrCreate(
            ['email' => self::ADMIN_EMAIL],
            ['name' => 'Summer Love', 'role' => 'admin', 'department' => 'Accounting']
        );

        $penalizedMulti = User::firstOrCreate(
            ['email' => self::PENALIZED_MULTI_EMAIL],
            ['name' => 'Jane Doe', 'role' => 'employee', 'department' => 'Operations']
        );

        $penalizedSingle = User::firstOrCreate(
            ['email' => self::PENALIZED_SINGLE_EMAIL],
            ['name' => 'John Smith', 'role' => 'employee', 'department' => 'Sales & Marketing']
        );

        $mixedUser = User::firstOrCreate(
            ['email' => self::MIXED_HISTORY_EMAIL],
            ['name' => 'Jasmine Aninion', 'role' => 'employee', 'department' => 'Service']
        );

        $resolvedUser = User::firstOrCreate(
            ['email' => self::RESOLVED_EMAIL],
            ['name' => 'System Administrator', 'role' => 'employee', 'department' => 'IT']
        );

        // 1. Penalized (2 active unsigned payout strikes)
        $this->seedStrike($penalizedMulti, [
            'cycle_number' => 1,
            'source_module' => 'cash_advance',
            'source_id' => 9101,
            'source_reference' => 'CA-SEED-9101',
            'trigger_type' => 'ca_unsigned_overdue',
            'reason' => 'Cash Advance CA-SEED-9101 remained unsigned 5 days after disbursement (limit: 3 days).',
            'status' => 'active',
            'created_at' => Carbon::now()->subDays(12),
        ], $admin);

        $this->seedStrike($penalizedMulti, [
            'cycle_number' => 1,
            'source_module' => 'reimbursement',
            'source_id' => 9103,
            'source_reference' => 'RMB-SEED-9103',
            'trigger_type' => 'rmb_unsigned_overdue',
            'reason' => 'Reimbursement RMB-SEED-9103 payout remained unsigned 4 days after being granted (limit: 3 days).',
            'status' => 'active',
            'created_at' => Carbon::now()->subDays(3),
        ], $admin);

        // 2. Penalized (1 active unsigned payout strike)
        $this->seedStrike($penalizedSingle, [
            'cycle_number' => 1,
            'source_module' => 'cash_advance',
            'source_id' => 9201,
            'source_reference' => 'CA-SEED-9201',
            'trigger_type' => 'ca_unsigned_overdue',
            'reason' => 'Cash Advance CA-SEED-9201 remained unsigned 6 days after disbursement (limit: 3 days).',
            'status' => 'active',
            'created_at' => Carbon::now()->subDays(14),
        ], $admin);

        // 3. Penalized (1 active + 1 auto-cleared) — tests per-item auto-clear history alongside active hold
        $this->seedStrike($mixedUser, [
            'cycle_number' => 1,
            'source_module' => 'cash_advance',
            'source_id' => 9301,
            'source_reference' => 'CA-SEED-9301',
            'trigger_type' => 'ca_unsigned_overdue',
            'reason' => 'Cash Advance CA-SEED-9301 remained unsigned 4 days after disbursement (limit: 3 days).',
            'status' => 'active',
            'created_at' => Carbon::now()->subDays(7),
        ], $admin);

        $this->seedStrike($mixedUser, [
            'cycle_number' => 1,
            'source_module' => 'reimbursement',
            'source_id' => 9303,
            'source_reference' => 'RMB-SEED-9303',
            'trigger_type' => 'rmb_unsigned_overdue',
            'reason' => 'Reimbursement RMB-SEED-9303 payout remained unsigned 4 days after being granted (limit: 3 days).',
            'status' => 'reset',
            'resolved_by_id' => $mixedUser->id,
            'resolved_at' => Carbon::now()->subDays(2),
            'resolution_note' => 'Automatically cleared after employee signed and acknowledged RMB-SEED-9303.',
            'created_at' => Carbon::now()->subDays(10),
        ], $admin);

        // 4. Clear (0 active, all past strikes auto-cleared upon signature)
        foreach ([
            ['id' => 9401, 'module' => 'cash_advance', 'ref' => 'CA-SEED-9401', 'trigger' => 'ca_unsigned_overdue', 'days' => 25],
            ['id' => 9403, 'module' => 'reimbursement', 'ref' => 'RMB-SEED-9403', 'trigger' => 'rmb_unsigned_overdue', 'days' => 15],
        ] as $item) {
            $this->seedStrike($resolvedUser, [
                'cycle_number' => 1,
                'source_module' => $item['module'],
                'source_id' => $item['id'],
                'source_reference' => $item['ref'],
                'trigger_type' => $item['trigger'],
                'reason' => "Seeded unsigned payout strike for {$item['ref']} (auto-cleared on signature).",
                'status' => 'reset',
                'resolved_by_id' => $resolvedUser->id,
                'resolved_at' => Carbon::now()->subDays(5),
                'resolution_note' => "Automatically cleared after employee signed and acknowledged {$item['ref']}.",
                'created_at' => Carbon::now()->subDays($item['days']),
            ], $admin);
        }

        $this->command?->info('Seeded penalty management test data (penalized multi, penalized single, mixed auto-cleared, clear).');
    }

    private function seedStrike(User $user, array $data, User $actor): PenaltyStrike
    {
        $existing = PenaltyStrike::where('user_id', $user->id)
            ->where('cycle_number', $data['cycle_number'])
            ->where('source_module', $data['source_module'])
            ->where('source_id', $data['source_id'])
            ->where('trigger_type', $data['trigger_type'])
            ->first();

        if ($existing) {
            return $existing;
        }

        return DB::transaction(function () use ($user, $data, $actor) {
            $createdAt = $data['created_at'] ?? Carbon::now();
            unset($data['created_at']);

            $strike = PenaltyStrike::create(array_merge([
                'user_id' => $user->id,
                'issued_by_id' => null,
                'issued_by_name' => 'System',
            ], $data));

            $strike->forceFill(['created_at' => $createdAt])->save();

            AuditLogService::log(
                actorId: (int) $actor->id,
                actorRole: (string) ($actor->role ?? 'admin'),
                actionType: 'SEED_PENALTY_STRIKE',
                entityType: 'penalty_strike',
                entityId: (int) $strike->id,
                beforeState: null,
                afterState: $strike->fresh()->toArray()
            );

            return $strike;
        });
    }
}
