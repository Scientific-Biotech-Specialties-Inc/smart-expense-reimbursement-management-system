<?php

namespace Database\Seeders;

use App\Modules\CashAdvances\Jobs\GenerateCashAdvanceMaskedProofJob;
use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\CashAdvances\Models\CashAdvanceDisbursement;
use App\Modules\CashAdvances\Models\CashAdvanceStatusHistory;
use App\Modules\Shared\Services\ReportGeneratorService;
use App\Modules\Reimbursements\Models\PayoutProof;
use App\Modules\Users\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Seeds one disbursed cash advance for employee@example.com with a proof of
 * payment attached (generated clean BPI transfer PDF stored on the supabase
 * disk and linked from the disbursement row via payout_proof_id), mirroring
 * apps/api/database/seeders/DisbursedReimbursementProofSeeder.php.
 *
 * Also generates the employee-facing masked copy via
 * GenerateCashAdvanceMaskedProofJob so the proof is viewable from the
 * cash advance details modal Proof of Payment tab.
 *
 * Idempotent: re-running reuses the marker advance instead of duplicating it.
 *
 * Run:
 *   docker compose exec php php artisan db:seed --class=DisbursedCashAdvanceProofSeeder
 */
class DisbursedCashAdvanceProofSeeder extends Seeder
{
    private const MARKER_PURPOSE = 'Seeded Disbursed Cash Advance — Proof of Payment Test';

    public function run(): void
    {
        $employee = User::where('email', 'employee@example.com')->first();
        if (! $employee) {
            throw new RuntimeException('employee@example.com not found. Seed users first, then re-run this seeder.');
        }

        $finance = User::whereIn('email', ['sum@sbsi.com', 'admin@example.com'])->first();
        if (! $finance) {
            throw new RuntimeException('No finance/admin user (sum@sbsi.com or admin@example.com) found to record the disbursement.');
        }

        $advance = CashAdvance::where('user_id', $employee->id)
            ->where('purpose', self::MARKER_PURPOSE)
            ->with(['disbursement.payoutProof', 'latestPreGrantProof'])
            ->first();

        if ($advance && $advance->disbursement) {
            $existingProof = $advance->disbursement->payoutProof;
            if ($existingProof) {
                $this->ensureMaskedCopy($existingProof);
            }
            $this->command?->info("Already seeded: cash advance #{$advance->id} (disbursement #{$advance->disbursement->id}, proof #{$advance->disbursement->payout_proof_id}).");
            $this->printTestInstructions($advance);

            return;
        }

        $referenceNumber = 'SEED-CA-PROOF-'.now()->timestamp;
        $transferDate = now()->subDay();

        $advance = DB::transaction(function () use ($employee, $finance, $advance, $referenceNumber, $transferDate): CashAdvance {
            $advance ??= CashAdvance::create([
                'user_id' => $employee->id,
                'purpose' => self::MARKER_PURPOSE,
                'amount' => 1500.00,
                'outstanding_balance' => 1500.00,
                'expected_disbursement_date' => $transferDate->toDateString(),
                'expected_liquidation_date' => now()->addDays(7)->toDateString(),
                'status' => 'disbursed',
                'payout_channel_type' => 'bank',
                'payout_method' => 'Bank Transfer',
                'payout_provider' => 'BPI',
                'payout_account_name' => $employee->name,
                'payout_account_last4' => '1234',
            ]);

            $pdfBytes = $this->buildNativePdf(
                $this->buildBankTransferPdfStream($referenceNumber, 'PHP 1,500.00', $employee->name, '1234', $transferDate->format('M j, Y')),
                stampAt: $transferDate,
            );
            $rawPath = 'payout-proofs/raw-ca/'.$advance->id.'/'.Str::uuid().'.pdf';
            Storage::disk('supabase')->put($rawPath, $pdfBytes);

            $proof = PayoutProof::create([
                'cash_advance_id' => $advance->id,
                'uploaded_by' => $finance->id,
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
                    'amount' => 1500.00,
                    'transfer_fee' => 0,
                    'transfer_date' => $transferDate->format('M j, Y'),
                    'reference_number' => $referenceNumber,
                    'recipient_name' => $employee->name,
                    'account_last4' => '1234',
                ],
            ]);

            CashAdvanceDisbursement::create([
                'cash_advance_id' => $advance->id,
                'disbursed_by_id' => $finance->id,
                'granted_by' => $finance->name,
                'disbursement_date' => now()->toDateString(),
                'channel' => 'Bank Transfer',
                'payout_method' => 'Bank Transfer',
                'reference_number' => $referenceNumber,
                'payout_proof_id' => $proof->id,
                'granter_signature' => 'SEEDED-SIGNATURE',
            ]);

            CashAdvanceStatusHistory::create([
                'cash_advance_id' => $advance->id,
                'from_status' => 'approved',
                'to_status' => 'disbursed',
                'changed_by' => $finance->id,
            ]);

            return $advance->fresh(['disbursement.payoutProof', 'latestPreGrantProof']);
        });

        $proof = $advance->disbursement?->payoutProof;

        if ($proof) {
            $this->ensureMaskedCopy($proof);
            $proof = $proof->fresh();
        }

        if ($advance->status !== 'disbursed' || ! $proof || $proof->content_match_status !== PayoutProof::MATCH_PASSED) {
            throw new RuntimeException("Seed incomplete: advance status '{$advance->status}', proof match '".($proof->content_match_status ?? 'missing')."'.");
        }

        $this->command?->info("Seeded cash advance #{$advance->id} (ref {$referenceNumber}) disbursed, proof #{$proof->id}, raw: {$proof->file_path}");
        $this->printTestInstructions($advance);
    }

    private function ensureMaskedCopy(PayoutProof $proof): void
    {
        if (empty($proof->masked_file_path)) {
            (new GenerateCashAdvanceMaskedProofJob($proof->id))->handle(
                app(ReportGeneratorService::class)
            );
        }
    }

    private function printTestInstructions(CashAdvance $advance): void
    {
        $this->command?->info('As employee@example.com: open this advance → "Proof of Payment" tab → View Proof (masked copy).');
        $this->command?->info('As sum@sbsi.com: same tab shows the raw proof.');
        $this->command?->info("Seeded cash advance id: {$advance->id}");
    }

    private function buildNativePdf(
        string $textStream,
        string $producer = 'BPI eStatement Generator 2.0',
        string $creator = 'BPI Online Banking',
        ?\Carbon\Carbon $stampAt = null,
    ): string {
        $compressed = gzcompress($textStream);
        $stamp = ($stampAt ?? now())->format('YmdHis');
        $info = "/Producer ({$producer}) /Creator ({$creator}) /CreationDate (D:{$stamp}+08'00') /ModDate (D:{$stamp}+08'00')";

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

    private function buildBankTransferPdfStream(
        string $ref = 'BPI-WF-20261209-01',
        string $amount = 'PHP 1,500.00',
        string $recipient = 'Jane Doe',
        string $last4 = '1234',
        string $date = 'Dec 9, 2026'
    ): string {
        return "BT\n"
            ."/F1 10 Tf 50 700 Td (BPI Fund Transfer Confirmation) Tj\n"
            ."0 -20 Td (From Account: SBSI Operating ****9999) Tj\n"
            ."0 -20 Td (To: {$recipient} ****{$last4}) Tj\n"
            ."0 -20 Td (Amount: {$amount}) Tj\n"
            ."0 -20 Td (Reference No.: {$ref}) Tj\n"
            ."0 -20 Td (Transfer Date: {$date}) Tj\n"
            ."ET";
    }
}
