<?php

namespace Tests\Feature;

use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\CashAdvances\Models\CashAdvanceDisbursement;
use App\Modules\Liquidations\Models\Liquidation;
use App\Modules\Liquidations\Models\PenaltyRecord;
use App\Modules\Penalties\Models\PenaltyStrike;
use App\Modules\Reimbursements\Models\ExpenseCategory;
use App\Modules\Reimbursements\Models\Payout;
use App\Modules\Reimbursements\Models\Receipt;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PenaltyModuleTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;
    private User $otherEmployee;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('supabase');

        $this->employee = User::create([
            'name' => 'Maria Employee',
            'email' => 'maria.employee@example.com',
            'role' => 'employee',
            'grade' => 'L2',
            'department' => 'Sales',
        ]);

        $this->otherEmployee = User::create([
            'name' => 'Carlos Employee',
            'email' => 'carlos.employee@example.com',
            'role' => 'employee',
            'grade' => 'L2',
            'department' => 'Operations',
        ]);

        $this->admin = User::create([
            'name' => 'Elena Admin',
            'email' => 'elena.admin@example.com',
            'role' => 'admin',
            'grade' => 'L5',
            'department' => 'accounting',
        ]);
    }

    private function employeeHeaders(?User $user = null): array
    {
        $target = $user ?? $this->employee;
        $token = $this->generateMockToken([
            'email' => $target->email,
            'role' => $target->role,
            'department' => $target->department,
            'first_name' => explode(' ', $target->name)[0],
            'last_name' => explode(' ', $target->name)[1] ?? 'User',
        ]);

        return [
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
        ];
    }

    private function adminHeaders(): array
    {
        $token = $this->generateMockToken([
            'email' => $this->admin->email,
            'role' => $this->admin->role,
            'department' => 'accounting',
            'first_name' => 'Elena',
            'last_name' => 'Admin',
        ]);

        return [
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
        ];
    }

    private function createUnsignedAdvanceWithStrike(User $user, int $index, array $overrides = []): array
    {
        $ca = CashAdvance::create([
            'user_id' => $user->id,
            'purpose' => "Unsigned Advance {$index}",
            'amount' => 1000.00,
            'outstanding_balance' => 1000.00,
            'status' => 'disbursed',
            'expected_disbursement_date' => Carbon::now()->subDays(6)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->addDays(10)->toDateString(),
            'acknowledged_at' => null,
        ]);

        CashAdvanceDisbursement::create([
            'cash_advance_id' => $ca->id,
            'disbursed_by_id' => $this->admin->id,
            'granted_by' => $this->admin->name,
            'disbursement_date' => Carbon::now()->subDays(6)->toDateString(),
            'channel' => 'Cash',
            'payout_method' => 'Cash',
            'reference_number' => "REF-STRIKE-{$index}-{$ca->id}",
        ]);

        $strike = PenaltyStrike::create(array_merge([
            'user_id' => $user->id,
            'cycle_number' => 1,
            'source_module' => 'cash_advance',
            'source_id' => $ca->id,
            'source_reference' => $ca->reference_no,
            'trigger_type' => 'ca_unsigned_overdue',
            'reason' => "Compliance strike #{$index}",
            'status' => 'active',
            'issued_by_id' => null,
            'issued_by_name' => 'System',
        ], $overrides));

        return [$ca, $strike];
    }

    public function test_me_returns_clear_standing_and_overdue_monetary_penalties(): void
    {
        $ca = CashAdvance::create([
            'user_id' => $this->employee->id,
            'purpose' => 'Overdue travel',
            'amount' => 1500.00,
            'outstanding_balance' => 1550.00,
            'status' => 'overdue',
            'expected_disbursement_date' => Carbon::now()->subDays(15)->toDateString(),
            // 8 days ago = exactly 1 penalty day past the 7-day grace period,
            // matching the seeded PenaltyRecord below (sync on /penalties/me keeps it).
            'expected_liquidation_date' => Carbon::now()->subDays(8)->toDateString(),
            'acknowledged_at' => Carbon::now()->subDays(14),
        ]);

        PenaltyRecord::create([
            'cash_advance_id' => $ca->id,
            'days_overdue' => 1,
            'penalty_amount' => 50.00,
        ]);

        $response = $this->withHeaders($this->employeeHeaders())
            ->getJson('/api/penalties/me');

        $response->assertOk()
            ->assertJsonPath('data.active_strikes_count', 0)
            ->assertJsonPath('data.standing', 'clear')
            ->assertJsonPath('data.is_penalized', false)
            ->assertJsonPath('data.overdue_monetary_penalties.total_amount', 50);

        $response->assertJsonMissingPath('data.strike_limit');
        $response->assertJsonMissingPath('data.pending_appeal');
        $response->assertJsonMissingPath('data.appeals');

        $this->assertCount(1, $response->json('data.overdue_monetary_penalties.records'));
        $this->assertEquals($ca->reference_no, $response->json('data.overdue_monetary_penalties.records.0.reference_no'));
    }

    public function test_sync_user_strikes_triggers_only_unsigned_payouts_and_never_liquidation_overdue(): void
    {
        // 1. Disbursed 4 days ago, unsigned -> SHOULD trigger ca_unsigned_overdue
        $unsignedOverdue = CashAdvance::create([
            'user_id' => $this->employee->id,
            'purpose' => 'Unsigned overdue CA',
            'amount' => 2000.00,
            'outstanding_balance' => 2000.00,
            'status' => 'disbursed',
            'expected_disbursement_date' => Carbon::now()->subDays(4)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->addDays(5)->toDateString(),
            'acknowledged_at' => null,
        ]);
        CashAdvanceDisbursement::create([
            'cash_advance_id' => $unsignedOverdue->id,
            'disbursed_by_id' => $this->admin->id,
            'granted_by' => $this->admin->name,
            'disbursement_date' => Carbon::now()->subDays(4)->toDateString(),
            'channel' => 'Cash',
            'payout_method' => 'Cash',
            'reference_number' => 'REF-UNSIGNED-4D',
        ]);

        // 2. Disbursed exactly 3 days ago, unsigned -> should NOT trigger (must be strictly > 3 days)
        $unsignedBoundary = CashAdvance::create([
            'user_id' => $this->employee->id,
            'purpose' => 'Unsigned 3-day boundary CA',
            'amount' => 1000.00,
            'outstanding_balance' => 1000.00,
            'status' => 'disbursed',
            'expected_disbursement_date' => Carbon::now()->subDays(3)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->addDays(5)->toDateString(),
            'acknowledged_at' => null,
        ]);
        CashAdvanceDisbursement::create([
            'cash_advance_id' => $unsignedBoundary->id,
            'disbursed_by_id' => $this->admin->id,
            'granted_by' => $this->admin->name,
            'disbursement_date' => Carbon::now()->subDays(3)->toDateString(),
            'channel' => 'Cash',
            'payout_method' => 'Cash',
            'reference_number' => 'REF-UNSIGNED-3D',
        ]);

        // 3. Signed CA with liquidation past due -> must NOT trigger a compliance strike (monetary fee only)
        CashAdvance::create([
            'user_id' => $this->employee->id,
            'purpose' => 'Overdue liquidation CA',
            'amount' => 3000.00,
            'outstanding_balance' => 3000.00,
            'status' => 'signed',
            'expected_disbursement_date' => Carbon::now()->subDays(10)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->subDay()->toDateString(),
            'acknowledged_at' => Carbon::now()->subDays(9),
        ]);

        // Hit /me twice to verify idempotency and immediate penalized standing at 1 strike
        $first = $this->withHeaders($this->employeeHeaders())->getJson('/api/penalties/me');
        $second = $this->withHeaders($this->employeeHeaders())->getJson('/api/penalties/me');

        $first->assertOk()
            ->assertJsonPath('data.active_strikes_count', 1)
            ->assertJsonPath('data.standing', 'penalized')
            ->assertJsonPath('data.is_penalized', true);

        $second->assertOk()
            ->assertJsonPath('data.active_strikes_count', 1);

        $this->assertDatabaseCount('penalty_strikes', 1);
        $this->assertDatabaseHas('penalty_strikes', [
            'user_id' => $this->employee->id,
            'source_module' => 'cash_advance',
            'source_id' => $unsignedOverdue->id,
            'trigger_type' => 'ca_unsigned_overdue',
            'status' => 'active',
        ]);

        $strikes = collect($second->json('data.active_strikes'));
        $this->assertTrue($strikes->contains('redirect_path', "/cash-advances?view={$unsignedOverdue->id}"));
    }

    public function test_penalties_calculate_command_accrues_monetary_overdue_without_liquidation_strikes(): void
    {
        $ca = CashAdvance::create([
            'user_id' => $this->employee->id,
            'purpose' => 'Overdue via command',
            'amount' => 1000.00,
            'outstanding_balance' => 1000.00,
            'status' => 'signed',
            'expected_disbursement_date' => Carbon::now()->subDays(12)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->subDays(10)->toDateString(),
            'acknowledged_at' => Carbon::now()->subDays(11),
        ]);

        $this->artisan('penalties:calculate')->assertSuccessful();

        $this->assertDatabaseHas('penalties', [
            'cash_advance_id' => $ca->id,
            'penalty_amount' => 50.00,
        ]);
        $this->assertDatabaseMissing('penalty_strikes', [
            'user_id' => $this->employee->id,
            'source_id' => $ca->id,
        ]);
    }

    public function test_one_active_strike_blocks_submissions_and_signing_clears_per_item_until_hold_lifts(): void
    {
        [$ca1, $strike1] = $this->createUnsignedAdvanceWithStrike($this->employee, 1);

        // Also create an overdue unsigned granted Reimbursement with active strike (#2)
        $rmb2 = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Overdue unsigned reimbursement',
            'amount' => 900.00,
            'date' => Carbon::now()->subDays(6)->toDateString(),
            'status' => 'granted',
            'submitted_by_name' => $this->employee->name,
        ]);
        Payout::create([
            'reimbursement_id' => $rmb2->id,
            'request_date' => Carbon::now()->subDays(6)->toDateString(),
            'approved_at' => Carbon::now()->subDays(5),
            'granted_at' => Carbon::now()->subDays(4),
            'approved_by' => $this->admin->name,
            'granted_by' => $this->admin->name,
            'payout_method' => 'Cash',
            'status' => Payout::STATUS_DISBURSED,
            'amount' => 900.00,
            'granter_signature' => 'data:image/png;base64,granterSig',
        ]);
        $strike2 = PenaltyStrike::create([
            'user_id' => $this->employee->id,
            'cycle_number' => 1,
            'source_module' => 'reimbursement',
            'source_id' => $rmb2->id,
            'source_reference' => $rmb2->reference_no,
            'trigger_type' => 'rmb_unsigned_overdue',
            'reason' => 'Unsigned reimbursement payout > 3 days',
            'status' => 'active',
            'issued_by_name' => 'System',
        ]);

        $category = ExpenseCategory::firstOrCreate(['name' => 'Meals']);
        $receipt = Receipt::create([
            'uploaded_by' => $this->employee->id,
            'file_path' => 'receipts/hold_test.png',
            'file_hash' => str_repeat('b', 64),
            'file_type' => 'png',
            'file_size_bytes' => 512,
            'vendor_name' => 'Hold Vendor',
            'total_amount' => 250.00,
        ]);

        // 1. Blocked at 2 active strikes: POST /api/reimbursements -> 403 PENALTY_HOLD_ACTIVE
        $this->withHeaders($this->employeeHeaders())
            ->post('/api/reimbursements', [
                'description' => 'Blocked lunch claim',
                'expense_category_id' => $category->id,
                'event_type' => 'Client Meeting',
                'amount' => 250.00,
                'date' => Carbon::now()->toDateString(),
                'receipt_ids' => [$receipt->id],
                'report_file' => UploadedFile::fake()->create('report.pdf', 100, 'application/pdf'),
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'PENALTY_HOLD_ACTIVE')
            ->assertJsonPath('active_strikes_count', 2);

        // 2. Blocked at 2 active strikes: POST /api/cash-advances -> 403 PENALTY_HOLD_ACTIVE
        $this->withHeaders($this->employeeHeaders())
            ->post('/api/cash-advances', [
                'purpose' => 'Blocked cash advance',
                'amount' => 1500.00,
                'expected_disbursement_date' => Carbon::now()->addDay()->toDateString(),
                'expected_liquidation_date' => Carbon::now()->addDays(5)->toDateString(),
                'documents' => [UploadedFile::fake()->create('ca.pdf', 100, 'application/pdf')],
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'PENALTY_HOLD_ACTIVE')
            ->assertJsonPath('active_strikes_count', 2);

        // 3. Employee signs CA #1 -> ONLY strike1 clears (2 -> 1 active), strike2 stays active, hold still active
        $this->withHeaders($this->employeeHeaders())
            ->postJson("/api/cash-advances/{$ca1->id}/acknowledge", [
                'signature' => 'data:image/png;base64,signaturePayload',
            ])
            ->assertOk();

        $this->assertDatabaseHas('penalty_strikes', [
            'id' => $strike1->id,
            'status' => 'reset',
        ]);
        $this->assertDatabaseHas('penalty_strikes', [
            'id' => $strike2->id,
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action_type' => 'PENALTY_STRIKE_AUTO_CLEARED',
            'entity_type' => 'penalty_strike',
            'entity_id' => $strike1->id,
        ]);

        // Still blocked at 1 active strike!
        $this->withHeaders($this->employeeHeaders())
            ->post('/api/cash-advances', [
                'purpose' => 'Still blocked at 1 strike',
                'amount' => 1500.00,
                'expected_disbursement_date' => Carbon::now()->addDay()->toDateString(),
                'expected_liquidation_date' => Carbon::now()->addDays(5)->toDateString(),
                'documents' => [UploadedFile::fake()->create('ca2.pdf', 100, 'application/pdf')],
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'PENALTY_HOLD_ACTIVE')
            ->assertJsonPath('active_strikes_count', 1);

        // 4. Liquidation is still allowed while penalized (no deadlock)
        $liqReceipt = Receipt::create([
            'uploaded_by' => $this->employee->id,
            'file_path' => 'receipts/liq_hold_ok.png',
            'file_hash' => str_repeat('c', 64),
            'file_type' => 'png',
            'file_size_bytes' => 512,
            'vendor_name' => 'Liq Vendor',
            'total_amount' => 1000.00,
        ]);

        $this->withHeaders($this->employeeHeaders())
            ->postJson('/api/liquidations', [
                'cash_advance_id' => $ca1->id,
                'receipts' => [[
                    'id' => $liqReceipt->id,
                    'vendor_name' => 'Liq Vendor',
                    'transaction_date' => Carbon::now()->toDateString(),
                    'total_amount' => 1000.00,
                    'event_type' => 'Client Meeting',
                ]],
                'total_expense_amount' => 1000.00,
            ])
            ->assertStatus(210);

        // 5. Employee signs Reimbursement #2 -> strike2 clears (1 -> 0 active), standing becomes clear, hold lifted
        $this->withHeaders($this->employeeHeaders())
            ->postJson("/api/reimbursements/{$rmb2->id}/acknowledge", [
                'employee_signature' => 'data:image/png;base64,empRmbSig',
            ])
            ->assertOk();

        $this->assertDatabaseHas('penalty_strikes', [
            'id' => $strike2->id,
            'status' => 'reset',
        ]);

        $meAfter = $this->withHeaders($this->employeeHeaders())->getJson('/api/penalties/me');
        $meAfter->assertOk()
            ->assertJsonPath('data.active_strikes_count', 0)
            ->assertJsonPath('data.standing', 'clear')
            ->assertJsonPath('data.is_penalized', false);
        $this->assertCount(2, $meAfter->json('data.history_strikes'));

        // New Cash Advance succeeds now that active strikes == 0
        $this->withHeaders($this->employeeHeaders())
            ->post('/api/cash-advances', [
                'purpose' => 'Post-auto-clear CA',
                'amount' => 1200.00,
                'expected_disbursement_date' => Carbon::now()->addDay()->toDateString(),
                'expected_liquidation_date' => Carbon::now()->addDays(5)->toDateString(),
                'documents' => [UploadedFile::fake()->create('ca3.pdf', 100, 'application/pdf')],
            ])
            ->assertStatus(201);
    }

    public function test_appeal_endpoints_and_manual_admin_routes_are_removed(): void
    {
        [$ca, $strike] = $this->createUnsignedAdvanceWithStrike($this->employee, 1);

        $this->withHeaders($this->employeeHeaders())
            ->post('/api/penalties/appeals', ['explanation' => 'Should not exist'])
            ->assertStatus(404);

        $this->withHeaders($this->adminHeaders())
            ->postJson('/api/penalties/admin/appeals/1/review', ['decision' => 'approve'])
            ->assertStatus(404);

        $this->withHeaders($this->adminHeaders())
            ->postJson("/api/penalties/admin/strikes/{$strike->id}/waive", ['reason' => 'Removed'])
            ->assertStatus(404);

        $this->withHeaders($this->adminHeaders())
            ->postJson("/api/penalties/admin/users/{$this->employee->id}/reset", ['reason' => 'Removed'])
            ->assertStatus(404);

        // Model guard rejects manual_admin and liquidation_overdue trigger types
        foreach (['manual_admin', 'liquidation_overdue'] as $disallowed) {
            try {
                PenaltyStrike::create([
                    'user_id' => $this->employee->id,
                    'cycle_number' => 1,
                    'source_module' => 'cash_advance',
                    'source_id' => $ca->id,
                    'source_reference' => $ca->reference_no,
                    'trigger_type' => $disallowed,
                    'reason' => "Disallowed trigger {$disallowed}",
                    'status' => 'active',
                    'issued_by_name' => 'System',
                ]);
                $this->fail("Expected InvalidArgumentException when creating {$disallowed} strike.");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($disallowed, $e->getMessage());
            }
        }
    }

    public function test_admin_endpoints_reject_non_admin_with_403(): void
    {
        $this->withHeaders($this->employeeHeaders())->getJson('/api/penalties/admin/overview')->assertStatus(403);
        $this->withHeaders($this->employeeHeaders())->getJson('/api/penalties/admin/strikes')->assertStatus(403);
        $this->withHeaders($this->employeeHeaders())->getJson("/api/penalties/admin/users/{$this->employee->id}")->assertStatus(403);
    }

    public function test_admin_overview_and_strikes_filters(): void
    {
        $this->createUnsignedAdvanceWithStrike($this->employee, 1);
        $this->createUnsignedAdvanceWithStrike($this->employee, 2);
        $this->createUnsignedAdvanceWithStrike($this->otherEmployee, 1);

        User::create([
            'name' => 'Zoe Clean',
            'email' => 'zoe.clean@example.com',
            'role' => 'employee',
            'grade' => 'L1',
            'department' => 'Marketing',
        ]);

        $overview = $this->withHeaders($this->adminHeaders())
            ->getJson('/api/penalties/admin/overview');

        $overview->assertOk()
            ->assertJsonPath('data.kpis.penalized_count', 2)
            ->assertJsonPath('data.kpis.active_strikes_total', 3)
            ->assertJsonPath('data.kpis.auto_cleared_count', 0);

        $overview->assertJsonMissingPath('data.pending_appeals');
        $overview->assertJsonMissingPath('data.kpis.pending_appeals_count');
        $overview->assertJsonMissingPath('data.kpis.warning_count');
        $this->assertCount(2, $overview->json('data.standings'));

        $filteredStanding = $this->withHeaders($this->adminHeaders())
            ->getJson('/api/penalties/admin/overview?standing=penalized&search=Maria');
        $filteredStanding->assertOk();
        $this->assertCount(1, $filteredStanding->json('data.standings'));
        $this->assertEquals($this->employee->id, $filteredStanding->json('data.standings.0.id'));

        $strikesRes = $this->withHeaders($this->adminHeaders())
            ->getJson('/api/penalties/admin/strikes?status=active&module=cash_advance&search=Carlos');
        $strikesRes->assertOk();
        $this->assertCount(1, $strikesRes->json('data'));
    }

    public function test_penalty_strikes_block_hard_deletes(): void
    {
        [, $strike] = $this->createUnsignedAdvanceWithStrike($this->employee, 1);

        $this->expectException(\Exception::class);
        $strike->delete();
    }

    public function test_sync_triggers_rmb_unsigned_overdue_across_sources_idempotently_and_auto_clears_on_sign(): void
    {
        // 1. Manual reimbursement granted 4 days ago, unsigned -> SHOULD trigger rmb_unsigned_overdue
        $overdueManual = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Overdue unsigned manual reimbursement',
            'amount' => 1250.00,
            'date' => Carbon::now()->subDays(6)->toDateString(),
            'status' => 'granted',
            'submitted_by_name' => $this->employee->name,
        ]);
        Payout::create([
            'reimbursement_id' => $overdueManual->id,
            'request_date' => Carbon::now()->subDays(6)->toDateString(),
            'approved_at' => Carbon::now()->subDays(5),
            'granted_at' => Carbon::now()->subDays(4),
            'approved_by' => $this->admin->name,
            'granted_by' => $this->admin->name,
            'payout_method' => 'Cash',
            'status' => Payout::STATUS_DISBURSED,
            'amount' => 1250.00,
            'granter_signature' => 'data:image/png;base64,granterSig',
        ]);

        // 2. PRS reimbursement granted 5 days ago, unsigned -> SHOULD also trigger rmb_unsigned_overdue
        $overduePrs = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Overdue unsigned PRS reimbursement',
            'amount' => 850.00,
            'date' => Carbon::now()->subDays(7)->toDateString(),
            'status' => 'granted',
            'source_system' => 'prs',
            'prs_activity_id' => 777,
            'submitted_by_name' => $this->employee->name,
        ]);
        Payout::create([
            'reimbursement_id' => $overduePrs->id,
            'request_date' => Carbon::now()->subDays(7)->toDateString(),
            'approved_at' => Carbon::now()->subDays(6),
            'granted_at' => Carbon::now()->subDays(5),
            'approved_by' => $this->admin->name,
            'granted_by' => $this->admin->name,
            'payout_method' => 'Bank Transfer',
            'status' => Payout::STATUS_DISBURSED,
            'amount' => 850.00,
            'granter_signature' => 'data:image/png;base64,granterSig',
        ]);

        // 3. Granted exactly 3 days ago, unsigned -> should NOT trigger (must be strictly > 3 days)
        $boundaryRmb = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Boundary 3-day reimbursement',
            'amount' => 500.00,
            'date' => Carbon::now()->subDays(4)->toDateString(),
            'status' => 'granted',
            'submitted_by_name' => $this->employee->name,
        ]);
        Payout::create([
            'reimbursement_id' => $boundaryRmb->id,
            'request_date' => Carbon::now()->subDays(4)->toDateString(),
            'approved_at' => Carbon::now()->subDays(3),
            'granted_at' => Carbon::now()->subDays(3),
            'approved_by' => $this->admin->name,
            'granted_by' => $this->admin->name,
            'payout_method' => 'Cash',
            'status' => Payout::STATUS_DISBURSED,
            'amount' => 500.00,
            'granter_signature' => 'data:image/png;base64,granterSig',
        ]);

        // First sync via /api/penalties/me
        $first = $this->withHeaders($this->employeeHeaders())
            ->getJson('/api/penalties/me');

        $first->assertOk()
            ->assertJsonPath('data.active_strikes_count', 2)
            ->assertJsonPath('data.standing', 'penalized')
            ->assertJsonPath('data.is_penalized', true);

        $strikes = collect($first->json('data.active_strikes'));
        $this->assertTrue($strikes->every(fn ($s) => $s['source_module'] === 'reimbursement' && $s['trigger_type'] === 'rmb_unsigned_overdue'));
        $this->assertContains("/reimbursements?view={$overdueManual->id}", $strikes->pluck('redirect_path')->all());
        $this->assertContains("/reimbursements?view={$overduePrs->id}", $strikes->pluck('redirect_path')->all());

        // Signing ONLY overdueManual clears ONLY overdueManual's strike (2 -> 1)
        $ack = $this->withHeaders($this->employeeHeaders())
            ->postJson("/api/reimbursements/{$overdueManual->id}/acknowledge", [
                'employee_signature' => 'data:image/png;base64,lateEmpSig',
            ]);
        $ack->assertOk();
        $this->assertNotNull($ack->json('data.payout.acknowledged_at'));

        $this->assertSame(
            1,
            PenaltyStrike::where('user_id', $this->employee->id)->where('status', 'active')->count()
        );
        $this->assertDatabaseHas('penalty_strikes', [
            'user_id' => $this->employee->id,
            'source_module' => 'reimbursement',
            'source_id' => $overdueManual->id,
            'status' => 'reset',
        ]);
        $this->assertDatabaseHas('penalty_strikes', [
            'user_id' => $this->employee->id,
            'source_module' => 'reimbursement',
            'source_id' => $overduePrs->id,
            'status' => 'active',
        ]);

        // penalties:calculate must also pick up a user who ONLY has an unsigned granted reimbursement
        $otherRmb = Reimbursement::create([
            'user_id' => $this->otherEmployee->id,
            'description' => 'Other employee unsigned reimbursement',
            'amount' => 450.00,
            'date' => Carbon::now()->subDays(5)->toDateString(),
            'status' => 'granted',
            'submitted_by_name' => $this->otherEmployee->name,
        ]);
        Payout::create([
            'reimbursement_id' => $otherRmb->id,
            'request_date' => Carbon::now()->subDays(5)->toDateString(),
            'approved_at' => Carbon::now()->subDays(5),
            'granted_at' => Carbon::now()->subDays(4),
            'approved_by' => $this->admin->name,
            'granted_by' => $this->admin->name,
            'payout_method' => 'Cash',
            'status' => Payout::STATUS_DISBURSED,
            'amount' => 450.00,
            'granter_signature' => 'data:image/png;base64,granterSig',
        ]);

        $this->artisan('penalties:calculate')->assertExitCode(0);

        $this->assertDatabaseHas('penalty_strikes', [
            'user_id' => $this->otherEmployee->id,
            'source_module' => 'reimbursement',
            'source_id' => $otherRmb->id,
            'trigger_type' => 'rmb_unsigned_overdue',
            'status' => 'active',
        ]);
    }

    public function test_one_active_strike_blocks_prs_and_ts_cash_advance_and_reimbursement_submissions(): void
    {
        config([
            'services.prs.internal_secret'       => 'prs-test-secret',
            'services.prs.reimbursement_api_key' => 'prs-api-key',
            'services.ts.internal_secret'        => 'ts-test-secret',
        ]);

        $this->createUnsignedAdvanceWithStrike($this->employee, 1);

        // 1. PRS Planned Activity Cash Advance is blocked at 1 active strike
        $this->postJson('/api/internal/prs/cash-advances', [
            'itinerary_id'               => 9101,
            'employee_email'             => $this->employee->email,
            'employee_name'              => $this->employee->name,
            'purpose'                    => 'Field visit travel advance',
            'client_name'                => 'St. Luke Medical Center',
            'amount'                     => 3500.00,
            'expected_disbursement_date' => Carbon::now()->addDays(2)->toDateString(),
            'expected_liquidation_date'  => Carbon::now()->addDays(10)->toDateString(),
        ], [
            'X-Internal-Secret' => 'prs-test-secret',
            'Accept'            => 'application/json',
        ])
            ->assertForbidden()
            ->assertJsonPath('code', 'PENALTY_HOLD_ACTIVE')
            ->assertJsonPath('active_strikes_count', 1);

        // 2. PRS Activity Reimbursement is blocked at 1 active strike
        $this->post('/api/internal/prs/reimbursements', [
            'activity_id'    => 9102,
            'employee_email' => $this->employee->email,
            'employee_name'  => $this->employee->name,
            'amount'         => 1250.00,
            'activity_date'  => Carbon::now()->toDateString(),
            'description'    => 'PRS field meal expense',
            'receipts'       => [UploadedFile::fake()->image('prs_receipt.jpg', 40, 40)],
        ], [
            'X-Internal-Secret' => 'prs-test-secret',
            'Accept'            => 'application/json',
        ])
            ->assertForbidden()
            ->assertJsonPath('code', 'PENALTY_HOLD_ACTIVE')
            ->assertJsonPath('active_strikes_count', 1);

        // 3. PRS API Reimbursement import is blocked at 1 active strike
        $this->postJson('/api/reimbursements/prs-requests', [
            'source_system'        => 'prs',
            'source_submission_id' => '9103',
            'is_request'           => true,
            'is_reimbursed'        => false,
            'source_user'          => [
                'email'      => $this->employee->email,
                'name'       => $this->employee->name,
                'department' => 'Sales',
            ],
            'receipt' => [
                'invoice_number'     => 'INV-PRS-9103',
                'transaction_date'   => Carbon::now()->toDateString(),
                'tin'                => '123-456-789-000',
                'vendor_name'        => 'Test Vendor',
                'vat_classification' => 'vat',
                'total_amount'       => 800.00,
                'vat_amount'         => 85.71,
            ],
            'reimbursement' => [
                'description' => 'PRS API import claim',
                'amount'      => 800.00,
                'date'        => Carbon::now()->toDateString(),
            ],
        ], [
            'Authorization' => 'Bearer prs-api-key',
            'Accept'        => 'application/json',
        ])
            ->assertForbidden()
            ->assertJsonPath('code', 'PENALTY_HOLD_ACTIVE')
            ->assertJsonPath('active_strikes_count', 1);

        // 4. TS Ticket Reimbursement is blocked at 1 active strike
        $this->post('/api/internal/ts/reimbursements', [
            'ticket_id'      => 9104,
            'ticket_number'  => 'TKT-9104',
            'employee_email' => $this->employee->email,
            'employee_name'  => $this->employee->name,
            'amount'         => 950.00,
            'expense_date'   => Carbon::now()->toDateString(),
            'description'    => 'TS onsite repair transport',
            'receipts'       => [UploadedFile::fake()->image('ts_receipt.jpg', 40, 40)],
        ], [
            'X-Internal-Secret' => 'ts-test-secret',
            'Accept'            => 'application/json',
        ])
            ->assertForbidden()
            ->assertJsonPath('code', 'PENALTY_HOLD_ACTIVE')
            ->assertJsonPath('active_strikes_count', 1);

        // 5. Non-penalized employee still succeeds via PRS
        $this->postJson('/api/internal/prs/cash-advances', [
            'itinerary_id'               => 9105,
            'employee_email'             => $this->otherEmployee->email,
            'employee_name'              => $this->otherEmployee->name,
            'purpose'                    => 'Field visit travel advance',
            'client_name'                => 'St. Luke Medical Center',
            'amount'                     => 2500.00,
            'expected_disbursement_date' => Carbon::now()->addDays(2)->toDateString(),
            'expected_liquidation_date'  => Carbon::now()->addDays(10)->toDateString(),
        ], [
            'X-Internal-Secret' => 'prs-test-secret',
            'Accept'            => 'application/json',
        ])
            ->assertCreated()
            ->assertJsonPath('itinerary_id', 9105);
    }

    public function test_admin_overview_includes_monetary_only_employee_and_totals_with_escaped_like(): void
    {
        $advance = CashAdvance::create([
            'user_id' => $this->otherEmployee->id,
            'purpose' => 'Overdue field kit advance',
            'amount' => 1500.00,
            'outstanding_balance' => 1600.00,
            'expected_disbursement_date' => Carbon::now()->subDays(20)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->addDays(5)->toDateString(),
            'status' => 'overdue',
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

        $response = $this->getJson('/api/penalties/admin/overview', $this->adminHeaders())
            ->assertOk();

        $standings = collect($response->json('data.standings'));
        $carlosRow = $standings->firstWhere('user_id', $this->otherEmployee->id);

        $this->assertNotNull($carlosRow);
        $this->assertSame(0, $carlosRow['active_strikes_count']);
        $this->assertSame('clear', $carlosRow['standing']);
        $this->assertSame(0, $carlosRow['total_strikes_count']);
        $this->assertEquals(100.0, $carlosRow['overdue_monetary_total']);
        $this->assertSame(2, $carlosRow['overdue_monetary_count']);

        // Literal % search must NOT act as wildcard matching all users
        $wildcardRes = $this->getJson('/api/penalties/admin/overview?search=' . urlencode('100%'), $this->adminHeaders())
            ->assertOk();
        $this->assertCount(0, $wildcardRes->json('data.standings'));

        // Search > 100 chars rejected with 422
        $tooLong = str_repeat('a', 101);
        $this->getJson('/api/penalties/admin/overview?search=' . $tooLong, $this->adminHeaders())
            ->assertStatus(422);
    }

    public function test_admin_employee_detail_enforces_rbac_and_404(): void
    {
        $this->getJson("/api/penalties/admin/users/{$this->employee->id}", $this->employeeHeaders())
            ->assertForbidden();

        $this->getJson('/api/penalties/admin/users/999999', $this->adminHeaders())
            ->assertNotFound();
    }

    public function test_admin_employee_detail_returns_deduplicated_audit_trail_and_breakdown(): void
    {
        $advance = CashAdvance::create([
            'user_id' => $this->employee->id,
            'purpose' => 'Provincial client audit',
            'amount' => 3000.00,
            'outstanding_balance' => 3100.00,
            'expected_disbursement_date' => Carbon::now()->subDays(25)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->addDays(10)->toDateString(),
            'status' => 'overdue',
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

        \App\Modules\AuditLogs\Services\AuditLogService::log(
            actorId: 0,
            actorRole: 'system',
            actionType: 'OVERDUE_PENALTY',
            entityType: 'cash_advance',
            entityId: (int) $advance->id,
            beforeState: ['outstanding_balance' => 3000.00, 'status' => 'disbursed'],
            afterState: [
                'outstanding_balance' => 3100.00,
                'status' => 'overdue',
                'days_overdue' => 2,
                'penalties_added' => 100.00,
            ],
            ipAddress: '127.0.0.1'
        );

        \App\Modules\AuditLogs\Services\AuditLogService::log(
            actorId: 0,
            actorRole: 'system',
            actionType: 'OVERDUE_PENALTY_REVERTED',
            entityType: 'cash_advance',
            entityId: (int) $advance->id,
            beforeState: ['outstanding_balance' => 3150.00, 'status' => 'overdue'],
            afterState: [
                'outstanding_balance' => 3100.00,
                'status' => 'overdue',
                'reverted_days' => 1,
            ],
            ipAddress: '127.0.0.1'
        );

        // One active unsigned-payout strike with raw audit log
        $strike = PenaltyStrike::create([
            'user_id' => $this->employee->id,
            'cycle_number' => 1,
            'source_module' => 'cash_advance',
            'source_id' => $advance->id,
            'source_reference' => $advance->reference_no,
            'trigger_type' => 'ca_unsigned_overdue',
            'reason' => 'Cash advance unsigned past 3-day grace period.',
            'status' => 'active',
            'issued_by_name' => 'System',
        ]);

        \App\Modules\AuditLogs\Services\AuditLogService::log(
            actorId: 0,
            actorRole: 'system',
            actionType: 'PENALTY_STRIKE_ISSUED',
            entityType: 'penalty_strike',
            entityId: (int) $strike->id,
            beforeState: null,
            afterState: $strike->toArray(),
            ipAddress: '127.0.0.1'
        );

        $response = $this->getJson("/api/penalties/admin/users/{$this->employee->id}", $this->adminHeaders())
            ->assertOk()
            ->assertJsonPath('data.user.id', $this->employee->id)
            ->assertJsonPath('data.active_strikes_count', 1)
            ->assertJsonPath('data.standing', 'penalized')
            ->assertJsonPath('data.is_penalized', true)
            ->assertJsonPath('data.totals.total_strikes_count', 1)
            ->assertJsonPath('data.totals.overdue_monetary_count', 2);

        $this->assertEquals(100.0, $response->json('data.totals.overdue_monetary_total'));
        $this->assertEquals(100.0, $response->json('data.overdue_monetary_penalties.total_amount'));

        $trail = collect($response->json('data.audit_trail'));
        $overdueEvents = $trail->where('action_type', 'OVERDUE_PENALTY');
        $revertedEvents = $trail->where('action_type', 'OVERDUE_PENALTY_REVERTED');
        $strikeEvents = $trail->where('action_type', 'PENALTY_STRIKE_ISSUED');

        $this->assertCount(1, $overdueEvents);
        $this->assertStringContainsString('PHP 100.00', (string) $overdueEvents->first()['comment']);
        $this->assertCount(1, $revertedEvents);
        $this->assertStringContainsString('Reverted 1 overdue penalty day', (string) $revertedEvents->first()['comment']);
        $this->assertCount(1, $strikeEvents);
        $this->assertSame('Cash advance unsigned past 3-day grace period.', $strikeEvents->first()['comment']);
    }

    public function test_admin_employee_detail_handles_spotless_employee_cleanly(): void
    {
        $response = $this->getJson("/api/penalties/admin/users/{$this->otherEmployee->id}", $this->adminHeaders())
            ->assertOk()
            ->assertJsonPath('data.user.id', $this->otherEmployee->id)
            ->assertJsonPath('data.active_strikes_count', 0)
            ->assertJsonPath('data.standing', 'clear')
            ->assertJsonPath('data.is_penalized', false)
            ->assertJsonPath('data.totals.total_strikes_count', 0)
            ->assertJsonPath('data.totals.overdue_monetary_count', 0);

        $this->assertEquals(0.0, $response->json('data.totals.overdue_monetary_total'));
        $this->assertSame([], $response->json('data.all_strikes'));
        $this->assertSame([], $response->json('data.overdue_monetary_penalties.records'));
        $this->assertSame([], $response->json('data.audit_trail'));
    }

    public function test_my_strike_audit_trail_returns_own_entries_and_404_for_others(): void
    {
        [, $strike] = $this->createUnsignedAdvanceWithStrike($this->employee, 11);

        \App\Modules\AuditLogs\Services\AuditLogService::log(
            actorId: 0,
            actorRole: 'system',
            actionType: 'PENALTY_STRIKE_ISSUED',
            entityType: 'penalty_strike',
            entityId: (int) $strike->id,
            beforeState: null,
            afterState: $strike->toArray(),
            ipAddress: '127.0.0.1'
        );

        // Strike without a raw audit log -> synthesized issued entry
        [, $seededStrike] = $this->createUnsignedAdvanceWithStrike($this->employee, 12);

        $response = $this->withHeaders($this->employeeHeaders())
            ->getJson("/api/penalties/me/strikes/{$strike->id}/audit-trail")
            ->assertOk();

        $trail = collect($response->json('data'));
        $this->assertCount(1, $trail->where('action_type', 'PENALTY_STRIKE_ISSUED'));
        $this->assertSame('Compliance strike #11', $trail->first()['comment']);

        $synthTrail = collect(
            $this->withHeaders($this->employeeHeaders())
                ->getJson("/api/penalties/me/strikes/{$seededStrike->id}/audit-trail")
                ->assertOk()
                ->json('data')
        );
        $this->assertCount(1, $synthTrail);
        $this->assertSame('synth-strike-issued-' . $seededStrike->id, $synthTrail->first()['id']);
        $this->assertSame('Compliance strike #12', $synthTrail->first()['comment']);

        [, $otherStrike] = $this->createUnsignedAdvanceWithStrike($this->otherEmployee, 13);

        $this->withHeaders($this->employeeHeaders())
            ->getJson("/api/penalties/me/strikes/{$otherStrike->id}/audit-trail")
            ->assertNotFound();

        $this->withHeaders($this->employeeHeaders())
            ->getJson('/api/penalties/me/strikes/999999/audit-trail')
            ->assertNotFound();
    }
}
