<?php

namespace Tests\Feature;

use App\Modules\CashAdvances\Jobs\GenerateCashAdvanceMaskedProofJob;
use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\Reimbursements\Jobs\DispatchPayoutProofToAiService;
use App\Modules\Shared\Services\ReportGeneratorService;
use App\Modules\Reimbursements\Models\PayoutProof;
use App\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CashAdvancePreGrantProofTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;
    private User $approver;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake([
            '*/api/verify-password' => Http::response(['valid' => true], 200),
        ]);

        $this->employee = User::create([
            'name' => 'John Employee',
            'email' => 'john.employee@example.com',
            'role' => 'employee',
            'grade' => 'L2',
            'department' => 'Sales',
        ]);

        $this->approver = User::create([
            'name' => 'Approver Admin',
            'email' => 'approver@example.com',
            'role' => 'admin',
            'grade' => 'L4',
            'department' => 'Accounting',
        ]);
    }

    private function approverToken(): string
    {
        return $this->generateMockToken([
            'email' => $this->approver->email,
            'role' => $this->approver->role,
            'department' => 'Accounting',
            'first_name' => 'Approver',
            'last_name' => 'Admin',
        ]);
    }

    private function makeApprovedBankAdvance(): CashAdvance
    {
        $advance = CashAdvance::create([
            'user_id' => $this->employee->id,
            'purpose' => 'Field equipment travel advance',
            'amount' => 5000.00,
            'status' => 'pending',
            'revision_count' => 0,
            'expected_disbursement_date' => Carbon::now()->addDays(2)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->addDays(7)->toDateString(),
            'payout_method' => 'Bank Transfer',
            'payout_provider' => 'UnionBank',
            'payout_account_name' => $this->employee->name,
            'payout_account_last4' => '9012',
        ]);

        $this->withHeaders(['Authorization' => 'Bearer ' . $this->approverToken()])
            ->postJson("/api/cash-advances/{$advance->id}/approve", [
                'comment' => 'Approved for field work.',
                'password' => 'password',
            ])
            ->assertOk();

        return $advance->fresh();
    }

    private function buildNativePdf(string $textStream): string
    {
        $compressed = gzcompress($textStream);
        $info = "/Producer (BPI eStatement Generator 2.0) /Creator (BPI Online Banking) /CreationDate (D:20261209093000+08'00') /ModDate (D:20261209093000+08'00')";

        return "%PDF-1.4\n"
            . "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
            . "2 0 obj\n<< /Type /Pages /Count 1 /Kids [3 0 R] >>\nendobj\n"
            . "3 0 obj\n<< /Type /Page /Parent 2 0 R /Contents 4 0 R >>\nendobj\n"
            . "4 0 obj\n<< /Filter /FlateDecode /Length " . strlen($compressed) . " >>\n"
            . "stream\n{$compressed}\nendstream\nendobj\n"
            . "5 0 obj\n<< {$info} >>\nendobj\n"
            . "trailer\n<< /Root 1 0 R /Info 5 0 R >>\n"
            . "%%EOF\n";
    }

    private function buildBankTransferPdfStream(string $ref, string $amount, string $recipient, string $last4, string $date): string
    {
        return "BT\n"
            . "/F1 10 Tf 50 700 Td (BPI Fund Transfer Confirmation) Tj\n"
            . "0 -20 Td (From Account: SBSI Operating ****9999) Tj\n"
            . "0 -20 Td (To: {$recipient} ****{$last4}) Tj\n"
            . "0 -20 Td (Amount: {$amount}) Tj\n"
            . "0 -20 Td (Reference No.: {$ref}) Tj\n"
            . "0 -20 Td (Transfer Date: {$date}) Tj\n"
            . "ET";
    }

    public function test_bank_transfer_disburse_requires_verified_pre_grant_proof_and_links_it(): void
    {
        Queue::fake();
        Storage::fake('supabase');

        $advance = $this->makeApprovedBankAdvance();
        $signature = 'data:image/png;base64,granterSigBase64Payload';

        // Reference-only Bank Transfer disburse is now blocked (parity with reimbursement)
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->approverToken()])
            ->postJson("/api/cash-advances/{$advance->id}/disburse", [
                'payout_method' => 'Bank Transfer',
                'reference' => 'REF-ONLY-001',
                'granter_signature' => $signature,
                'password' => 'password',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payout_proof_id']);
        $this->assertSame('approved', $advance->fresh()->status);

        // Upload matching native PDF proof -> strict verification passes, still approved
        $validPdf = $this->buildNativePdf($this->buildBankTransferPdfStream(
            ref: 'CA-PRE-2026-01',
            amount: 'PHP 5,000.00',
            recipient: $this->employee->name,
            last4: '9012',
            date: now()->setTimezone('Asia/Manila')->format('M j, Y')
        ));

        $pdfUpload = $this->withHeaders(['Authorization' => 'Bearer ' . $this->approverToken()])
            ->post("/api/cash-advances/{$advance->id}/payout/pre-grant-proof", [
                'proof' => UploadedFile::fake()->createWithContent('transfer.pdf', $validPdf),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.proof.payout_id', null)
            ->assertJsonPath('data.proof.cash_advance_id', $advance->id)
            ->assertJsonPath('data.proof.content_match_status', PayoutProof::MATCH_PASSED)
            ->assertJsonPath('data.proof.reference_number', 'CA-PRE-2026-01');

        $this->assertSame('approved', $advance->fresh()->status);
        $this->assertFalse($advance->disbursement()->exists());

        // Disburse with verified proof id (no typed reference) links proof + reference
        $proofId = (int) $pdfUpload->json('data.proof.id');
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->approverToken()])
            ->postJson("/api/cash-advances/{$advance->id}/disburse", [
                'payout_method' => 'Bank Transfer',
                'payout_proof_id' => $proofId,
                'granter_signature' => $signature,
                'password' => 'password',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'disbursed')
            ->assertJsonPath('data.payout.reference_number', 'CA-PRE-2026-01');

        $this->assertDatabaseHas('cash_advance_disbursements', [
            'cash_advance_id' => $advance->id,
            'payout_proof_id' => $proofId,
            'reference_number' => 'CA-PRE-2026-01',
        ]);
    }

    public function test_disburse_cannot_skip_step2_proof_or_reference(): void
    {
        $bank = $this->makeApprovedBankAdvance();
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->approverToken()])
            ->postJson("/api/cash-advances/{$bank->id}/disburse", [
                'payout_method' => 'Bank Transfer',
                'proof_skipped' => true,
                'granter_signature' => 'data:image/png;base64,sig',
                'password' => 'password',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payout_proof_id');
        $this->assertDatabaseMissing('cash_advance_disbursements', [
            'cash_advance_id' => $bank->id,
        ]);
        $this->assertSame('approved', $bank->fresh()->status);

        $card = CashAdvance::create([
            'user_id' => $this->employee->id,
            'purpose' => 'Card no-reference advance',
            'amount' => 2500.00,
            'status' => 'approved',
            'revision_count' => 0,
            'expected_disbursement_date' => Carbon::now()->addDays(2)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->addDays(7)->toDateString(),
            'payout_method' => 'Card',
        ]);
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->approverToken()])
            ->postJson("/api/cash-advances/{$card->id}/disburse", [
                'payout_method' => 'Card',
                'proof_skipped' => true,
                'granter_signature' => 'data:image/png;base64,sig',
                'password' => 'password',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reference');
        $this->assertSame('approved', $card->fresh()->status);
    }

    public function test_soft_flagged_proof_is_strictly_rejected_and_blocks_disburse(): void
    {
        Queue::fake();
        Storage::fake('supabase');

        $advance = $this->makeApprovedBankAdvance();

        $pngUpload = $this->withHeaders(['Authorization' => 'Bearer ' . $this->approverToken()])
            ->post("/api/cash-advances/{$advance->id}/payout/pre-grant-proof", [
                'proof' => UploadedFile::fake()->image('scanned-proof.png', 640, 480),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.proof.content_match_status', PayoutProof::MATCH_PENDING);

        $pendingProofId = (int) $pngUpload->json('data.proof.id');
        Queue::assertPushed(DispatchPayoutProofToAiService::class);

        config(['services.ai_service.api_key' => 'test-ai-key']);
        $this->withHeaders(['Authorization' => 'Bearer test-ai-key'])
            ->postJson("/api/reimbursements/payout-proofs/{$pendingProofId}/ocr-callback", [
                'status' => 'completed',
                'amount' => 5000.00,
                'reference_number' => 'CA-SOFT-001',
                'transfer_date' => now()->setTimezone('Asia/Manila')->format('Y-m-d H:i:s'),
                'recipient_name' => $this->employee->name,
                'account_last4' => '9012',
                'confidence' => 0.65,
            ])
            ->assertOk()
            ->assertJsonPath('data.content_match_status', PayoutProof::MATCH_FAILED_HARD);

        $this->withHeaders(['Authorization' => 'Bearer ' . $this->approverToken()])
            ->postJson("/api/cash-advances/{$advance->id}/disburse", [
                'payout_method' => 'Bank Transfer',
                'payout_proof_id' => $pendingProofId,
                'granter_signature' => 'data:image/png;base64,sig',
                'password' => 'password',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payout_proof_id']);

        $this->assertSame('approved', $advance->fresh()->status);
    }

    public function test_card_disburse_still_uses_reference_number_without_proof(): void
    {
        Storage::fake('supabase');

        $advance = CashAdvance::create([
            'user_id' => $this->employee->id,
            'purpose' => 'Card travel advance',
            'amount' => 2500.00,
            'status' => 'approved',
            'revision_count' => 0,
            'expected_disbursement_date' => Carbon::now()->addDays(2)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->addDays(7)->toDateString(),
            'payout_method' => 'Card',
            'payout_account_name' => $this->employee->name,
            'payout_account_last4' => '9012',
        ]);

        // Proof upload does not apply to Card (reference-only, parity with reimbursement)
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->approverToken()])
            ->post("/api/cash-advances/{$advance->id}/payout/pre-grant-proof", [
                'proof' => UploadedFile::fake()->image('card-proof.png', 640, 480),
            ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['proof']);

        $this->withHeaders(['Authorization' => 'Bearer ' . $this->approverToken()])
            ->postJson("/api/cash-advances/{$advance->id}/disburse", [
                'payout_method' => 'Card',
                'reference' => 'CARD-REF-777',
                'granter_signature' => 'data:image/png;base64,cardSig',
                'password' => 'password',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'disbursed')
            ->assertJsonPath('data.payout.reference_number', 'CARD-REF-777');

        $this->assertDatabaseHas('cash_advance_disbursements', [
            'cash_advance_id' => $advance->id,
            'reference_number' => 'CARD-REF-777',
            'payout_proof_id' => null,
        ]);
    }

    private function employeeToken(): string
    {
        return $this->generateMockToken([
            'email' => $this->employee->email,
            'role' => $this->employee->role,
            'department' => $this->employee->department,
            'first_name' => 'John',
            'last_name' => 'Employee',
        ]);
    }

    private function uploadPassingProof(CashAdvance $advance, string $ref): PayoutProof
    {
        $validPdf = $this->buildNativePdf($this->buildBankTransferPdfStream(
            ref: $ref,
            amount: 'PHP 5,000.00',
            recipient: $this->employee->name,
            last4: '9012',
            date: now()->setTimezone('Asia/Manila')->format('M j, Y')
        ));

        $res = $this->withHeaders(['Authorization' => 'Bearer ' . $this->approverToken()])
            ->post("/api/cash-advances/{$advance->id}/payout/pre-grant-proof", [
                'proof' => UploadedFile::fake()->createWithContent('transfer.pdf', $validPdf),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.proof.content_match_status', PayoutProof::MATCH_PASSED);

        return PayoutProof::findOrFail((int) $res->json('data.proof.id'));
    }

    private function disburseWithProof(CashAdvance $advance, int $proofId): void
    {
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->approverToken()])
            ->postJson("/api/cash-advances/{$advance->id}/disburse", [
                'payout_method' => 'Bank Transfer',
                'payout_proof_id' => $proofId,
                'granter_signature' => 'data:image/png;base64,sig',
                'password' => 'password',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'disbursed');
    }

    public function test_passed_cash_advance_proof_generates_masked_copy_and_role_scoped_proof_url(): void
    {
        Queue::fake();
        Storage::fake('supabase');

        $advance = $this->makeApprovedBankAdvance();
        $proof = $this->uploadPassingProof($advance, 'CA-MASK-001');

        Queue::assertPushed(GenerateCashAdvanceMaskedProofJob::class);

        (new GenerateCashAdvanceMaskedProofJob($proof->id))
            ->handle(app(ReportGeneratorService::class));

        $proof->refresh();
        $this->assertNotEmpty($proof->masked_file_path);
        $this->assertTrue(Storage::disk('supabase')->exists($proof->masked_file_path));

        $this->disburseWithProof($advance, $proof->id);

        $empRes = $this->withHeaders(['Authorization' => 'Bearer ' . $this->employeeToken()])
            ->getJson("/api/cash-advances/{$advance->id}/payout/proof-url")
            ->assertOk()
            ->assertJsonPath('data.visibility', 'masked')
            ->assertJsonPath('data.proof_id', $proof->id);
        $this->assertStringContainsString('payout-proofs/masked-ca/', $empRes->json('data.url'));

        $finRes = $this->withHeaders(['Authorization' => 'Bearer ' . $this->approverToken()])
            ->getJson("/api/cash-advances/{$advance->id}/payout/proof-url")
            ->assertOk()
            ->assertJsonPath('data.visibility', 'raw');
        $this->assertStringContainsString('payout-proofs/pre-grant/cash-advance/', $finRes->json('data.url'));

        $other = User::create([
            'name' => 'Other Employee',
            'email' => 'other.employee@example.com',
            'role' => 'employee',
            'grade' => 'L2',
            'department' => 'Sales',
        ]);
        $otherToken = $this->generateMockToken([
            'email' => $other->email,
            'role' => 'employee',
            'department' => 'Sales',
            'first_name' => 'Other',
            'last_name' => 'Employee',
        ]);
        $this->withHeaders(['Authorization' => 'Bearer ' . $otherToken])
            ->getJson("/api/cash-advances/{$advance->id}/payout/proof-url")
            ->assertStatus(403);
    }

    public function test_cash_advance_proof_url_employee_gets_404_until_masked_copy_exists(): void
    {
        Queue::fake();
        Storage::fake('supabase');

        $advance = $this->makeApprovedBankAdvance();
        $proof = $this->uploadPassingProof($advance, 'CA-MASK-002');

        // Masked job was pushed but never ran (Queue::fake), so no masked copy yet.
        $this->assertEmpty($proof->fresh()->masked_file_path);

        $this->disburseWithProof($advance, $proof->id);

        $this->withHeaders(['Authorization' => 'Bearer ' . $this->employeeToken()])
            ->getJson("/api/cash-advances/{$advance->id}/payout/proof-url")
            ->assertStatus(404);

        $this->withHeaders(['Authorization' => 'Bearer ' . $this->approverToken()])
            ->getJson("/api/cash-advances/{$advance->id}/payout/proof-url")
            ->assertOk()
            ->assertJsonPath('data.visibility', 'raw');
    }
}
