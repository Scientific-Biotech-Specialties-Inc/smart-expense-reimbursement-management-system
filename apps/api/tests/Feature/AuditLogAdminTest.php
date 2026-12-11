<?php

namespace Tests\Feature;

use App\Modules\AuditLogs\Models\AuditLog;
use App\Modules\AuditLogs\Services\AuditLogService;
use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditLogAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;
    private User $otherEmployee;
    private User $admin;
    private User $finance;
    private Reimbursement $reimbursement;
    private CashAdvance $cashAdvance;

    protected function setUp(): void
    {
        parent::setUp();

        $this->employee = User::create([
            'email' => 'juan@sbsi.com', 'name' => 'Juan Dela Cruz',
            'role' => 'employee', 'grade' => 'L2', 'department' => 'Operations',
        ]);
        $this->otherEmployee = User::create([
            'email' => 'maria@sbsi.com', 'name' => 'Maria Santos',
            'role' => 'employee', 'grade' => 'L2', 'department' => 'Sales',
        ]);
        // SERMS middleware derives local admin from Accounting department.
        $this->admin = User::create([
            'email' => 'admin@sbsi.com', 'name' => 'Alex Reyes',
            'role' => 'admin', 'grade' => 'L5', 'department' => 'Accounting',
        ]);
        $this->finance = User::create([
            'email' => 'finance@sbsi.com', 'name' => 'Finance Officer',
            'role' => 'employee', 'grade' => 'L3', 'department' => 'Finance',
        ]);

        $this->reimbursement = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Field Client Lunch',
            'amount' => 1200.00,
            'date' => '2026-10-20',
            'cutoff_period' => '2026-10-B',
            'status' => 'pending',
            'submitted_by_name' => $this->employee->name,
        ]);

        $this->cashAdvance = CashAdvance::create([
            'user_id' => $this->otherEmployee->id,
            'purpose' => 'Travel advance',
            'amount' => 5000.00,
            'outstanding_balance' => 5000.00,
            'expected_disbursement_date' => '2026-10-21',
            'expected_liquidation_date' => '2026-10-28',
            'status' => 'pending',
        ]);

        // Employee submits own reimbursement; admin revises it (actor != owner).
        AuditLogService::log($this->employee->id, 'employee', 'CLAIM_SUBMITTED', 'reimbursement', $this->reimbursement->id, null, ['amount' => 1200]);
        AuditLogService::log($this->admin->id, 'admin', 'CLAIM_REVISED', 'reimbursement', $this->reimbursement->id, ['amount' => 1200], ['amount' => 1500]);
        // Other employee's cash advance submission.
        AuditLogService::log($this->otherEmployee->id, 'employee', 'CASH_ADVANCE_SUBMITTED', 'cash_advance', $this->cashAdvance->id, null, ['amount' => 5000]);
    }

    private function headersFor(User $user): array
    {
        $token = $this->generateMockToken([
            'email' => $user->email,
            'role' => $user->role,
            'department' => $user->department,
        ]);

        return ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'];
    }

    public function test_admin_sees_all_logs_with_owner_names_including_actions_by_others_on_employee_requests(): void
    {
        $response = $this->withHeaders($this->headersFor($this->admin))->getJson('/api/audit-logs');

        $response->assertOk();
        // >= 3: staging observers may also auto-log entity creation.
        $this->assertGreaterThanOrEqual(3, $response->json('total'));

        $rows = collect($response->json('data'));
        $revised = $rows->firstWhere('action_type', 'CLAIM_REVISED');
        $this->assertNotNull($revised);
        $this->assertSame($this->employee->id, $revised['owner_id']);
        $this->assertSame('Juan Dela Cruz', $revised['owner_name']);
        $this->assertSame($this->admin->id, $revised['actor_id']);
        $this->assertSame($this->reimbursement->id, $revised['entity_id']);
    }

    public function test_employee_id_filter_returns_only_that_owners_logs(): void
    {
        $response = $this->withHeaders($this->headersFor($this->admin))
            ->getJson('/api/audit-logs?employee_id=' . $this->otherEmployee->id);

        $response->assertOk();
        $this->assertSame(1, $response->json('total'));
        $this->assertSame('Maria Santos', $response->json('data.0.owner_name'));
        $this->assertSame('cash_advance', $response->json('data.0.domain'));
    }

    public function test_finance_role_can_list_all_logs(): void
    {
        // Finance access path in SERMS: auth-module Redis permissions grant serms.*.manage.
        \Illuminate\Support\Facades\Cache::put('user_permissions:auth-finance-1', ['serms.reimbursements.manage']);
        $financeToken = $this->generateMockToken([
            'sub' => 'auth-finance-1',
            'email' => $this->finance->email,
            'role' => 'finance',
            'department' => 'Finance',
        ]);
        $this->withHeaders(['Authorization' => 'Bearer ' . $financeToken, 'Accept' => 'application/json'])
            ->getJson('/api/audit-logs')->assertOk();
    }

    public function test_employee_lists_only_own_or_actor_logs_with_ip_masked(): void
    {
        // Employee acted on the other employee's cash advance (actor branch).
        AuditLogService::log($this->employee->id, 'employee', 'CASH_ADVANCE_REVISED', 'cash_advance', $this->cashAdvance->id, ['amount' => 5000], ['amount' => 6000]);

        $response = $this->withHeaders($this->headersFor($this->employee))
            ->getJson('/api/audit-logs?per_page=100');

        $response->assertOk();
        $rows = collect($response->json('data'));
        $actions = $rows->pluck('action_type')->all();

        // Own records (incl. admin's revision on own reimbursement) + own actions on others' records.
        $this->assertContains('CLAIM_SUBMITTED', $actions);
        $this->assertContains('CLAIM_REVISED', $actions);
        $this->assertContains('CASH_ADVANCE_REVISED', $actions);
        // Other employee's submission: employee is neither owner nor actor.
        $this->assertNotContains('CASH_ADVANCE_SUBMITTED', $actions);

        foreach ($rows as $row) {
            $this->assertNull($row['ip_address']);
        }
    }

    public function test_employee_id_param_cannot_widen_employee_scope(): void
    {
        $response = $this->withHeaders($this->headersFor($this->employee))
            ->getJson('/api/audit-logs?employee_id=' . $this->otherEmployee->id . '&per_page=100');

        $response->assertOk();
        foreach ($response->json('data') as $row) {
            $this->assertTrue(
                $row['owner_id'] === $this->employee->id || $row['actor_id'] === $this->employee->id,
                'Employee scope leaked a row they neither own nor acted on.'
            );
        }
        $this->assertNotContains('CASH_ADVANCE_SUBMITTED', collect($response->json('data'))->pluck('action_type')->all());
    }

    public function test_employee_employees_endpoint_returns_only_self(): void
    {
        $response = $this->withHeaders($this->headersFor($this->employee))->getJson('/api/audit-logs/employees');

        $response->assertOk();
        $this->assertEquals([['id' => $this->employee->id, 'name' => 'Juan Dela Cruz']], $response->json('data'));
    }

    public function test_employee_csv_export_contains_only_own_or_actor_rows_and_writes_audit_log(): void
    {
        // Employee acted on the other employee's cash advance (actor branch).
        AuditLogService::log($this->employee->id, 'employee', 'CASH_ADVANCE_REVISED', 'cash_advance', $this->cashAdvance->id, ['amount' => 5000], ['amount' => 6000]);

        $response = $this->withHeaders($this->headersFor($this->employee))
            ->get('/api/audit-logs/export');

        $response->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        $content = method_exists($response, 'streamedContent') ? $response->streamedContent() : $response->getContent();
        $this->assertStringContainsString('CLAIM_REVISED', $content);
        $this->assertStringContainsString('CASH_ADVANCE_REVISED', $content);
        $this->assertStringNotContainsString('CASH_ADVANCE_SUBMITTED', $content);

        $this->assertTrue(AuditLog::where('action_type', 'REPORT_EXPORTED')
            ->where('entity_type', 'audit_log')
            ->where('actor_id', $this->employee->id)
            ->exists());
    }

    public function test_employees_endpoint_lists_distinct_request_owners(): void
    {
        $response = $this->withHeaders($this->headersFor($this->admin))->getJson('/api/audit-logs/employees');

        $response->assertOk();
        $names = collect($response->json('data'))->pluck('name')->all();
        $this->assertEqualsCanonicalizing(['Juan Dela Cruz', 'Maria Santos'], $names);
    }

    public function test_sort_oldest_returns_ascending_and_search_matches_owner_name(): void
    {
        // Stagger timestamps by id so ordering assertions are deterministic.
        foreach (AuditLog::orderBy('id')->get() as $i => $log) {
            \Illuminate\Support\Facades\DB::table('audit_logs')->where('id', $log->id)
                ->update(['created_at' => sprintf('2026-10-01 09:%02d:00', $i)]);
        }

        $oldest = $this->withHeaders($this->headersFor($this->admin))
            ->getJson('/api/audit-logs?sort=oldest&per_page=100');
        $oldest->assertOk();
        $times = collect($oldest->json('data'))->pluck('created_at')->all();
        $sorted = $times;
        sort($sorted);
        $this->assertSame($sorted, $times);

        $searched = $this->withHeaders($this->headersFor($this->admin))
            ->getJson('/api/audit-logs?search=Juan');
        $searched->assertOk();
        foreach ($searched->json('data') as $row) {
            $this->assertSame('Juan Dela Cruz', $row['owner_name']);
        }
        $this->assertNotEmpty($searched->json('data'));
    }

    public function test_csv_export_returns_filtered_rows_and_writes_export_audit_log(): void
    {
        $response = $this->withHeaders($this->headersFor($this->admin))
            ->get('/api/audit-logs/export?employee_id=' . $this->employee->id);

        $response->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        $content = method_exists($response, 'streamedContent') ? $response->streamedContent() : $response->getContent();
        $this->assertStringContainsString('CLAIM_REVISED', $content);
        $this->assertStringNotContainsString('CASH_ADVANCE_SUBMITTED', $content);

        $this->assertTrue(AuditLog::where('action_type', 'REPORT_EXPORTED')
            ->where('entity_type', 'audit_log')
            ->where('actor_id', $this->admin->id)
            ->exists());
    }
}
