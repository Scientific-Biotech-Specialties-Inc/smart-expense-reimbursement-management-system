<?php

namespace Database\Seeders;

use App\Modules\AuditLogs\Services\AuditLogService;
use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\CashAdvances\Models\CashAdvanceApprovalAction;
use App\Modules\CashAdvances\Models\CashAdvanceDisbursement;
use App\Modules\CashAdvances\Models\CashAdvanceStatusHistory;
use App\Modules\Reimbursements\Models\ExpenseCategory;
use App\Modules\Reimbursements\Models\Receipt;
use App\Modules\Reimbursements\Models\ReceiptItem;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PrsUiTestSeeder extends Seeder
{
    public function run(): void
    {
        $employee = User::where('email', 'employee@example.com')->first()
            ?? User::where('role', 'employee')->firstOrFail();

        $salesEmployee = User::where('email', 'sales.employee1@sbsi.com')->first()
            ?? $employee;

        $approver = User::where('email', 'sum@sbsi.com')->first()
            ?? User::where('role', 'admin')->first();

        ExpenseCategory::ensureDefaults();
        $mealsCategory = ExpenseCategory::where('name', 'Meals')->first()
            ?? ExpenseCategory::firstOrCreate(['name' => 'Meals']);
        $travelCategory = ExpenseCategory::where('name', 'Travel')->first()
            ?? ExpenseCategory::firstOrCreate(['name' => 'Travel']);

        DB::transaction(function () use ($employee, $salesEmployee, $approver, $mealsCategory, $travelCategory) {
            $this->seedPrsReimbursements($employee, $salesEmployee, $approver, $mealsCategory, $travelCategory);
            $this->seedPrsCashAdvances($employee, $salesEmployee, $approver);
        });

        $this->command?->info('Seeded PRS reimbursements and cash advances for UI inspection.');
    }

    private function seedPrsReimbursements(
        User $employee,
        User $salesEmployee,
        ?User $approver,
        ExpenseCategory $mealsCategory,
        ExpenseCategory $travelCategory
    ): void {
        $today = Carbon::today();

        $definitions = [
            [
                'prs_activity_id' => 1001,
                'user' => $employee,
                'description' => 'Client Product Demo & Physician Lunch — St. Luke\'s BGC',
                'client_name' => 'St. Luke\'s Medical Center - Global City',
                'event_type' => 'Product Demo',
                'category_id' => $mealsCategory->id,
                'amount' => 3450.00,
                'date' => $today->copy()->subDays(2)->toDateString(),
                'status' => 'pending',
                'rejection_comment' => null,
                'approved_at' => null,
                'receipt' => [
                    'file_path' => 'receipts/receipt_3.jpg',
                    'vendor_name' => 'Yamachan Japanese Restaurant',
                    'tin' => '303-124-202-000',
                    'invoice_number' => 'PRS-INV-1001',
                    'location' => 'Bonifacio Global City, Taguig',
                    'vat_classification' => 'vat',
                    'vendor_accredited' => true,
                    'vendor_audit_required' => false,
                    'items' => [
                        ['name' => 'Client Lunch Set (4 pax)', 'quantity' => 4, 'price' => 770.09],
                        ['name' => 'Service Charge', 'quantity' => 1, 'price' => 369.64],
                    ],
                ],
            ],
            [
                'prs_activity_id' => 1002,
                'user' => $employee,
                'description' => 'Hospital Lab Accreditation Follow-Up Visit — Makati Med',
                'client_name' => 'Makati Medical Center',
                'event_type' => 'Site Visit',
                'category_id' => $travelCategory->id,
                'amount' => 5200.00,
                'date' => $today->copy()->subDays(5)->toDateString(),
                'status' => 'approved',
                'rejection_comment' => null,
                'approved_at' => $today->copy()->subDays(3),
                'receipt' => [
                    'file_path' => 'receipts/receipt_1.jpg',
                    'vendor_name' => 'Metro Transport & Fleet Corp.',
                    'tin' => '214-889-102-000',
                    'invoice_number' => 'PRS-INV-1002',
                    'location' => 'Amorsolo St., Makati City',
                    'vat_classification' => 'vat',
                    'vendor_accredited' => true,
                    'vendor_audit_required' => false,
                    'items' => [
                        ['name' => 'Executive Van Rental (Full Day)', 'quantity' => 1, 'price' => 4642.86],
                        ['name' => 'Parking & Toll Fees', 'quantity' => 1, 'price' => 557.14],
                    ],
                ],
            ],
            [
                'prs_activity_id' => 1003,
                'user' => $salesEmployee,
                'description' => 'Department Briefing Refreshments — PGH Oncology Unit',
                'client_name' => 'Philippine General Hospital',
                'event_type' => 'Field Presentation',
                'category_id' => $mealsCategory->id,
                'amount' => 1850.00,
                'date' => $today->copy()->subDays(4)->toDateString(),
                'status' => 'revise',
                'rejection_comment' => 'Please attach the signed PRS attendance sheet to complete verification.',
                'approved_at' => null,
                'receipt' => [
                    'file_path' => 'receipts/receipt_2.jpg',
                    'vendor_name' => 'Jollibee Foods Corporation',
                    'tin' => '000-388-771-000',
                    'invoice_number' => 'PRS-INV-1003',
                    'location' => 'Taft Avenue, Manila',
                    'vat_classification' => 'vat',
                    'vendor_accredited' => false,
                    'vendor_audit_required' => true,
                    'items' => [
                        ['name' => 'Chickenjoy Meal Boxes', 'quantity' => 10, 'price' => 185.00],
                    ],
                ],
            ],
        ];

        foreach ($definitions as $def) {
            $exists = Reimbursement::where('source_system', 'prs')
                ->where('prs_activity_id', $def['prs_activity_id'])
                ->exists();

            if ($exists) {
                continue;
            }

            $user = $def['user'];
            $rcpt = $def['receipt'];
            $total = $def['amount'];
            $subtotal = round($total / 1.12, 2);
            $vatAmount = round($total - $subtotal, 2);
            $hash = hash('sha256', "prs-ui-seed-reimb-{$def['prs_activity_id']}");

            $receipt = Receipt::create([
                'uploaded_by' => $user->id,
                'file_path' => [$rcpt['file_path']],
                'file_hash' => [$hash],
                'file_type' => ['jpeg'],
                'file_size_bytes' => [124500],
                'vendor_name' => $rcpt['vendor_name'],
                'transaction_date' => $def['date'],
                'total_amount' => $total,
                'subtotal' => $subtotal,
                'vat_amount' => $vatAmount,
                'tin' => $rcpt['tin'],
                'invoice_number' => $rcpt['invoice_number'],
                'vat_classification' => $rcpt['vat_classification'],
                'currency' => 'PHP',
                'location' => $rcpt['location'],
                'expense_category_id' => $def['category_id'],
                'event_type' => $def['event_type'],
                'ocr_confidence_score' => 96.40,
                'ocr_flagged' => false,
                'is_archived' => false,
                'is_draft' => false,
                'status' => $def['status'] === 'approved' ? 'approved' : 'submitted',
                'vendor_matched' => $rcpt['vendor_accredited'],
                'vendor_accredited' => $rcpt['vendor_accredited'],
                'vendor_audit_required' => $rcpt['vendor_audit_required'],
                'vendor_status_tag' => $rcpt['vendor_audit_required']
                    ? '[Unverified Vendor — Secondary Accounting Audit Required]'
                    : null,
            ]);

            foreach ($rcpt['items'] as $item) {
                ReceiptItem::create([
                    'receipt_id' => $receipt->id,
                    'name' => $item['name'],
                    'quantity' => $item['quantity'],
                    'price' => $item['price'],
                ]);
            }

            $reimbursement = Reimbursement::create([
                'user_id' => $user->id,
                'receipt_id' => $receipt->id,
                'description' => $def['description'],
                'expense_category_id' => $def['category_id'],
                'client_name' => $def['client_name'],
                'event_type' => $def['event_type'],
                'amount' => $total,
                'date' => $def['date'],
                'status' => $def['status'],
                'rejection_comment' => $def['rejection_comment'],
                'submitted_by_name' => $user->name,
                'approved_by' => $def['status'] === 'approved' ? ($approver?->name ?? 'Summer Love') : null,
                'approved_at' => $def['approved_at'],
                'source_system' => 'prs',
                'source_submission_id' => (string) $def['prs_activity_id'],
                'prs_activity_id' => $def['prs_activity_id'],
                'is_request' => true,
            ]);

            $reimbursement->receipts()->attach($receipt->id);

            AuditLogService::log(
                actorId: $user->id,
                actorRole: (string) ($user->role ?? 'employee'),
                actionType: 'PRS_REIMBURSEMENT_RECEIVED',
                entityType: 'reimbursement',
                entityId: $reimbursement->id,
                beforeState: null,
                afterState: $reimbursement->toArray(),
                ipAddress: '127.0.0.1'
            );
        }
    }

    private function seedPrsCashAdvances(
        User $employee,
        User $salesEmployee,
        ?User $approver
    ): void {
        $today = Carbon::today();
        $approverId = $approver?->id ?? $employee->id;

        $definitions = [
            [
                'itinerary_id' => 2001,
                'user' => $employee,
                'client_name' => 'St. Luke\'s Medical Center - Global City',
                'purpose' => 'Field Sales Visit & Diagnostic Kit Demo at St. Luke\'s Medical Center BGC',
                'amount' => 8500.00,
                'expected_disbursement_date' => $today->copy()->addDays(2)->toDateString(),
                'expected_liquidation_date' => $today->copy()->addDays(9)->toDateString(),
                'status' => 'pending',
            ],
            [
                'itinerary_id' => 2002,
                'user' => $employee,
                'client_name' => 'Cebu Doctors\' University Hospital',
                'purpose' => 'Regional Hospital Onboarding Trip at Cebu Doctors\' University Hospital',
                'amount' => 15000.00,
                'expected_disbursement_date' => $today->copy()->addDay()->toDateString(),
                'expected_liquidation_date' => $today->copy()->addDays(8)->toDateString(),
                'status' => 'approved',
            ],
            [
                'itinerary_id' => 2003,
                'user' => $salesEmployee,
                'client_name' => 'Davao Doctors Hospital',
                'purpose' => 'Mindanao Lab Equipment Demo at Davao Doctors Hospital',
                'amount' => 12000.00,
                'expected_disbursement_date' => $today->copy()->subDays(2)->toDateString(),
                'expected_liquidation_date' => $today->copy()->addDays(5)->toDateString(),
                'status' => 'disbursed',
                'disbursement_ref' => 'PRS-DISB-2003',
            ],
        ];

        foreach ($definitions as $def) {
            $exists = CashAdvance::where('source_system', 'prs')
                ->where('itinerary_id', $def['itinerary_id'])
                ->exists();

            if ($exists) {
                continue;
            }

            $user = $def['user'];
            $isDisbursed = $def['status'] === 'disbursed';
            $isApproved = in_array($def['status'], ['approved', 'disbursed'], true);

            $advance = CashAdvance::create([
                'user_id' => $user->id,
                'purpose' => $def['purpose'],
                'client_name' => $def['client_name'],
                'amount' => $def['amount'],
                'outstanding_balance' => $isDisbursed ? $def['amount'] : 0.00,
                'expected_disbursement_date' => $def['expected_disbursement_date'],
                'expected_liquidation_date' => $def['expected_liquidation_date'],
                'status' => $def['status'],
                'source_system' => 'prs',
                'itinerary_id' => $def['itinerary_id'],
            ]);

            $submittedAt = $today->copy()->subDays(4);
            CashAdvanceStatusHistory::create([
                'cash_advance_id' => $advance->id,
                'from_status' => null,
                'to_status' => 'pending',
                'changed_by' => $user->id,
                'changed_at' => $submittedAt,
            ]);

            if ($isApproved) {
                $approvedAt = $today->copy()->subDays(3);
                CashAdvanceApprovalAction::create([
                    'cash_advance_id' => $advance->id,
                    'approver_id' => $approverId,
                    'action' => 'approved',
                    'comment' => 'Approved for PRS scheduled field itinerary.',
                    'actioned_at' => $approvedAt,
                ]);

                CashAdvanceStatusHistory::create([
                    'cash_advance_id' => $advance->id,
                    'from_status' => 'pending',
                    'to_status' => 'approved',
                    'changed_by' => $approverId,
                    'changed_at' => $approvedAt,
                ]);
            }

            if ($isDisbursed) {
                $disbursedAt = $today->copy()->subDays(2);
                CashAdvanceDisbursement::create([
                    'cash_advance_id' => $advance->id,
                    'disbursed_by_id' => $approverId,
                    'disbursement_date' => $disbursedAt,
                    'channel' => 'bank-transfer',
                    'reference_number' => $def['disbursement_ref'],
                ]);

                CashAdvanceStatusHistory::create([
                    'cash_advance_id' => $advance->id,
                    'from_status' => 'approved',
                    'to_status' => 'disbursed',
                    'changed_by' => $approverId,
                    'changed_at' => $disbursedAt,
                ]);
            }

            AuditLogService::log(
                actorId: $user->id,
                actorRole: (string) ($user->role ?? 'employee'),
                actionType: 'PRS_CASH_ADVANCE_CREATED',
                entityType: 'cash_advance',
                entityId: $advance->id,
                beforeState: null,
                afterState: $advance->toArray(),
                ipAddress: '127.0.0.1'
            );
        }
    }
}
