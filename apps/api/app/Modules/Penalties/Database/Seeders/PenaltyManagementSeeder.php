<?php

namespace App\Modules\Penalties\Database\Seeders;

use App\Modules\AuditLogs\Services\AuditLogService;
use App\Modules\Penalties\Models\PenaltyAppeal;
use App\Modules\Penalties\Models\PenaltyStrike;
use App\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Seeds realistic penalty strikes and compliance appeals across all standing tiers
 * (Penalized + Pending Appeal, Penalized without Appeal, Warning + Waived history,
 * and Clear with Resolved Cycle) for testing the Penalty Management module.
 *
 * Run via Docker:
 *   docker exec serms_php php artisan db:seed --class=PenaltyManagementSeeder
 */
class PenaltyManagementSeeder extends Seeder
{
    public const ADMIN_EMAIL = 'sum@sbsi.com';
    public const PENALIZED_APPEAL_EMAIL = 'employee@example.com';
    public const PENALIZED_NO_APPEAL_EMAIL = 'sales.employee1@sbsi.com';
    public const WARNING_EMAIL = 'slosinada@gmail.com';
    public const RESOLVED_EMAIL = 'admin@example.com';

    public function run(): void
    {
        $admin = User::firstOrCreate(
            ['email' => self::ADMIN_EMAIL],
            ['name' => 'Summer Love', 'role' => 'admin', 'department' => 'Accounting']
        );

        $penalizedWithAppeal = User::firstOrCreate(
            ['email' => self::PENALIZED_APPEAL_EMAIL],
            ['name' => 'Jane Doe', 'role' => 'employee', 'department' => 'Operations']
        );

        $penalizedNoAppeal = User::firstOrCreate(
            ['email' => self::PENALIZED_NO_APPEAL_EMAIL],
            ['name' => 'John Smith', 'role' => 'employee', 'department' => 'Sales & Marketing']
        );

        $warningUser = User::firstOrCreate(
            ['email' => self::WARNING_EMAIL],
            ['name' => 'Jasmine Aninion', 'role' => 'employee', 'department' => 'Service']
        );

        $resolvedUser = User::firstOrCreate(
            ['email' => self::RESOLVED_EMAIL],
            ['name' => 'System Administrator', 'role' => 'employee', 'department' => 'IT']
        );

        $letterMeta = $this->ensureSampleAppealLetter('penalties/appeals/seed-compliance-appeal-letter.pdf');

        // 1. Penalized (3/3 active) + Pending Appeal — tests Approve / Reject Appeal
        $this->seedStrike($penalizedWithAppeal, [
            'cycle_number' => 1,
            'source_module' => 'cash_advance',
            'source_id' => 9101,
            'source_reference' => 'CA-SEED-9101',
            'trigger_type' => 'ca_unsigned_overdue',
            'reason' => 'Cash Advance CA-SEED-9101 remained unsigned 5 days after disbursement (limit: 3 days).',
            'status' => 'active',
            'created_at' => Carbon::now()->subDays(12),
        ], $admin);

        $this->seedStrike($penalizedWithAppeal, [
            'cycle_number' => 1,
            'source_module' => 'cash_advance',
            'source_id' => 9102,
            'source_reference' => 'CA-SEED-9102',
            'trigger_type' => 'liquidation_overdue',
            'reason' => 'Liquidation for Cash Advance CA-SEED-9102 is overdue with outstanding balance.',
            'status' => 'active',
            'created_at' => Carbon::now()->subDays(8),
        ], $admin);

        $this->seedStrike($penalizedWithAppeal, [
            'cycle_number' => 1,
            'source_module' => 'reimbursement',
            'source_id' => 9103,
            'source_reference' => 'RMB-SEED-9103',
            'trigger_type' => 'rmb_unsigned_overdue',
            'reason' => 'Reimbursement RMB-SEED-9103 payout remained unsigned 4 days after being granted (limit: 3 days).',
            'status' => 'active',
            'created_at' => Carbon::now()->subDays(3),
        ], $admin);

        $this->seedAppeal($penalizedWithAppeal, [
            'cycle_number' => 1,
            'explanation' => 'I was on an extended provincial client deployment with limited internet access and could not acknowledge the disbursements and submit liquidation receipts before the cutoff. All pending receipts have now been uploaded and verified.',
            'letter_file_path' => $letterMeta['path'],
            'letter_file_name' => 'Compliance_Appeal_Letter_Jane_Doe.pdf',
            'letter_mime_type' => 'application/pdf',
            'letter_file_hash' => $letterMeta['hash'],
            'status' => 'pending',
            'created_at' => Carbon::now()->subDay(),
        ], $admin);

        // 2. Penalized (3/3 active) WITHOUT appeal — tests Reset Strikes / Waive Strike
        $this->seedStrike($penalizedNoAppeal, [
            'cycle_number' => 1,
            'source_module' => 'cash_advance',
            'source_id' => 9201,
            'source_reference' => 'CA-SEED-9201',
            'trigger_type' => 'ca_unsigned_overdue',
            'reason' => 'Cash Advance CA-SEED-9201 remained unsigned 6 days after disbursement (limit: 3 days).',
            'status' => 'active',
            'created_at' => Carbon::now()->subDays(14),
        ], $admin);

        $this->seedStrike($penalizedNoAppeal, [
            'cycle_number' => 1,
            'source_module' => 'cash_advance',
            'source_id' => 9202,
            'source_reference' => 'CA-SEED-9202',
            'trigger_type' => 'liquidation_overdue',
            'reason' => 'Liquidation for Cash Advance CA-SEED-9202 is overdue with outstanding balance.',
            'status' => 'active',
            'created_at' => Carbon::now()->subDays(9),
        ], $admin);

        $this->seedStrike($penalizedNoAppeal, [
            'cycle_number' => 1,
            'source_module' => 'reimbursement',
            'source_id' => 9203,
            'source_reference' => 'RMB-SEED-9203',
            'trigger_type' => 'rmb_unsigned_overdue',
            'reason' => 'Reimbursement RMB-SEED-9203 payout remained unsigned 5 days after being granted (limit: 3 days).',
            'status' => 'active',
            'created_at' => Carbon::now()->subDays(2),
        ], $admin);

        // 3. Warning (2/3 active + 1 waived) — tests Warning standing & Waive Strike
        $this->seedStrike($warningUser, [
            'cycle_number' => 1,
            'source_module' => 'cash_advance',
            'source_id' => 9301,
            'source_reference' => 'CA-SEED-9301',
            'trigger_type' => 'ca_unsigned_overdue',
            'reason' => 'Cash Advance CA-SEED-9301 remained unsigned 4 days after disbursement (limit: 3 days).',
            'status' => 'active',
            'created_at' => Carbon::now()->subDays(7),
        ], $admin);

        $this->seedStrike($warningUser, [
            'cycle_number' => 1,
            'source_module' => 'liquidation',
            'source_id' => 9302,
            'source_reference' => 'CA-SEED-9302',
            'trigger_type' => 'liquidation_overdue',
            'reason' => 'Liquidation for Cash Advance CA-SEED-9302 is overdue with outstanding balance.',
            'status' => 'active',
            'created_at' => Carbon::now()->subDays(4),
        ], $admin);

        $this->seedStrike($warningUser, [
            'cycle_number' => 1,
            'source_module' => 'reimbursement',
            'source_id' => 9303,
            'source_reference' => 'RMB-SEED-9303',
            'trigger_type' => 'rmb_unsigned_overdue',
            'reason' => 'Reimbursement RMB-SEED-9303 payout remained unsigned 4 days after being granted (limit: 3 days).',
            'status' => 'waived',
            'resolved_by_id' => $admin->id,
            'resolved_at' => Carbon::now()->subDays(2),
            'resolution_note' => 'Waived after confirming bank notification delay with Accounting.',
            'created_at' => Carbon::now()->subDays(10),
        ], $admin);

        // 4. Clear (0/3 active, Cycle 1 resolved via Approved Appeal) — tests Clear tab & Resolved Cycles KPI
        $approvedAppeal = $this->seedAppeal($resolvedUser, [
            'cycle_number' => 1,
            'explanation' => 'Medical leave prevented timely submission of liquidation receipts. Supporting HR leave form and original receipts were submitted upon return.',
            'letter_file_path' => $letterMeta['path'],
            'letter_file_name' => 'Compliance_Appeal_Letter_Resolved.pdf',
            'letter_mime_type' => 'application/pdf',
            'letter_file_hash' => $letterMeta['hash'],
            'status' => 'approved',
            'reviewed_by_id' => $admin->id,
            'reviewed_by_name' => $admin->name,
            'reviewed_at' => Carbon::now()->subDays(5),
            'admin_comment' => 'Verified medical leave documentation with HR. Cycle 1 strikes reset.',
            'created_at' => Carbon::now()->subDays(6),
        ], $admin);

        foreach ([
            ['id' => 9401, 'module' => 'cash_advance', 'ref' => 'CA-SEED-9401', 'trigger' => 'ca_unsigned_overdue', 'days' => 25],
            ['id' => 9402, 'module' => 'cash_advance', 'ref' => 'CA-SEED-9402', 'trigger' => 'liquidation_overdue', 'days' => 20],
            ['id' => 9403, 'module' => 'reimbursement', 'ref' => 'RMB-SEED-9403', 'trigger' => 'rmb_unsigned_overdue', 'days' => 15],
        ] as $item) {
            $this->seedStrike($resolvedUser, [
                'cycle_number' => 1,
                'source_module' => $item['module'],
                'source_id' => $item['id'],
                'source_reference' => $item['ref'],
                'trigger_type' => $item['trigger'],
                'reason' => "Seeded Cycle 1 strike for {$item['ref']} (resolved via approved appeal).",
                'status' => 'reset',
                'appeal_id' => $approvedAppeal->id,
                'resolved_by_id' => $admin->id,
                'resolved_at' => Carbon::now()->subDays(5),
                'resolution_note' => 'Verified medical leave documentation with HR. Cycle 1 strikes reset.',
                'created_at' => Carbon::now()->subDays($item['days']),
            ], $admin);
        }

        $this->command?->info('Seeded penalty management test data (penalized + pending appeal, penalized, warning + waived, resolved cycle).');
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

    private function seedAppeal(User $user, array $data, User $actor): PenaltyAppeal
    {
        $existing = PenaltyAppeal::where('user_id', $user->id)
            ->where('cycle_number', $data['cycle_number'])
            ->where('status', $data['status'])
            ->first();

        if ($existing) {
            return $existing;
        }

        return DB::transaction(function () use ($user, $data, $actor) {
            $createdAt = $data['created_at'] ?? Carbon::now();
            unset($data['created_at']);

            $appeal = PenaltyAppeal::create(array_merge([
                'user_id' => $user->id,
            ], $data));

            $appeal->forceFill(['created_at' => $createdAt])->save();

            AuditLogService::log(
                actorId: (int) $actor->id,
                actorRole: (string) ($actor->role ?? 'admin'),
                actionType: 'SEED_PENALTY_APPEAL',
                entityType: 'penalty_appeal',
                entityId: (int) $appeal->id,
                beforeState: null,
                afterState: $appeal->fresh()->toArray()
            );

            return $appeal;
        });
    }

    /**
     * Upload a minimal valid PDF appeal letter so "View Letter" renders cleanly.
     *
     * @return array{path: string, hash: string}
     */
    private function ensureSampleAppealLetter(string $storagePath): array
    {
        $pdfBytes = "%PDF-1.4\n1 0 obj<< /Type /Catalog /Pages 2 0 R >>endobj\n"
            . "2 0 obj<< /Type /Pages /Kids [3 0 R] /Count 1 >>endobj\n"
            . "3 0 obj<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>endobj\n"
            . "4 0 obj<< /Length 68 >>stream\nBT /F1 14 Tf 72 720 Td (SERMS Seeded Compliance Appeal Letter) Tj ET\nendstream\nendobj\n"
            . "5 0 obj<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>endobj\n"
            . "xref\n0 6\n0000000000 65535 f \n0000000009 00000 n \n0000000058 00000 n \n0000000115 00000 n \n0000000241 00000 n \n0000000359 00000 n \n"
            . "trailer<< /Size 6 /Root 1 0 R >>\nstartxref\n429\n%%EOF\n";

        try {
            if (!Storage::disk('supabase')->exists($storagePath)) {
                Storage::disk('supabase')->put($storagePath, $pdfBytes);
            }
        } catch (\Throwable $e) {
            Log::warning('PenaltyManagementSeeder: failed to upload sample appeal letter to supabase disk.', [
                'path' => $storagePath,
                'error' => $e->getMessage(),
            ]);
        }

        return [
            'path' => $storagePath,
            'hash' => hash('sha256', $pdfBytes),
        ];
    }
}
