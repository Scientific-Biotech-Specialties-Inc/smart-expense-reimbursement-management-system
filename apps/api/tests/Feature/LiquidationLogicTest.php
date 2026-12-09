<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Modules\Users\Models\User;
use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\Liquidations\Models\Liquidation;
use App\Modules\Liquidations\Models\PenaltyRecord;
use App\Modules\Reimbursements\Models\Receipt;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Ai\Contracts\AsyncOcrEngineInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\UploadedFile;
use Carbon\Carbon;

class LiquidationLogicTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;
    private User $admin;
    private CashAdvance $cashAdvance;

    protected function setUp(): void
    {
        parent::setUp();

        $this->employee = User::create([
            'name' => 'John Employee',
            'email' => 'john.employee@example.com',
            'role' => 'employee',
            'grade' => 'L2',
            'department' => 'Sales',
        ]);

        $this->admin = User::create([
            'name' => 'Jane Admin',
            'email' => 'jane.admin@example.com',
            'role' => 'admin',
            'grade' => 'L5',
            'department' => 'accounting',
        ]);

        $this->cashAdvance = CashAdvance::create([
            'user_id' => $this->employee->id,
            'purpose' => 'Business travel to Cebu',
            'amount' => 5000.00,
            'outstanding_balance' => 5000.00,
            'status' => 'signed',
            'acknowledged_at' => Carbon::now()->subDay(),
            'expected_disbursement_date' => Carbon::now()->addDays(2),
            'expected_liquidation_date' => Carbon::now()->addDays(7),
        ]);

        Storage::fake('supabase');
    }

    public function test_liquidation_exposes_formatted_reference_no(): void
    {
        $liquidation = Liquidation::create([
            'cash_advance_id' => $this->cashAdvance->id,
            'user_id' => $this->employee->id,
            'status' => 'pending',
            'reimbursement_ids' => [],
            'total_expense_amount' => 0,
            'outstanding_balance' => 5000.00,
        ]);

        $year = $liquidation->created_at->format('Y');
        $expected = 'LIQ-' . $year . '-' . str_pad((string) $liquidation->id, 5, '0', STR_PAD_LEFT);

        $this->assertSame($expected, $liquidation->reference_no);
        $this->assertSame($expected, $liquidation->toArray()['reference_no']);
    }

    public function test_submit_liquidation_transitions_cash_advance_status(): void
    {
        $receipt = Receipt::create([
            'uploaded_by' => $this->employee->id,
            'file_path' => 'receipts/test_ocr.png',
            'file_hash' => str_repeat('d', 64),
            'file_type' => 'png',
            'file_size_bytes' => 512,
            'vendor_name' => 'Original Vendor',
            'total_amount' => 5000.00,
        ]);

        $token = $this->generateMockToken([
            'email' => $this->employee->email,
            'role' => $this->employee->role,
            'first_name' => 'John',
            'last_name' => 'Employee',
        ]);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->postJson('/api/liquidations', [
            'cash_advance_id' => $this->cashAdvance->id,
            'receipts' => [
                [
                    'id' => $receipt->id,
                    'vendor_name' => 'Edited Vendor',
                    'transaction_date' => '2026-06-12',
                    'total_amount' => 5000.00,
                    'vat_amount' => 600.00,
                    'tin' => '123-456-789-000',
                    'invoice_number' => 'INV-9999',
                    'event_type' => 'Client Meeting',
                ]
            ],
            'total_expense_amount' => 5000.00,
        ]);

        $response->assertStatus(210);

        // Verify cash advance is locked/under-review
        $this->cashAdvance->refresh();
        $this->assertEquals('under-review', $this->cashAdvance->status);

        // Verify receipt is updated
        $receipt->refresh();
        $this->assertEquals('Edited Vendor', $receipt->vendor_name);
        $this->assertEquals('pending', $receipt->status);

        // Verify liquidation is stored
        $this->assertDatabaseHas('liquidations', [
            'cash_advance_id' => $this->cashAdvance->id,
            'user_id' => $this->employee->id,
            'status' => 'pending',
            'total_expense_amount' => 5000.00,
            'outstanding_balance' => 5000.00,
        ]);
    }

    public function test_submit_liquidation_blocks_amount_less_than_outstanding_balance(): void
    {
        $receipt = Receipt::create([
            'uploaded_by' => $this->employee->id,
            'file_path' => 'receipts/test_ocr.png',
            'file_hash' => str_repeat('d', 64),
            'file_type' => 'png',
            'file_size_bytes' => 512,
            'vendor_name' => 'Original Vendor',
            'total_amount' => 3000.00,
        ]);

        $token = $this->generateMockToken([
            'email' => $this->employee->email,
            'role' => $this->employee->role,
            'first_name' => 'John',
            'last_name' => 'Employee',
        ]);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->postJson('/api/liquidations', [
            'cash_advance_id' => $this->cashAdvance->id,
            'receipts' => [
                [
                    'id' => $receipt->id,
                    'vendor_name' => 'Edited Vendor',
                    'transaction_date' => '2026-06-12',
                    'total_amount' => 3000.00,
                    'event_type' => 'Client Meeting',
                ]
            ],
            'total_expense_amount' => 3000.00,
            'shortfall_explanation' => 'Remaining cash to be returned later.',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['total_expense_amount']);
        $this->assertDatabaseCount('liquidations', 0);
        $this->assertEquals('signed', $this->cashAdvance->fresh()->status);
        $this->assertEquals('Original Vendor', $receipt->fresh()->vendor_name);
    }

    public function test_update_liquidation_blocks_amount_less_than_outstanding_balance(): void
    {
        $liquidation = Liquidation::create([
            'cash_advance_id' => $this->cashAdvance->id,
            'user_id' => $this->employee->id,
            'status' => 'revise',
            'reimbursement_ids' => [],
            'total_expense_amount' => 5000.00,
            'outstanding_balance' => 5000.00,
        ]);

        $token = $this->generateMockToken([
            'email' => $this->employee->email,
            'role' => $this->employee->role,
            'first_name' => 'John',
            'last_name' => 'Employee',
        ]);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->putJson("/api/liquidations/{$liquidation->id}", [
            'total_expense_amount' => 4500.00,
            'shortfall_explanation' => 'Trying to lower amount during revision.',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['total_expense_amount']);
        $this->assertEquals(5000.00, (float) $liquidation->fresh()->total_expense_amount);
        $this->assertEquals('revise', $liquidation->fresh()->status);
    }

    private function makeOverdueAdvanceWithPenalty(): CashAdvance
    {
        $advance = CashAdvance::create([
            'user_id' => $this->employee->id,
            'purpose' => '[Penalty Test] Quarterly Lab Supplies Cash Advance',
            'amount' => 9500.00,
            'outstanding_balance' => 10000.00,
            'status' => 'signed',
            'acknowledged_at' => Carbon::now()->subDays(20),
            'expected_disbursement_date' => Carbon::now()->subDays(20),
            'expected_liquidation_date' => Carbon::now()->subDays(17),
        ]);

        for ($day = 1; $day <= 10; $day++) {
            PenaltyRecord::create([
                'cash_advance_id' => $advance->id,
                'days_overdue' => $day,
                'penalty_amount' => 50.00,
            ]);
        }

        return $advance;
    }

    public function test_submit_liquidation_excludes_overdue_penalty_from_required_balance(): void
    {
        $advance = $this->makeOverdueAdvanceWithPenalty();

        $receipt = Receipt::create([
            'uploaded_by' => $this->employee->id,
            'file_path' => 'receipts/test_ocr.png',
            'file_hash' => str_repeat('e', 64),
            'file_type' => 'png',
            'file_size_bytes' => 512,
            'vendor_name' => 'Lab Supplier',
            'total_amount' => 9500.00,
        ]);

        $token = $this->generateMockToken([
            'email' => $this->employee->email,
            'role' => $this->employee->role,
            'first_name' => 'John',
            'last_name' => 'Employee',
        ]);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->postJson('/api/liquidations', [
            'cash_advance_id' => $advance->id,
            'receipts' => [
                [
                    'id' => $receipt->id,
                    'vendor_name' => 'Lab Supplier',
                    'transaction_date' => '2026-06-12',
                    'total_amount' => 9500.00,
                    'event_type' => 'Lab Supplies',
                ]
            ],
            'total_expense_amount' => 9500.00,
        ]);

        $response->assertStatus(210);
        $this->assertDatabaseHas('liquidations', [
            'cash_advance_id' => $advance->id,
            'status' => 'pending',
            'total_expense_amount' => 9500.00,
        ]);
    }

    public function test_audit_approval_over_principal_leaves_unpaid_penalty_outstanding(): void
    {
        Http::fake([
            '*/api/verify-password' => Http::response(['valid' => true], 200),
        ]);

        $advance = $this->makeOverdueAdvanceWithPenalty();
        $advance->update(['status' => 'under-review']);

        $liquidation = Liquidation::create([
            'cash_advance_id' => $advance->id,
            'user_id' => $this->employee->id,
            'status' => 'pending',
            'reimbursement_ids' => [99],
            'total_expense_amount' => 9800.00,
            'outstanding_balance' => 10000.00,
        ]);

        $token = $this->generateMockToken([
            'email' => $this->admin->email,
            'role' => $this->admin->role,
            'first_name' => 'Jane',
            'last_name' => 'Admin',
            'department' => 'accounting',
        ]);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->postJson("/api/liquidations/{$liquidation->id}/audit", [
            'status' => 'approved',
            'password' => 'supersecret',
        ]);

        $response->assertStatus(200);

        $advance->refresh();
        $this->assertEquals('liquidated', $advance->status);
        // The ₱300 overpayment must not eat into the ₱500 penalty, which remains separately payable.
        $this->assertEquals(500.00, (float) $advance->outstanding_balance);
        $this->assertEquals(
            500.00,
            app(\App\Modules\Shared\Services\PenaltyPaymentService::class)
                ->getUnpaidPenaltiesForUser($this->employee->id)['total_unpaid']
        );
    }

    public function test_audit_liquidation_approval_on_full_payment_sets_advance_to_liquidated(): void
    {
        Http::fake([
            '*/api/verify-password' => Http::response(['valid' => true], 200),
        ]);

        $liquidation = Liquidation::create([
            'cash_advance_id' => $this->cashAdvance->id,
            'user_id' => $this->employee->id,
            'status' => 'pending',
            'reimbursement_ids' => [99],
            'total_expense_amount' => 5000.00,
            'outstanding_balance' => 5000.00,
        ]);

        $token = $this->generateMockToken([
            'email' => $this->admin->email,
            'role' => $this->admin->role,
            'first_name' => 'Jane',
            'last_name' => 'Admin',
            'department' => 'accounting',
        ]);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->postJson("/api/liquidations/{$liquidation->id}/audit", [
            'status' => 'approved',
            'password' => 'supersecret',
        ]);

        $response->assertStatus(200);

        $liquidation->refresh();
        $this->assertEquals('liquidated', $liquidation->status);

        // Full payment → advance must be liquidated, not settled
        $this->cashAdvance->refresh();
        $this->assertEquals('liquidated', $this->cashAdvance->status);
    }

    public function test_audit_liquidation_rejection_requires_admin_note(): void
    {
        Http::fake([
            '*/api/verify-password' => Http::response(['valid' => true], 200),
        ]);

        $liquidation = Liquidation::create([
            'cash_advance_id' => $this->cashAdvance->id,
            'user_id' => $this->employee->id,
            'status' => 'pending',
            'reimbursement_ids' => [99],
            'total_expense_amount' => 5000.00,
            'outstanding_balance' => 5000.00,

        ]);

        $token = $this->generateMockToken([
            'email' => $this->admin->email,
            'role' => $this->admin->role,
            'first_name' => 'Jane',
            'last_name' => 'Admin',
            'department' => 'accounting',
        ]);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->postJson("/api/liquidations/{$liquidation->id}/audit", [
            'status' => 'revise',
            'password' => 'supersecret',
            // admin_note missing
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['admin_note']);

        // Send short admin note
        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->postJson("/api/liquidations/{$liquidation->id}/audit", [
            'status' => 'revise',
            'password' => 'supersecret',
            'admin_note' => 'no', // < 10 chars
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['admin_note']);

        // Rejected status is no longer accepted on liquidation audit
        $rejectedResp = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->postJson("/api/liquidations/{$liquidation->id}/audit", [
            'status' => 'rejected',
            'password' => 'supersecret',
            'admin_note' => 'Attempting to reject liquidation directly.',
        ]);

        $rejectedResp->assertStatus(422);
        $rejectedResp->assertJsonValidationErrors(['status']);
    }

    public function test_audit_liquidation_approval_sets_advance_to_liquidated(): void
    {
        Http::fake([
            '*/api/verify-password' => Http::response(['valid' => true], 200),
        ]);

        $this->cashAdvance->update(['status' => 'under-review']);

        $liquidation = Liquidation::create([
            'cash_advance_id' => $this->cashAdvance->id,
            'user_id' => $this->employee->id,
            'status' => 'pending',
            'reimbursement_ids' => [99],
            'total_expense_amount' => 5000.00,
            'outstanding_balance' => 5000.00,
        ]);

        $token = $this->generateMockToken([
            'email' => $this->admin->email,
            'role' => $this->admin->role,
            'first_name' => 'Jane',
            'last_name' => 'Admin',
            'department' => 'accounting',
        ]);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->postJson("/api/liquidations/{$liquidation->id}/audit", [
            'status' => 'approved',
            'password' => 'supersecret',
        ]);

        $response->assertStatus(200);

        $this->cashAdvance->refresh();
        $this->assertEquals('liquidated', $this->cashAdvance->status);
        $this->assertEquals(0.0, (float) $this->cashAdvance->outstanding_balance);
    }

    public function test_resubmission_is_allowed_on_incomplete_advance(): void
    {
        // Set cash advance to incomplete (post-first-round approval with 2,000 remaining balance)
        $this->cashAdvance->update([
            'status' => 'incomplete',
            'outstanding_balance' => 2000.00,
            'acknowledged_at' => now(),
        ]);

        $receipt = Receipt::create([
            'uploaded_by' => $this->employee->id,
            'file_path' => 'receipts/test_ocr2.png',
            'file_hash' => str_repeat('e', 64),
            'file_type' => 'png',
            'file_size_bytes' => 512,
            'vendor_name' => 'Second Round Vendor',
            'total_amount' => 2000.00,
        ]);

        $token = $this->generateMockToken([
            'email' => $this->employee->email,
            'role' => $this->employee->role,
            'first_name' => 'John',
            'last_name' => 'Employee',
        ]);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->postJson('/api/liquidations', [
            'cash_advance_id' => $this->cashAdvance->id,
            'receipts' => [
                [
                    'id' => $receipt->id,
                    'vendor_name' => 'Second Round Vendor',
                    'transaction_date' => '2026-06-14',
                    'total_amount' => 2000.00,
                    'event_type' => 'Client Meeting',
                ]
            ],
            'total_expense_amount' => 2000.00,
            'shortfall_explanation' => 'Partial payment toward remaining balance after first round.',
        ]);

        // Must succeed — incomplete is a reconcilable state
        $response->assertStatus(210);

        $this->cashAdvance->refresh();
        $this->assertEquals('under-review', $this->cashAdvance->status);

        // Two liquidation instances must be linked to the same cash advance
        $this->assertDatabaseCount('liquidations', 1); // only this one created in this test
        $this->assertDatabaseHas('liquidations', [
            'cash_advance_id' => $this->cashAdvance->id,
            'total_expense_amount' => 2000.00,
        ]);
    }

    public function test_audit_revise_and_reject_revert_advance_to_signed_or_overdue(): void
    {
        Http::fake([
            '*/api/verify-password' => Http::response(['valid' => true], 200),
        ]);

        $this->cashAdvance->update([
            'status' => 'under-review',
            'expected_liquidation_date' => Carbon::now()->addDays(5),
        ]);

        $liquidation = Liquidation::create([
            'cash_advance_id' => $this->cashAdvance->id,
            'user_id' => $this->employee->id,
            'status' => 'pending',
            'revision_count' => 0,
            'reimbursement_ids' => [],
            'total_expense_amount' => 5000.00,
            'outstanding_balance' => 5000.00,
        ]);

        $token = $this->generateMockToken([
            'email' => $this->admin->email,
            'role' => $this->admin->role,
            'first_name' => 'Jane',
            'last_name' => 'Admin',
            'department' => 'accounting',
        ]);

        // Strike 1 -> liquidation becomes 'revise', advance reverts to 'signed'
        $reviseResp = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->postJson("/api/liquidations/{$liquidation->id}/audit", [
            'status' => 'revise',
            'password' => 'supersecret',
            'admin_note' => 'Please clarify the meal receipt date.',
        ]);

        $reviseResp->assertStatus(200);
        $liquidation->refresh();
        $this->cashAdvance->refresh();
        $this->assertEquals('revise', $liquidation->status);
        $this->assertEquals('signed', $this->cashAdvance->status);

        // Past-due advance + 3rd+ revision still stays 'revise' (no terminal rejection) and reverts advance to 'overdue'
        $this->cashAdvance->update([
            'status' => 'under-review',
            'expected_liquidation_date' => Carbon::now()->subDays(3),
        ]);
        $liquidation->update(['status' => 'pending', 'revision_count' => 2]);

        $thirdReviseResp = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->postJson("/api/liquidations/{$liquidation->id}/audit", [
            'status' => 'revise',
            'password' => 'supersecret',
            'admin_note' => 'Receipts are not valid for the claimed amounts.',
        ]);

        $thirdReviseResp->assertStatus(200);
        $liquidation->refresh();
        $this->cashAdvance->refresh();
        $this->assertEquals('revise', $liquidation->status);
        $this->assertEquals(3, (int) $liquidation->revision_count);
        $this->assertEquals('overdue', $this->cashAdvance->status);
    }

    public function test_destroy_pending_liquidation_hard_deletes_unreferenced_receipts_and_reverts_advance(): void
    {
        Http::fake([
            '*/api/verify-password' => Http::response(['valid' => true], 200),
        ]);

        Storage::disk('supabase')->put('receipts/liq_only.jpg', 'receipt-bytes');
        Storage::disk('supabase')->put('receipts/shared.jpg', 'shared-bytes');
        Storage::disk('supabase')->put('report_letters/report.pdf', 'report-bytes');

        $exclusiveReceipt = Receipt::create([
            'uploaded_by' => $this->employee->id,
            'file_path' => 'receipts/liq_only.jpg',
            'file_hash' => str_repeat('a', 64),
            'file_type' => 'jpg',
            'file_size_bytes' => 256,
            'vendor_name' => 'Exclusive Vendor',
            'total_amount' => 3000.00,
        ]);

        $sharedReceipt = Receipt::create([
            'uploaded_by' => $this->employee->id,
            'file_path' => 'receipts/shared.jpg',
            'file_hash' => str_repeat('b', 64),
            'file_type' => 'jpg',
            'file_size_bytes' => 256,
            'vendor_name' => 'Shared Vendor',
            'total_amount' => 2000.00,
        ]);

        Reimbursement::create([
            'user_id' => $this->employee->id,
            'receipt_id' => $sharedReceipt->id,
            'description' => 'Shared reimbursement receipt',
            'status' => 'pending',
            'amount' => 2000.00,
            'date' => Carbon::now()->toDateString(),
        ]);

        $this->cashAdvance->update([
            'status' => 'under-review',
            'expected_liquidation_date' => Carbon::now()->addDays(5),
        ]);

        $liquidation = Liquidation::create([
            'cash_advance_id' => $this->cashAdvance->id,
            'user_id' => $this->employee->id,
            'status' => 'pending',
            'reimbursement_ids' => [$exclusiveReceipt->id, $sharedReceipt->id],
            'total_expense_amount' => 5000.00,
            'outstanding_balance' => 5000.00,
            'report_file_path' => 'report_letters/report.pdf',
        ]);

        $ocrEngineMock = $this->createMock(AsyncOcrEngineInterface::class);
        $ocrEngineMock->expects($this->once())
            ->method('deleteReceiptEmbedding')
            ->with($exclusiveReceipt->id);
        $this->app->instance(AsyncOcrEngineInterface::class, $ocrEngineMock);

        $token = $this->generateMockToken([
            'email' => $this->employee->email,
            'role' => $this->employee->role,
            'first_name' => 'John',
            'last_name' => 'Employee',
        ]);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->deleteJson("/api/liquidations/{$liquidation->id}", [
            'password' => 'supersecret',
        ]);

        $response->assertStatus(200);

        $this->assertDatabaseMissing('liquidations', ['id' => $liquidation->id]);
        $this->assertDatabaseMissing('receipts', ['id' => $exclusiveReceipt->id]);
        $this->assertDatabaseHas('receipts', ['id' => $sharedReceipt->id]);

        Storage::disk('supabase')->assertMissing('report_letters/report.pdf');
        Storage::disk('supabase')->assertMissing('receipts/liq_only.jpg');
        Storage::disk('supabase')->assertExists('receipts/shared.jpg');

        $this->cashAdvance->refresh();
        $this->assertEquals('signed', $this->cashAdvance->status);
    }

    public function test_destroy_already_deleted_liquidation_returns_clean_404_without_model_class_leak(): void
    {
        Http::fake([
            '*/api/verify-password' => Http::response(['valid' => true], 200),
        ]);

        $this->cashAdvance->update([
            'status' => 'under-review',
            'expected_liquidation_date' => Carbon::now()->addDays(5),
        ]);

        $liquidation = Liquidation::create([
            'cash_advance_id' => $this->cashAdvance->id,
            'user_id' => $this->employee->id,
            'status' => 'pending',
            'reimbursement_ids' => [],
            'total_expense_amount' => 5000.00,
            'outstanding_balance' => 5000.00,
        ]);

        $token = $this->generateMockToken([
            'email' => $this->employee->email,
            'role' => $this->employee->role,
            'first_name' => 'John',
            'last_name' => 'Employee',
        ]);

        $firstResponse = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->deleteJson("/api/liquidations/{$liquidation->id}", [
            'password' => 'supersecret',
        ]);
        $firstResponse->assertStatus(200);

        $secondResponse = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->deleteJson("/api/liquidations/{$liquidation->id}", [
            'password' => 'supersecret',
        ]);

        $secondResponse->assertStatus(404)
            ->assertExactJson([
                'message' => 'Liquidation not found or has already been deleted.',
            ]);
    }

    public function test_submit_liquidation_blocks_rejected_receipts(): void
    {
        $token = $this->generateMockToken([
            'email' => $this->employee->email,
            'role' => $this->employee->role,
            'first_name' => 'John',
            'last_name' => 'Employee',
        ]);

        foreach (['rejected', 'automatic-rejected'] as $status) {
            $receipt = Receipt::create([
                'uploaded_by' => $this->employee->id,
                'file_path' => "receipts/liq_rej_{$status}.png",
                'file_hash' => hash('sha256', "liq_rejected_{$status}"),
                'file_type' => 'png',
                'file_size_bytes' => 512,
                'vendor_name' => 'Rejected Liq Vendor',
                'total_amount' => 5000.00,
                'status' => $status,
                'ocr_flagged' => true,
                'rejection_code' => 'faded',
                'rejection_reason' => 'Receipt is too faded.',
            ]);

            $response = $this->withHeaders([
                'Authorization' => 'Bearer ' . $token,
            ])->postJson('/api/liquidations', [
                'cash_advance_id' => $this->cashAdvance->id,
                'receipts' => [
                    [
                        'id' => $receipt->id,
                        'vendor_name' => 'Tampered Liq Vendor',
                        'transaction_date' => '2026-06-12',
                        'total_amount' => 5000.00,
                    ],
                ],
                'total_expense_amount' => 5000.00,
            ]);

            $response->assertStatus(422);
            $response->assertJsonValidationErrors(['receipts']);

            $this->assertDatabaseHas('receipts', [
                'id' => $receipt->id,
                'status' => $status,
                'vendor_name' => 'Rejected Liq Vendor',
            ]);
        }
    }

    public function test_scan_rejects_pdf_and_non_image_files_for_liquidation_receipts(): void
    {
        $token = $this->generateMockToken([
            'email' => $this->employee->email,
            'role' => $this->employee->role,
            'first_name' => 'John',
            'last_name' => 'Employee',
        ]);

        $pdf = UploadedFile::fake()->create('receipt.pdf', 100, 'application/pdf');
        $txt = UploadedFile::fake()->create('notes.txt', 10, 'text/plain');

        foreach ([$pdf, $txt] as $file) {
            $response = $this->withHeaders([
                'Authorization' => 'Bearer ' . $token,
            ])->postJson('/api/liquidations/scan', [
                'files' => [$file],
            ]);

            $response->assertStatus(422);
            $response->assertJsonValidationErrors(['files.0']);
        }
    }

    public function test_submit_liquidation_persists_per_receipt_notes(): void
    {
        $receipt = Receipt::create([
            'uploaded_by' => $this->employee->id,
            'file_path' => 'receipts/test_notes.png',
            'file_hash' => hash('sha256', 'test_notes_receipt'),
            'file_type' => 'png',
            'file_size_bytes' => 512,
            'vendor_name' => 'Coffee Shop',
            'total_amount' => 5000.00,
        ]);

        $token = $this->generateMockToken([
            'email' => $this->employee->email,
            'role' => $this->employee->role,
            'first_name' => 'John',
            'last_name' => 'Employee',
        ]);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->postJson('/api/liquidations', [
            'cash_advance_id' => $this->cashAdvance->id,
            'receipts' => [
                [
                    'id' => $receipt->id,
                    'vendor_name' => 'Coffee Shop',
                    'transaction_date' => '2026-06-12',
                    'total_amount' => 5000.00,
                    'vat_amount' => 535.71,
                    'tin' => '123-456-789-000',
                    'invoice_number' => 'INV-NOTES-1',
                    'event_type' => 'Client Meeting',
                    'notes' => 'Client meeting refreshments in Cebu',
                ],
            ],
            'total_expense_amount' => 5000.00,
        ]);

        $response->assertStatus(210);

        $this->assertDatabaseHas('receipts', [
            'id' => $receipt->id,
            'event_type' => 'Client Meeting',
            'notes' => 'Client meeting refreshments in Cebu',
        ]);
    }

    public function test_submit_liquidation_requires_event_type_on_every_receipt(): void
    {
        $receipt = Receipt::create([
            'uploaded_by' => $this->employee->id,
            'file_path' => 'receipts/test_missing_event_type.png',
            'file_hash' => str_repeat('e', 64),
            'file_type' => 'png',
            'file_size_bytes' => 512,
            'vendor_name' => 'Bake Shop',
            'total_amount' => 5000.00,
            'event_type' => null,
        ]);

        $token = $this->generateMockToken([
            'email' => $this->employee->email,
            'role' => $this->employee->role,
            'first_name' => 'John',
            'last_name' => 'Employee',
        ]);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->postJson('/api/liquidations', [
            'cash_advance_id' => $this->cashAdvance->id,
            'receipts' => [
                [
                    'id' => $receipt->id,
                    'vendor_name' => 'Bake Shop',
                    'transaction_date' => '2026-06-12',
                    'total_amount' => 5000.00,
                    'tin' => '123-456-789-000',
                    'invoice_number' => 'INV-NO-EVENT-1',
                    'event_type' => '',
                ],
            ],
            'total_expense_amount' => 5000.00,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['receipts']);
        $this->assertDatabaseCount('liquidations', 0);
    }
}
