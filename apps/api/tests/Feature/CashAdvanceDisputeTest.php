<?php

namespace Tests\Feature;

use App\Modules\AuditLogs\Models\AuditLog;
use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\CashAdvances\Models\CashAdvanceApprovalAction;
use App\Modules\CashAdvances\Models\CashAdvanceDisbursement;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Penalties\Models\PenaltyStrike;
use App\Modules\Reimbursements\Models\PayoutDispute;
use App\Modules\Reimbursements\Models\PayoutProof;
use App\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CashAdvanceDisputeTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;
    private User $otherEmployee;
    private User $financeDisburser;
    private User $financeReviewer;
    private User $financeManager;
    private string $aiApiKey = 'test-ca-dispute-ai-key';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('supabase');

        config([
            'services.ai_service.api_key' => $this->aiApiKey,
            'services.ai_service.url' => 'http://ocr-pipeline.test',
            'filesystems.disks.supabase.url' => 'http://storage.test/supabase',
        ]);

        $this->employee = User::create([
            'name' => 'Jane Doe',
            'email' => 'jane.dispute@example.com',
            'role' => 'employee',
            'department' => 'Operations',
            'grade' => 'L2',
        ]);

        $this->otherEmployee = User::create([
            'name' => 'Juan Dela Cruz',
            'email' => 'juan.dispute@example.com',
            'role' => 'employee',
            'department' => 'Sales',
            'grade' => 'L2',
        ]);

        $this->financeDisburser = User::create([
            'name' => 'Carlo Disburser',
            'email' => 'carlo.disburser@example.com',
            'role' => 'admin',
            'department' => 'Accounting',
            'grade' => 'L2',
        ]);

        $this->financeReviewer = User::create([
            'name' => 'Elena Reviewer',
            'email' => 'elena.reviewer@example.com',
            'role' => 'admin',
            'department' => 'Accounting',
            'grade' => 'L2',
        ]);

        $this->financeManager = User::create([
            'name' => 'Marco Manager',
            'email' => 'marco.manager@example.com',
            'role' => 'admin',
            'department' => 'Accounting',
            'grade' => 'L4',
        ]);
    }

    private function authHeaders(User $user): array
    {
        $token = $this->generateMockToken([
            'email' => $user->email,
            'role' => $user->role,
            'department' => $user->department,
            'first_name' => $user->first_name ?: 'User',
            'last_name' => $user->last_name ?: 'Test',
        ]);

        return [
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
        ];
    }

    private function fakePassword(bool $valid = true): void
    {
        Http::fake([
            '*/api/verify-password' => Http::response(['valid' => $valid], 200),
        ]);
    }

    private function createDisbursedAdvance(array $overrides = [], ?User $disburser = null): array
    {
        $disburser ??= $this->financeDisburser;
        $disbursedDaysAgo = Carbon::now()->subDays(2);

        $advance = CashAdvance::create(array_merge([
            'user_id' => $this->employee->id,
            'purpose' => 'Dispute flow travel advance',
            'amount' => 5000.00,
            'status' => 'disbursed',
            'revision_count' => 0,
            'expected_disbursement_date' => Carbon::now()->subDays(3)->toDateString(),
            'expected_liquidation_date' => Carbon::now()->addDays(5)->toDateString(),
            'payout_method' => 'Bank Transfer',
            'payout_provider' => 'UnionBank',
            'payout_account_name' => 'Jane Doe',
            'payout_account_last4' => '3304',
        ], $overrides));

        CashAdvanceApprovalAction::create([
            'cash_advance_id' => $advance->id,
            'approver_id' => $this->financeManager->id,
            'action' => 'approved',
            'comment' => 'Approved.',
            'actioned_at' => Carbon::now()->subDays(3),
        ]);

        $rawPath = "payout-proofs/pre-grant/cash-advance/{$advance->id}/orig.pdf";
        Storage::disk('supabase')->put($rawPath, $this->buildNativePdf($this->buildBankTransferPdfStream('CA-ORIG-001', 'PHP 5,000.00', Carbon::now()->subDays(2)->format('M j, Y'))));

        $companyProof = PayoutProof::create([
            'cash_advance_id' => $advance->id,
            'uploaded_by' => $disburser->id,
            'uploader_role' => PayoutProof::ROLE_FINANCE,
            'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
            'file_path' => $rawPath,
            'mime_type' => 'application/pdf',
            'file_hash' => hash('sha256', 'ca-orig-' . $advance->id . '-' . uniqid('', true)),
            'reference_number' => 'CA-ORIG-' . $advance->id,
            'metadata_status' => PayoutProof::METADATA_PASSED,
            'metadata_flags_json' => ['producer' => 'BPI eStatement Generator 2.0'],
            'content_match_status' => PayoutProof::MATCH_PASSED,
            'extracted_fields_json' => [
                'amount' => 5000.00,
                'reference_number' => 'CA-ORIG-' . $advance->id,
                'recipient_name' => 'Jane Doe',
                'account_last4' => '3304',
            ],
        ]);

        $disbursement = CashAdvanceDisbursement::create([
            'cash_advance_id' => $advance->id,
            'disbursed_by_id' => $disburser->id,
            'granted_by' => $disburser->name,
            'disbursement_date' => $disbursedDaysAgo->toDateString(),
            'channel' => 'Bank Transfer',
            'payout_method' => 'Bank Transfer',
            'reference_number' => 'CA-ORIG-' . $advance->id,
            'payout_proof_id' => $companyProof->id,
            'granter_signature' => 'data:image/png;base64,sig',
        ]);

        return [$advance->fresh(), $disbursement, $companyProof];
    }

    private function buildCleanPngBytes(int $width = 120, int $height = 80): string
    {
        $im = imagecreatetruecolor($width, $height);
        $white = imagecolorallocate($im, 255, 255, 255);
        imagefill($im, 0, 0, $white);
        ob_start();
        imagepng($im);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return $bytes;
    }

    private function buildTamperedPhotoshopPngBytes(): string
    {
        $png = $this->buildCleanPngBytes();
        $iendPos = strrpos($png, "\x00\x00\x00\x00IEND");
        $this->assertNotFalse($iendPos);

        $chunkData = "Software\0Adobe Photoshop CC 2026";
        $chunkType = 'tEXt';
        $crc = pack('N', crc32($chunkType . $chunkData));
        $chunk = pack('N', strlen($chunkData)) . $chunkType . $chunkData . $crc;

        return substr($png, 0, $iendPos) . $chunk . substr($png, $iendPos);
    }

    private function buildNativePdf(string $textStream, string $producer = 'BPI eStatement Generator 2.0', string $creator = 'BPI Online Banking'): string
    {
        $compressed = gzcompress($textStream);
        $info = "/Producer ({$producer}) /Creator ({$creator}) /CreationDate (D:20261209093000+08'00') /ModDate (D:20261209093000+08'00')";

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

    private function buildBankTransferPdfStream(string $ref, string $amount, ?string $date = null, string $recipient = 'Jane Doe', string $last4 = '3304'): string
    {
        $date ??= now()->setTimezone('Asia/Manila')->format('M j, Y');

        return "BT\n"
            . "/F1 10 Tf 50 700 Td (BPI Fund Transfer Confirmation) Tj\n"
            . "0 -20 Td (From Account: SBSI Operating ****9999) Tj\n"
            . "0 -20 Td (To: {$recipient} ****{$last4}) Tj\n"
            . "0 -20 Td (Amount: {$amount}) Tj\n"
            . "0 -20 Td (Reference No.: {$ref}) Tj\n"
            . "0 -20 Td (Transfer Date: {$date}) Tj\n"
            . "ET";
    }

    private function openDispute(CashAdvance $advance, array $data = []): int
    {
        $res = $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/cash-advances/{$advance->id}/payout/dispute", array_merge([
                'reason_category' => 'not_credited',
                'reason' => 'Funds did not appear in my account.',
                'proof' => UploadedFile::fake()->createWithContent('history.png', $this->buildCleanPngBytes()),
            ], $data))
            ->assertStatus(201);

        return (int) $res->json('data.id');
    }

    public function test_employee_opens_dispute_with_guards_and_role_scoped_show(): void
    {
        [$advance, $disbursement, $companyProof] = $this->createDisbursedAdvance();

        // Non-owner blocked 403
        $this->withHeaders($this->authHeaders($this->otherEmployee))
            ->post("/api/cash-advances/{$advance->id}/payout/dispute", [
                'reason_category' => 'not_credited',
                'reason' => 'Not mine.',
                'proof' => UploadedFile::fake()->createWithContent('x.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(403);

        // Signed advance cannot be disputed (409)
        [$signedAdvance] = $this->createDisbursedAdvance(['status' => 'signed']);
        $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/cash-advances/{$signedAdvance->id}/payout/dispute", [
                'reason_category' => 'not_credited',
                'reason' => 'Too late, already signed.',
                'proof' => UploadedFile::fake()->createWithContent('x.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(409);

        // Wrong-amount without actual amount -> 422
        $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/cash-advances/{$advance->id}/payout/dispute", [
                'reason_category' => 'wrong_amount',
                'reason' => 'Underpaid.',
                'proof' => UploadedFile::fake()->createWithContent('x.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['actual_amount_received']);

        // Happy path
        $disputeId = $this->openDispute($advance);
        $dispute = PayoutDispute::with(['initialProof'])->findOrFail($disputeId);

        $this->assertSame('disputed', $advance->fresh()->status);
        $this->assertSame($advance->id, (int) $dispute->cash_advance_id);
        $this->assertNull($dispute->payout_id);
        $this->assertSame(PayoutProof::STAGE_DISPUTE_INITIAL, $dispute->initialProof->proof_stage);
        $this->assertSame($advance->id, (int) $dispute->initialProof->cash_advance_id);

        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'cash_advance',
            'entity_id' => $advance->id,
            'actor_id' => $this->employee->id,
            'action_type' => 'CASH_ADVANCE_DISPUTE_OPENED',
        ]);
        $this->assertTrue(Notification::where('user_id', $this->financeDisburser->id)
            ->where('type', 'cash_advance_dispute_opened')
            ->where('record_id', $advance->id)
            ->exists());

        // Duplicate active dispute -> 409
        $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/cash-advances/{$advance->id}/payout/dispute", [
                'reason_category' => 'not_credited',
                'reason' => 'Second dispute.',
                'proof' => UploadedFile::fake()->createWithContent('dup.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(409);

        // Show: unrelated employee 403, finance raw company proof, owner masked (no file)
        $this->withHeaders($this->authHeaders($this->otherEmployee))
            ->getJson("/api/cash-advances/disputes/{$disputeId}")
            ->assertStatus(403);

        $finRes = $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->getJson("/api/cash-advances/disputes/{$disputeId}")
            ->assertOk()
            ->assertJsonPath('data.company_proof.id', $companyProof->id)
            ->assertJsonPath('data.company_proof.visibility', 'raw')
            ->assertJsonPath('data.cash_advance.id', $advance->id);
        $this->assertStringContainsString('payout-proofs/pre-grant/', (string) $finRes->json('data.company_proof.url'));

        $empRes = $this->withHeaders($this->authHeaders($this->employee))
            ->getJson("/api/cash-advances/disputes/{$disputeId}")
            ->assertOk()
            ->assertJsonPath('data.company_proof.visibility', 'masked');
        $this->assertNull($empRes->json('data.company_proof.url'));
    }

    public function test_opening_dispute_with_tampered_screenshot_is_rejected_422(): void
    {
        [$advance] = $this->createDisbursedAdvance();

        $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/cash-advances/{$advance->id}/payout/dispute", [
                'reason_category' => 'not_credited',
                'reason' => 'Funds never reflected.',
                'proof' => UploadedFile::fake()->createWithContent('edited.png', $this->buildTamperedPhotoshopPngBytes()),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['proof']);

        $this->assertSame('disbursed', $advance->fresh()->status);
        $this->assertDatabaseCount('payout_disputes', 0);
    }

    public function test_official_pdf_request_and_upload_strictly_enforce_unedited_pdf(): void
    {
        [$advance] = $this->createDisbursedAdvance();
        $disputeId = $this->openDispute($advance);

        $this->withHeaders($this->authHeaders($this->employee))
            ->postJson("/api/cash-advances/disputes/{$disputeId}/request-official-pdf")
            ->assertStatus(403);

        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->postJson("/api/cash-advances/disputes/{$disputeId}/request-official-pdf", [
                'note' => 'Please upload your official UnionBank statement PDF.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', PayoutDispute::STATUS_AWAITING_OFFICIAL_PDF);

        $cleanPdf = $this->buildNativePdf('BT /F1 10 Tf 50 700 Td (UnionBank Official Statement Dec 1 - Dec 31 2026) Tj ET');

        $this->withHeaders($this->authHeaders($this->otherEmployee))
            ->post("/api/cash-advances/disputes/{$disputeId}/official-statement", [
                'proof' => UploadedFile::fake()->createWithContent('statement.pdf', $cleanPdf),
            ])
            ->assertStatus(403);

        $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/cash-advances/disputes/{$disputeId}/official-statement", [
                'proof' => UploadedFile::fake()->createWithContent('statement.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['proof']);

        $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/cash-advances/disputes/{$disputeId}/official-statement", [
                'proof' => UploadedFile::fake()->createWithContent('canva.pdf', $this->buildNativePdf('BT /F1 10 Tf 50 700 Td (Edited) Tj ET', producer: 'Canva')),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['proof']);

        $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/cash-advances/disputes/{$disputeId}/official-statement", [
                'proof' => UploadedFile::fake()->createWithContent('statement.pdf', $cleanPdf),
            ])
            ->assertOk()
            ->assertJsonPath('data.status', PayoutDispute::STATUS_OPEN)
            ->assertJsonPath('data.official_pdf_proof.proof_stage', PayoutProof::STAGE_DISPUTE_OFFICIAL_PDF)
            ->assertJsonPath('data.official_pdf_proof.metadata_status', PayoutProof::METADATA_PASSED);
    }

    public function test_resolve_redisbursed_enforces_official_pdf_gate_and_updates_disbursement(): void
    {
        $this->fakePassword(true);
        [$advance, $disbursement] = $this->createDisbursedAdvance();

        $strike = PenaltyStrike::create([
            'user_id' => $this->employee->id,
            'cycle_number' => 1,
            'source_module' => 'cash_advance',
            'source_id' => $advance->id,
            'source_reference' => $advance->reference_no,
            'trigger_type' => 'ca_unsigned_overdue',
            'reason' => 'Unsigned before dispute.',
            'status' => 'active',
            'issued_by_name' => 'System',
        ]);

        $disputeId = $this->openDispute($advance, [
            'reason_category' => 'wrong_amount',
            'actual_amount_received' => 4000.00,
            'reason' => 'Only PHP 4,000.00 arrived.',
        ]);

        $partialPdf = fn (string $ref, string $recipient = 'Jane Doe') => UploadedFile::fake()->createWithContent(
            'redisburse.pdf',
            $this->buildNativePdf($this->buildBankTransferPdfStream($ref, 'PHP 1,000.00', recipient: $recipient))
        );

        // Without official PDF -> 422 gate
        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->post("/api/cash-advances/disputes/{$disputeId}/resolve", [
                'outcome' => PayoutDispute::STATUS_RESOLVED_REDISBURSED,
                'difference_amount' => 1000.00,
                'resolution_notes' => 'Re-disbursing PHP 1,000.00 shortfall.',
                'proof' => $partialPdf('CA-REDISB-1000'),
                'password' => 'password',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['official_pdf_proof_id']);

        // Upload official PDF
        $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/cash-advances/disputes/{$disputeId}/official-statement", [
                'proof' => UploadedFile::fake()->createWithContent('official.pdf', $this->buildNativePdf('BT /F1 10 Tf 50 700 Td (UnionBank Official Statement) Tj ET')),
            ])
            ->assertOk();

        // Difference exceeding advance amount -> 422
        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->post("/api/cash-advances/disputes/{$disputeId}/resolve", [
                'outcome' => PayoutDispute::STATUS_RESOLVED_REDISBURSED,
                'difference_amount' => 9000.00,
                'resolution_notes' => 'Invalid excess difference.',
                'proof' => $partialPdf('CA-REDISB-X'),
                'password' => 'password',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['difference_amount']);

        // Masked-name (soft-flagged) proof -> 422 strict
        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->post("/api/cash-advances/disputes/{$disputeId}/resolve", [
                'outcome' => PayoutDispute::STATUS_RESOLVED_REDISBURSED,
                'difference_amount' => 1000.00,
                'resolution_notes' => 'Masked proof attempt.',
                'proof' => $partialPdf('CA-REDISB-MASKED', 'J*** D***'),
                'password' => 'password',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['proof']);
        $this->assertSame('disputed', $advance->fresh()->status);
        $this->assertSame(PayoutDispute::STATUS_OPEN, PayoutDispute::findOrFail($disputeId)->status);

        // Valid partial re-disbursement
        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->post("/api/cash-advances/disputes/{$disputeId}/resolve", [
                'outcome' => PayoutDispute::STATUS_RESOLVED_REDISBURSED,
                'difference_amount' => 1000.00,
                'resolution_notes' => 'Verified shortfall via official statement; re-disbursed PHP 1,000.00.',
                'proof' => $partialPdf('CA-REDISB-1000-OK'),
                'password' => 'password',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', PayoutDispute::STATUS_RESOLVED_REDISBURSED)
            ->assertJsonPath('data.difference_amount', '1000.00');

        $freshDisbursement = $disbursement->fresh();
        $this->assertSame('disbursed', $advance->fresh()->status);
        $this->assertSame('CA-REDISB-1000-OK', $freshDisbursement->reference_number);
        $this->assertSame(Carbon::now()->toDateString(), $freshDisbursement->disbursement_date->toDateString());
        $this->assertNotNull($freshDisbursement->payout_proof_id);
        $this->assertSame(PayoutProof::STAGE_REDISBURSEMENT, PayoutProof::findOrFail($freshDisbursement->payout_proof_id)->proof_stage);
        $this->assertSame('reset', $strike->fresh()->status);

        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'cash_advance',
            'entity_id' => $advance->id,
            'actor_id' => $this->financeReviewer->id,
            'action_type' => 'CASH_ADVANCE_DISPUTE_RESOLVED',
        ]);
        $this->assertTrue(Notification::where('user_id', $this->employee->id)
            ->where('type', 'cash_advance_dispute_resolved')
            ->where('record_id', $advance->id)
            ->exists());
    }

    public function test_segregation_blocks_original_disburser_and_fee_only_returns_to_awaiting_signature(): void
    {
        config([
            'services.capstone_auth.url' => 'http://auth.test',
        ]);
        Http::fake([
            'http://auth.test/api/verify-password' => Http::sequence()
                ->push(['valid' => false], 200)
                ->push(['valid' => true], 200)
                ->push(['valid' => true], 200),
        ]);

        [$advance] = $this->createDisbursedAdvance();
        $disputeId = $this->openDispute($advance);

        // Original disburser (L2) blocked 403 before password check
        $this->withHeaders($this->authHeaders($this->financeDisburser))
            ->postJson("/api/cash-advances/disputes/{$disputeId}/resolve", [
                'outcome' => PayoutDispute::STATUS_RESOLVED_CONFIRMED,
                'resolution_notes' => 'Disburser ruling on own dispute.',
                'password' => 'password',
            ])
            ->assertStatus(403);

        // Reviewer with wrong password -> 422
        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->postJson("/api/cash-advances/disputes/{$disputeId}/resolve", [
                'outcome' => PayoutDispute::STATUS_RESOLVED_FEE_ONLY,
                'resolution_notes' => 'PHP 50.00 transfer fee deducted by bank.',
                'password' => 'wrong-password',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);

        // Reviewer with correct password -> fee_only, back to disbursed awaiting signature
        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->postJson("/api/cash-advances/disputes/{$disputeId}/resolve", [
                'outcome' => PayoutDispute::STATUS_RESOLVED_FEE_ONLY,
                'resolution_notes' => 'PHP 50.00 transfer fee deducted by bank; balance confirmed.',
                'password' => 'password',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', PayoutDispute::STATUS_RESOLVED_FEE_ONLY);

        $fresh = $advance->fresh();
        $this->assertSame('disbursed', $fresh->status);
        $this->assertNull($fresh->acknowledged_at);

        // L4 manager who originally disbursed qualifies for segregation fallback
        [$mgrAdvance] = $this->createDisbursedAdvance([], $this->financeManager);
        $mgrDisputeId = $this->openDispute($mgrAdvance);
        $this->withHeaders($this->authHeaders($this->financeManager))
            ->postJson("/api/cash-advances/disputes/{$mgrDisputeId}/resolve", [
                'outcome' => PayoutDispute::STATUS_RESOLVED_CONFIRMED,
                'resolution_notes' => 'L4 manager verified funds arrived.',
                'password' => 'password',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', PayoutDispute::STATUS_RESOLVED_CONFIRMED);
    }

    public function test_async_image_redisburse_stays_disputed_until_ocr_callback_applies(): void
    {
        $this->fakePassword(true);
        Http::fake([
            '*/api/ocr/process' => Http::response(['job_id' => 'job-ca-redisb-1', 'status' => 'queued'], 202),
        ]);

        [$advance, $disbursement] = $this->createDisbursedAdvance();
        $disputeId = $this->openDispute($advance, [
            'reason_category' => 'wrong_amount',
            'actual_amount_received' => 4000.00,
            'reason' => 'Underpaid by PHP 1,000.00.',
        ]);

        $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/cash-advances/disputes/{$disputeId}/official-statement", [
                'proof' => UploadedFile::fake()->createWithContent('official.pdf', $this->buildNativePdf('BT /F1 10 Tf 50 700 Td (UnionBank Official Statement) Tj ET')),
            ])
            ->assertOk();

        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->post("/api/cash-advances/disputes/{$disputeId}/resolve", [
                'outcome' => PayoutDispute::STATUS_RESOLVED_REDISBURSED,
                'difference_amount' => 1000.00,
                'resolution_notes' => 'Re-disbursed PHP 1,000.00 via screenshot.',
                'proof' => UploadedFile::fake()->createWithContent('redisb.png', $this->buildCleanPngBytes(150, 90)),
                'password' => 'password',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', PayoutDispute::STATUS_RESOLVED_REDISBURSED);

        // Pending OCR: still disputed, disbursement untouched
        $this->assertSame('disputed', $advance->fresh()->status);
        $this->assertSame('CA-ORIG-' . $advance->id, $disbursement->fresh()->reference_number);

        $redisbProof = PayoutProof::where('cash_advance_id', $advance->id)
            ->where('proof_stage', PayoutProof::STAGE_REDISBURSEMENT)
            ->latest('id')
            ->firstOrFail();
        $this->assertSame(PayoutProof::MATCH_PENDING, $redisbProof->content_match_status);

        // OCR callback passes -> disbursement updated, CA back to disbursed
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->aiApiKey])
            ->postJson("/api/reimbursements/payout-proofs/{$redisbProof->id}/ocr-callback", [
                'status' => 'completed',
                'amount' => 1000.00,
                'transfer_date' => now()->setTimezone('Asia/Manila')->format('Y-m-d H:i:s'),
                'reference_number' => 'CA-CB-1000',
                'recipient_name' => 'Jane Doe',
                'account_last4' => '3304',
                'confidence' => 0.95,
            ])
            ->assertOk();

        $this->assertSame('disbursed', $advance->fresh()->status);
        $freshDisbursement = $disbursement->fresh();
        $this->assertSame('CA-CB-1000', $freshDisbursement->reference_number);
        $this->assertSame((int) $redisbProof->id, (int) $freshDisbursement->payout_proof_id);
    }
}
