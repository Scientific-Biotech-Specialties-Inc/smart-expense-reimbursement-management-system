<?php

namespace Tests\Feature;

use App\Modules\AuditLogs\Models\AuditLog;
use App\Modules\CashAdvances\Jobs\UpdatePrsCashAdvanceStatusJob;
use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\CashAdvances\Models\CashAdvanceApprovalAction;
use App\Modules\CashAdvances\Models\CashAdvanceDisbursement;
use App\Modules\CashAdvances\Models\CashAdvanceStatusHistory;
use App\Modules\Liquidations\Models\Liquidation;
use App\Modules\Liquidations\Models\PenaltyRecord;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Reimbursements\Jobs\UpdatePrsReimbursementStatusJob;
use App\Modules\Reimbursements\Jobs\UpdateTsReimbursementStatusJob;
use App\Modules\Reimbursements\Models\Payout;
use App\Modules\Reimbursements\Models\Receipt;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class RequestRevertToPendingTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;
    private User $admin;
    private User $peerAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->employee = User::create([
            'name' => 'Juan Dela Cruz',
            'email' => 'juan.revert@example.com',
            'role' => 'employee',
            'grade' => 'L2',
            'department' => 'Sales',
        ]);

        $this->admin = User::create([
            'name' => 'Maria Reyes',
            'email' => 'maria.admin@example.com',
            'role' => 'admin',
            'grade' => 'L4',
            'department' => 'Accounting',
        ]);

        $this->peerAdmin = User::create([
            'name' => 'Carlos Cruz',
            'email' => 'carlos.admin@example.com',
            'role' => 'admin',
            'grade' => 'L4',
            'department' => 'Accounting',
        ]);
    }

    private function authHeader(User $user): array
    {
        $token = $this->generateMockToken([
            'email' => $user->email,
            'role' => $user->role,
            'department' => $user->department,
            'first_name' => explode(' ', $user->name)[0],
            'last_name' => explode(' ', $user->name)[1] ?? 'User',
        ]);

        return ['Authorization' => 'Bearer ' . $token];
    }

    private function fakeVerifyPassword(bool $valid = true): void
    {
        Http::fake([
            '*/api/verify-password' => Http::response(['valid' => $valid], 200),
        ]);
    }

    public function test_admin_can_revert_approved_revise_and_rejected_reimbursements_with_expected_field_and_sync_behavior(): void
    {
        Queue::fake();
        $this->fakeVerifyPassword(true);

        // 1. Approved PRS Reimbursement -> revision_count unchanged, approval fields cleared, receipts reset, PRS job dispatched
        $approvedReceipt = Receipt::create([
            'uploaded_by' => $this->employee->id,
            'file_path' => 'receipts/rmb_approved.png',
            'file_hash' => str_repeat('1', 64),
            'file_type' => 'png',
            'file_size_bytes' => 1024,
            'vendor_name' => 'Metro Supplies',
            'total_amount' => 1250.00,
            'status' => 'approved',
            'is_draft' => false,
        ]);

        $approvedClaim = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Field calibration kit',
            'amount' => 1250.00,
            'date' => Carbon::now()->toDateString(),
            'status' => 'approved',
            'revision_count' => 1,
            'approved_by' => $this->peerAdmin->name,
            'approved_at' => Carbon::now()->subHour(),
            'secondary_audit_confirmed_at' => Carbon::now()->subHour(),
            'secondary_audit_by' => $this->peerAdmin->name,
            'secondary_audit_note' => 'Verified offline',
            'submitted_by_name' => $this->employee->name,
            'source_system' => 'prs',
            'prs_activity_id' => 901,
            'source_submission_id' => '901',
        ]);
        $approvedClaim->receipts()->attach($approvedReceipt->id);

        $reason = 'Accidentally clicked approve before checking VAT TIN.';
        $res1 = $this->withHeaders($this->authHeader($this->admin))
            ->postJson("/api/reimbursements/{$approvedClaim->id}/revert", [
                'reason' => $reason,
                'password' => 'password',
            ]);

        $res1->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.revision_count', 1)
            ->assertJsonPath('data.approved_by', null)
            ->assertJsonPath('data.approved_at', null)
            ->assertJsonPath('data.admin_notes', $reason);

        $approvedClaim->refresh();
        $approvedReceipt->refresh();
        $this->assertEquals('pending', $approvedClaim->status);
        $this->assertEquals(1, (int) $approvedClaim->revision_count);
        $this->assertNull($approvedClaim->approved_by);
        $this->assertNull($approvedClaim->secondary_audit_confirmed_at);
        $this->assertEquals('pending', $approvedReceipt->status);

        $this->assertDatabaseHas('audit_logs', [
            'action_type' => 'CLAIM_REVERTED',
            'entity_type' => 'reimbursement',
            'entity_id' => $approvedClaim->id,
            'actor_id' => $this->admin->id,
        ]);
        $log = AuditLog::where('action_type', 'CLAIM_REVERTED')
            ->where('entity_id', $approvedClaim->id)
            ->first();
        $this->assertEquals($reason, $log->after_state['comment'] ?? null);

        $this->assertTrue(Notification::where('user_id', $this->employee->id)
            ->where('type', 'reimbursement_reverted')
            ->where('record_id', $approvedClaim->id)
            ->exists());

        Queue::assertPushed(UpdatePrsReimbursementStatusJob::class, function ($job) use ($approvedClaim) {
            return $job->reimbursementId === $approvedClaim->id && $job->status === 'pending';
        });

        // 2. Rejected TS Reimbursement -> revision_count decrements by 1 (3 -> 2), TS job dispatched
        $rejectedClaim = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'TS ticket transport',
            'amount' => 800.00,
            'date' => Carbon::now()->toDateString(),
            'status' => 'rejected',
            'revision_count' => 3,
            'admin_notes' => 'Old rejection note',
            'rejection_comment' => 'Wrong receipt attached',
            'submitted_by_name' => $this->employee->name,
            'source_system' => 'ts',
            'ticket_id' => 555,
            'ticket_number' => 'TKT-0555',
        ]);

        $res2 = $this->withHeaders($this->authHeader($this->admin))
            ->postJson("/api/reimbursements/{$rejectedClaim->id}/revert", [
                'reason' => 'Re-opening rejected claim after supervisor clarification.',
                'password' => 'password',
            ]);

        $res2->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.revision_count', 2)
            ->assertJsonPath('data.rejection_comment', null)
            ->assertJsonPath('data.admin_notes', 'Re-opening rejected claim after supervisor clarification.');

        Queue::assertPushed(UpdateTsReimbursementStatusJob::class, function ($job) use ($rejectedClaim) {
            return $job->reimbursementId === $rejectedClaim->id && $job->status === 'pending';
        });

        // 3. Revise Reimbursement with revision_count = 0 clamps at 0
        $reviseClaim = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Meal claim',
            'amount' => 300.00,
            'date' => Carbon::now()->toDateString(),
            'status' => 'revise',
            'revision_count' => 0,
            'rejection_comment' => 'Need clearer photo',
            'submitted_by_name' => $this->employee->name,
        ]);

        $res3 = $this->withHeaders($this->authHeader($this->admin))
            ->postJson("/api/reimbursements/{$reviseClaim->id}/revert", [
                'reason' => 'Photo is actually legible on zoom.',
                'password' => 'password',
            ]);

        $res3->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.revision_count', 0);
    }

    public function test_admin_can_revert_approved_revise_and_rejected_cash_advances_without_stale_approved_hydration(): void
    {
        Queue::fake();
        $this->fakeVerifyPassword(true);

        $approvedAdvance = CashAdvance::create([
            'user_id' => $this->employee->id,
            'purpose' => 'Davao Field Calibration',
            'amount' => 5000.00,
            'status' => 'approved',
            'revision_count' => 0,
            'expected_disbursement_date' => Carbon::now()->addDays(2)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->addDays(10)->toDateString(),
            'source_system' => 'prs',
            'itinerary_id' => 77,
        ]);

        CashAdvanceApprovalAction::create([
            'cash_advance_id' => $approvedAdvance->id,
            'approver_id' => $this->peerAdmin->id,
            'action' => 'approved',
            'comment' => 'Approved earlier',
        ]);

        $res1 = $this->withHeaders($this->authHeader($this->admin))
            ->postJson("/api/cash-advances/{$approvedAdvance->id}/revert", [
                'reason' => 'Reverting approval due to budget reallocation check.',
                'password' => 'password',
            ]);

        $res1->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.revision_count', 0)
            ->assertJsonMissingPath('data.approved_by');

        // Approval actions remain append-only; status history records transition.
        // Revert reason is persisted as the latest reviewer note.
        $this->assertEquals(2, CashAdvanceApprovalAction::where('cash_advance_id', $approvedAdvance->id)->count());
        $this->assertEquals(
            'Reverting approval due to budget reallocation check.',
            CashAdvanceApprovalAction::where('cash_advance_id', $approvedAdvance->id)->latest('id')->first()->comment
        );
        $this->assertTrue(CashAdvanceStatusHistory::where('cash_advance_id', $approvedAdvance->id)
            ->where('from_status', 'approved')
            ->where('to_status', 'pending')
            ->exists());
        $this->assertDatabaseHas('audit_logs', [
            'action_type' => 'CASH_ADVANCE_REVERTED',
            'entity_type' => 'cash_advance',
            'entity_id' => $approvedAdvance->id,
        ]);
        Queue::assertPushed(UpdatePrsCashAdvanceStatusJob::class);

        // Rejected Cash Advance -> revision_count decrements 3 -> 2
        $rejectedAdvance = CashAdvance::create([
            'user_id' => $this->employee->id,
            'purpose' => 'Iloilo Travel',
            'amount' => 2500.00,
            'status' => 'rejected',
            'revision_count' => 3,
            'expected_disbursement_date' => Carbon::now()->addDays(2)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->addDays(10)->toDateString(),
        ]);

        $res2 = $this->withHeaders($this->authHeader($this->admin))
            ->postJson("/api/cash-advances/{$rejectedAdvance->id}/revert", [
                'reason' => 'Re-evaluating rejected request with updated quote.',
                'password' => 'password',
            ]);

        $res2->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.revision_count', 2);
    }

    public function test_reverting_liquidated_liquidation_restores_outstanding_balance_including_immutable_penalties(): void
    {
        Queue::fake();
        $this->fakeVerifyPassword(true);

        $advance = CashAdvance::create([
            'user_id' => $this->employee->id,
            'purpose' => 'Cebu Site Audit',
            'amount' => 5000.00,
            'outstanding_balance' => 0.00,
            'status' => 'liquidated',
            'acknowledged_at' => Carbon::now()->subDays(12),
            'expected_disbursement_date' => Carbon::now()->subDays(12)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->subDays(10)->toDateString(),
            'source_system' => 'prs',
            'itinerary_id' => 88,
        ]);

        PenaltyRecord::create([
            'cash_advance_id' => $advance->id,
            'days_overdue' => 1,
            'penalty_amount' => 50.00,
        ]);
        PenaltyRecord::create([
            'cash_advance_id' => $advance->id,
            'days_overdue' => 2,
            'penalty_amount' => 50.00,
        ]);

        $receipt = Receipt::create([
            'uploaded_by' => $this->employee->id,
            'file_path' => 'receipts/liq_settled.png',
            'file_hash' => str_repeat('2', 64),
            'file_type' => 'png',
            'file_size_bytes' => 2048,
            'vendor_name' => 'Hotel Cebu',
            'total_amount' => 5100.00,
            'status' => 'approved',
            'is_draft' => false,
        ]);

        $liquidation = Liquidation::create([
            'cash_advance_id' => $advance->id,
            'user_id' => $this->employee->id,
            'status' => 'liquidated',
            'revision_count' => 1,
            'reimbursement_ids' => [$receipt->id],
            'total_expense_amount' => 5100.00,
            'outstanding_balance' => 0.00,
            'admin_note' => 'Settled in full',
        ]);

        $res = $this->withHeaders($this->authHeader($this->admin))
            ->postJson("/api/liquidations/{$liquidation->id}/revert", [
                'reason' => 'Receipt TIN needs secondary verification before final settlement.',
                'password' => 'password',
            ]);

        $res->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.revision_count', 1)
            ->assertJsonPath('data.admin_note', null);

        $advance->refresh();
        $liquidation->refresh();
        $receipt->refresh();

        $this->assertEquals('under-review', $advance->status);
        $this->assertEquals(5100.00, (float) $advance->outstanding_balance);
        $this->assertEquals('pending', $liquidation->status);
        $this->assertEquals(5100.00, (float) $liquidation->outstanding_balance);
        $this->assertEquals('pending', $receipt->status);
        $this->assertEquals(2, PenaltyRecord::where('cash_advance_id', $advance->id)->count());

        $this->assertTrue(CashAdvanceStatusHistory::where('cash_advance_id', $advance->id)
            ->where('from_status', 'liquidated')
            ->where('to_status', 'under-review')
            ->exists());
        $this->assertDatabaseHas('audit_logs', [
            'action_type' => 'LIQUIDATION_REVERTED',
            'entity_type' => 'liquidation',
            'entity_id' => $liquidation->id,
        ]);
        Queue::assertPushed(UpdatePrsCashAdvanceStatusJob::class, function ($job) use ($advance) {
            return $job->cashAdvanceId === $advance->id && $job->status === 'under-review';
        });
    }

    public function test_blocks_revert_on_post_payout_or_invalid_statuses_with_409(): void
    {
        $this->fakeVerifyPassword(true);

        // Granted Reimbursement with Payout
        $grantedClaim = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Granted Claim',
            'amount' => 500.00,
            'date' => Carbon::now()->toDateString(),
            'status' => 'granted',
            'submitted_by_name' => $this->employee->name,
        ]);
        Payout::create([
            'reimbursement_id' => $grantedClaim->id,
            'request_date' => Carbon::now()->toDateString(),
            'approved_at' => Carbon::now(),
            'granted_at' => Carbon::now(),
            'approved_by' => $this->admin->name,
            'granted_by' => $this->admin->name,
            'payout_method' => 'Cash',
            'amount' => 500.00,
        ]);

        $this->withHeaders($this->authHeader($this->admin))
            ->postJson("/api/reimbursements/{$grantedClaim->id}/revert", [
                'reason' => 'Attempting revert on granted payout.',
                'password' => 'password',
            ])
            ->assertStatus(409);

        // Already-pending Reimbursement
        $pendingClaim = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Pending Claim',
            'amount' => 500.00,
            'date' => Carbon::now()->toDateString(),
            'status' => 'pending',
            'submitted_by_name' => $this->employee->name,
        ]);

        $this->withHeaders($this->authHeader($this->admin))
            ->postJson("/api/reimbursements/{$pendingClaim->id}/revert", [
                'reason' => 'Attempting revert on pending claim.',
                'password' => 'password',
            ])
            ->assertStatus(409);

        // Disbursed Cash Advance
        $disbursedAdvance = CashAdvance::create([
            'user_id' => $this->employee->id,
            'purpose' => 'Disbursed CA',
            'amount' => 2000.00,
            'outstanding_balance' => 2000.00,
            'status' => 'disbursed',
            'expected_disbursement_date' => Carbon::now()->addDay()->toDateString(),
            'expected_liquidation_date' => Carbon::now()->addDays(5)->toDateString(),
        ]);
        CashAdvanceDisbursement::create([
            'cash_advance_id' => $disbursedAdvance->id,
            'disbursed_by_id' => $this->admin->id,
            'disbursement_date' => Carbon::now()->toDateString(),
            'channel' => 'Cash',
            'reference_number' => 'REF-001',
        ]);

        $this->withHeaders($this->authHeader($this->admin))
            ->postJson("/api/cash-advances/{$disbursedAdvance->id}/revert", [
                'reason' => 'Attempting revert after funds disbursed.',
                'password' => 'password',
            ])
            ->assertStatus(409);

        // Pending Liquidation
        $pendingLiq = Liquidation::create([
            'cash_advance_id' => $disbursedAdvance->id,
            'user_id' => $this->employee->id,
            'status' => 'pending',
            'reimbursement_ids' => [],
            'total_expense_amount' => 2000.00,
            'outstanding_balance' => 2000.00,
        ]);

        $this->withHeaders($this->authHeader($this->admin))
            ->postJson("/api/liquidations/{$pendingLiq->id}/revert", [
                'reason' => 'Attempting revert on pending liquidation.',
                'password' => 'password',
            ])
            ->assertStatus(409);
    }

    public function test_blocks_reverting_rejected_records_when_active_replacement_exists(): void
    {
        $this->fakeVerifyPassword(true);

        // 1. TS ticket active replacement
        $rejectedTs = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Old TS claim',
            'amount' => 500.00,
            'date' => Carbon::now()->toDateString(),
            'status' => 'rejected',
            'revision_count' => 3,
            'source_system' => 'ts',
            'ticket_id' => 999,
            'ticket_number' => 'TKT-0999',
            'submitted_by_name' => $this->employee->name,
        ]);
        Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'New TS claim',
            'amount' => 500.00,
            'date' => Carbon::now()->toDateString(),
            'status' => 'pending',
            'source_system' => 'ts',
            'ticket_id' => 999,
            'ticket_number' => 'TKT-0999',
            'submitted_by_name' => $this->employee->name,
        ]);

        $this->withHeaders($this->authHeader($this->admin))
            ->postJson("/api/reimbursements/{$rejectedTs->id}/revert", [
                'reason' => 'Trying to restore old rejected TS claim.',
                'password' => 'password',
            ])
            ->assertStatus(409);

        // 2. Liquidation active sibling replacement
        $advance = CashAdvance::create([
            'user_id' => $this->employee->id,
            'purpose' => 'Replacement CA',
            'amount' => 1000.00,
            'outstanding_balance' => 1000.00,
            'status' => 'under-review',
            'expected_disbursement_date' => Carbon::now()->subDays(5)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->addDays(5)->toDateString(),
        ]);
        $rejectedLiq = Liquidation::create([
            'cash_advance_id' => $advance->id,
            'user_id' => $this->employee->id,
            'status' => 'rejected',
            'revision_count' => 3,
            'reimbursement_ids' => [],
            'total_expense_amount' => 1000.00,
            'outstanding_balance' => 1000.00,
        ]);
        Liquidation::create([
            'cash_advance_id' => $advance->id,
            'user_id' => $this->employee->id,
            'status' => 'pending',
            'reimbursement_ids' => [],
            'total_expense_amount' => 1000.00,
            'outstanding_balance' => 1000.00,
        ]);

        $this->withHeaders($this->authHeader($this->admin))
            ->postJson("/api/liquidations/{$rejectedLiq->id}/revert", [
                'reason' => 'Trying to restore old rejected liquidation.',
                'password' => 'password',
            ])
            ->assertStatus(409);
    }

    public function test_rbac_and_self_revert_are_strictly_blocked_with_403(): void
    {
        $this->fakeVerifyPassword(true);

        $ownAdminClaim = Reimbursement::create([
            'user_id' => $this->admin->id,
            'description' => 'Admin own claim',
            'amount' => 450.00,
            'date' => Carbon::now()->toDateString(),
            'status' => 'rejected',
            'revision_count' => 3,
            'submitted_by_name' => $this->admin->name,
        ]);

        $ownAdminAdvance = CashAdvance::create([
            'user_id' => $this->admin->id,
            'purpose' => 'Admin own CA',
            'amount' => 1500.00,
            'status' => 'rejected',
            'revision_count' => 3,
            'expected_disbursement_date' => Carbon::now()->addDay()->toDateString(),
            'expected_liquidation_date' => Carbon::now()->addDays(5)->toDateString(),
        ]);

        $ownAdminLiq = Liquidation::create([
            'cash_advance_id' => $ownAdminAdvance->id,
            'user_id' => $this->admin->id,
            'status' => 'rejected',
            'revision_count' => 3,
            'reimbursement_ids' => [],
            'total_expense_amount' => 1500.00,
            'outstanding_balance' => 1500.00,
        ]);

        $otherClaim = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Employee claim',
            'amount' => 450.00,
            'date' => Carbon::now()->toDateString(),
            'status' => 'approved',
            'submitted_by_name' => $this->employee->name,
        ]);

        $payload = [
            'reason' => 'Attempting unauthorized or self revert action.',
            'password' => 'password',
        ];

        // Employee blocked from reverting
        $this->withHeaders($this->authHeader($this->employee))
            ->postJson("/api/reimbursements/{$otherClaim->id}/revert", $payload)
            ->assertStatus(403);

        // Accounting admin blocked from reverting own requests
        $this->withHeaders($this->authHeader($this->admin))
            ->postJson("/api/reimbursements/{$ownAdminClaim->id}/revert", $payload)
            ->assertStatus(403);

        $this->withHeaders($this->authHeader($this->admin))
            ->postJson("/api/cash-advances/{$ownAdminAdvance->id}/revert", $payload)
            ->assertStatus(403);

        $this->withHeaders($this->authHeader($this->admin))
            ->postJson("/api/liquidations/{$ownAdminLiq->id}/revert", $payload)
            ->assertStatus(403);
    }

    public function test_short_or_whitespace_reason_returns_422_without_mutations(): void
    {
        $claim = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Validation check',
            'amount' => 600.00,
            'date' => Carbon::now()->toDateString(),
            'status' => 'rejected',
            'revision_count' => 3,
            'submitted_by_name' => $this->employee->name,
        ]);

        $this->fakeVerifyPassword(true);
        $this->withHeaders($this->authHeader($this->admin))
            ->postJson("/api/reimbursements/{$claim->id}/revert", [
                'reason' => '   short   ',
                'password' => 'password',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);

        $claim->refresh();
        $this->assertEquals('rejected', $claim->status);
        $this->assertEquals(3, (int) $claim->revision_count);
    }

    public function test_invalid_password_returns_422_without_mutations(): void
    {
        $claim = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Password validation check',
            'amount' => 600.00,
            'date' => Carbon::now()->toDateString(),
            'status' => 'rejected',
            'revision_count' => 3,
            'submitted_by_name' => $this->employee->name,
        ]);

        $this->fakeVerifyPassword(false);
        $this->withHeaders($this->authHeader($this->admin))
            ->postJson("/api/reimbursements/{$claim->id}/revert", [
                'reason' => 'Valid length revert explanation.',
                'password' => 'wrong-password',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);

        $claim->refresh();
        $this->assertEquals('rejected', $claim->status);
        $this->assertEquals(3, (int) $claim->revision_count);
    }
}
