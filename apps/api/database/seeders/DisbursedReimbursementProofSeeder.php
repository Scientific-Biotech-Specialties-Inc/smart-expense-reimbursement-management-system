<?php

namespace Database\Seeders;

use App\Modules\Reimbursements\Jobs\GenerateMaskedProofJob;
use App\Modules\Reimbursements\Models\Payout;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Reimbursements\Services\PayoutProofService;
use App\Modules\Shared\Services\BusinessDayCalculator;
use App\Modules\Shared\Services\ReportGeneratorService;
use App\Modules\Users\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Seeds one disbursed reimbursement for employee@example.com with a real
 * disbursement proof (generated clean BPI transfer PDF uploaded through
 * PayoutProofService), so the employee/admin Proof of Payment tab in the
 * reimbursement details modal can be tested end-to-end.
 *
 * Idempotent: re-running reuses the marker claim instead of duplicating it.
 *
 * Run:
 *   docker compose exec php php artisan db:seed --class=DisbursedReimbursementProofSeeder
 */
class DisbursedReimbursementProofSeeder extends Seeder
{
    private const MARKER_DESCRIPTION = 'Seeded Disbursed Reimbursement — Proof of Payment Tab Test';

    public function run(): void
    {
        $employee = User::where('email', 'employee@example.com')->first();
        if (! $employee) {
            throw new RuntimeException('employee@example.com not found. Seed users first, then re-run this seeder.');
        }

        $finance = User::whereIn('email', ['sum@sbsi.com', 'admin@example.com'])->first();
        if (! $finance) {
            throw new RuntimeException('No finance/admin user (sum@sbsi.com or admin@example.com) found to upload the proof.');
        }

        $claim = Reimbursement::where('user_id', $employee->id)
            ->where('description', self::MARKER_DESCRIPTION)
            ->with('payout.latestDisbursementProof')
            ->first();

        if ($claim && $claim->payout && $claim->payout->latestDisbursementProof) {
            $this->command?->info("Already seeded: reimbursement #{$claim->id} (payout #{$claim->payout->id}, proof #{$claim->payout->latestDisbursementProof->id}).");
            $this->printTestInstructions($claim);

            return;
        }

        // Approval must predate the PDF transfer date (content matcher gate).
        $approvedAt = now()->copy()->subDays(2);
        $grantedAt = now()->copy()->subDay();

        if (! $claim) {
            $claim = DB::transaction(function () use ($employee, $finance, $approvedAt, $grantedAt): Reimbursement {
                $claim = Reimbursement::create([
                    'user_id' => $employee->id,
                    'description' => self::MARKER_DESCRIPTION,
                    'amount' => 1500.00,
                    'penalty_deduction_amount' => 0.00,
                    'net_payout_amount' => 1500.00,
                    'date' => $approvedAt->toDateString(),
                    'status' => 'granted',
                    'submitted_by_name' => $employee->name,
                    'approved_by' => $finance->name,
                    'approved_at' => $approvedAt,
                    'payout_channel_type' => 'bank',
                    'payout_provider' => 'BPI',
                    'payout_account_name' => $employee->name,
                    'payout_account_last4' => '1234',
                ]);

                Payout::create([
                    'reimbursement_id' => $claim->id,
                    'request_date' => $approvedAt->toDateString(),
                    'approved_at' => $approvedAt,
                    'granted_at' => $grantedAt,
                    'approved_by' => $finance->name,
                    'granted_by' => $finance->name,
                    'payout_method' => 'Bank Transfer',
                    'amount' => 1500.00,
                    'gross_amount' => 1500.00,
                    'penalty_deduction_amount' => 0.00,
                    'status' => Payout::STATUS_PENDING_PROOF,
                ]);

                return $claim;
            });
        }

        $payout = $claim->payout()->firstOrFail();

        if ($payout->status === Payout::STATUS_PENDING_PROOF) {
            $claim->forceFill(['approved_at' => $approvedAt])->save();
            $payout->forceFill(['approved_at' => $approvedAt, 'granted_at' => $grantedAt])->save();
        }

        $referenceNumber = 'SEED-PROOF-'.now()->timestamp;
        $pdfPath = tempnam(sys_get_temp_dir(), 'seed-proof-').'.pdf';

        try {
            file_put_contents($pdfPath, $this->buildNativePdf(
                $this->buildBankTransferPdfStream($referenceNumber, 'PHP 1,500.00', $employee->name, '1234', $grantedAt->format('M j, Y')),
                stampAt: $grantedAt,
            ));

            $file = new UploadedFile($pdfPath, 'seed_bpi_transfer.pdf', 'application/pdf', null, true);

            $result = app(PayoutProofService::class)->submitDisbursementProof(
                $finance,
                $payout,
                $file,
                '127.0.0.1',
            );
        } finally {
            @unlink($pdfPath);
        }

        $proof = $result['proof']->fresh();

        // Deterministic seeding: run masked generation inline when the queue has not already.
        if (empty($proof->masked_file_path)) {
            (new GenerateMaskedProofJob($proof->id))->handle(
                app(BusinessDayCalculator::class),
                app(ReportGeneratorService::class),
            );
            $proof = $proof->fresh();
        }

        $payout->refresh();

        if ($payout->status !== Payout::STATUS_DISBURSED || empty($proof->masked_file_path)) {
            throw new RuntimeException("Seed incomplete: payout status '{$payout->status}', masked_file_path '".($proof->masked_file_path ?? '')."'.");
        }

        $this->command?->info("Seeded reimbursement #{$claim->id} (ref {$referenceNumber}), payout #{$payout->id} disbursed, proof #{$proof->id}, masked: {$proof->masked_file_path}");
        $this->printTestInstructions($claim);
    }

    private function printTestInstructions(Reimbursement $claim): void
    {
        $this->command?->info('As employee@example.com: Reimbursements → View seeded claim → "Proof of Payment" tab (masked copy).');
        $this->command?->info('As sum@sbsi.com: same claim → Proof of Payment tab shows the raw proof.');
        $this->command?->info("Seeded claim id: {$claim->id}");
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
