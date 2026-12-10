<?php

namespace Tests\Feature;

use App\Modules\AuditLogs\Models\AuditLog;
use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\Liquidations\Models\Liquidation;
use App\Modules\Liquidations\Models\PenaltyRecord;
use App\Modules\Penalties\Models\PenaltyPayment;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReimbursementPenaltyDeductionTest extends TestCase
{
    use RefreshDatabase;

    private function authHeaders(User $user): array
    {
        $token = $this->generateMockToken([
            'email' => $user->email,
            'role' => $user->role,
            'first_name' => $user->name,
            'last_name' => 'Test',
            'department' => $user->department ?? 'Operations',
        ]);

        return ['Authorization' => "Bearer {$token}"];
    }

    private function createUser(string $role = 'employee', string $email = 'emp@example.com'): User
    {
        return User::create([
            'name' => ucfirst($role) . ' User',
            'email' => $email,
            'password' => bcrypt('password'),
            'role' => $role,
            'department' => $role === 'admin' ? 'accounting' : 'Operations',
            'grade' => $role === 'admin' ? 'L5' : 'L2',
        ]);
    }

    private function createOverdueAdvanceWithPenalties(
        User $employee,
        float $principal,
        int $penaltyDays,
        string $expectedLiquidationDate,
        string $status = 'overdue'
    ): CashAdvance {
        $penaltyTotal = $penaltyDays * 50.00;
        $advance = CashAdvance::create([
            'user_id' => $employee->id,
            'purpose' => "Field Trip {$expectedLiquidationDate}",
            'amount' => $principal,
            'outstanding_balance' => $principal + $penaltyTotal,
            'expected_disbursement_date' => now()->subDays(30)->toDateString(),
            'expected_liquidation_date' => $expectedLiquidationDate,
            'status' => $status,
        ]);

        for ($day = 1; $day <= $penaltyDays; $day++) {
            PenaltyRecord::create([
                'cash_advance_id' => $advance->id,
                'days_overdue' => $day,
                'penalty_amount' => 50.00,
            ]);
        }

        return $advance;
    }

    private function createApprovedReimbursement(User $employee, float $amount): Reimbursement
    {
        return Reimbursement::create([
            'user_id' => $employee->id,
            'description' => 'Field Expense Claim',
            'amount' => $amount,
            'date' => now()->toDateString(),
            'status' => 'approved',
            'submitted_by_name' => $employee->name,
            'approved_by' => 'Finance Admin',
            'approved_at' => now(),
        ]);
    }

    public function test_granting_reimbursement_automatically_deducts_unpaid_penalty_and_preserves_gross(): void
    {
        $employee = $this->createUser('employee', 'emp-deduct@example.com');
        $admin = $this->createUser('admin', 'admin-deduct@example.com');

        // 4 days overdue past 7-day grace = PHP 200.00 penalty on PHP 5,000.00 advance
        $advance = $this->createOverdueAdvanceWithPenalties(
            $employee,
            5000.00,
            4,
            now()->subDays(11)->toDateString()
        );

        $reimbursement = $this->createApprovedReimbursement($employee, 1000.00);

        // Preview before grant
        $showRes = $this->withHeaders($this->authHeaders($admin))->getJson("/api/reimbursements/{$reimbursement->id}");
        $showRes->assertOk()
            ->assertJsonPath('penalty_deduction_preview.gross_amount', 1000)
            ->assertJsonPath('penalty_deduction_preview.estimated_deduction', 200)
            ->assertJsonPath('penalty_deduction_preview.estimated_net_payout', 800)
            ->assertJsonPath('penalty_deduction_preview.is_full_offset', false);

        // Grant payout
        $grantRes = $this->withHeaders($this->authHeaders($admin))->postJson("/api/reimbursements/{$reimbursement->id}/grant", [
            'granted_by' => $admin->name,
            'payout_method' => 'Card',
            'reference_number' => 'CARD-PEN-001',
            'granter_signature' => 'data:image/png;base64,iVBORw0KGgo=',
        ]);

        $grantRes->assertOk()
            ->assertJsonPath('data.status', 'granted')
            ->assertJsonPath('data.amount', '1000.00')
            ->assertJsonPath('data.penalty_deduction_amount', '200.00')
            ->assertJsonPath('data.net_payout_amount', '800.00')
            ->assertJsonPath('data.payout.amount', '800.00')
            ->assertJsonPath('data.payout.gross_amount', '1000.00')
            ->assertJsonPath('data.payout.penalty_deduction_amount', '200.00')
            ->assertJsonPath('data.payout.payout_method', 'Card')
            ->assertJsonPath('data.remaining_penalty_after', 0);

        // Cash advance outstanding balance reduced by penalty only (5200 -> 5000)
        $advance->refresh();
        $this->assertEquals(5000.00, (float) $advance->outstanding_balance);

        // Immutable penalty_payments ledger recorded
        $this->assertDatabaseHas('penalty_payments', [
            'cash_advance_id' => $advance->id,
            'user_id' => $employee->id,
            'reimbursement_id' => $reimbursement->id,
            'amount' => '200.00',
            'payment_method' => PenaltyPayment::METHOD_REIMBURSEMENT_DEDUCTION,
            'recorded_by' => $admin->id,
        ]);

        // Audit log recorded
        $this->assertTrue(
            AuditLog::where('action_type', 'PENALTY_SETTLED_VIA_REIMBURSEMENT')
                ->where('entity_id', $advance->id)
                ->exists()
        );

        // /api/penalties/me reflects 0 unpaid and 200 paid
        $penaltiesRes = $this->withHeaders($this->authHeaders($employee))->getJson('/api/penalties/me');
        $penaltiesRes->assertOk()
            ->assertJsonPath('data.overdue_monetary_penalties.total_amount', 0)
            ->assertJsonPath('data.overdue_monetary_penalties.unpaid_total', 0)
            ->assertJsonPath('data.overdue_monetary_penalties.paid_total', 200)
            ->assertJsonPath('data.overdue_monetary_penalties.accrued_total', 200);
    }

    public function test_partial_deduction_forces_penalty_offset_and_carries_balance_forward(): void
    {
        $employee = $this->createUser('employee', 'emp-partial@example.com');
        $admin = $this->createUser('admin', 'admin-partial@example.com');

        // 10 days overdue = PHP 500.00 penalty
        $advance = $this->createOverdueAdvanceWithPenalties(
            $employee,
            3000.00,
            10,
            now()->subDays(20)->toDateString()
        );

        $firstClaim = $this->createApprovedReimbursement($employee, 300.00);
        $secondClaim = $this->createApprovedReimbursement($employee, 450.00);

        // First claim (300 < 500) -> full Penalty Offset, 0.00 net, 200 carried forward
        $res1 = $this->withHeaders($this->authHeaders($admin))->postJson("/api/reimbursements/{$firstClaim->id}/grant", [
            'granted_by' => $admin->name,
            'payout_method' => 'Bank Transfer',
            'granter_signature' => 'data:image/png;base64,iVBORw0KGgo=',
        ]);

        $res1->assertOk()
            ->assertJsonPath('data.penalty_deduction_amount', '300.00')
            ->assertJsonPath('data.net_payout_amount', '0.00')
            ->assertJsonPath('data.payout.amount', '0.00')
            ->assertJsonPath('data.payout.payout_method', 'Penalty Offset')
            ->assertJsonPath('data.remaining_penalty_after', 200);

        // Granted detail fetch reports the overdue balance left after the deduction
        $this->withHeaders($this->authHeaders($admin))->getJson("/api/reimbursements/{$firstClaim->id}")
            ->assertOk()
            ->assertJsonPath('remaining_penalty_after', 200);

        // Employee can still sign/acknowledge the PHP 0.00 Penalty Offset payout
        $ackRes = $this->withHeaders($this->authHeaders($employee))->postJson("/api/reimbursements/{$firstClaim->id}/acknowledge", [
            'employee_signature' => 'data:image/png;base64,iVBORw0KGgo=',
        ]);
        $ackRes->assertOk();

        // Second claim (450) deducts remaining 200 -> net payout 250
        $res2 = $this->withHeaders($this->authHeaders($admin))->postJson("/api/reimbursements/{$secondClaim->id}/grant", [
            'granted_by' => $admin->name,
            'payout_method' => 'E-wallet',
            'granter_signature' => 'data:image/png;base64,iVBORw0KGgo=',
        ]);

        $res2->assertOk()
            ->assertJsonPath('data.penalty_deduction_amount', '200.00')
            ->assertJsonPath('data.net_payout_amount', '250.00')
            ->assertJsonPath('data.payout.amount', '250.00')
            ->assertJsonPath('data.payout.payout_method', 'E-wallet');

        $advance->refresh();
        $this->assertEquals(3000.00, (float) $advance->outstanding_balance);
    }

    public function test_fifo_allocation_settles_oldest_overdue_cash_advance_first(): void
    {
        $employee = $this->createUser('employee', 'emp-fifo@example.com');
        $admin = $this->createUser('admin', 'admin-fifo@example.com');

        // Newer advance created first in DB, older due date created second -> FIFO must pick older due date first
        // Use status 'liquidated' so PenaltySyncService does not accrue extra days during test
        $newerAdvance = $this->createOverdueAdvanceWithPenalties(
            $employee,
            2000.00,
            6, // PHP 300
            now()->subDays(13)->toDateString(),
            'liquidated'
        );
        $olderAdvance = $this->createOverdueAdvanceWithPenalties(
            $employee,
            2000.00,
            4, // PHP 200
            now()->subDays(25)->toDateString(),
            'liquidated'
        );

        $claim = $this->createApprovedReimbursement($employee, 350.00);

        $res = $this->withHeaders($this->authHeaders($admin))->postJson("/api/reimbursements/{$claim->id}/grant", [
            'granted_by' => $admin->name,
            'payout_method' => 'Penalty Offset',
            'granter_signature' => 'data:image/png;base64,iVBORw0KGgo=',
        ]);

        $res->assertOk()
            ->assertJsonPath('data.penalty_deduction_amount', '350.00')
            ->assertJsonPath('data.net_payout_amount', '0.00');

        // Older advance fully settled (200), newer advance partially settled (150)
        $this->assertDatabaseHas('penalty_payments', [
            'cash_advance_id' => $olderAdvance->id,
            'reimbursement_id' => $claim->id,
            'amount' => '200.00',
        ]);
        $this->assertDatabaseHas('penalty_payments', [
            'cash_advance_id' => $newerAdvance->id,
            'reimbursement_id' => $claim->id,
            'amount' => '150.00',
        ]);
    }

    public function test_concurrent_pending_reimbursements_do_not_double_deduct(): void
    {
        $employee = $this->createUser('employee', 'emp-nodup@example.com');
        $admin = $this->createUser('admin', 'admin-nodup@example.com');

        $this->createOverdueAdvanceWithPenalties(
            $employee,
            1000.00,
            3, // PHP 150 (10 days past due = 3 penalty days after 7-day grace)
            now()->subDays(10)->toDateString()
        );

        $claimA = $this->createApprovedReimbursement($employee, 500.00);
        $claimB = $this->createApprovedReimbursement($employee, 500.00);

        // Both preview 150 before either is granted
        $this->withHeaders($this->authHeaders($admin))->getJson("/api/reimbursements/{$claimA->id}")
            ->assertJsonPath('penalty_deduction_preview.estimated_deduction', 150);
        $this->withHeaders($this->authHeaders($admin))->getJson("/api/reimbursements/{$claimB->id}")
            ->assertJsonPath('penalty_deduction_preview.estimated_deduction', 150);

        // Grant A -> settles 150
        $this->withHeaders($this->authHeaders($admin))->postJson("/api/reimbursements/{$claimA->id}/grant", [
            'granted_by' => $admin->name,
            'payout_method' => 'Card',
            'reference_number' => 'CARD-CONC-A',
            'granter_signature' => 'data:image/png;base64,iVBORw0KGgo=',
        ])->assertOk()->assertJsonPath('data.penalty_deduction_amount', '150.00');

        // Grant B -> deducts 0
        $this->withHeaders($this->authHeaders($admin))->postJson("/api/reimbursements/{$claimB->id}/grant", [
            'granted_by' => $admin->name,
            'payout_method' => 'Card',
            'reference_number' => 'CARD-CONC-B',
            'granter_signature' => 'data:image/png;base64,iVBORw0KGgo=',
        ])->assertOk()
            ->assertJsonPath('data.penalty_deduction_amount', '0.00')
            ->assertJsonPath('data.net_payout_amount', '500.00');
    }

    public function test_penalty_payment_is_append_only_and_liquidation_revert_accounts_for_paid_penalties(): void
    {
        $employee = $this->createUser('employee', 'emp-revert@example.com');
        $admin = $this->createUser('admin', 'admin-revert@example.com');

        $advance = $this->createOverdueAdvanceWithPenalties(
            $employee,
            2000.00,
            4, // PHP 200 penalty -> total 2200
            now()->subDays(14)->toDateString(),
            'liquidated'
        );

        $liquidation = Liquidation::create([
            'cash_advance_id' => $advance->id,
            'user_id' => $employee->id,
            'status' => 'liquidated',
            'reimbursement_ids' => [],
            'total_expense_amount' => 2000.00,
            'outstanding_balance' => 200.00,
        ]);
        $advance->update(['outstanding_balance' => 200.00]);

        $claim = $this->createApprovedReimbursement($employee, 500.00);
        $this->withHeaders($this->authHeaders($admin))->postJson("/api/reimbursements/{$claim->id}/grant", [
            'granted_by' => $admin->name,
            'payout_method' => 'Card',
            'reference_number' => 'CARD-REV-001',
            'granter_signature' => 'data:image/png;base64,iVBORw0KGgo=',
        ])->assertOk();

        // Immutability check on PenaltyPayment
        $payment = PenaltyPayment::firstOrFail();
        $this->expectException(\RuntimeException::class);
        try {
            $payment->update(['amount' => 1.00]);
        } finally {
            // Also verify revert restores 2000 (not 2200) because 200 penalty is already paid
            Http::fake(['*' => Http::response(['valid' => true], 200)]);
            config(['services.auth_service.url' => 'http://auth.test']);

            $revertRes = $this->withHeaders($this->authHeaders($admin))->postJson("/api/liquidations/{$liquidation->id}/revert", [
                'reason' => 'Re-auditing attached receipt line items for compliance.',
                'password' => 'password',
            ]);
            $revertRes->assertOk();

            $advance->refresh();
            $this->assertEquals(2000.00, (float) $advance->outstanding_balance);
        }
    }
}
