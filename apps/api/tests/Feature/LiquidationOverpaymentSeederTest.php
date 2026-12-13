<?php

namespace Tests\Feature;

use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\CashAdvances\Models\CashAdvanceApprovalAction;
use App\Modules\CashAdvances\Models\CashAdvanceDisbursement;
use App\Modules\CashAdvances\Models\CashAdvanceStatusHistory;
use App\Modules\Liquidations\Models\Liquidation;
use App\Modules\Reimbursements\Models\Receipt;
use App\Modules\Users\Models\User;
use Database\Seeders\LiquidationOverpaymentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LiquidationOverpaymentSeederTest extends TestCase
{
    use RefreshDatabase;

    private function seedUsers(): array
    {
        $employee = User::create([
            'name' => 'Jane Doe',
            'email' => LiquidationOverpaymentSeeder::EMPLOYEE_EMAIL,
            'role' => 'employee',
            'department' => 'Operations',
        ]);

        $admin = User::create([
            'name' => 'Summer Love',
            'email' => LiquidationOverpaymentSeeder::ADMIN_EMAIL,
            'role' => 'admin',
            'is_admin' => true,
            'department' => 'Accounting',
        ]);

        return [$employee, $admin];
    }

    public function test_it_seeds_approved_liquidation_with_overpayment_and_real_receipt_idempotently(): void
    {
        Storage::fake('supabase');
        [$employee, $admin] = $this->seedUsers();

        $this->seed(LiquidationOverpaymentSeeder::class);
        $this->seed(LiquidationOverpaymentSeeder::class);

        $advances = CashAdvance::where('user_id', $employee->id)
            ->where('purpose', LiquidationOverpaymentSeeder::MARKER_PURPOSE)
            ->get();

        $this->assertCount(1, $advances);
        $advance = $advances->firstOrFail();

        $this->assertSame('liquidated', $advance->status);
        $this->assertSame(2000.00, (float) $advance->amount);
        $this->assertSame(0.00, (float) $advance->outstanding_balance);
        $this->assertNotNull($advance->acknowledged_at);
        $this->assertNotNull($advance->signature);

        $this->assertSame(1, CashAdvanceApprovalAction::where('cash_advance_id', $advance->id)->where('action', 'approved')->count());
        $this->assertSame(1, CashAdvanceDisbursement::where('cash_advance_id', $advance->id)->count());

        $history = CashAdvanceStatusHistory::where('cash_advance_id', $advance->id)
            ->orderBy('id')
            ->pluck('to_status')
            ->all();
        $this->assertSame(['pending', 'approved', 'disbursed', 'signed', 'under-review', 'liquidated'], $history);

        $liquidation = Liquidation::where('cash_advance_id', $advance->id)->firstOrFail();
        $this->assertSame('liquidated', $liquidation->status);
        $this->assertSame(0.00, (float) $liquidation->outstanding_balance);
        $this->assertGreaterThan((float) $advance->amount, (float) $liquidation->total_expense_amount);

        $receipt = Receipt::with('items')
            ->where('invoice_number', LiquidationOverpaymentSeeder::RECEIPT_INVOICE_NUMBER)
            ->firstOrFail();
        $this->assertSame('Albertsons', $receipt->vendor_name);
        $this->assertSame('USD', $receipt->currency);
        $this->assertSame(44.04, (float) $receipt->total_amount);
        $this->assertSame('approved', $receipt->status);
        $this->assertFalse($receipt->is_draft);
        $this->assertCount(10, $receipt->items);
        $this->assertSame([$receipt->id], $liquidation->reimbursement_ids);
        Storage::disk('supabase')->assertExists(LiquidationOverpaymentSeeder::RECEIPT_STORAGE_PATH);

        $token = $this->generateMockToken([
            'email' => $employee->email,
            'role' => $employee->role,
            'first_name' => 'Jane',
            'last_name' => 'Doe',
        ]);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->getJson("/api/liquidations/{$liquidation->id}");
        $response->assertOk();
        $response->assertJsonPath('status', 'liquidated');
        $this->assertGreaterThan(0, (float) $response->json('overpayment_amount'));
        $this->assertSame($admin->id, (int) $advance->approvalActions()->first()->approver_id);
    }
}
