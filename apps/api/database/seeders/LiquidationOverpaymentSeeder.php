<?php

namespace Database\Seeders;

use App\Modules\AuditLogs\Services\AuditLogService;
use App\Modules\CashAdvances\Database\Seeders\SignatureTestingSeeder;
use App\Modules\CashAdvances\Jobs\GenerateCashAdvanceMaskedProofJob;
use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\CashAdvances\Models\CashAdvanceApprovalAction;
use App\Modules\CashAdvances\Models\CashAdvanceDisbursement;
use App\Modules\CashAdvances\Models\CashAdvanceStatusHistory;
use App\Modules\Liquidations\Models\Liquidation;
use App\Modules\Reimbursements\Models\ExpenseCategory;
use App\Modules\Reimbursements\Models\PayoutProof;
use App\Modules\Reimbursements\Models\Receipt;
use App\Modules\Reimbursements\Models\ReceiptItem;
use App\Modules\Shared\Services\CurrencyConversionService;
use App\Modules\Shared\Services\ReportGeneratorService;
use App\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Seeds a fully approved, disbursed, signed, and liquidated Cash Advance + Liquidation
 * for employee@example.com using the real Albertsons receipt (`receipt 19.png`, $44.04 USD)
 * against a PHP 2,000.00 cash advance so overpayment forwarding to reimbursement is ready.
 *
 * Run:
 *   docker compose exec php php artisan db:seed --class=LiquidationOverpaymentSeeder
 */
class LiquidationOverpaymentSeeder extends Seeder
{
    public const EMPLOYEE_EMAIL = 'employee@example.com';

    public const ADMIN_EMAIL = 'sum@sbsi.com';

    public const MARKER_PURPOSE = 'Albertsons Field Meals & Supplies — Overpayment Forward Test';

    public const RECEIPT_FIXTURE_RELATIVE = 'seeders/fixtures/receipt-19.png';

    public const RECEIPT_STORAGE_PATH = 'receipts/seed-albertsons-receipt-19.png';

    public const RECEIPT_INVOICE_NUMBER = '2847-047823';

    public const CASH_ADVANCE_AMOUNT = 2000.00;

    /**
     * Real line items from C:\Projects\ocr-pipeline\docs\receipts\receipt 19.png (Albertsons).
     *
     * @var array<int, array{name: string, quantity: int, price: float}>
     */
    private const RECEIPT_ITEMS = [
        ['name' => 'Organic Bananas', 'quantity' => 2, 'price' => 3.18],
        ['name' => '2% Milk Gallon', 'quantity' => 1, 'price' => 4.99],
        ['name' => 'Whole Wheat Bread', 'quantity' => 1, 'price' => 3.49],
        ['name' => 'Greek Yogurt 6oz', 'quantity' => 3, 'price' => 5.97],
        ['name' => 'Rotisserie Chicken', 'quantity' => 1, 'price' => 7.99],
        ['name' => 'Roma Tomatoes lb', 'quantity' => 2, 'price' => 2.98],
        ['name' => 'Fresh Spinach', 'quantity' => 1, 'price' => 3.29],
        ['name' => 'Signature Pasta', 'quantity' => 1, 'price' => 1.99],
        ['name' => 'Pasta Sauce 24oz', 'quantity' => 1, 'price' => 2.79],
        ['name' => 'Shredded Mozzarella', 'quantity' => 1, 'price' => 4.49],
    ];

    public function run(): void
    {
        $employee = User::where('email', self::EMPLOYEE_EMAIL)->first();
        if (! $employee) {
            throw new RuntimeException(self::EMPLOYEE_EMAIL.' not found. Seed users first.');
        }

        $admin = User::where('email', self::ADMIN_EMAIL)->first()
            ?? User::where('is_admin', true)->where('id', '!=', $employee->id)->first();
        if (! $admin) {
            throw new RuntimeException('No approver/admin user found.');
        }

        $fixturePath = database_path(self::RECEIPT_FIXTURE_RELATIVE);
        if (! is_file($fixturePath)) {
            throw new RuntimeException("Receipt fixture not found at {$fixturePath}.");
        }

        $receiptBytes = file_get_contents($fixturePath);
        if ($receiptBytes === false || $receiptBytes === '') {
            throw new RuntimeException("Failed to read receipt fixture at {$fixturePath}.");
        }

        $this->ensureProfileSignatures($employee, $admin);
        ExpenseCategory::ensureDefaults();
        $category = ExpenseCategory::where('name', 'Meals')->first() ?? ExpenseCategory::firstOrFail();

        $submittedAt = Carbon::now()->subDays(5);
        $approvedAt = Carbon::now()->subDays(4);
        $disbursedAt = Carbon::now()->subDays(4);
        $signedAt = Carbon::now()->subDays(3);
        $liquidatedAt = Carbon::now()->subDay();
        $dueDate = Carbon::today()->addDays(10);

        $result = DB::transaction(function () use (
            $employee,
            $admin,
            $category,
            $receiptBytes,
            $submittedAt,
            $approvedAt,
            $disbursedAt,
            $signedAt,
            $liquidatedAt,
            $dueDate
        ): array {
            $receipt = $this->upsertRealReceipt($employee, $category, $receiptBytes);
            $convertedPhpTotal = $receipt->getEffectivePhpAmount();

            $advance = $this->upsertApprovedCashAdvance(
                $employee,
                $admin,
                $submittedAt,
                $approvedAt,
                $disbursedAt,
                $signedAt,
                $dueDate
            );

            $proof = $this->upsertDisbursementAndProof($advance, $employee, $admin, $disbursedAt);
            $liquidation = $this->upsertLiquidatedSettlement(
                $advance,
                $employee,
                $admin,
                $receipt,
                $convertedPhpTotal,
                $disbursedAt,
                $liquidatedAt
            );

            $this->syncStatusHistory($advance, $employee, $admin, $submittedAt, $approvedAt, $disbursedAt, $signedAt, $liquidatedAt);

            return [
                'receipt' => $receipt->fresh('items'),
                'advance' => $advance->fresh(),
                'liquidation' => $liquidation->fresh(),
                'proof' => $proof->fresh(),
            ];
        });

        /** @var PayoutProof $proof */
        $proof = $result['proof'];
        if (empty($proof->masked_file_path)) {
            (new GenerateCashAdvanceMaskedProofJob($proof->id))->handle(
                app(ReportGeneratorService::class)
            );
        }

        /** @var CashAdvance $advance */
        $advance = $result['advance'];
        /** @var Liquidation $liquidation */
        $liquidation = $result['liquidation'];
        /** @var Receipt $receipt */
        $receipt = $result['receipt'];
        $overpayment = round((float) $liquidation->total_expense_amount - (float) $advance->amount, 2);

        $this->command?->info(sprintf(
            'Seeded CA #%d (%s, PHP %s) + Liquidation #%d (%s, PHP %s) + Receipt #%d (USD %s -> PHP %s). Overpayment ready: PHP %s.',
            $advance->id,
            $advance->reference_no,
            number_format((float) $advance->amount, 2),
            $liquidation->id,
            $liquidation->reference_no,
            number_format((float) $liquidation->total_expense_amount, 2),
            $receipt->id,
            number_format((float) $receipt->total_amount, 2),
            number_format((float) $receipt->converted_php_amount, 2),
            number_format($overpayment, 2)
        ));
    }

    private function ensureProfileSignatures(User $employee, User $admin): void
    {
        if (empty($employee->signature)) {
            $employee->signature = SignatureTestingSeeder::DEMO_SIGNATURE_EMPLOYEE;
            $employee->save();
        }
        if (empty($admin->signature)) {
            $admin->signature = SignatureTestingSeeder::DEMO_SIGNATURE_ADMIN;
            $admin->save();
        }
    }

    private function upsertRealReceipt(User $employee, ExpenseCategory $category, string $receiptBytes): Receipt
    {
        $fileHash = hash('sha256', $receiptBytes);
        $fileSize = strlen($receiptBytes);

        // System boundary: upload actual receipt 19.png bytes to Supabase storage
        try {
            Storage::disk('supabase')->put(self::RECEIPT_STORAGE_PATH, $receiptBytes);
        } catch (\Throwable $e) {
            Log::error('LiquidationOverpaymentSeeder: failed to store receipt 19.png on Supabase disk', [
                'path' => self::RECEIPT_STORAGE_PATH,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }

        $receipt = Receipt::withTrashed()
            ->where('invoice_number', self::RECEIPT_INVOICE_NUMBER)
            ->orWhere('file_hash', 'like', "%{$fileHash}%")
            ->first();

        if ($receipt && $receipt->trashed()) {
            $receipt->restore();
        }

        $payload = app(CurrencyConversionService::class)->enrichReceiptPayload([
            'uploaded_by' => $employee->id,
            'file_path' => [self::RECEIPT_STORAGE_PATH],
            'file_hash' => [$fileHash],
            'file_type' => ['png'],
            'file_size_bytes' => [$fileSize],
            'vendor_name' => 'Albertsons',
            'transaction_date' => '2024-11-15',
            'subtotal' => 41.16,
            'vat_amount' => 2.88,
            'total_amount' => 44.04,
            'discount_amount' => 0.00,
            'discount_type' => 'none',
            'tin' => '284-704-782-300',
            'invoice_number' => self::RECEIPT_INVOICE_NUMBER,
            'vat_classification' => 'vat',
            'currency' => 'USD',
            'location' => '2847 N Main Street, Santa Ana, CA 92705',
            'expense_category_id' => $category->id,
            'event_type' => 'Client Meeting',
            'ocr_confidence_score' => 0.96,
            'ocr_flagged' => false,
            'is_archived' => false,
            'is_draft' => false,
            'status' => 'approved',
            'notes' => 'Albertsons field client meeting meals & supplies (USD $44.04).',
            'rejection_code' => null,
            'rejection_reason' => null,
        ], $receipt);

        $before = $receipt?->toArray();
        if ($receipt) {
            $receipt->update($payload);
        } else {
            $receipt = Receipt::create($payload);
        }

        $receipt->items()->delete();
        $receipt->items()->createMany(self::RECEIPT_ITEMS);

        AuditLogService::log(
            actorId: $employee->id,
            actorRole: (string) ($employee->role ?? 'employee'),
            actionType: $before ? 'SEED_RECEIPT_UPDATED' : 'RECEIPT_CREATED',
            entityType: 'receipt',
            entityId: $receipt->id,
            beforeState: $before,
            afterState: $receipt->fresh('items')->toArray()
        );

        return $receipt;
    }

    private function upsertApprovedCashAdvance(
        User $employee,
        User $admin,
        Carbon $submittedAt,
        Carbon $approvedAt,
        Carbon $disbursedAt,
        Carbon $signedAt,
        Carbon $dueDate
    ): CashAdvance {
        $advance = CashAdvance::where('user_id', $employee->id)
            ->where('purpose', self::MARKER_PURPOSE)
            ->first();

        $templateData = [
            'type' => 'cash-advance',
            'date' => $submittedAt->toDateString(),
            'purpose' => self::MARKER_PURPOSE,
            'subject' => 'OPERATIONAL CASH ADVANCE REQUEST',
            'salutation' => 'Dear Ms. Roxas,',
            'salutationAboveSubject' => true,
            'recipientName' => 'Lourdes C. Roxas',
            'recipientTitle' => 'Finance and Administration Director',
            'recipientCompany' => 'Scientific Biotech Specialties, Inc. (SBSI)',
            'signatoryName' => $employee->name,
            'signatoryRole' => (string) ($employee->role ?? 'employee'),
            'signatoryDepartment' => (string) ($employee->department ?? 'Operations'),
            'signatorySignature' => SignatureTestingSeeder::DEMO_SIGNATURE_EMPLOYEE,
            'totalAmount' => self::CASH_ADVANCE_AMOUNT,
            'allocatedAmount' => self::CASH_ADVANCE_AMOUNT,
            'utilizedAmount' => 0,
            'variance' => 0,
            'disbursementDate' => $disbursedAt->toDateString(),
            'liquidationDeadline' => $dueDate->toDateString(),
            'breakdownItems' => [
                ['description' => self::MARKER_PURPOSE, 'amount' => self::CASH_ADVANCE_AMOUNT],
            ],
            'additionalNotes' => 'Seeded cash advance with full approval chain for overpayment reimbursement testing.',
            'removedSourceIds' => [],
        ];

        $attributes = [
            'user_id' => $employee->id,
            'purpose' => self::MARKER_PURPOSE,
            'amount' => self::CASH_ADVANCE_AMOUNT,
            'outstanding_balance' => 0.00,
            'expected_disbursement_date' => $disbursedAt->toDateString(),
            'expected_liquidation_date' => $dueDate->toDateString(),
            'status' => 'liquidated',
            'revision_count' => 0,
            'signature' => SignatureTestingSeeder::DEMO_SIGNATURE_EMPLOYEE,
            'acknowledged_at' => $signedAt,
            'payout_channel_type' => 'bank',
            'payout_method' => 'Bank Transfer',
            'payout_provider' => 'BPI',
            'payout_account_name' => $employee->name,
            'payout_account_last4' => '1234',
            'report_template_data' => $templateData,
        ];

        $before = $advance?->toArray();
        if ($advance) {
            $advance->update($attributes);
        } else {
            $advance = CashAdvance::create($attributes);
            $advance->submitted_at = $submittedAt;
            $advance->save();
        }

        CashAdvanceApprovalAction::updateOrCreate(
            ['cash_advance_id' => $advance->id, 'action' => 'approved'],
            [
                'approver_id' => $admin->id,
                'comment' => 'Approved all threshold checks for operational cash advance.',
                'actioned_at' => $approvedAt,
            ]
        );

        AuditLogService::log(
            actorId: $admin->id,
            actorRole: (string) ($admin->role ?? 'admin'),
            actionType: 'CASH_ADVANCE_APPROVED',
            entityType: 'cash_advance',
            entityId: $advance->id,
            beforeState: $before,
            afterState: $advance->fresh()->toArray()
        );

        return $advance;
    }

    private function upsertDisbursementAndProof(
        CashAdvance $advance,
        User $employee,
        User $admin,
        Carbon $disbursedAt
    ): PayoutProof {
        $existingDisbursement = $advance->disbursement()->with('payoutProof')->first();
        if ($existingDisbursement && $existingDisbursement->payoutProof) {
            return $existingDisbursement->payoutProof;
        }

        $referenceNumber = sprintf('SEED-OVP-%05d', $advance->id);
        $pdfBytes = $this->buildDisbursementPdf(
            $referenceNumber,
            'PHP '.number_format(self::CASH_ADVANCE_AMOUNT, 2),
            $employee->name,
            '1234',
            $disbursedAt->format('M j, Y'),
            $disbursedAt
        );
        $rawPath = 'payout-proofs/raw-ca/'.$advance->id.'/'.Str::uuid().'.pdf';

        // System boundary: upload proof PDF to Supabase storage
        try {
            Storage::disk('supabase')->put($rawPath, $pdfBytes);
        } catch (\Throwable $e) {
            Log::error('LiquidationOverpaymentSeeder: failed to store disbursement proof PDF', [
                'cash_advance_id' => $advance->id,
                'path' => $rawPath,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }

        $proof = PayoutProof::create([
            'cash_advance_id' => $advance->id,
            'uploaded_by' => $admin->id,
            'uploader_role' => PayoutProof::ROLE_FINANCE,
            'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
            'file_path' => $rawPath,
            'mime_type' => 'application/pdf',
            'file_hash' => hash('sha256', $pdfBytes),
            'reference_number' => $referenceNumber,
            'metadata_status' => PayoutProof::METADATA_PASSED,
            'metadata_flags_json' => [],
            'content_match_status' => PayoutProof::MATCH_PASSED,
            'extracted_fields_json' => [
                'amount' => self::CASH_ADVANCE_AMOUNT,
                'transfer_fee' => 0,
                'transfer_date' => $disbursedAt->format('M j, Y'),
                'reference_number' => $referenceNumber,
                'recipient_name' => $employee->name,
                'account_last4' => '1234',
            ],
        ]);

        CashAdvanceDisbursement::updateOrCreate(
            ['cash_advance_id' => $advance->id],
            [
                'disbursed_by_id' => $admin->id,
                'granted_by' => $admin->name,
                'disbursement_date' => $disbursedAt->toDateString(),
                'channel' => 'Bank Transfer',
                'payout_method' => 'Bank Transfer',
                'payout_method_other' => null,
                'reference_number' => $referenceNumber,
                'payout_proof_id' => $proof->id,
                'granter_signature' => SignatureTestingSeeder::DEMO_SIGNATURE_ADMIN,
            ]
        );

        return $proof;
    }

    private function upsertLiquidatedSettlement(
        CashAdvance $advance,
        User $employee,
        User $admin,
        Receipt $receipt,
        float $convertedPhpTotal,
        Carbon $disbursedAt,
        Carbon $liquidatedAt
    ): Liquidation {
        $overpayment = round(max(0.0, $convertedPhpTotal - (float) $advance->amount), 2);
        $variance = round((float) $advance->amount - $convertedPhpTotal, 2);

        $templateData = [
            'type' => 'liquidation',
            'date' => $liquidatedAt->toDateString(),
            'purpose' => self::MARKER_PURPOSE,
            'subject' => 'CASH ADVANCE LIQUIDATION REPORT',
            'salutation' => 'Dear Ms. Roxas,',
            'salutationAboveSubject' => true,
            'recipientName' => 'Lourdes C. Roxas',
            'recipientTitle' => 'Finance and Administration Director',
            'recipientCompany' => 'Scientific Biotech Specialties, Inc. (SBSI)',
            'signatoryName' => $employee->name,
            'signatoryRole' => (string) ($employee->role ?? 'employee'),
            'signatoryDepartment' => (string) ($employee->department ?? 'Operations'),
            'signatorySignature' => SignatureTestingSeeder::DEMO_SIGNATURE_EMPLOYEE,
            'allocatedAmount' => (float) $advance->amount,
            'utilizedAmount' => $convertedPhpTotal,
            'totalAmount' => $convertedPhpTotal,
            'variance' => $variance,
            'disbursementDate' => $disbursedAt->toDateString(),
            'expenseDate' => '2024-11-15',
            'breakdownItems' => [
                [
                    'description' => 'Albertsons (Invoice #'.self::RECEIPT_INVOICE_NUMBER.', USD 44.04)',
                    'amount' => $convertedPhpTotal,
                ],
            ],
            'additionalNotes' => sprintf(
                'Approved liquidation with PHP %s overpayment ready to forward to reimbursement.',
                number_format($overpayment, 2)
            ),
            'removedSourceIds' => [],
        ];

        $existing = Liquidation::where('cash_advance_id', $advance->id)->first();
        $before = $existing?->toArray();

        $liquidation = Liquidation::updateOrCreate(
            ['cash_advance_id' => $advance->id],
            [
                'user_id' => $employee->id,
                'status' => 'liquidated',
                'revision_count' => 0,
                'reimbursement_ids' => [$receipt->id],
                'total_expense_amount' => $convertedPhpTotal,
                'outstanding_balance' => 0.00,
                'shortfall_explanation' => null,
                'admin_note' => sprintf(
                    'Approved and settled; overpayment of PHP %s is ready to forward to reimbursement.',
                    number_format($overpayment, 2)
                ),
                'report_template_data' => $templateData,
            ]
        );

        AuditLogService::log(
            actorId: $admin->id,
            actorRole: (string) ($admin->role ?? 'admin'),
            actionType: 'LIQUIDATION_APPROVED',
            entityType: 'liquidation',
            entityId: $liquidation->id,
            beforeState: $before,
            afterState: $liquidation->fresh()->toArray()
        );

        return $liquidation;
    }

    private function syncStatusHistory(
        CashAdvance $advance,
        User $employee,
        User $admin,
        Carbon $submittedAt,
        Carbon $approvedAt,
        Carbon $disbursedAt,
        Carbon $signedAt,
        Carbon $liquidatedAt
    ): void {
        if ($advance->statusHistory()->exists()) {
            return;
        }

        $entries = [
            ['from' => null, 'to' => 'pending', 'by' => $employee->id, 'at' => $submittedAt],
            ['from' => 'pending', 'to' => 'approved', 'by' => $admin->id, 'at' => $approvedAt],
            ['from' => 'approved', 'to' => 'disbursed', 'by' => $admin->id, 'at' => $disbursedAt],
            ['from' => 'disbursed', 'to' => 'signed', 'by' => $employee->id, 'at' => $signedAt],
            ['from' => 'signed', 'to' => 'under-review', 'by' => $employee->id, 'at' => $signedAt->copy()->addHours(2)],
            ['from' => 'under-review', 'to' => 'liquidated', 'by' => $admin->id, 'at' => $liquidatedAt],
        ];

        foreach ($entries as $entry) {
            CashAdvanceStatusHistory::create([
                'cash_advance_id' => $advance->id,
                'from_status' => $entry['from'],
                'to_status' => $entry['to'],
                'changed_by' => $entry['by'],
                'changed_at' => $entry['at'],
            ]);
        }
    }

    private function buildDisbursementPdf(
        string $ref,
        string $amount,
        string $recipient,
        string $last4,
        string $date,
        Carbon $stampAt
    ): string {
        $textStream = "BT\n"
            ."/F1 10 Tf 50 700 Td (BPI Fund Transfer Confirmation) Tj\n"
            ."0 -20 Td (From Account: SBSI Operating ****9999) Tj\n"
            ."0 -20 Td (To: {$recipient} ****{$last4}) Tj\n"
            ."0 -20 Td (Amount: {$amount}) Tj\n"
            ."0 -20 Td (Reference No.: {$ref}) Tj\n"
            ."0 -20 Td (Transfer Date: {$date}) Tj\n"
            ."ET\n";

        $compressed = gzcompress($textStream);
        $stamp = $stampAt->format('YmdHis');
        $info = "/Producer (BPI eStatement Generator 2.0) /Creator (BPI Online Banking) /CreationDate (D:{$stamp}+08'00') /ModDate (D:{$stamp}+08'00')";

        return "%PDF-1.4\n"
            ."1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
            ."2 0 obj\n<< /Type /Pages /Count 1 /Kids [3 0 R] >>\nendobj\n"
            ."3 0 obj\n<< /Type /Page /Parent 2 0 R /Contents 4 0 R >>\nendobj\n"
            ."4 0 obj\n<< /Filter /FlateDecode /Length ".strlen($compressed)." >>\n"
            ."stream\n{$compressed}\nendstream\nendobj\n"
            ."5 0 obj\n<< {$info} >>\nendobj\n"
            ."trailer\n<< /Root 1 0 R /Info 5 0 R >>\n"
            ."%%EOF\n";
    }
}
