<?php

namespace Tests\Feature;

use App\Modules\AuditLogs\Services\AuditLogService;
use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\Liquidations\Models\Liquidation;
use App\Modules\Liquidations\Models\PenaltyRecord;
use App\Modules\Penalties\Models\PenaltyStrike;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class EmployeeOverviewTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $salesEmployee;
    private User $opsManager;
    private User $zeroActivityEmployee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Elena Admin',
            'email' => 'elena.admin@example.com',
            'role' => 'admin',
            'grade' => 'L5',
            'department' => 'Accounting',
        ]);

        $this->salesEmployee = User::create([
            'name' => 'Maria Sales',
            'email' => 'maria.sales@example.com',
            'role' => 'employee',
            'grade' => 'L2',
            'department' => 'Sales',
        ]);

        $this->opsManager = User::create([
            'name' => 'Marco Operations',
            'email' => 'marco.ops@example.com',
            'role' => 'approver',
            'grade' => 'L4',
            'department' => 'Operations',
        ]);

        $this->zeroActivityEmployee = User::create([
            'name' => 'Noel Quiet',
            'email' => 'noel.quiet@example.com',
            'role' => 'employee',
            'grade' => 'L1',
            'department' => 'Engineering',
        ]);
    }

    private function authHeaders(User $user): array
    {
        $parts = explode(' ', $user->name, 2);
        $token = $this->generateMockToken([
            'email' => $user->email,
            'role' => $user->role,
            'department' => $user->department,
            'first_name' => $parts[0] ?? 'User',
            'last_name' => $parts[1] ?? 'Name',
        ]);

        return [
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
        ];
    }

    public function test_unauthenticated_cannot_access_employee_overview(): void
    {
        $this->getJson('/api/admin/employees')->assertStatus(401);
        $this->getJson('/api/admin/employees/' . $this->salesEmployee->id)->assertStatus(401);
    }

    public function test_non_accounting_users_are_forbidden_from_employee_overview(): void
    {
        $this->withHeaders($this->authHeaders($this->salesEmployee))
            ->getJson('/api/admin/employees')
            ->assertStatus(403);

        $this->withHeaders($this->authHeaders($this->opsManager))
            ->getJson('/api/admin/employees')
            ->assertStatus(403);

        $this->withHeaders($this->authHeaders($this->opsManager))
            ->getJson('/api/admin/employees/' . $this->salesEmployee->id)
            ->assertStatus(403);
    }

    public function test_accounting_admin_sees_all_users_including_zero_activity_and_zero_strikes(): void
    {
        $response = $this->withHeaders($this->authHeaders($this->admin))
            ->getJson('/api/admin/employees')
            ->assertOk();

        $data = $response->json('data');
        $this->assertSame(4, $data['kpis']['total_employees']);
        $this->assertSame(0, $data['kpis']['penalized_count']);

        $ids = collect($data['employees'])->pluck('user_id')->all();
        $this->assertContains($this->admin->id, $ids);
        $this->assertContains($this->salesEmployee->id, $ids);
        $this->assertContains($this->opsManager->id, $ids);
        $this->assertContains($this->zeroActivityEmployee->id, $ids);

        $zeroRow = collect($data['employees'])->firstWhere('user_id', $this->zeroActivityEmployee->id);
        $this->assertNotNull($zeroRow);
        $this->assertSame('clear', $zeroRow['standing']);
        $this->assertSame(0, $zeroRow['active_strikes_count']);
        $this->assertEquals(0.0, $zeroRow['reimbursements_approved_total']);
        $this->assertEquals(0.0, $zeroRow['cash_advances_disbursed_total']);
        $this->assertEquals(0.0, $zeroRow['live_outstanding_balance']);
        $this->assertEquals(0.0, $zeroRow['liquidations_approved_total']);

        $this->assertEqualsCanonicalizing(
            ['Accounting', 'Engineering', 'Operations', 'Sales'],
            $data['departments']
        );
    }

    public function test_sql_financial_totals_exclude_pending_and_rejected_and_track_live_outstanding_balance(): void
    {
        Reimbursement::create([
            'user_id' => $this->salesEmployee->id,
            'description' => 'Approved travel',
            'amount' => 1200.50,
            'date' => Carbon::now()->toDateString(),
            'status' => 'approved',
        ]);
        Reimbursement::create([
            'user_id' => $this->salesEmployee->id,
            'description' => 'Granted meals',
            'amount' => 800.00,
            'date' => Carbon::now()->toDateString(),
            'status' => 'granted',
        ]);
        Reimbursement::create([
            'user_id' => $this->salesEmployee->id,
            'description' => 'Pending hotel',
            'amount' => 500.00,
            'date' => Carbon::now()->toDateString(),
            'status' => 'pending',
        ]);
        Reimbursement::create([
            'user_id' => $this->salesEmployee->id,
            'description' => 'Rejected claim',
            'amount' => 300.00,
            'date' => Carbon::now()->toDateString(),
            'status' => 'rejected',
        ]);

        $disbursedCa = CashAdvance::create([
            'user_id' => $this->salesEmployee->id,
            'purpose' => 'Active Field Advance',
            'amount' => 5000.00,
            'outstanding_balance' => 5000.00,
            'status' => 'disbursed',
            'expected_disbursement_date' => Carbon::now()->subDays(1)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->addDays(10)->toDateString(),
        ]);

        $settledCa = CashAdvance::create([
            'user_id' => $this->salesEmployee->id,
            'purpose' => 'Settled Field Advance',
            'amount' => 3000.00,
            'outstanding_balance' => 0.00,
            'status' => 'liquidated',
            'expected_disbursement_date' => Carbon::now()->subDays(10)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->subDays(2)->toDateString(),
            'acknowledged_at' => Carbon::now()->subDays(9),
        ]);

        CashAdvance::create([
            'user_id' => $this->salesEmployee->id,
            'purpose' => 'Pending Advance',
            'amount' => 4000.00,
            'outstanding_balance' => null,
            'status' => 'pending',
            'expected_disbursement_date' => Carbon::now()->addDays(2)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->addDays(12)->toDateString(),
        ]);

        CashAdvance::create([
            'user_id' => $this->salesEmployee->id,
            'purpose' => 'Rejected Advance',
            'amount' => 1500.00,
            'outstanding_balance' => null,
            'status' => 'rejected',
            'expected_disbursement_date' => Carbon::now()->subDays(2)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->addDays(5)->toDateString(),
        ]);

        Liquidation::create([
            'cash_advance_id' => $settledCa->id,
            'user_id' => $this->salesEmployee->id,
            'status' => 'liquidated',
            'reimbursement_ids' => [],
            'total_expense_amount' => 3000.00,
            'outstanding_balance' => 0.00,
        ]);

        Liquidation::create([
            'cash_advance_id' => $disbursedCa->id,
            'user_id' => $this->salesEmployee->id,
            'status' => 'pending',
            'reimbursement_ids' => [],
            'total_expense_amount' => 1000.00,
            'outstanding_balance' => 4000.00,
        ]);

        Liquidation::create([
            'cash_advance_id' => $disbursedCa->id,
            'user_id' => $this->salesEmployee->id,
            'status' => 'rejected',
            'reimbursement_ids' => [],
            'total_expense_amount' => 500.00,
            'outstanding_balance' => 5000.00,
        ]);

        $response = $this->withHeaders($this->authHeaders($this->admin))
            ->getJson('/api/admin/employees')
            ->assertOk();

        $data = $response->json('data');
        $row = collect($data['employees'])->firstWhere('user_id', $this->salesEmployee->id);

        $this->assertNotNull($row);
        $this->assertEquals(2000.50, $row['reimbursements_approved_total']);
        $this->assertSame(2, $row['reimbursements_approved_count']);
        $this->assertSame(1, $row['reimbursements_pending_count']);
        $this->assertEquals(500.00, $row['reimbursements_pending_total']);
        $this->assertSame(1, $row['reimbursements_rejected_count']);

        $this->assertEquals(8000.00, $row['cash_advances_disbursed_total']);
        $this->assertSame(2, $row['cash_advances_disbursed_count']);
        $this->assertEquals(5000.00, $row['live_outstanding_balance']);
        $this->assertSame(1, $row['cash_advances_pending_count']);
        $this->assertSame(1, $row['cash_advances_rejected_count']);

        $this->assertEquals(3000.00, $row['liquidations_approved_total']);
        $this->assertSame(1, $row['liquidations_approved_count']);
        $this->assertSame(1, $row['liquidations_pending_count']);
        $this->assertSame(1, $row['liquidations_rejected_count']);

        $this->assertEquals(2000.50, $data['kpis']['reimbursements_approved_total']);
        $this->assertEquals(500.00, $data['kpis']['reimbursements_pending_total']);
        $this->assertEquals(8000.00, $data['kpis']['cash_advances_disbursed_total']);
        $this->assertEquals(4000.00, $data['kpis']['cash_advances_pending_total']);
        $this->assertSame(1, $data['kpis']['cash_advances_pending_count']);
        $this->assertEquals(5000.00, $data['kpis']['live_outstanding_balance']);
        $this->assertEquals(3000.00, $data['kpis']['liquidations_approved_total']);
        $this->assertEquals(1000.00, $data['kpis']['liquidations_pending_total']);
        $this->assertSame(1, $data['kpis']['liquidations_pending_count']);
        $this->assertEquals(1000.00, $row['liquidations_pending_total']);
    }

    public function test_period_filtering_department_standing_search_and_like_escaping(): void
    {
        $oldDate = Carbon::now()->subMonths(8);

        $oldRmb = Reimbursement::create([
            'user_id' => $this->salesEmployee->id,
            'description' => 'Old approved claim',
            'amount' => 4500.00,
            'date' => $oldDate->toDateString(),
            'status' => 'approved',
        ]);
        $oldRmb->timestamps = false;
        $oldRmb->created_at = $oldDate;
        $oldRmb->updated_at = $oldDate;
        $oldRmb->save();

        Reimbursement::create([
            'user_id' => $this->salesEmployee->id,
            'description' => 'Current month claim',
            'amount' => 750.00,
            'date' => Carbon::now()->toDateString(),
            'status' => 'approved',
        ]);

        $oldCa = CashAdvance::create([
            'user_id' => $this->salesEmployee->id,
            'purpose' => 'Old Advance Still Outstanding',
            'amount' => 2000.00,
            'outstanding_balance' => 2000.00,
            'status' => 'disbursed',
            'expected_disbursement_date' => $oldDate->toDateString(),
            'expected_liquidation_date' => Carbon::now()->addDays(15)->toDateString(),
            'acknowledged_at' => null,
        ]);
        $oldCa->timestamps = false;
        $oldCa->created_at = $oldDate;
        $oldCa->updated_at = $oldDate;
        $oldCa->save();

        // Give salesEmployee 1 active strike (penalized)
        PenaltyStrike::create([
            'user_id' => $this->salesEmployee->id,
            'cycle_number' => 1,
            'source_module' => 'cash_advance',
            'source_id' => $oldCa->id,
            'source_reference' => $oldCa->reference_no,
            'trigger_type' => 'ca_unsigned_overdue',
            'reason' => 'Unsigned grace exceeded',
            'status' => 'active',
            'issued_by_name' => 'System',
        ]);

        // Month preset excludes oldRmb and oldCa from period totals, but keeps live_outstanding_balance and standing
        $monthResp = $this->withHeaders($this->authHeaders($this->admin))
            ->getJson('/api/admin/employees?period=month&department=Sales&standing=penalized')
            ->assertOk();

        $rows = $monthResp->json('data.employees');
        $this->assertCount(1, $rows);
        $this->assertSame($this->salesEmployee->id, $rows[0]['user_id']);
        $this->assertEquals(750.00, $rows[0]['reimbursements_approved_total']);
        $this->assertEquals(0.00, $rows[0]['cash_advances_disbursed_total']);
        $this->assertEquals(2000.00, $rows[0]['live_outstanding_balance']);
        $this->assertSame('penalized', $rows[0]['standing']);

        // Literal % wildcard should NOT match everyone
        $wildcardResp = $this->withHeaders($this->authHeaders($this->admin))
            ->getJson('/api/admin/employees?search=%25')
            ->assertOk();
        $this->assertCount(0, $wildcardResp->json('data.employees'));

        // Search by EMP-XXXX formatted ID
        $empCodeResp = $this->withHeaders($this->authHeaders($this->admin))
            ->getJson('/api/admin/employees?search=' . urlencode($this->zeroActivityEmployee->employee_id))
            ->assertOk();
        $this->assertCount(1, $empCodeResp->json('data.employees'));
        $this->assertSame($this->zeroActivityEmployee->id, $empCodeResp->json('data.employees.0.user_id'));

        // Invalid enum rejected with 422
        $this->withHeaders($this->authHeaders($this->admin))
            ->getJson('/api/admin/employees?period=invalid')
            ->assertStatus(422);
    }

    public function test_admin_employee_detail_returns_404_when_missing_and_full_profile_with_deep_links_and_audit_trail(): void
    {
        $this->withHeaders($this->authHeaders($this->admin))
            ->getJson('/api/admin/employees/999999')
            ->assertStatus(404);

        $rmb = Reimbursement::create([
            'user_id' => $this->salesEmployee->id,
            'description' => 'Client site visit meals',
            'client_name' => 'Acme Bio',
            'amount' => 1450.00,
            'date' => Carbon::now()->toDateString(),
            'status' => 'approved',
        ]);

        $ca = CashAdvance::create([
            'user_id' => $this->salesEmployee->id,
            'purpose' => 'Regional Calibration Trip',
            'amount' => 6000.00,
            'outstanding_balance' => 1500.00,
            'status' => 'overdue',
            'expected_disbursement_date' => Carbon::now()->subDays(15)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->subDays(9)->toDateString(),
            'acknowledged_at' => Carbon::now()->subDays(14),
        ]);

        $liq = Liquidation::create([
            'cash_advance_id' => $ca->id,
            'user_id' => $this->salesEmployee->id,
            'status' => 'pending',
            'reimbursement_ids' => [],
            'total_expense_amount' => 4500.00,
            'outstanding_balance' => 1500.00,
        ]);

        PenaltyRecord::create([
            'cash_advance_id' => $ca->id,
            'days_overdue' => 1,
            'penalty_amount' => 50.00,
        ]);

        AuditLogService::log(
            actorId: (int) $this->salesEmployee->id,
            actorRole: 'employee',
            actionType: 'CLAIM_SUBMITTED',
            entityType: 'reimbursement',
            entityId: (int) $rmb->id,
            beforeState: null,
            afterState: ['amount' => 1450.00, 'status' => 'pending']
        );

        AuditLogService::log(
            actorId: (int) $this->admin->id,
            actorRole: 'admin',
            actionType: 'CLAIM_APPROVED',
            entityType: 'reimbursement',
            entityId: (int) $rmb->id,
            beforeState: ['status' => 'pending'],
            afterState: ['status' => 'approved']
        );

        $detailResp = $this->withHeaders($this->authHeaders($this->admin))
            ->getJson('/api/admin/employees/' . $this->salesEmployee->id)
            ->assertOk();

        $detail = $detailResp->json('data');

        $this->assertSame($this->salesEmployee->id, $detail['user']['id']);
        $this->assertSame($this->salesEmployee->employee_id, $detail['user']['employee_id']);
        $this->assertEquals(1450.00, $detail['financials']['reimbursements']['accrued_total']);
        $this->assertSame(1, $detail['financials']['reimbursements']['accrued_count']);
        $this->assertEquals(6000.00, $detail['financials']['cash_advances']['disbursed_total']);
        $this->assertSame(0, $detail['financials']['cash_advances']['approved_count']);
        $this->assertSame(0, $detail['financials']['cash_advances']['pending_review_count']);
        $this->assertSame(
            '/admin/penalties?user=' . $this->salesEmployee->id,
            $detail['compliance']['penalty_redirect_path']
        );
        $this->assertGreaterThanOrEqual(50.0, $detail['compliance']['overdue_monetary_total']);

        $this->assertCount(1, $detail['reimbursements']);
        $this->assertSame('/reimbursements?view=' . $rmb->id, $detail['reimbursements'][0]['redirect_path']);
        $this->assertSame($rmb->reference_no, $detail['reimbursements'][0]['reference_no']);

        $this->assertCount(1, $detail['cash_advances']);
        $this->assertSame('/cash-advances?view=' . $ca->id, $detail['cash_advances'][0]['redirect_path']);
        $this->assertSame($ca->reference_no, $detail['cash_advances'][0]['reference_no']);

        $this->assertCount(1, $detail['liquidations']);
        $this->assertSame('/liquidations?view=' . $liq->id, $detail['liquidations'][0]['redirect_path']);

        $actionTypes = collect($detail['activity_trail'])->pluck('action_type')->all();
        $this->assertContains('CLAIM_SUBMITTED', $actionTypes);
        $this->assertContains('CLAIM_APPROVED', $actionTypes);
        $this->assertContains('LIQUIDATION_SUBMITTED', $actionTypes);
        $this->assertContains('OVERDUE_PENALTY', $actionTypes);
    }

    public function test_directory_supports_backend_pagination_sorting_and_validation(): void
    {
        Reimbursement::create([
            'user_id' => $this->salesEmployee->id,
            'description' => 'Top claim',
            'amount' => 3000.00,
            'date' => Carbon::now()->toDateString(),
            'status' => 'approved',
        ]);
        Reimbursement::create([
            'user_id' => $this->opsManager->id,
            'description' => 'Mid claim',
            'amount' => 1200.00,
            'date' => Carbon::now()->toDateString(),
            'status' => 'approved',
        ]);

        $page1 = $this->withHeaders($this->authHeaders($this->admin))
            ->getJson('/api/admin/employees?page=1&per_page=2&sort_by=reimbursements_approved_total&sort_dir=desc')
            ->assertOk();

        $p1Data = $page1->json('data');
        $p1Meta = $page1->json('meta');

        $this->assertCount(2, $p1Data['employees']);
        $this->assertSame($this->salesEmployee->id, $p1Data['employees'][0]['user_id']);
        $this->assertSame($this->opsManager->id, $p1Data['employees'][1]['user_id']);
        $this->assertSame(4, $p1Data['kpis']['total_employees']);
        $this->assertSame(1, $p1Meta['current_page']);
        $this->assertSame(2, $p1Meta['last_page']);
        $this->assertSame(2, $p1Meta['per_page']);
        $this->assertSame(4, $p1Meta['total']);
        $this->assertSame(1, $p1Meta['from']);
        $this->assertSame(2, $p1Meta['to']);
        $this->assertSame($p1Meta, $p1Data['pagination']);

        $page2 = $this->withHeaders($this->authHeaders($this->admin))
            ->getJson('/api/admin/employees?page=2&per_page=2&sort_by=reimbursements_approved_total&sort_dir=desc')
            ->assertOk();

        $p2Data = $page2->json('data');
        $p2Meta = $page2->json('meta');

        $this->assertCount(2, $p2Data['employees']);
        $this->assertSame(2, $p2Meta['current_page']);
        $this->assertSame(3, $p2Meta['from']);
        $this->assertSame(4, $p2Meta['to']);

        $p1Ids = collect($p1Data['employees'])->pluck('user_id')->all();
        $p2Ids = collect($p2Data['employees'])->pluck('user_id')->all();
        $this->assertEmpty(array_intersect($p1Ids, $p2Ids));

        $this->withHeaders($this->authHeaders($this->admin))
            ->getJson('/api/admin/employees?page=0')
            ->assertStatus(422);

        $this->withHeaders($this->authHeaders($this->admin))
            ->getJson('/api/admin/employees?per_page=101')
            ->assertStatus(422);

        $this->withHeaders($this->authHeaders($this->admin))
            ->getJson('/api/admin/employees?sort_by=invalid_col')
            ->assertStatus(422);
    }

    public function test_period_filtered_detail_deduplicates_older_overdue_penalties_and_handles_mixed_timezones(): void
    {
        $oldDate = Carbon::now()->subMonths(4);

        $oldCa = CashAdvance::create([
            'user_id' => $this->salesEmployee->id,
            'purpose' => 'Old Overdue Advance',
            'amount' => 4000.00,
            'outstanding_balance' => 0.00,
            'status' => 'liquidated',
            'expected_disbursement_date' => $oldDate->toDateString(),
            'expected_liquidation_date' => $oldDate->copy()->addDays(5)->toDateString(),
            'acknowledged_at' => $oldDate,
        ]);
        $oldCa->timestamps = false;
        $oldCa->created_at = $oldDate;
        $oldCa->updated_at = $oldDate;
        $oldCa->save();

        PenaltyRecord::create([
            'cash_advance_id' => $oldCa->id,
            'days_overdue' => 1,
            'penalty_amount' => 50.00,
        ]);

        AuditLogService::log(
            actorId: 0,
            actorRole: 'system',
            actionType: 'OVERDUE_PENALTY',
            entityType: 'cash_advance',
            entityId: (int) $oldCa->id,
            beforeState: null,
            afterState: ['penalty_amount' => 50.00]
        );

        $resp = $this->withHeaders($this->authHeaders($this->admin))
            ->getJson('/api/admin/employees/' . $this->salesEmployee->id . '?period=month')
            ->assertOk();

        $trail = $resp->json('data.activity_trail');
        $synthPenaltyIds = collect($trail)
            ->pluck('id')
            ->filter(fn ($id) => str_starts_with((string) $id, 'synth-pen-'))
            ->all();
        $overduePenaltyEntries = collect($trail)
            ->where('action_type', 'OVERDUE_PENALTY')
            ->values();

        $this->assertEmpty($synthPenaltyIds, 'Older CA penalty with raw audit log should not emit duplicate synth-pen-* entry');
        $this->assertCount(1, $overduePenaltyEntries);

        // Also verify mixed-timezone timestamps sort chronologically by UTC instant, not ASCII string
        $mixedTz = AuditLogService::buildUserOverviewTrail(
            user: $this->salesEmployee,
            reimbursements: collect(),
            cashAdvances: collect(),
            liquidations: collect(),
            strikes: collect([
                (object) [
                    'id' => 10,
                    'reason' => 'First in UTC (16:30Z)',
                    'status' => 'active',
                    'issued_by_name' => 'System',
                    'created_at' => '2026-12-08T00:30:00+08:00',
                ],
                (object) [
                    'id' => 11,
                    'reason' => 'Second in UTC (16:45Z)',
                    'status' => 'active',
                    'issued_by_name' => 'System',
                    'created_at' => '2026-12-07T16:45:00Z',
                ],
            ]),
            monetaryRecords: collect(),
            canManage: true
        );

        $this->assertSame('synth-strike-issued-10', $mixedTz[0]['id']);
        $this->assertSame('synth-strike-issued-11', $mixedTz[1]['id']);
    }

    public function test_directory_clamps_out_of_range_page_scopes_kpis_to_filters_and_handles_large_numeric_search(): void
    {
        Reimbursement::create([
            'user_id' => $this->salesEmployee->id,
            'description' => 'Sales approved',
            'amount' => 1500.00,
            'date' => Carbon::now()->toDateString(),
            'status' => 'approved',
        ]);
        Reimbursement::create([
            'user_id' => $this->opsManager->id,
            'description' => 'Ops approved',
            'amount' => 2500.00,
            'date' => Carbon::now()->toDateString(),
            'status' => 'approved',
        ]);

        // Out-of-range page=99 clamps to last_page=1 rather than returning empty rows
        $clamped = $this->withHeaders($this->authHeaders($this->admin))
            ->getJson('/api/admin/employees?page=99&per_page=10')
            ->assertOk();

        $this->assertSame(1, $clamped->json('meta.current_page'));
        $this->assertSame(4, $clamped->json('meta.total'));
        $this->assertCount(4, $clamped->json('data.employees'));

        // Department filter scopes KPIs to matching employees
        $salesOnly = $this->withHeaders($this->authHeaders($this->admin))
            ->getJson('/api/admin/employees?department=Sales')
            ->assertOk();

        $this->assertSame(1, $salesOnly->json('data.kpis.total_employees'));
        $this->assertEquals(1500.00, $salesOnly->json('data.kpis.reimbursements_approved_total'));

        // Huge 20-digit numeric search does not overflow to PHP_INT_MAX or crash
        $hugeSearch = $this->withHeaders($this->authHeaders($this->admin))
            ->getJson('/api/admin/employees?search=99999999999999999999')
            ->assertOk();

        $this->assertCount(0, $hugeSearch->json('data.employees'));
        $this->assertTrue(Cache::has('serms:employee_overview:sync_cooldown'));
    }

    public function test_directory_and_detail_support_custom_specific_date_and_date_range_filtering(): void
    {
        $day1 = Carbon::create(2026, 11, 10, 9, 15, 0);
        $day2 = Carbon::create(2026, 11, 20, 23, 30, 0);
        $day3 = Carbon::create(2026, 12, 1, 14, 0, 0);

        $rmb1 = Reimbursement::create([
            'user_id' => $this->salesEmployee->id,
            'description' => 'Day 1 expense',
            'amount' => 100.00,
            'date' => $day1->toDateString(),
            'status' => 'approved',
        ]);
        $rmb1->timestamps = false;
        $rmb1->created_at = $day1;
        $rmb1->updated_at = $day1;
        $rmb1->save();

        $rmb2 = Reimbursement::create([
            'user_id' => $this->salesEmployee->id,
            'description' => 'Day 2 expense',
            'amount' => 250.00,
            'date' => $day2->toDateString(),
            'status' => 'approved',
        ]);
        $rmb2->timestamps = false;
        $rmb2->created_at = $day2;
        $rmb2->updated_at = $day2;
        $rmb2->save();

        $rmb3 = Reimbursement::create([
            'user_id' => $this->salesEmployee->id,
            'description' => 'Day 3 expense',
            'amount' => 400.00,
            'date' => $day3->toDateString(),
            'status' => 'approved',
        ]);
        $rmb3->timestamps = false;
        $rmb3->created_at = $day3;
        $rmb3->updated_at = $day3;
        $rmb3->save();

        $ca2 = CashAdvance::create([
            'user_id' => $this->salesEmployee->id,
            'purpose' => 'Day 2 advance',
            'amount' => 2000.00,
            'outstanding_balance' => 1200.00,
            'status' => 'disbursed',
            'expected_disbursement_date' => $day2->toDateString(),
            'expected_liquidation_date' => $day3->copy()->addDays(10)->toDateString(),
            'acknowledged_at' => $day2,
        ]);
        $ca2->timestamps = false;
        $ca2->created_at = $day2;
        $ca2->updated_at = $day2;
        $ca2->save();

        $ca3 = CashAdvance::create([
            'user_id' => $this->salesEmployee->id,
            'purpose' => 'Day 3 advance',
            'amount' => 5000.00,
            'outstanding_balance' => 5000.00,
            'status' => 'disbursed',
            'expected_disbursement_date' => $day3->toDateString(),
            'expected_liquidation_date' => $day3->copy()->addDays(15)->toDateString(),
            'acknowledged_at' => $day3,
        ]);
        $ca3->timestamps = false;
        $ca3->created_at = $day3;
        $ca3->updated_at = $day3;
        $ca3->save();

        $liq2 = Liquidation::create([
            'cash_advance_id' => $ca2->id,
            'user_id' => $this->salesEmployee->id,
            'status' => 'approved',
            'reimbursement_ids' => [],
            'total_expense_amount' => 800.00,
            'outstanding_balance' => 0.00,
        ]);
        $liq2->timestamps = false;
        $liq2->created_at = $day2;
        $liq2->updated_at = $day2;
        $liq2->save();

        // Single specific date (2026-11-20) via equal date_from and date_to (includes 23:30:00)
        $singleDayResp = $this->withHeaders($this->authHeaders($this->admin))
            ->getJson('/api/admin/employees?period=custom&date_from=2026-11-20&date_to=2026-11-20')
            ->assertOk();

        $singleData = $singleDayResp->json('data');
        $this->assertSame('custom', $singleData['period']);
        $this->assertSame('2026-11-20', $singleData['date_from']);
        $this->assertSame('2026-11-20', $singleData['date_to']);
        $salesSingle = collect($singleData['employees'])->firstWhere('user_id', $this->salesEmployee->id);
        $this->assertEquals(250.00, $salesSingle['reimbursements_approved_total']);
        $this->assertEquals(2000.00, $salesSingle['cash_advances_disbursed_total']);
        $this->assertEquals(800.00, $salesSingle['liquidations_approved_total']);
        // Live exposure stays all-time regardless of custom period
        $this->assertEquals(6200.00, $salesSingle['live_outstanding_balance']);

        // Date range (2026-11-10 to 2026-11-20)
        $rangeResp = $this->withHeaders($this->authHeaders($this->admin))
            ->getJson('/api/admin/employees?period=custom&date_from=2026-11-10&date_to=2026-11-20')
            ->assertOk();

        $salesRange = collect($rangeResp->json('data.employees'))->firstWhere('user_id', $this->salesEmployee->id);
        $this->assertEquals(350.00, $salesRange['reimbursements_approved_total']);

        // Open-ended start date (from 2026-11-20 onward)
        $fromOnlyResp = $this->withHeaders($this->authHeaders($this->admin))
            ->getJson('/api/admin/employees?period=custom&date_from=2026-11-20')
            ->assertOk();

        $salesFromOnly = collect($fromOnlyResp->json('data.employees'))->firstWhere('user_id', $this->salesEmployee->id);
        $this->assertEquals(650.00, $salesFromOnly['reimbursements_approved_total']);

        // Employee detail endpoint with custom single-day range
        $detailResp = $this->withHeaders($this->authHeaders($this->admin))
            ->getJson('/api/admin/employees/' . $this->salesEmployee->id . '?period=custom&date_from=2026-11-20&date_to=2026-11-20')
            ->assertOk();

        $detail = $detailResp->json('data');
        $this->assertSame('custom', $detail['period']);
        $this->assertSame('2026-11-20', $detail['date_from']);
        $this->assertSame('2026-11-20', $detail['date_to']);
        $this->assertEquals(250.00, $detail['financials']['reimbursements']['approved_total']);
        $this->assertCount(1, $detail['reimbursements']);
        $this->assertSame('Day 2 expense', $detail['reimbursements'][0]['description']);
        $this->assertCount(1, $detail['cash_advances']);
        $this->assertCount(1, $detail['liquidations']);

        // Validation: date_from > date_to or malformed dates return 422 on both index and show
        $this->withHeaders($this->authHeaders($this->admin))
            ->getJson('/api/admin/employees?period=custom&date_from=2026-12-10&date_to=2026-12-01')
            ->assertStatus(422);

        $this->withHeaders($this->authHeaders($this->admin))
            ->getJson('/api/admin/employees/' . $this->salesEmployee->id . '?period=custom&date_from=2026-12-10&date_to=2026-12-01')
            ->assertStatus(422);

        $this->withHeaders($this->authHeaders($this->admin))
            ->getJson('/api/admin/employees?period=custom&date_from=12/01/2026')
            ->assertStatus(422);
    }
}
