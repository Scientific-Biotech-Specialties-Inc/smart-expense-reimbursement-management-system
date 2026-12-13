<?php

namespace Tests\Feature;

use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\Liquidations\Models\Liquidation;
use App\Modules\Reimbursements\Models\ExpenseCategory;
use App\Modules\Reimbursements\Models\Receipt;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LiquidationOverpaymentReimbursementTest extends TestCase
{
    use RefreshDatabase;

    public function test_forwarding_liquidation_overpayment_computes_net_amount_and_blocks_duplicate_claims(): void
    {
        Storage::fake('supabase');

        $employee = User::create([
            'name' => 'Jane Doe',
            'email' => 'employee@example.com',
            'role' => 'employee',
            'department' => 'Operations',
        ]);

        $otherUser = User::create([
            'name' => 'Other User',
            'email' => 'other@example.com',
            'role' => 'employee',
            'department' => 'Operations',
        ]);

        $category = ExpenseCategory::firstOrCreate(['name' => 'Meals']);

        $receipt = Receipt::create([
            'uploaded_by' => $employee->id,
            'file_path' => ['receipts/seed-albertsons-receipt-19.png'],
            'file_hash' => [str_repeat('a', 64)],
            'file_type' => ['png'],
            'file_size_bytes' => [1024],
            'vendor_name' => 'Albertsons',
            'transaction_date' => '2024-11-15',
            'total_amount' => 44.04,
            'subtotal' => 41.16,
            'vat_amount' => 2.88,
            'vat_classification' => 'vat',
            'currency' => 'USD',
            'exchange_rate' => 64.094347,
            'converted_php_amount' => 2822.72,
            'tin' => '284-704-782-300',
            'invoice_number' => '2847-047823',
            'expense_category_id' => $category->id,
            'event_type' => 'Client Meeting',
            'status' => 'approved',
            'is_draft' => false,
        ]);

        $advance = CashAdvance::create([
            'user_id' => $employee->id,
            'purpose' => 'Overpayment test',
            'amount' => 2000.00,
            'outstanding_balance' => 0.00,
            'status' => 'liquidated',
            'acknowledged_at' => now()->subDays(2),
            'expected_disbursement_date' => now()->subDays(4)->toDateString(),
            'expected_liquidation_date' => now()->addDays(10)->toDateString(),
        ]);

        $liquidation = Liquidation::create([
            'cash_advance_id' => $advance->id,
            'user_id' => $employee->id,
            'status' => 'liquidated',
            'reimbursement_ids' => [$receipt->id],
            'total_expense_amount' => 2822.72,
            'outstanding_balance' => 0.00,
        ]);

        $otherToken = $this->generateMockToken([
            'email' => $otherUser->email,
            'role' => $otherUser->role,
            'first_name' => 'Other',
            'last_name' => 'User',
        ]);

        // Non-owner cannot claim someone else's liquidation overpayment
        $this->withHeaders([
            'Authorization' => 'Bearer '.$otherToken,
            'Accept' => 'application/json',
        ])->post('/api/reimbursements', [
            'description' => 'Albertsons',
            'expense_category_id' => $category->id,
            'event_type' => 'Client Meeting',
            'amount' => 822.72,
            'date' => '2024-11-15',
            'receipt_ids' => [$receipt->id],
            'liquidation_id' => $liquidation->id,
            'payout_method' => 'Other',
            'payout_method_other' => 'GCash',
            'payout_account_number' => '09171234567',
            'report_file' => UploadedFile::fake()->create('report.pdf', 100, 'application/pdf'),
        ])->assertStatus(422); // receipt ownership guard

        $token = $this->generateMockToken([
            'email' => $employee->email,
            'role' => $employee->role,
            'first_name' => 'Jane',
            'last_name' => 'Doe',
        ]);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ])->post('/api/reimbursements', [
            'description' => 'Albertsons',
            'expense_category_id' => $category->id,
            'event_type' => 'Client Meeting',
            'amount' => 822.72,
            'date' => '2024-11-15',
            'receipt_ids' => [$receipt->id],
            'liquidation_id' => $liquidation->id,
            'payout_method' => 'Other',
            'payout_method_other' => 'GCash',
            'payout_account_number' => '09171234567',
            'report_file' => UploadedFile::fake()->create('report.pdf', 100, 'application/pdf'),
        ]);

        $response->assertStatus(201);
        $createdId = $response->json('data.id');
        $reimbursement = Reimbursement::findOrFail($createdId);

        $this->assertSame($liquidation->id, $reimbursement->liquidation_id);
        $this->assertEquals(822.72, (float) $reimbursement->amount);
        $this->assertSame('approved', $receipt->fresh()->status);

        // Duplicate overpayment claim for the same liquidation is blocked
        $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ])->post('/api/reimbursements', [
            'description' => 'Albertsons',
            'expense_category_id' => $category->id,
            'event_type' => 'Client Meeting',
            'amount' => 822.72,
            'date' => '2024-11-15',
            'receipt_ids' => [$receipt->id],
            'liquidation_id' => $liquidation->id,
            'payout_method' => 'Other',
            'payout_method_other' => 'GCash',
            'payout_account_number' => '09171234567',
            'report_file' => UploadedFile::fake()->create('report.pdf', 100, 'application/pdf'),
        ])->assertStatus(422);
    }
}
