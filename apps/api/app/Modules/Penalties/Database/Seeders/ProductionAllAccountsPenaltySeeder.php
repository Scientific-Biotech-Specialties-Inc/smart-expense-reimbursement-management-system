<?php

namespace App\Modules\Penalties\Database\Seeders;

use App\Modules\AuditLogs\Services\AuditLogService;
use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\CashAdvances\Models\CashAdvanceApprovalAction;
use App\Modules\CashAdvances\Models\CashAdvanceDisbursement;
use App\Modules\CashAdvances\Models\CashAdvanceStatusHistory;
use App\Modules\Liquidations\Models\Liquidation;
use App\Modules\Liquidations\Models\PenaltyRecord;
use App\Modules\Penalties\Services\PenaltyStrikeService;
use App\Modules\Reimbursements\Models\ExpenseCategory;
use App\Modules\Reimbursements\Models\Payout;
use App\Modules\Reimbursements\Models\Receipt;
use App\Modules\Reimbursements\Models\ReceiptItem;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Seeds 2 unsigned overdue Cash Advances (+ strikes), 2 unsigned overdue Reimbursements (+ strikes),
 * and 2 overdue Liquidations linked to overdue Cash Advances (with daily PenaltyRecords) for every user.
 */
class ProductionAllAccountsPenaltySeeder extends Seeder
{
    private const DEMO_SIGNATURE = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAWgAAAB4CAYAAADfRGj6AAAACXBIWXMAAA7EAAAOxAGVKw4bAAAEt0lEQVR4nO3dTXLjNhAGUCY15/DeZ/D55wzZ5yLOIqWKzJASJRJAd+O9lWtqLAIg8bEF/nhZAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAIDw/hjdgCw+Pr++bz///ddv4wY09+foBmRwH84AvQjoNwhsoAcB/YQwBkYR0ABBudj1wNaFQRcLgV5U0ABBqQB3PKqUVdFADypogKAE9AYVMhCBgH7DfWi7DQ9oRUCvqJ6BKAQ0QFAqxDuvVs+qbaAlFTTwkOss4/wa3YAoVMPw0/2cuP1sbvSlgj7B3RxUtXc8f3x+fTvW+xHQi+oZ7q0DeGtOCOo+hNFyPqAFPBUcDeat33XctzF9BS1c61PpPXcknG///kpwc870AU1tt+DwlXzf0XBe/5+tl4gZ42tNXTFeWT2rxOPxdfyxd4L56Ged/Tz+pYKmnHUlp9L7vyvDee/3jfN5057hrq54VdAxPAseld714fzs81ttZwbTDliLQI0Y0h+fX99R2tLa0eCZNaRbB/Oz7fXYZjVTDlarII0W0NHa09I7fZ0pQHqH86Nt995+Ztagi1pPisprge+eiPbuRLiybRGMDOfb9lwHeM90Z7HWVWWEqnXdhtETtKWrxrtilRdxv1uffs10g1I9oPe2H3GyntGqP1WCOvr+FtTHTLXE0SM8o75AqdJX+ZbhU+EpuejhvCyeSDwq3I5rqVd1O6qKPrrd0VX+GT3DJ1s1nSGY92Qb616mGYCeoTQiAGf4azARTny9t31UhjYeIah/mqbjvSd3hhNCpkk9+oQSOTgy7ccjrE//Z4oOZ6hoR20nw+QeHc57bbmJcLfOyHa0Iqgnu0hYzRXBFfni4bN3aowQ5cJW9XBeFhcSl2WCCnrkBM92S1+kMMwQQKOq6Qxj00Kkby+9lO7cstQN6MqPq2cLoF7tzTYurcwU1CU7dTM6bLKGaJT3NmSadK1DQzj/NMv6dKnOrEWY7FmXIUYEQoT9dVaLoBbO+6oHdYlObIky2a9sx8hbBVtvM8r+usJVIS2Yj6u67JG+A3siTfgr2jLDWnqLzx/TGtUHpeWIs37K5S8za7aThqt1ftFqofQu68zrT4uLe3dmpdVmY7cixbQVz5MEmW55mxbZguhI9X0bGPCc+UOgChhtnbF49gR+nNFiETrU097QS2c2VJyiaOKiEF29snDiH3q6ciTcTOOC9tKHQiRJ3/Ft81V7FNPgplnSh0Q0QOg4vuaj7RVED328TnPX17nNWWWODKFWiXrOzzWYSycnzMm7CkT0FVkPNHsrUsLZzinxITJFGqP2pqpH1uqP3YLvamgg8gezsuy/ZBA1r5ABOknT8ZgW7c5Yx+eceELzlNBD1YxnJelVl9glNQBXTXcAJYleUBntXUycYIB1tIGdKXqOXv7gTZ+jW7ArIQy8EzKkKhUPQPsSbvEAVBduupT9QzMQgUNAAAAAEArLrIBYbz6Ny6vEPlmAw+qQCIjAoxxBDSlCDAqCVva04YAI7LIyw0jGIwVAUZkAmwu4Xe2wOQVAoxKrEFPRoBBHgJ6RYABAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAACT+wenE9wo2dR9ZgAAAABJRU5ErkJggg==';

    public function run(): void
    {
        ExpenseCategory::ensureDefaults();
        $categoryId = (int) (ExpenseCategory::where('name', 'Meals')->value('id') ?? ExpenseCategory::value('id') ?? 1);

        $users = User::orderBy('id')->get();
        if ($users->isEmpty()) {
            return;
        }

        $defaultApprover = User::whereIn('role', ['admin', 'finance_admin', 'super_admin'])
            ->orderBy('id')
            ->first() ?? $users->first();

        $strikeService = app(PenaltyStrikeService::class);

        foreach ($users as $user) {
            $approver = $defaultApprover->id === $user->id
                ? ($users->firstWhere('id', '!=', $user->id) ?? $defaultApprover)
                : $defaultApprover;

            foreach ([1, 2] as $slot) {
                $this->seedUnsignedCashAdvance($user, $approver, $slot);
                $this->seedUnsignedReimbursement($user, $approver, $categoryId, $slot);
                $this->seedOverdueLiquidation($user, $approver, $categoryId, $slot);
            }

            $strikeService->syncUserStrikes((int) $user->id);
        }

        $this->command?->info("Seeded 2 CA penalties, 2 RMB penalties, and 2 overdue liquidations for {$users->count()} account(s).");
    }

    private function seedUnsignedCashAdvance(User $user, User $approver, int $slot): void
    {
        $purpose = "[Prod Seed] Unsigned Overdue Cash Advance #{$slot} (User #{$user->id})";
        $disbursedDaysAgo = 4 + $slot;
        $disbursedAt = Carbon::today()->subDays($disbursedDaysAgo);
        $approvedAt = $disbursedAt->copy()->subDay();
        $submittedAt = $approvedAt->copy()->subDay();
        $amount = 4500.00 + ($slot * 1000.00);

        DB::transaction(function () use ($user, $approver, $slot, $purpose, $disbursedAt, $approvedAt, $submittedAt, $amount): void {
            $advance = CashAdvance::where('user_id', $user->id)->where('purpose', $purpose)->first();
            $beforeState = $advance?->toArray();

            if (! $advance) {
                $advance = CashAdvance::create([
                    'user_id' => $user->id,
                    'purpose' => $purpose,
                    'amount' => $amount,
                    'outstanding_balance' => $amount,
                    'expected_disbursement_date' => $disbursedAt,
                    'expected_liquidation_date' => Carbon::today()->addDays(10 + $slot),
                    'status' => 'disbursed',
                    'signature' => null,
                    'acknowledged_at' => null,
                ]);
                $advance->forceFill(['submitted_at' => $submittedAt, 'created_at' => $submittedAt])->save();

                foreach ([
                    ['from' => null, 'to' => 'pending', 'at' => $submittedAt, 'by' => $user->id],
                    ['from' => 'pending', 'to' => 'approved', 'at' => $approvedAt, 'by' => $approver->id],
                    ['from' => 'approved', 'to' => 'disbursed', 'at' => $disbursedAt, 'by' => $approver->id],
                ] as $transition) {
                    CashAdvanceStatusHistory::create([
                        'cash_advance_id' => $advance->id,
                        'from_status' => $transition['from'],
                        'to_status' => $transition['to'],
                        'changed_by' => $transition['by'],
                        'changed_at' => $transition['at'],
                    ]);
                }
            } else {
                $advance->forceFill([
                    'amount' => $amount,
                    'outstanding_balance' => $amount,
                    'expected_disbursement_date' => $disbursedAt,
                    'expected_liquidation_date' => Carbon::today()->addDays(10 + $slot),
                    'status' => 'disbursed',
                    'signature' => null,
                    'acknowledged_at' => null,
                ])->save();
            }

            CashAdvanceApprovalAction::updateOrCreate(
                ['cash_advance_id' => $advance->id, 'action' => 'approved'],
                [
                    'approver_id' => $approver->id,
                    'comment' => 'Approved for field disbursement.',
                    'actioned_at' => $approvedAt,
                ]
            );

            CashAdvanceDisbursement::updateOrCreate(
                ['cash_advance_id' => $advance->id],
                [
                    'disbursed_by_id' => $approver->id,
                    'granted_by' => $approver->name,
                    'disbursement_date' => $disbursedAt,
                    'channel' => 'E-wallet',
                    'payout_method' => 'E-wallet',
                    'payout_method_other' => null,
                    'reference_number' => "PROD-CA-SIG-{$user->id}-{$slot}",
                    'granter_signature' => self::DEMO_SIGNATURE,
                ]
            );

            AuditLogService::log(
                actorId: (int) $approver->id,
                actorRole: (string) ($approver->role ?? 'admin'),
                actionType: 'SEED_UNSIGNED_CASH_ADVANCE',
                entityType: 'cash_advance',
                entityId: (int) $advance->id,
                beforeState: $beforeState,
                afterState: $advance->fresh()->toArray()
            );
        });
    }

    private function seedUnsignedReimbursement(User $user, User $approver, int $categoryId, int $slot): void
    {
        $description = "[Prod Seed] Unsigned Overdue Reimbursement #{$slot} (User #{$user->id})";
        $grantedDaysAgo = 4 + $slot;
        $requestDate = Carbon::today()->subDays($grantedDaysAgo + 3);
        $approvedAt = Carbon::now()->subDays($grantedDaysAgo + 1);
        $grantedAt = Carbon::now()->subDays($grantedDaysAgo);
        $responseDueAt = Carbon::now()->subDays(1 + $slot);
        $amount = 1800.00 + ($slot * 500.00);

        DB::transaction(function () use ($user, $approver, $categoryId, $slot, $description, $requestDate, $approvedAt, $grantedAt, $responseDueAt, $amount): void {
            $reimbursement = Reimbursement::where('user_id', $user->id)->where('description', $description)->first();
            $beforeState = $reimbursement?->toArray();

            if (! $reimbursement) {
                $reimbursement = Reimbursement::create([
                    'user_id' => $user->id,
                    'description' => $description,
                    'user_comment' => 'Field expense claim awaiting payout confirmation signature.',
                    'expense_category_id' => $categoryId,
                    'amount' => $amount,
                    'date' => $requestDate,
                    'status' => 'granted',
                    'submitted_by_name' => $user->name,
                    'approved_by' => $approver->name,
                    'approved_at' => $approvedAt,
                    'is_request' => true,
                ]);
            } else {
                $reimbursement->forceFill([
                    'amount' => $amount,
                    'status' => 'granted',
                    'date' => $requestDate,
                    'approved_by' => $approver->name,
                    'approved_at' => $approvedAt,
                ])->save();
            }

            Payout::updateOrCreate(
                ['reimbursement_id' => $reimbursement->id],
                [
                    'request_date' => $requestDate,
                    'approved_at' => $approvedAt,
                    'granted_at' => $grantedAt,
                    'disbursed_at' => $grantedAt,
                    'response_due_at' => $responseDueAt,
                    'approved_by' => $approver->name,
                    'granted_by' => $approver->name,
                    'payout_method' => 'Cash',
                    'reference_number' => "PROD-RMB-SIG-{$user->id}-{$slot}",
                    'status' => Payout::STATUS_DISBURSED,
                    'amount' => $amount,
                    'granter_signature' => self::DEMO_SIGNATURE,
                    'employee_signature' => null,
                    'acknowledged_at' => null,
                    'confirmed_at' => null,
                ]
            );

            AuditLogService::log(
                actorId: (int) $approver->id,
                actorRole: (string) ($approver->role ?? 'admin'),
                actionType: 'SEED_UNSIGNED_REIMBURSEMENT',
                entityType: 'reimbursement',
                entityId: (int) $reimbursement->id,
                beforeState: $beforeState,
                afterState: $reimbursement->fresh()->toArray()
            );
        });
    }

    private function seedOverdueLiquidation(User $user, User $approver, int $categoryId, int $slot): void
    {
        $purpose = "[Prod Seed] Overdue Liquidation Cash Advance #{$slot} (User #{$user->id})";
        $overdueDays = 3 + ($slot * 2);
        $dueDate = Carbon::today()->subDays(7 + $overdueDays);
        $disbursedAt = $dueDate->copy()->subDays(10);
        $approvedAt = $disbursedAt->copy()->subDays(2);
        $submittedAt = $approvedAt->copy()->subDays(2);
        $advanceAmount = 6000.00 + ($slot * 2000.00);
        $penaltyTotal = $overdueDays * 50.00;
        $totalBalance = $advanceAmount + $penaltyTotal;
        $invoiceNumber = "INV-PROD-LIQ-{$user->id}-{$slot}";

        DB::transaction(function () use (
            $user,
            $approver,
            $categoryId,
            $slot,
            $purpose,
            $overdueDays,
            $dueDate,
            $disbursedAt,
            $approvedAt,
            $submittedAt,
            $advanceAmount,
            $totalBalance,
            $invoiceNumber
        ): void {
            $advance = CashAdvance::where('user_id', $user->id)->where('purpose', $purpose)->first();

            if (! $advance) {
                $advance = CashAdvance::create([
                    'user_id' => $user->id,
                    'purpose' => $purpose,
                    'amount' => $advanceAmount,
                    'outstanding_balance' => $totalBalance,
                    'expected_disbursement_date' => $disbursedAt,
                    'expected_liquidation_date' => $dueDate,
                    'status' => 'overdue',
                    'signature' => 'SEEDED-SIGNATURE-' . $user->id,
                    'acknowledged_at' => $disbursedAt->copy()->addDay(),
                ]);
                $advance->forceFill(['created_at' => $submittedAt, 'submitted_at' => $submittedAt])->save();
            } else {
                $advance->forceFill([
                    'amount' => $advanceAmount,
                    'outstanding_balance' => $totalBalance,
                    'expected_disbursement_date' => $disbursedAt,
                    'expected_liquidation_date' => $dueDate,
                    'status' => 'overdue',
                    'signature' => 'SEEDED-SIGNATURE-' . $user->id,
                    'acknowledged_at' => $disbursedAt->copy()->addDay(),
                ])->save();
            }

            CashAdvanceApprovalAction::updateOrCreate(
                ['cash_advance_id' => $advance->id, 'action' => 'approved'],
                [
                    'approver_id' => $approver->id,
                    'comment' => 'Approved for operations travel.',
                    'actioned_at' => $approvedAt,
                ]
            );

            CashAdvanceDisbursement::updateOrCreate(
                ['cash_advance_id' => $advance->id],
                [
                    'disbursed_by_id' => $approver->id,
                    'granted_by' => $approver->name,
                    'disbursement_date' => $disbursedAt,
                    'channel' => 'bank-transfer',
                    'payout_method' => 'Bank Transfer',
                    'reference_number' => "PROD-LIQ-OVD-{$user->id}-{$slot}",
                    'granter_signature' => self::DEMO_SIGNATURE,
                ]
            );

            $advance->statusHistory()->delete();
            foreach ([
                ['from' => null, 'to' => 'pending', 'at' => $submittedAt, 'by' => $user->id],
                ['from' => 'pending', 'to' => 'approved', 'at' => $approvedAt, 'by' => $approver->id],
                ['from' => 'approved', 'to' => 'disbursed', 'at' => $disbursedAt, 'by' => $approver->id],
                ['from' => 'disbursed', 'to' => 'signed', 'at' => $disbursedAt->copy()->addDay(), 'by' => $user->id],
                ['from' => 'signed', 'to' => 'overdue', 'at' => $dueDate->copy()->addDays(8), 'by' => $approver->id],
            ] as $transition) {
                CashAdvanceStatusHistory::create([
                    'cash_advance_id' => $advance->id,
                    'from_status' => $transition['from'],
                    'to_status' => $transition['to'],
                    'changed_by' => $transition['by'],
                    'changed_at' => $transition['at'],
                ]);
            }

            // Ensure immutable days_overdue rows 1..N exist without duplicating
            for ($day = 1; $day <= $overdueDays; $day++) {
                PenaltyRecord::firstOrCreate(
                    ['cash_advance_id' => $advance->id, 'days_overdue' => $day],
                    ['penalty_amount' => 50.00]
                );
            }

            $filePath = 'receipts/mock_receipt.png';
            $fileHash = hash('sha256', implode('|', [$filePath, $user->id, $invoiceNumber, $advanceAmount]));
            $receipt = Receipt::where('invoice_number', $invoiceNumber)->first();

            if (! $receipt) {
                $receipt = Receipt::create([
                    'uploaded_by' => $user->id,
                    'file_path' => [$filePath],
                    'file_hash' => [$fileHash],
                    'file_type' => ['png'],
                    'file_size_bytes' => [125000],
                    'vendor_name' => "Field Operations Vendor #{$slot}",
                    'transaction_date' => $disbursedAt->copy()->addDays(2)->toDateString(),
                    'total_amount' => $advanceAmount,
                    'vat_amount' => round($advanceAmount * 0.12 / 1.12, 2),
                    'tin' => '123-456-789-000',
                    'invoice_number' => $invoiceNumber,
                    'vat_classification' => 'vat',
                    'currency' => 'PHP',
                    'location' => 'Metro Manila',
                    'ocr_confidence_score' => 98.00,
                    'ocr_flagged' => false,
                    'is_archived' => false,
                    'expense_category_id' => $categoryId,
                    'status' => 'approved',
                ]);

                ReceiptItem::create([
                    'receipt_id' => $receipt->id,
                    'name' => "Liquidation Expense Item #{$slot}",
                    'quantity' => 1,
                    'price' => $advanceAmount,
                ]);
            }

            $liquidation = Liquidation::where('cash_advance_id', $advance->id)->first();
            $beforeLiq = $liquidation?->toArray();

            if ($liquidation) {
                $liquidation->update([
                    'status' => 'pending',
                    'reimbursement_ids' => [$receipt->id],
                    'total_expense_amount' => $advanceAmount,
                    'outstanding_balance' => $totalBalance,
                ]);
            } else {
                $liquidation = Liquidation::create([
                    'cash_advance_id' => $advance->id,
                    'user_id' => $user->id,
                    'status' => 'pending',
                    'reimbursement_ids' => [$receipt->id],
                    'total_expense_amount' => $advanceAmount,
                    'outstanding_balance' => $totalBalance,
                    'shortfall_explanation' => null,
                    'admin_note' => null,
                ]);
            }

            AuditLogService::log(
                actorId: (int) $user->id,
                actorRole: (string) ($user->role ?? 'employee'),
                actionType: 'SEED_OVERDUE_LIQUIDATION',
                entityType: 'liquidation',
                entityId: (int) $liquidation->id,
                beforeState: $beforeLiq,
                afterState: $liquidation->fresh()->toArray()
            );
        });
    }
}
