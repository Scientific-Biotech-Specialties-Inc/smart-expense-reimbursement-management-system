<?php

namespace Tests\Feature;

use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\CashAdvances\Models\CashAdvanceDisbursement;
use App\Modules\Liquidations\Models\Liquidation;
use App\Modules\Liquidations\Models\PenaltyRecord;
use App\Modules\Penalties\Models\PenaltyAppeal;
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

    private function createStrike(User $user, int $index, array $overrides = []): PenaltyStrike
    {
        $ca = CashAdvance::create([
            'user_id' => $user->id,
            'purpose' => "Advance {$index}",
            'amount' => 1000.00,
            'outstanding_balance' => 1000.00,
            'status' => 'signed',
            'expected_disbursement_date' => Carbon::now()->subDays(10)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->addDays(10)->toDateString(),
            'acknowledged_at' => Carbon::now()->subDays(9),
        ]);

        return PenaltyStrike::create(array_merge([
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
            'expected_liquidation_date' => Carbon::now()->addDays(5)->toDateString(),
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
            ->assertJsonPath('data.strike_limit', 3)
            ->assertJsonPath('data.standing', 'clear')
            ->assertJsonPath('data.is_penalized', false)
            ->assertJsonPath('data.current_cycle', 1)
            ->assertJsonPath('data.pending_appeal', null)
            ->assertJsonPath('data.overdue_monetary_penalties.total_amount', 50);

        $this->assertCount(1, $response->json('data.overdue_monetary_penalties.records'));
        $this->assertEquals($ca->reference_no, $response->json('data.overdue_monetary_penalties.records.0.reference_no'));
    }

    public function test_sync_user_strikes_triggers_ca_unsigned_overdue_and_liquidation_overdue_idempotently(): void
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

        // 3. Signed CA with liquidation past due and no active/settled liquidation -> SHOULD trigger liquidation_overdue
        $liquidationOverdue = CashAdvance::create([
            'user_id' => $this->employee->id,
            'purpose' => 'Overdue liquidation CA',
            'amount' => 3000.00,
            'outstanding_balance' => 3000.00,
            'status' => 'signed',
            'expected_disbursement_date' => Carbon::now()->subDays(10)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->subDay()->toDateString(),
            'acknowledged_at' => Carbon::now()->subDays(9),
        ]);

        // 4. Signed CA past due BUT has pending liquidation -> should NOT trigger liquidation_overdue
        $pausedAdvance = CashAdvance::create([
            'user_id' => $this->employee->id,
            'purpose' => 'Paused liquidation CA',
            'amount' => 2500.00,
            'outstanding_balance' => 2500.00,
            'status' => 'signed',
            'expected_disbursement_date' => Carbon::now()->subDays(10)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->subDay()->toDateString(),
            'acknowledged_at' => Carbon::now()->subDays(9),
        ]);
        Liquidation::create([
            'cash_advance_id' => $pausedAdvance->id,
            'user_id' => $this->employee->id,
            'status' => 'pending',
            'reimbursement_ids' => [],
            'total_expense_amount' => 2500.00,
            'outstanding_balance' => 2500.00,
        ]);

        // Hit /me twice to verify idempotency
        $first = $this->withHeaders($this->employeeHeaders())->getJson('/api/penalties/me');
        $second = $this->withHeaders($this->employeeHeaders())->getJson('/api/penalties/me');

        $first->assertOk()
            ->assertJsonPath('data.active_strikes_count', 2)
            ->assertJsonPath('data.standing', 'warning')
            ->assertJsonPath('data.is_penalized', false);

        $second->assertOk()
            ->assertJsonPath('data.active_strikes_count', 2);

        $this->assertDatabaseCount('penalty_strikes', 2);
        $this->assertDatabaseHas('penalty_strikes', [
            'user_id' => $this->employee->id,
            'source_module' => 'cash_advance',
            'source_id' => $unsignedOverdue->id,
            'trigger_type' => 'ca_unsigned_overdue',
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('penalty_strikes', [
            'user_id' => $this->employee->id,
            'source_module' => 'cash_advance',
            'source_id' => $liquidationOverdue->id,
            'trigger_type' => 'liquidation_overdue',
            'status' => 'active',
        ]);

        $strikes = collect($second->json('data.active_strikes'));
        $this->assertTrue($strikes->contains('redirect_path', "/cash-advances?view={$unsignedOverdue->id}"));
        $this->assertTrue($strikes->contains('redirect_path', "/cash-advances?view={$liquidationOverdue->id}"));
    }

    public function test_penalties_calculate_command_also_syncs_compliance_strikes(): void
    {
        $ca = CashAdvance::create([
            'user_id' => $this->employee->id,
            'purpose' => 'Overdue via command',
            'amount' => 1000.00,
            'outstanding_balance' => 1000.00,
            'status' => 'signed',
            'expected_disbursement_date' => Carbon::now()->subDays(12)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->subDays(2)->toDateString(),
            'acknowledged_at' => Carbon::now()->subDays(11),
        ]);

        $this->artisan('penalties:calculate')->assertSuccessful();

        $this->assertDatabaseHas('penalty_strikes', [
            'user_id' => $this->employee->id,
            'source_module' => 'cash_advance',
            'source_id' => $ca->id,
            'trigger_type' => 'liquidation_overdue',
            'status' => 'active',
        ]);
    }

    public function test_three_strikes_blocks_reimbursement_and_cash_advance_creation_but_allows_signing_and_liquidation(): void
    {
        $this->createStrike($this->employee, 1);
        $this->createStrike($this->employee, 2);
        $this->createStrike($this->employee, 3);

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

        // 1. Blocked: POST /api/reimbursements -> 403 PENALTY_HOLD_ACTIVE
        $reimbRes = $this->withHeaders($this->employeeHeaders())
            ->post('/api/reimbursements', [
                'description' => 'Blocked lunch claim',
                'expense_category_id' => $category->id,
                'event_type' => 'Client Meeting',
                'amount' => 250.00,
                'date' => Carbon::now()->toDateString(),
                'receipt_ids' => [$receipt->id],
                'report_file' => UploadedFile::fake()->create('report.pdf', 100, 'application/pdf'),
            ]);

        $reimbRes->assertStatus(403)
            ->assertJsonPath('code', 'PENALTY_HOLD_ACTIVE')
            ->assertJsonPath('active_strikes_count', 3);

        // 2. Blocked: POST /api/cash-advances -> 403 PENALTY_HOLD_ACTIVE
        $caRes = $this->withHeaders($this->employeeHeaders())
            ->post('/api/cash-advances', [
                'purpose' => 'Blocked cash advance',
                'amount' => 1500.00,
                'expected_disbursement_date' => Carbon::now()->addDay()->toDateString(),
                'expected_liquidation_date' => Carbon::now()->addDays(5)->toDateString(),
                'documents' => [UploadedFile::fake()->create('ca.pdf', 100, 'application/pdf')],
            ]);

        $caRes->assertStatus(403)
            ->assertJsonPath('code', 'PENALTY_HOLD_ACTIVE')
            ->assertJsonPath('active_strikes_count', 3);

        // 3. Allowed (no deadlock): POST /api/cash-advances/{id}/acknowledge
        $disbursedAdvance = CashAdvance::create([
            'user_id' => $this->employee->id,
            'purpose' => 'Must still allow signing',
            'amount' => 1000.00,
            'outstanding_balance' => 1000.00,
            'status' => 'disbursed',
            'expected_disbursement_date' => Carbon::now()->subDays(5)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->addDays(5)->toDateString(),
            'acknowledged_at' => null,
        ]);

        $ackRes = $this->withHeaders($this->employeeHeaders())
            ->postJson("/api/cash-advances/{$disbursedAdvance->id}/acknowledge", [
                'signature' => 'data:image/png;base64,signaturePayload',
            ]);
        $ackRes->assertOk();

        // 4. Allowed (no deadlock): POST /api/liquidations
        $liqReceipt = Receipt::create([
            'uploaded_by' => $this->employee->id,
            'file_path' => 'receipts/liq_hold_ok.png',
            'file_hash' => str_repeat('c', 64),
            'file_type' => 'png',
            'file_size_bytes' => 512,
            'vendor_name' => 'Liq Vendor',
            'total_amount' => 1000.00,
        ]);

        $liqRes = $this->withHeaders($this->employeeHeaders())
            ->postJson('/api/liquidations', [
                'cash_advance_id' => $disbursedAdvance->id,
                'receipts' => [[
                    'id' => $liqReceipt->id,
                    'vendor_name' => 'Liq Vendor',
                    'transaction_date' => Carbon::now()->toDateString(),
                    'total_amount' => 1000.00,
                    'event_type' => 'Client Meeting',
                ]],
                'total_expense_amount' => 1000.00,
            ]);
        $liqRes->assertStatus(210);
    }

    public function test_employee_appeal_submission_validation_and_duplicate_conflict(): void
    {
        // Cannot submit appeal with < 3 strikes
        $this->createStrike($this->employee, 1);

        $tooEarly = $this->withHeaders($this->employeeHeaders())
            ->post('/api/penalties/appeals', [
                'explanation' => 'I was traveling in an area without internet access.',
                'letter_file' => UploadedFile::fake()->create('letter.pdf', 200, 'application/pdf'),
            ]);
        $tooEarly->assertStatus(422);

        // Reach 3 strikes
        $this->createStrike($this->employee, 2);
        $this->createStrike($this->employee, 3);

        // Reject invalid mime type
        $badFile = $this->withHeaders($this->employeeHeaders())
            ->post('/api/penalties/appeals', [
                'explanation' => 'Please accept my compliance appeal letter.',
                'letter_file' => UploadedFile::fake()->create('letter.exe', 100, 'application/octet-stream'),
            ]);
        $badFile->assertStatus(422);

        // Valid appeal succeeds (201)
        $file = UploadedFile::fake()->create('appeal-letter.pdf', 300, 'application/pdf');
        $created = $this->withHeaders($this->employeeHeaders())
            ->post('/api/penalties/appeals', [
                'explanation' => 'I delayed the liquidation due to extended fieldwork.',
                'letter_file' => $file,
            ]);

        $created->assertStatus(201)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.letter_file_name', 'appeal-letter.pdf')
            ->assertJsonPath('data.cycle_number', 1);

        $this->assertArrayNotHasKey('letter_type', $created->json('data'));

        $appeal = PenaltyAppeal::firstOrFail();
        $this->assertStringStartsWith('penalties/appeals/', $appeal->letter_file_path);
        $this->assertEquals(64, strlen($appeal->letter_file_hash));
        Storage::disk('supabase')->assertExists($appeal->letter_file_path);

        $this->assertDatabaseHas('audit_logs', [
            'action_type' => 'PENALTY_APPEAL_SUBMITTED',
            'entity_type' => 'penalty_appeal',
            'entity_id' => $appeal->id,
        ]);

        // Duplicate pending appeal in same cycle -> 409 Conflict
        $duplicate = $this->withHeaders($this->employeeHeaders())
            ->post('/api/penalties/appeals', [
                'explanation' => 'Submitting another duplicate appeal in the same cycle.',
                'letter_file' => UploadedFile::fake()->create('second.pdf', 100, 'application/pdf'),
            ]);
        $duplicate->assertStatus(409);
    }

    public function test_admin_endpoints_reject_non_admin_with_403(): void
    {
        $this->withHeaders($this->employeeHeaders())->getJson('/api/penalties/admin/overview')->assertStatus(403);
        $this->withHeaders($this->employeeHeaders())->getJson('/api/penalties/admin/strikes')->assertStatus(403);
        $this->withHeaders($this->employeeHeaders())->postJson('/api/penalties/admin/appeals/1/review', ['decision' => 'approve'])->assertStatus(403);
    }

    public function test_admin_overview_and_strikes_filters(): void
    {
        $this->createStrike($this->employee, 1);
        $this->createStrike($this->employee, 2);
        $this->createStrike($this->employee, 3);
        $this->createStrike($this->otherEmployee, 1);

        PenaltyAppeal::create([
            'user_id' => $this->employee->id,
            'cycle_number' => 1,
            'explanation' => 'Detailed explanation for delayed liquidation.',
            'letter_file_path' => 'penalties/appeals/test.pdf',
            'letter_file_name' => 'test.pdf',
            'letter_mime_type' => 'application/pdf',
            'letter_file_hash' => str_repeat('d', 64),
            'status' => 'pending',
        ]);

        $zeroStrikeEmployee = User::create([
            'name' => 'Zoe Clean',
            'email' => 'zoe.clean@example.com',
            'role' => 'employee',
            'grade' => 'L1',
            'department' => 'Marketing',
        ]);

        $overview = $this->withHeaders($this->adminHeaders())
            ->getJson('/api/penalties/admin/overview');

        $overview->assertOk()
            ->assertJsonPath('data.kpis.penalized_count', 1)
            ->assertJsonPath('data.kpis.warning_count', 1)
            ->assertJsonPath('data.kpis.pending_appeals_count', 1)
            ->assertJsonPath('data.kpis.resolved_cycles_count', 0);

        $this->assertCount(1, $overview->json('data.pending_appeals'));
        $this->assertCount(3, $overview->json('data.pending_appeals.0.active_strikes'));
        $this->assertCount(2, $overview->json('data.standings'));
        $this->assertSame(1, $overview->json('data.standings.0.current_cycle'));
        $overview->assertJsonMissingPath('data.employees');

        $filteredStanding = $this->withHeaders($this->adminHeaders())
            ->getJson('/api/penalties/admin/overview?standing=penalized&search=Maria');
        $filteredStanding->assertOk();
        $this->assertCount(1, $filteredStanding->json('data.standings'));
        $this->assertEquals($this->employee->id, $filteredStanding->json('data.standings.0.id'));
        $filteredStanding->assertJsonMissingPath('data.employees');

        $strikesRes = $this->withHeaders($this->adminHeaders())
            ->getJson('/api/penalties/admin/strikes?status=active&module=cash_advance&search=Carlos');
        $strikesRes->assertOk();
        $this->assertCount(1, $strikesRes->json('data'));
    }

    public function test_admin_appeal_review_reject_then_resubmit_and_approve_resets_strikes_and_lifts_hold(): void
    {
        // Setup monetary PenaltyRecord to confirm it remains untouched
        $caForMonetary = CashAdvance::create([
            'user_id' => $this->employee->id,
            'purpose' => 'Monetary penalty preservation',
            'amount' => 1000.00,
            'outstanding_balance' => 0.00,
            'status' => 'liquidated',
            'expected_disbursement_date' => Carbon::now()->subDays(10)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->subDays(8)->toDateString(),
            'acknowledged_at' => Carbon::now()->subDays(9),
        ]);
        $monetaryRecord = PenaltyRecord::create([
            'cash_advance_id' => $caForMonetary->id,
            'days_overdue' => 1,
            'penalty_amount' => 50.00,
        ]);

        $this->createStrike($this->employee, 1);
        $this->createStrike($this->employee, 2);
        $this->createStrike($this->employee, 3);

        // Self-approval check: admin has an appeal on their own user_id -> 403
        $selfAppeal = PenaltyAppeal::create([
            'user_id' => $this->admin->id,
            'cycle_number' => 1,
            'explanation' => 'Self appeal should be blocked.',
            'letter_file_path' => 'penalties/appeals/self.pdf',
            'letter_file_name' => 'self.pdf',
            'letter_mime_type' => 'application/pdf',
            'letter_file_hash' => str_repeat('e', 64),
            'status' => 'pending',
        ]);

        $this->withHeaders($this->adminHeaders())
            ->postJson("/api/penalties/admin/appeals/{$selfAppeal->id}/review", [
                'decision' => 'approve',
            ])
            ->assertStatus(403);

        // Employee submits appeal
        $this->withHeaders($this->employeeHeaders())
            ->post('/api/penalties/appeals', [
                'explanation' => 'Initial appeal explanation with details.',
                'letter_file' => UploadedFile::fake()->create('initial.pdf', 100, 'application/pdf'),
            ])->assertStatus(201);

        $firstAppeal = PenaltyAppeal::where('user_id', $this->employee->id)->latest('id')->firstOrFail();

        // Reject without comment -> 422
        $this->withHeaders($this->adminHeaders())
            ->postJson("/api/penalties/admin/appeals/{$firstAppeal->id}/review", [
                'decision' => 'reject',
                'comment' => '   ',
            ])->assertStatus(422);

        // Reject with comment -> 200
        $this->withHeaders($this->adminHeaders())
            ->postJson("/api/penalties/admin/appeals/{$firstAppeal->id}/review", [
                'decision' => 'reject',
                'comment' => 'Please attach supervisor endorsement.',
            ])->assertOk()
            ->assertJsonPath('data.status', 'rejected');

        // Employee can resubmit after rejection
        $this->withHeaders($this->employeeHeaders())
            ->post('/api/penalties/appeals', [
                'explanation' => 'Updated appeal with supervisor endorsement attached.',
                'letter_file' => UploadedFile::fake()->create('endorsed.pdf', 100, 'application/pdf'),
            ])->assertStatus(201);

        $secondAppeal = PenaltyAppeal::where('user_id', $this->employee->id)->latest('id')->firstOrFail();

        // Admin approves second appeal -> resets strikes to 0/3, increments cycle, lifts hold
        $approveRes = $this->withHeaders($this->adminHeaders())
            ->postJson("/api/penalties/admin/appeals/{$secondAppeal->id}/review", [
                'decision' => 'approve',
                'comment' => 'Approved. Keep liquidation dates on track.',
            ]);
        $approveRes->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $meAfter = $this->withHeaders($this->employeeHeaders())->getJson('/api/penalties/me');
        $meAfter->assertOk()
            ->assertJsonPath('data.active_strikes_count', 0)
            ->assertJsonPath('data.standing', 'clear')
            ->assertJsonPath('data.is_penalized', false)
            ->assertJsonPath('data.current_cycle', 2);

        $overviewAfter = $this->withHeaders($this->adminHeaders())->getJson('/api/penalties/admin/overview?search=Maria');
        $overviewAfter->assertOk()
            ->assertJsonPath('data.standings.0.current_cycle', 2)
            ->assertJsonPath('data.standings.0.active_strikes_count', 0)
            ->assertJsonPath('data.standings.0.standing', 'clear');

        $this->assertCount(3, $meAfter->json('data.history_strikes'));
        $this->assertDatabaseMissing('penalty_strikes', [
            'user_id' => $this->employee->id,
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('penalty_strikes', [
            'user_id' => $this->employee->id,
            'status' => 'reset',
            'appeal_id' => $secondAppeal->id,
            'resolved_by_id' => $this->admin->id,
        ]);

        // Monetary penalties table untouched
        $this->assertDatabaseHas('penalties', ['id' => $monetaryRecord->id, 'penalty_amount' => 50.00]);

        // Hold lifted: employee can now create a new Cash Advance
        $caAfter = $this->withHeaders($this->employeeHeaders())
            ->post('/api/cash-advances', [
                'purpose' => 'Post-approval CA',
                'amount' => 1200.00,
                'expected_disbursement_date' => Carbon::now()->addDay()->toDateString(),
                'expected_liquidation_date' => Carbon::now()->addDays(5)->toDateString(),
                'documents' => [UploadedFile::fake()->create('ca.pdf', 100, 'application/pdf')],
            ]);
        $caAfter->assertStatus(201);
    }

    public function test_admin_waive_reset_and_manual_strike_removal(): void
    {
        $strike1 = $this->createStrike($this->employee, 1);
        $this->createStrike($this->employee, 2);

        // Manual strike issuance and record picker routes are removed
        $this->withHeaders($this->adminHeaders())
            ->postJson('/api/penalties/admin/strikes', [
                'user_id' => $this->employee->id,
                'source_module' => 'cash_advance',
                'source_id' => $strike1->source_id,
                'reason' => 'Manual strike should no longer exist.',
            ])->assertStatus(405);

        $this->withHeaders($this->adminHeaders())
            ->getJson("/api/penalties/admin/users/{$this->employee->id}/records")
            ->assertStatus(404);

        // Admin overview no longer includes the unused manual-strike employees directory
        $overviewRes = $this->withHeaders($this->adminHeaders())
            ->getJson('/api/penalties/admin/overview');
        $overviewRes->assertOk()
            ->assertJsonMissingPath('data.employees');

        // Model guard rejects manual_admin trigger_type
        try {
            PenaltyStrike::create([
                'user_id' => $this->employee->id,
                'cycle_number' => 1,
                'source_module' => 'cash_advance',
                'source_id' => $strike1->source_id,
                'source_reference' => $strike1->source_reference,
                'trigger_type' => 'manual_admin',
                'reason' => 'Disallowed manual trigger',
                'status' => 'active',
                'issued_by_id' => $this->admin->id,
                'issued_by_name' => $this->admin->name,
            ]);
            $this->fail('Expected InvalidArgumentException when creating a manual_admin strike.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('manual_admin', $e->getMessage());
        }

        // Waive and manual reset routes are removed -> 404
        $this->withHeaders($this->adminHeaders())
            ->postJson("/api/penalties/admin/strikes/{$strike1->id}/waive", ['reason' => 'Verified valid exception.'])
            ->assertStatus(404);

        $this->withHeaders($this->adminHeaders())
            ->postJson("/api/penalties/admin/users/{$this->employee->id}/reset", ['reason' => 'Quarterly compliance amnesty.'])
            ->assertStatus(404);
    }

    public function test_penalty_strikes_and_appeals_block_hard_deletes(): void
    {
        $strike = $this->createStrike($this->employee, 1);
        $appeal = PenaltyAppeal::create([
            'user_id' => $this->employee->id,
            'cycle_number' => 1,
            'explanation' => 'Immutability check appeal.',
            'letter_file_path' => 'penalties/appeals/immut.pdf',
            'letter_file_name' => 'immut.pdf',
            'letter_mime_type' => 'application/pdf',
            'letter_file_hash' => str_repeat('a', 64),
            'status' => 'pending',
        ]);

        $this->expectException(\Exception::class);
        $strike->delete();
    }

    public function test_penalty_appeals_block_hard_deletes(): void
    {
        $appeal = PenaltyAppeal::create([
            'user_id' => $this->employee->id,
            'cycle_number' => 1,
            'explanation' => 'Immutability check appeal.',
            'letter_file_path' => 'penalties/appeals/immut2.pdf',
            'letter_file_name' => 'immut2.pdf',
            'letter_mime_type' => 'application/pdf',
            'letter_file_hash' => str_repeat('a', 64),
            'status' => 'pending',
        ]);

        $this->expectException(\Exception::class);
        $appeal->delete();
    }

    public function test_sync_triggers_rmb_unsigned_overdue_across_sources_idempotently_and_allows_signing_while_penalized(): void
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
            'amount' => 500.00,
            'granter_signature' => 'data:image/png;base64,granterSig',
        ]);

        // 4. Granted 6 days ago, already signed -> should NOT trigger
        $signedRmb = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Signed reimbursement',
            'amount' => 600.00,
            'date' => Carbon::now()->subDays(8)->toDateString(),
            'status' => 'granted',
            'submitted_by_name' => $this->employee->name,
        ]);
        Payout::create([
            'reimbursement_id' => $signedRmb->id,
            'request_date' => Carbon::now()->subDays(8)->toDateString(),
            'approved_at' => Carbon::now()->subDays(7),
            'granted_at' => Carbon::now()->subDays(6),
            'approved_by' => $this->admin->name,
            'granted_by' => $this->admin->name,
            'payout_method' => 'Cash',
            'amount' => 600.00,
            'granter_signature' => 'data:image/png;base64,granterSig',
            'employee_signature' => 'data:image/png;base64,empSig',
            'acknowledged_at' => Carbon::now()->subDays(5),
        ]);

        // First sync via /api/penalties/me
        $first = $this->withHeaders($this->employeeHeaders())
            ->getJson('/api/penalties/me');

        $first->assertOk()
            ->assertJsonPath('data.active_strikes_count', 2)
            ->assertJsonPath('data.standing', 'warning');

        $strikes = collect($first->json('data.active_strikes'));
        $this->assertTrue($strikes->every(fn ($s) => $s['source_module'] === 'reimbursement' && $s['trigger_type'] === 'rmb_unsigned_overdue'));
        $this->assertContains("/reimbursements?view={$overdueManual->id}", $strikes->pluck('redirect_path')->all());
        $this->assertContains("/reimbursements?view={$overduePrs->id}", $strikes->pluck('redirect_path')->all());
        $this->assertDatabaseHas('audit_logs', [
            'action_type' => 'PENALTY_STRIKE_ISSUED',
            'entity_type' => 'penalty_strike',
        ]);

        // Second sync must be idempotent
        $this->withHeaders($this->employeeHeaders())
            ->getJson('/api/penalties/me')
            ->assertOk()
            ->assertJsonPath('data.active_strikes_count', 2);

        // Add a 3rd strike to put employee on penalty hold, then verify signing the granted reimbursement is still allowed
        // and does not auto-waive the existing strike.
        $this->createStrike($this->employee, 3);

        $ack = $this->withHeaders($this->employeeHeaders())
            ->postJson("/api/reimbursements/{$overdueManual->id}/acknowledge", [
                'employee_signature' => 'data:image/png;base64,lateEmpSig',
            ]);
        $ack->assertOk();
        $this->assertNotNull($ack->json('data.payout.acknowledged_at'));

        // Strike remains active after late signing
        $this->assertSame(
            3,
            PenaltyStrike::where('user_id', $this->employee->id)->where('status', 'active')->count()
        );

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

    public function test_three_active_strikes_blocks_prs_and_ts_cash_advance_and_reimbursement_submissions(): void
    {
        config([
            'services.prs.internal_secret'       => 'prs-test-secret',
            'services.prs.reimbursement_api_key' => 'prs-api-key',
            'services.ts.internal_secret'        => 'ts-test-secret',
        ]);

        for ($i = 1; $i <= 3; $i++) {
            $this->createStrike($this->employee, $i);
        }

        // 1. PRS Planned Activity Cash Advance is blocked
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
            ->assertJsonPath('active_strikes_count', 3);

        $this->assertDatabaseMissing('cash_advances', ['itinerary_id' => 9101]);

        // 2. PRS Activity Reimbursement (multipart) is blocked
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
            ->assertJsonPath('active_strikes_count', 3);

        $this->assertDatabaseMissing('reimbursements', ['prs_activity_id' => 9102]);

        // 3. PRS API Reimbursement import is blocked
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
            ->assertJsonPath('active_strikes_count', 3);

        $this->assertDatabaseMissing('reimbursements', ['source_submission_id' => '9103']);

        // 4. TS Ticket Reimbursement is blocked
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
            ->assertJsonPath('active_strikes_count', 3);

        $this->assertDatabaseMissing('reimbursements', ['ticket_id' => 9104]);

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

        // pending_appeal filter returns only employees with pending appeals and floats them to top
        PenaltyAppeal::create([
            'user_id' => $this->employee->id,
            'cycle_number' => 1,
            'explanation' => 'Awaiting admin appeal review.',
            'letter_file_path' => 'penalties/appeals/test-appeal.pdf',
            'letter_file_name' => 'test-appeal.pdf',
            'letter_mime_type' => 'application/pdf',
            'letter_file_hash' => hash('sha256', 'test-appeal'),
            'status' => 'pending',
        ]);

        $pendingOnlyRes = $this->getJson('/api/penalties/admin/overview?standing=pending_appeal', $this->adminHeaders())
            ->assertOk();
        $this->assertCount(1, $pendingOnlyRes->json('data.standings'));
        $this->assertSame($this->employee->id, $pendingOnlyRes->json('data.standings.0.user_id'));

        $allRes = $this->getJson('/api/penalties/admin/overview', $this->adminHeaders())->assertOk();
        $this->assertSame($this->employee->id, $allRes->json('data.standings.0.user_id'));
    }

    public function test_admin_employee_detail_enforces_rbac_and_404(): void
    {
        // Non-admin receives 403
        $this->getJson("/api/penalties/admin/users/{$this->employee->id}", $this->employeeHeaders())
            ->assertForbidden();

        // Non-existent user receives 404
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

        // Two daily monetary penalty rows backed by ONE batch OVERDUE_PENALTY audit log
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

        // One active strike with raw audit log
        $strike = PenaltyStrike::create([
            'user_id' => $this->employee->id,
            'cycle_number' => 1,
            'source_module' => 'cash_advance',
            'source_id' => $advance->id,
            'source_reference' => $advance->reference_no,
            'trigger_type' => 'liquidation_overdue',
            'reason' => 'Liquidation overdue for provincial audit.',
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
            ->assertJsonPath('data.standing', 'warning')
            ->assertJsonPath('data.totals.total_strikes_count', 1)
            ->assertJsonPath('data.totals.overdue_monetary_count', 2);

        $this->assertEquals(100.0, $response->json('data.totals.overdue_monetary_total'));
        $this->assertEquals(100.0, $response->json('data.overdue_monetary_penalties.total_amount'));
        $this->assertStringContainsString(
            "/cash-advances?view={$advance->id}",
            $response->json('data.overdue_monetary_penalties.records.0.redirect_path')
        );

        $trail = collect($response->json('data.audit_trail'));
        $overdueEvents = $trail->where('action_type', 'OVERDUE_PENALTY');
        $revertedEvents = $trail->where('action_type', 'OVERDUE_PENALTY_REVERTED');
        $strikeEvents = $trail->where('action_type', 'PENALTY_STRIKE_ISSUED');

        // Must NOT double-count OVERDUE_PENALTY via synth-pen-* when real audit_log exists
        $this->assertCount(1, $overdueEvents);
        $this->assertStringContainsString('PHP 100.00', (string) $overdueEvents->first()['comment']);
        $this->assertCount(1, $revertedEvents);
        $this->assertStringContainsString('Reverted 1 overdue penalty day', (string) $revertedEvents->first()['comment']);
        $this->assertCount(1, $strikeEvents);
        $this->assertSame('Liquidation overdue for provincial audit.', $strikeEvents->first()['comment']);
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
        $this->assertSame([], $response->json('data.appeals'));
        $this->assertSame([], $response->json('data.overdue_monetary_penalties.records'));
        $this->assertSame([], $response->json('data.audit_trail'));
    }
}
