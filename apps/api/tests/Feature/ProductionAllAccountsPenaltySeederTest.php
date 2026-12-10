<?php

namespace Tests\Feature;

use App\Modules\AuditLogs\Models\AuditLog;
use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\Liquidations\Models\Liquidation;
use App\Modules\Liquidations\Models\PenaltyRecord;
use App\Modules\Penalties\Database\Seeders\ProductionAllAccountsPenaltySeeder;
use App\Modules\Penalties\Models\PenaltyStrike;
use App\Modules\Penalties\Services\PenaltyStrikeService;
use App\Modules\Reimbursements\Models\Receipt;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductionAllAccountsPenaltySeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_seeds_two_ca_strikes_two_rmb_strikes_and_two_overdue_liquidations_for_every_account_idempotently(): void
    {
        $employee = User::create([
            'name' => 'Test Employee',
            'email' => 'emp1@example.com',
            'role' => 'employee',
            'department' => 'Operations',
        ]);

        $admin = User::create([
            'name' => 'Test Admin',
            'email' => 'admin1@example.com',
            'role' => 'admin',
            'department' => 'Accounting',
        ]);

        $sales = User::create([
            'name' => 'Test Sales',
            'email' => 'sales1@example.com',
            'role' => 'employee',
            'department' => 'Sales',
        ]);

        $users = [$employee, $admin, $sales];

        $this->seed(ProductionAllAccountsPenaltySeeder::class);

        $strikeService = app(PenaltyStrikeService::class);

        foreach ($users as $user) {
            // 1. 2 unsigned overdue Cash Advances + 2 active ca_unsigned_overdue strikes
            $caStrikes = PenaltyStrike::where('user_id', $user->id)
                ->where('source_module', 'cash_advance')
                ->where('trigger_type', 'ca_unsigned_overdue')
                ->where('status', 'active')
                ->get();
            $this->assertCount(2, $caStrikes, "Expected 2 active CA strikes for {$user->email}");

            foreach ($caStrikes as $strike) {
                $ca = CashAdvance::with('disbursement')->find($strike->source_id);
                $this->assertNotNull($ca);
                $this->assertSame($user->id, (int) $ca->user_id);
                $this->assertSame('disbursed', $ca->status);
                $this->assertNull($ca->acknowledged_at);
                $this->assertNotNull($ca->disbursement);
            }

            // 2. 2 unsigned overdue Reimbursements + 2 active rmb_unsigned_overdue strikes
            $rmbStrikes = PenaltyStrike::where('user_id', $user->id)
                ->where('source_module', 'reimbursement')
                ->where('trigger_type', 'rmb_unsigned_overdue')
                ->where('status', 'active')
                ->get();
            $this->assertCount(2, $rmbStrikes, "Expected 2 active RMB strikes for {$user->email}");

            foreach ($rmbStrikes as $strike) {
                $rmb = Reimbursement::with('payout')->find($strike->source_id);
                $this->assertNotNull($rmb);
                $this->assertSame($user->id, (int) $rmb->user_id);
                $this->assertSame('granted', $rmb->status);
                $this->assertNotNull($rmb->payout);
                $this->assertNull($rmb->payout->acknowledged_at);
                $this->assertNull($rmb->payout->confirmed_at);
            }

            // 3. 2 overdue Liquidations linked to overdue Cash Advances with PenaltyRecords
            $overdueAdvances = CashAdvance::with(['penalties', 'liquidations', 'disbursement'])
                ->where('user_id', $user->id)
                ->where('status', 'overdue')
                ->get();
            $this->assertCount(2, $overdueAdvances, "Expected 2 overdue CAs for {$user->email}");

            foreach ($overdueAdvances as $overdueAdvance) {
                $this->assertNotNull($overdueAdvance->disbursement);
                $this->assertNotNull($overdueAdvance->acknowledged_at);
                $this->assertGreaterThan(0, $overdueAdvance->penalties->count());
                $this->assertGreaterThan(
                    (float) $overdueAdvance->amount,
                    (float) $overdueAdvance->outstanding_balance
                );

                $liquidation = $overdueAdvance->liquidations->first();
                $this->assertNotNull($liquidation);
                $this->assertSame((int) $overdueAdvance->id, (int) $liquidation->cash_advance_id);
                $this->assertSame($user->id, (int) $liquidation->user_id);
                $this->assertSame('pending', $liquidation->status);
                $this->assertNotEmpty($liquidation->reimbursement_ids);
                $this->assertNotNull(Receipt::find($liquidation->reimbursement_ids[0]));
            }

            // Summary remains penalized with 4 active strikes and sync does not auto-clear them
            $sync = $strikeService->syncUserStrikes($user->id);
            $this->assertSame(0, $sync['cleared']);
            $summary = $strikeService->getEmployeeSummary($user);
            $this->assertSame(4, $summary['active_strikes_count']);
            $this->assertSame('penalized', $summary['standing']);
        }

        // Verify audit logs were recorded
        $this->assertGreaterThan(0, AuditLog::where('action_type', 'SEED_OVERDUE_LIQUIDATION')->count());

        // Idempotency check: running again must not duplicate any records
        $caBefore = CashAdvance::count();
        $rmbBefore = Reimbursement::count();
        $liqBefore = Liquidation::count();
        $penBefore = PenaltyRecord::count();
        $strikeBefore = PenaltyStrike::count();

        $this->seed(ProductionAllAccountsPenaltySeeder::class);

        $this->assertSame($caBefore, CashAdvance::count());
        $this->assertSame($rmbBefore, Reimbursement::count());
        $this->assertSame($liqBefore, Liquidation::count());
        $this->assertSame($penBefore, PenaltyRecord::count());
        $this->assertSame($strikeBefore, PenaltyStrike::count());
    }
}
