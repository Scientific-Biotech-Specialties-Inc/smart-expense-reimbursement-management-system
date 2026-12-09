<?php

namespace Tests\Feature;

use App\Modules\Ai\Contracts\AsyncOcrEngineInterface;
use App\Modules\Ai\Exceptions\AiServiceException;
use App\Modules\Ai\Services\AiServiceOcrEngine;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Reimbursements\Jobs\DispatchPayoutProofToAiService;
use App\Modules\Reimbursements\Jobs\GenerateMaskedProofJob;
use App\Modules\Reimbursements\Models\Payout;
use App\Modules\Reimbursements\Models\PayoutProof;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Reimbursements\Services\PayoutProofService;
use App\Modules\Reimbursements\Services\PdfTextExtractor;
use App\Modules\Shared\Services\BusinessDayCalculator;
use App\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Mockery;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Tests\TestCase;

class PayoutProofVerificationFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;
    private User $otherEmployee;
    private User $finance;
    private string $aiApiKey = 'test-ai-service-key';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('supabase');
        config([
            'services.ai_service.api_key' => $this->aiApiKey,
            'services.ai_service.url' => 'http://ocr-pipeline.test',
            'services.ai_service.callback_base_url' => 'http://serms.test',
            'filesystems.disks.supabase.url' => 'http://storage.test/supabase',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00:00', 'Asia/Manila'));

        $this->employee = User::create([
            'auth_id' => 601,
            'name' => 'Juan Dela Cruz',
            'email' => 'juan.proof@sbsi.com',
            'role' => 'employee',
            'department' => 'Operations',
            'grade' => 'L2',
        ]);

        $this->otherEmployee = User::create([
            'auth_id' => 602,
            'name' => 'Maria Clara',
            'email' => 'maria.other@sbsi.com',
            'role' => 'employee',
            'department' => 'Sales',
            'grade' => 'L2',
        ]);

        $this->finance = User::create([
            'auth_id' => 603,
            'name' => 'Elena Finance',
            'email' => 'elena.finance@sbsi.com',
            'role' => 'admin',
            'department' => 'accounting',
            'grade' => 'L4',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function createClaimAndPayout(array $reimbursementOverrides = [], array $payoutOverrides = []): array
    {
        $approvedAt = Carbon::parse('2026-12-09 09:00:00', 'Asia/Manila')->utc();

        $reimbursement = Reimbursement::create(array_merge([
            'user_id' => $this->employee->id,
            'description' => 'Client Travel Expense',
            'amount' => 1500.00,
            'penalty_deduction_amount' => 0.00,
            'net_payout_amount' => 1500.00,
            'date' => '2026-12-08',
            'status' => 'granted',
            'submitted_by_name' => $this->employee->name,
            'approved_by' => $this->finance->name,
            'approved_at' => $approvedAt,
            'payout_channel_type' => 'bank',
            'payout_provider' => 'BPI',
            'payout_account_name' => 'Juan Dela Cruz',
            'payout_account_last4' => '1234',
        ], $reimbursementOverrides));

        $payout = Payout::create(array_merge([
            'reimbursement_id' => $reimbursement->id,
            'request_date' => '2026-12-08',
            'approved_at' => $approvedAt,
            'granted_at' => now(),
            'approved_by' => $this->finance->name,
            'granted_by' => $this->finance->name,
            'payout_method' => 'Bank Transfer',
            'amount' => 1500.00,
            'gross_amount' => 1500.00,
            'penalty_deduction_amount' => 0.00,
            'status' => Payout::STATUS_PENDING_PROOF,
        ], $payoutOverrides));

        return [$reimbursement, $payout];
    }

    private function buildNativePdf(
        string $textStream,
        string $producer = 'BPI eStatement Generator 2.0',
        string $creator = 'BPI Online Banking'
    ): string {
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

    private function buildCleanBankPdfStream(
        string $ref = 'BPI-20261209-1001',
        string $amount = 'PHP 1,500.00',
        string $recipient = 'Juan Dela Cruz',
        string $last4 = '1234',
        string $date = 'Dec 9, 2026'
    ): string {
        return "BT\n"
            . "/F1 10 Tf 50 700 Td (BPI Fund Transfer Confirmation) Tj\n"
            . "0 -20 Td (From Account: SBSI Operating ****9999) Tj\n"
            . "0 -20 Td (To: {$recipient} ****{$last4}) Tj\n"
            . "0 -20 Td (Amount: {$amount}) Tj\n"
            . "0 -20 Td (Reference No.: {$ref}) Tj\n"
            . "0 -20 Td (Transfer Date: {$date}) Tj\n"
            . "ET";
    }

    private function buildWhitePngBytes(int $width = 200, int $height = 100): string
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

    public function test_native_pdf_upload_passes_checks_generates_masked_summary_pdf_and_transitions_to_disbursed(): void
    {
        [$reimbursement, $payout] = $this->createClaimAndPayout();
        $pdfBytes = $this->buildNativePdf($this->buildCleanBankPdfStream('BPI-REF-20261209-01'));
        $file = UploadedFile::fake()->createWithContent('bpi_transfer.pdf', $pdfBytes);

        $service = app(PayoutProofService::class);
        $result = $service->submitDisbursementProof($this->finance, $payout, $file, '10.10.1.5');

        /** @var Payout $updatedPayout */
        $updatedPayout = $result['payout'];
        /** @var PayoutProof $proof */
        $proof = $result['proof'];

        $this->assertSame(Payout::STATUS_DISBURSED, $updatedPayout->status);
        $this->assertNotNull($updatedPayout->disbursed_at);
        $this->assertNotNull($updatedPayout->response_due_at);

        $expectedDue = app(BusinessDayCalculator::class)->addBusinessDays(now(), 3);
        $this->assertSame($expectedDue->toDateString(), $updatedPayout->response_due_at->toDateString());

        $this->assertSame(PayoutProof::METADATA_PASSED, $proof->metadata_status);
        $this->assertSame(PayoutProof::MATCH_PASSED, $proof->content_match_status);
        $this->assertSame('BPI-REF-20261209-01', $proof->reference_number);
        $this->assertStringStartsWith("payout-proofs/raw/{$payout->id}/", $proof->file_path);
        $this->assertNotNull($proof->masked_file_path);
        $this->assertStringStartsWith("payout-proofs/masked/{$payout->id}/", $proof->masked_file_path);

        Storage::disk('supabase')->assertExists($proof->file_path);
        Storage::disk('supabase')->assertExists($proof->masked_file_path);

        // Verify the generated SERMS Verified Disbursement Summary PDF contains required human-readable details
        $maskedPdfBytes = Storage::disk('supabase')->get($proof->masked_file_path);
        $this->assertStringStartsWith('%PDF-1.4', $maskedPdfBytes);
        $summaryText = app(PdfTextExtractor::class)->extractText($maskedPdfBytes);
        $this->assertNotNull($summaryText);
        $this->assertStringContainsString($reimbursement->reference_no, $summaryText);
        $this->assertStringContainsString('BPI-REF-20261209-01', $summaryText);
        $this->assertStringContainsString('Dec 9, 2026', $summaryText);
        $this->assertStringContainsString('PHP 1,500.00', $summaryText);
        $this->assertStringContainsString('****1234', $summaryText);

        // Verify immutable audit logs
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'reimbursement',
            'entity_id' => $reimbursement->id,
            'action_type' => 'PAYOUT_PROOF_UPLOADED',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'reimbursement',
            'entity_id' => $reimbursement->id,
            'action_type' => 'PAYOUT_DISBURSED',
        ]);

        // Verify employee notification with Medium Date deadline
        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->employee->id,
            'type' => 'payout_disbursed',
            'record_type' => 'reimbursement',
            'record_id' => $reimbursement->id,
        ]);

        $notification = Notification::where('user_id', $this->employee->id)
            ->where('type', 'payout_disbursed')
            ->where('record_id', $reimbursement->id)
            ->firstOrFail();
        $this->assertSame('PHP 1,500.00', $notification->metadata['amount'] ?? null);
    }

    public function test_native_pdf_upload_with_tampered_metadata_or_wrong_amount_rejects_with_422(): void
    {
        [$reimbursement, $payout] = $this->createClaimAndPayout();
        $service = app(PayoutProofService::class);

        $tamperedPdf = $this->buildNativePdf($this->buildCleanBankPdfStream(), producer: 'Canva');
        $tamperedFile = UploadedFile::fake()->createWithContent('canva.pdf', $tamperedPdf);

        try {
            $service->submitDisbursementProof($this->finance, $payout, $tamperedFile, '10.10.1.5');
            $this->fail('Expected ValidationException for tampered Canva PDF.');
        } catch (ValidationException $e) {
            $this->assertSame(422, $e->status);
        }

        $wrongAmountPdf = $this->buildNativePdf(
            $this->buildCleanBankPdfStream(ref: 'BPI-WRONG-AMT', amount: 'PHP 900.00')
        );
        $wrongAmountFile = UploadedFile::fake()->createWithContent('wrong_amount.pdf', $wrongAmountPdf);

        try {
            $service->submitDisbursementProof($this->finance, $payout, $wrongAmountFile, '10.10.1.5');
            $this->fail('Expected ValidationException for mismatched transfer amount.');
        } catch (ValidationException $e) {
            $this->assertSame(422, $e->status);
        }

        $this->assertSame(Payout::STATUS_PENDING_PROOF, $payout->fresh()->status);
        $this->assertSame([], Storage::disk('supabase')->allFiles("payout-proofs/raw/{$payout->id}"));
    }

    public function test_image_upload_sets_verifying_and_dispatches_ai_service_job(): void
    {
        Queue::fake();

        [$reimbursement, $payout] = $this->createClaimAndPayout();
        $pngBytes = $this->buildWhitePngBytes();
        $file = UploadedFile::fake()->createWithContent('gcash_receipt.png', $pngBytes);

        $service = app(PayoutProofService::class);
        $result = $service->submitDisbursementProof($this->finance, $payout, $file, '10.10.1.5');

        $this->assertSame(Payout::STATUS_VERIFYING, $result['payout']->status);
        $this->assertSame(PayoutProof::METADATA_CLEAN_NO_EXIF, $result['proof']->metadata_status);
        $this->assertSame(PayoutProof::MATCH_PENDING, $result['proof']->content_match_status);
        Storage::disk('supabase')->assertExists($result['proof']->file_path);

        Queue::assertPushed(DispatchPayoutProofToAiService::class, function (DispatchPayoutProofToAiService $job) use ($result) {
            return $job->proofId === $result['proof']->id;
        });
    }

    public function test_ocr_callback_requires_bearer_auth_and_redacts_gd_image_before_disbursing(): void
    {
        [$reimbursement, $payout] = $this->createClaimAndPayout();
        $pngBytes = $this->buildWhitePngBytes(200, 100);
        $rawPath = "payout-proofs/raw/{$payout->id}/gcash_proof.png";
        Storage::disk('supabase')->put($rawPath, $pngBytes);

        $proof = PayoutProof::create([
            'payout_id' => $payout->id,
            'uploaded_by' => $this->finance->id,
            'uploader_role' => PayoutProof::ROLE_FINANCE,
            'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
            'file_path' => $rawPath,
            'mime_type' => 'image/png',
            'file_hash' => hash('sha256', $pngBytes),
            'metadata_status' => PayoutProof::METADATA_CLEAN_NO_EXIF,
            'metadata_flags_json' => ['exif_present' => false],
            'content_match_status' => PayoutProof::MATCH_PENDING,
        ]);
        $payout->update(['status' => Payout::STATUS_VERIFYING]);

        // 1. Unauthenticated callback rejected 401
        $this->postJson("/api/reimbursements/payout-proofs/{$proof->id}/ocr-callback", [
            'amount' => 1500.00,
        ])->assertStatus(401);

        // 2. Valid bearer token completes Check #2, runs GD redaction on source_account & source_balance, and disburses
        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $this->aiApiKey,
        ])->postJson("/api/reimbursements/payout-proofs/{$proof->id}/ocr-callback", [
            'proof_id' => $proof->id,
            'status' => 'completed',
            'amount' => 1500.00,
            'transfer_date' => '2026-12-09 10:15:00',
            'reference_number' => 'GCASH-20261209-8881',
            'recipient_name' => 'Juan Dela Cruz',
            'account_last4' => '1234',
            'confidence' => 0.94,
            'redaction_boxes' => [
                ['field' => 'source_account', 'x' => 10, 'y' => 10, 'width' => 80, 'height' => 20],
                ['field' => 'source_balance', 'x' => 10, 'y' => 40, 'width' => 60, 'height' => 15],
            ],
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.proof_id', $proof->id)
            ->assertJsonPath('data.content_match_status', PayoutProof::MATCH_PASSED)
            ->assertJsonPath('data.payout_status', Payout::STATUS_DISBURSED);

        $freshProof = $proof->fresh();
        $freshPayout = $payout->fresh();

        $this->assertSame(Payout::STATUS_DISBURSED, $freshPayout->status);
        $this->assertNotNull($freshPayout->response_due_at);
        $this->assertNotNull($freshProof->masked_file_path);
        $this->assertStringEndsWith('.png', $freshProof->masked_file_path);
        Storage::disk('supabase')->assertExists($freshProof->masked_file_path);

        // Assert solid black redaction boxes were painted onto masked PNG while raw PNG stayed white
        $maskedGd = imagecreatefromstring((string) Storage::disk('supabase')->get($freshProof->masked_file_path));
        $rawGd = imagecreatefromstring((string) Storage::disk('supabase')->get($freshProof->file_path));
        $this->assertNotFalse($maskedGd);
        $this->assertNotFalse($rawGd);

        $insideMasked = imagecolorat($maskedGd, 20, 15) & 0xFFFFFF;
        $outsideMasked = imagecolorat($maskedGd, 150, 80) & 0xFFFFFF;
        $insideRaw = imagecolorat($rawGd, 20, 15) & 0xFFFFFF;
        imagedestroy($maskedGd);
        imagedestroy($rawGd);

        $this->assertSame(0x000000, $insideMasked);
        $this->assertSame(0xFFFFFF, $outsideMasked);
        $this->assertSame(0xFFFFFF, $insideRaw);

        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'reimbursement',
            'entity_id' => $reimbursement->id,
            'action_type' => 'PAYOUT_PROOF_VERIFIED',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'reimbursement',
            'entity_id' => $reimbursement->id,
            'action_type' => 'PAYOUT_DISBURSED',
        ]);
    }

    public function test_ocr_callback_with_masked_name_sets_needs_override_and_pending_proof(): void
    {
        [$reimbursement, $payout] = $this->createClaimAndPayout();
        $rawPath = "payout-proofs/raw/{$payout->id}/masked_name.png";
        Storage::disk('supabase')->put($rawPath, $this->buildWhitePngBytes());

        $proof = PayoutProof::create([
            'payout_id' => $payout->id,
            'uploaded_by' => $this->finance->id,
            'uploader_role' => PayoutProof::ROLE_FINANCE,
            'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
            'file_path' => $rawPath,
            'mime_type' => 'image/png',
            'file_hash' => hash('sha256', 'masked-name-proof'),
            'metadata_status' => PayoutProof::METADATA_CLEAN_NO_EXIF,
            'content_match_status' => PayoutProof::MATCH_PENDING,
        ]);
        $payout->update(['status' => Payout::STATUS_VERIFYING]);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $this->aiApiKey,
        ])->postJson("/api/reimbursements/payout-proofs/{$proof->id}/ocr-callback", [
            'amount' => 1500.00,
            'transfer_date' => '2026-12-09',
            'reference_number' => 'GCASH-MASKED-001',
            'recipient_name' => 'J*** D***',
            'account_last4' => '1234',
            'confidence' => 0.91,
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.content_match_status', PayoutProof::MATCH_NEEDS_OVERRIDE)
            ->assertJsonPath('data.payout_status', Payout::STATUS_PENDING_PROOF);

        $this->assertNull($proof->fresh()->masked_file_path);
        $this->assertSame(Payout::STATUS_PENDING_PROOF, $payout->fresh()->status);

        // Replay guard: subsequent callback for non-pending proof must be ignored cleanly
        $replay = $this->withHeaders([
            'Authorization' => 'Bearer ' . $this->aiApiKey,
        ])->postJson("/api/reimbursements/payout-proofs/{$proof->id}/ocr-callback", [
            'amount' => 1500.00,
            'transfer_date' => '2026-12-09',
            'reference_number' => 'GCASH-REPLAY-999',
            'recipient_name' => 'Juan Dela Cruz',
            'account_last4' => '1234',
            'confidence' => 0.99,
        ]);

        $replay->assertStatus(200)
            ->assertJsonPath('data.content_match_status', PayoutProof::MATCH_NEEDS_OVERRIDE);
        $this->assertSame('GCASH-MASKED-001', $proof->fresh()->reference_number);
    }

    public function test_employee_gets_only_masked_proof_url_while_finance_gets_raw_proof_url(): void
    {
        [$reimbursement, $payout] = $this->createClaimAndPayout();
        $rawPath = "payout-proofs/raw/{$payout->id}/raw_receipt.pdf";
        $maskedPath = "payout-proofs/masked/{$payout->id}/summary_1.pdf";
        Storage::disk('supabase')->put($rawPath, 'raw-bytes');
        Storage::disk('supabase')->put($maskedPath, 'masked-bytes');

        $proof = PayoutProof::create([
            'payout_id' => $payout->id,
            'uploaded_by' => $this->finance->id,
            'uploader_role' => PayoutProof::ROLE_FINANCE,
            'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
            'file_path' => $rawPath,
            'masked_file_path' => $maskedPath,
            'mime_type' => 'application/pdf',
            'file_hash' => hash('sha256', 'url-isolation-proof'),
            'metadata_status' => PayoutProof::METADATA_PASSED,
            'content_match_status' => PayoutProof::MATCH_PASSED,
        ]);

        $service = app(PayoutProofService::class);

        $employeeUrl = $service->getSignedProofUrl($proof, $this->employee, false);
        $financeUrl = $service->getSignedProofUrl($proof, $this->finance, true);

        $this->assertStringContainsString($maskedPath, $employeeUrl);
        $this->assertStringNotContainsString($rawPath, $employeeUrl);
        $this->assertStringNotContainsString('payout-proofs/raw/', $employeeUrl);

        $this->assertStringContainsString($rawPath, $financeUrl);
        $this->assertStringNotContainsString($maskedPath, $financeUrl);

        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        $service->getSignedProofUrl($proof, $this->otherEmployee, false);
    }

    public function test_duplicate_file_hash_and_duplicate_reference_number_return_409_conflict(): void
    {
        [, $payoutOne] = $this->createClaimAndPayout();
        [, $payoutTwo] = $this->createClaimAndPayout();
        $service = app(PayoutProofService::class);

        $pdfOneBytes = $this->buildNativePdf($this->buildCleanBankPdfStream('DUP-REF-777'));
        $fileOne = UploadedFile::fake()->createWithContent('proof1.pdf', $pdfOneBytes);
        $service->submitDisbursementProof($this->finance, $payoutOne, $fileOne, '10.10.1.5');

        // 1. Re-uploading identical bytes (same file_hash) on another payout returns 409 Conflict
        $duplicateHashFile = UploadedFile::fake()->createWithContent('proof1_copy.pdf', $pdfOneBytes);
        try {
            $service->submitDisbursementProof($this->finance, $payoutTwo, $duplicateHashFile, '10.10.1.5');
            $this->fail('Expected ConflictHttpException for duplicate file_hash.');
        } catch (ConflictHttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }

        // 2. Uploading a different file binary carrying the same reference_number returns 409 Conflict
        $differentBytesSameRef = $this->buildNativePdf(
            $this->buildCleanBankPdfStream('DUP-REF-777'),
            producer: 'BPI eStatement Generator 2.1'
        );
        $duplicateRefFile = UploadedFile::fake()->createWithContent('proof2_same_ref.pdf', $differentBytesSameRef);
        try {
            $service->submitDisbursementProof($this->finance, $payoutTwo, $duplicateRefFile, '10.10.1.5');
            $this->fail('Expected ConflictHttpException for duplicate reference_number.');
        } catch (ConflictHttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }

        $this->assertSame(Payout::STATUS_PENDING_PROOF, $payoutTwo->fresh()->status);
    }

    public function test_supabase_storage_exception_returns_503_without_corrupting_payout_status(): void
    {
        [$reimbursement, $payout] = $this->createClaimAndPayout();
        $pdfBytes = $this->buildNativePdf($this->buildCleanBankPdfStream('BPI-503-001'));
        $file = UploadedFile::fake()->createWithContent('bpi_503.pdf', $pdfBytes);

        Storage::shouldReceive('disk')
            ->with('supabase')
            ->andThrow(new \RuntimeException('Supabase bucket unavailable'));

        $service = app(PayoutProofService::class);

        try {
            $service->submitDisbursementProof($this->finance, $payout, $file, '10.10.1.5');
            $this->fail('Expected ServiceUnavailableHttpException when Supabase fails.');
        } catch (ServiceUnavailableHttpException $e) {
            $this->assertSame(503, $e->getStatusCode());
        }

        $this->assertSame(Payout::STATUS_PENDING_PROOF, $payout->fresh()->status);
        $this->assertDatabaseCount('payout_proofs', 0);
    }

    public function test_generate_masked_proof_job_failure_exhaustion_marks_verification_error_reverts_payout_and_alerts_admins(): void
    {
        [$reimbursement, $payout] = $this->createClaimAndPayout();
        $proof = PayoutProof::create([
            'payout_id' => $payout->id,
            'uploaded_by' => $this->finance->id,
            'uploader_role' => PayoutProof::ROLE_FINANCE,
            'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
            'file_path' => "payout-proofs/raw/{$payout->id}/broken.png",
            'mime_type' => 'image/png',
            'file_hash' => hash('sha256', 'broken-masking-proof'),
            'metadata_status' => PayoutProof::METADATA_CLEAN_NO_EXIF,
            'content_match_status' => PayoutProof::MATCH_PASSED,
        ]);
        $payout->update(['status' => Payout::STATUS_VERIFYING]);

        $job = new GenerateMaskedProofJob($proof->id);
        $this->assertSame(3, $job->tries);
        $this->assertSame([30, 60, 120], $job->backoff());

        $job->failed(new \RuntimeException('Supabase upload timed out during masking.'));

        $this->assertSame(PayoutProof::MATCH_VERIFICATION_ERROR, $proof->fresh()->content_match_status);
        $this->assertSame(Payout::STATUS_PENDING_PROOF, $payout->fresh()->status);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->finance->id,
            'type' => 'admin_payout_verification_error',
            'record_type' => 'reimbursement',
            'record_id' => $reimbursement->id,
        ]);
    }

    public function test_ai_service_ocr_engine_dispatches_payout_proof_with_mode_and_throws_on_error(): void
    {
        Http::fake([
            'http://ocr-pipeline.test/api/ocr/process' => Http::sequence()
                ->push(['job_id' => 'job-123', 'status' => 'queued'], 202)
                ->push(['message' => 'Internal Error'], 500),
        ]);

        /** @var AsyncOcrEngineInterface $engine */
        $engine = app(AsyncOcrEngineInterface::class);
        $this->assertInstanceOf(AiServiceOcrEngine::class, $engine);

        $engine->sendPayoutProofForProcessing(
            99,
            ['https://supabase.test/signed/proof.png'],
            'http://serms.test/api/reimbursements/payout-proofs/99/ocr-callback'
        );

        Http::assertSent(function ($request) {
            return $request->url() === 'http://ocr-pipeline.test/api/ocr/process'
                && ($request['mode'] ?? null) === 'payout_proof'
                && ($request['proof_id'] ?? null) === 99
                && ($request['callback_url'] ?? null) === 'http://serms.test/api/reimbursements/payout-proofs/99/ocr-callback';
        });

        $this->expectException(AiServiceException::class);
        $engine->sendPayoutProofForProcessing(
            99,
            ['https://supabase.test/signed/proof.png'],
            'http://serms.test/api/reimbursements/payout-proofs/99/ocr-callback'
        );
    }

    public function test_scanned_pdf_without_text_layer_falls_back_to_async_ocr_pipeline(): void
    {
        Queue::fake();

        [, $payout] = $this->createClaimAndPayout();
        // Minimal PDF with short non-extractable text (< 20 chars) simulating a scanned image PDF
        $scannedPdf = $this->buildNativePdf('BT /F1 10 Tf (Scan) Tj ET');
        $file = UploadedFile::fake()->createWithContent('scanned_bank_slip.pdf', $scannedPdf);

        $result = app(PayoutProofService::class)->submitDisbursementProof($this->finance, $payout, $file, '10.10.1.5');

        $this->assertSame(Payout::STATUS_VERIFYING, $result['payout']->status);
        $this->assertSame(PayoutProof::MATCH_PENDING, $result['proof']->content_match_status);

        Queue::assertPushed(DispatchPayoutProofToAiService::class, fn ($job) => $job->proofId === $result['proof']->id);
    }

    public function test_native_pdf_with_masked_recipient_sets_needs_override_and_keeps_pending_proof(): void
    {
        Queue::fake();

        [$reimbursement, $payout] = $this->createClaimAndPayout();
        $pdfBytes = $this->buildNativePdf(
            $this->buildCleanBankPdfStream(ref: 'BPI-MASKED-PDF-01', recipient: 'J*** D***')
        );
        $file = UploadedFile::fake()->createWithContent('masked_native.pdf', $pdfBytes);

        $result = app(PayoutProofService::class)->submitDisbursementProof($this->finance, $payout, $file, '10.10.1.5');

        $this->assertSame(Payout::STATUS_PENDING_PROOF, $result['payout']->status);
        $this->assertSame(PayoutProof::MATCH_NEEDS_OVERRIDE, $result['proof']->content_match_status);
        $this->assertNull($result['proof']->masked_file_path);
        $this->assertSame('BPI-MASKED-PDF-01', $result['proof']->reference_number);
        $this->assertNotEmpty($result['proof']->extracted_fields_json['soft_flags'] ?? []);

        Queue::assertNotPushed(GenerateMaskedProofJob::class);
    }

    public function test_dispatch_payout_proof_job_handle_and_failed_recover_cleanly(): void
    {
        [$reimbursement, $payout] = $this->createClaimAndPayout();
        $rawPath = "payout-proofs/raw/{$payout->id}/dispatch_test.png";
        Storage::disk('supabase')->put($rawPath, $this->buildWhitePngBytes());

        $proof = PayoutProof::create([
            'payout_id' => $payout->id,
            'uploaded_by' => $this->finance->id,
            'uploader_role' => PayoutProof::ROLE_FINANCE,
            'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
            'file_path' => $rawPath,
            'mime_type' => 'image/png',
            'file_hash' => hash('sha256', 'dispatch-job-proof'),
            'metadata_status' => PayoutProof::METADATA_CLEAN_NO_EXIF,
            'content_match_status' => PayoutProof::MATCH_PENDING,
        ]);
        $payout->update(['status' => Payout::STATUS_VERIFYING]);

        $mockEngine = Mockery::mock(AsyncOcrEngineInterface::class);
        $mockEngine->shouldReceive('sendPayoutProofForProcessing')
            ->once()
            ->with(
                $proof->id,
                Mockery::on(fn (array $urls) => count($urls) === 1 && str_contains($urls[0], $rawPath)),
                "http://serms.test/api/reimbursements/payout-proofs/{$proof->id}/ocr-callback"
            );

        $job = new DispatchPayoutProofToAiService($proof->id);
        $this->assertSame(3, $job->tries);
        $this->assertSame([30, 60, 120], $job->backoff());
        $job->handle($mockEngine, app(PayoutProofService::class));

        $job->failed(new \RuntimeException('OCR service 503 exhausted'));

        $this->assertSame(PayoutProof::MATCH_VERIFICATION_ERROR, $proof->fresh()->content_match_status);
        $this->assertSame(Payout::STATUS_PENDING_PROOF, $payout->fresh()->status);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->finance->id,
            'type' => 'admin_payout_verification_error',
            'record_id' => $reimbursement->id,
        ]);
    }

    public function test_ocr_callback_handles_duplicate_reference_and_failed_status(): void
    {
        [$reimbursementOne, $payoutOne] = $this->createClaimAndPayout();
        PayoutProof::create([
            'payout_id' => $payoutOne->id,
            'uploaded_by' => $this->finance->id,
            'uploader_role' => PayoutProof::ROLE_FINANCE,
            'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
            'file_path' => "payout-proofs/raw/{$payoutOne->id}/existing.png",
            'mime_type' => 'image/png',
            'file_hash' => hash('sha256', 'existing-verified-ref'),
            'reference_number' => 'GCASH-EXISTING-555',
            'metadata_status' => PayoutProof::METADATA_CLEAN_NO_EXIF,
            'content_match_status' => PayoutProof::MATCH_PASSED,
        ]);

        [$reimbursementTwo, $payoutTwo] = $this->createClaimAndPayout();
        $proofDup = PayoutProof::create([
            'payout_id' => $payoutTwo->id,
            'uploaded_by' => $this->finance->id,
            'uploader_role' => PayoutProof::ROLE_FINANCE,
            'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
            'file_path' => "payout-proofs/raw/{$payoutTwo->id}/dup_ref.png",
            'mime_type' => 'image/png',
            'file_hash' => hash('sha256', 'dup-ref-callback'),
            'metadata_status' => PayoutProof::METADATA_CLEAN_NO_EXIF,
            'content_match_status' => PayoutProof::MATCH_PENDING,
        ]);
        $payoutTwo->refresh()->update(['status' => Payout::STATUS_VERIFYING]);

        $dupRes = $this->withHeaders(['Authorization' => 'Bearer ' . $this->aiApiKey])
            ->postJson("/api/reimbursements/payout-proofs/{$proofDup->id}/ocr-callback", [
                'amount' => 1500.00,
                'transfer_date' => '2026-12-09',
                'reference_number' => 'GCASH-EXISTING-555',
                'recipient_name' => 'Juan Dela Cruz',
                'account_last4' => '1234',
                'confidence' => 0.95,
            ]);

        $dupRes->assertStatus(200)
            ->assertJsonPath('data.content_match_status', PayoutProof::MATCH_FAILED_HARD)
            ->assertJsonPath('data.payout_status', Payout::STATUS_PENDING_PROOF);
        $this->assertNull($proofDup->fresh()->reference_number);
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'reimbursement',
            'entity_id' => $reimbursementTwo->id,
            'action_type' => 'PAYOUT_PROOF_REJECTED',
        ]);

        // Status 'failed' from AI pipeline marks verification_error and alerts admins
        $proofErr = PayoutProof::create([
            'payout_id' => $payoutTwo->id,
            'uploaded_by' => $this->finance->id,
            'uploader_role' => PayoutProof::ROLE_FINANCE,
            'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
            'file_path' => "payout-proofs/raw/{$payoutTwo->id}/err_cb.png",
            'mime_type' => 'image/png',
            'file_hash' => hash('sha256', 'err-callback'),
            'metadata_status' => PayoutProof::METADATA_CLEAN_NO_EXIF,
            'content_match_status' => PayoutProof::MATCH_PENDING,
        ]);
        $payoutTwo->refresh()->update(['status' => Payout::STATUS_VERIFYING]);

        $errRes = $this->withHeaders(['Authorization' => 'Bearer ' . $this->aiApiKey])
            ->postJson("/api/reimbursements/payout-proofs/{$proofErr->id}/ocr-callback", [
                'status' => 'failed',
                'error' => 'Model timeout',
            ]);

        $errRes->assertStatus(200)
            ->assertJsonPath('data.content_match_status', PayoutProof::MATCH_VERIFICATION_ERROR)
            ->assertJsonPath('data.payout_status', Payout::STATUS_PENDING_PROOF);
    }

    public function test_signed_proof_url_uses_s3_temporary_url_and_blocks_missing_masked_file_for_employee(): void
    {
        [, $payout] = $this->createClaimAndPayout();
        $unmaskedProof = PayoutProof::create([
            'payout_id' => $payout->id,
            'uploaded_by' => $this->finance->id,
            'uploader_role' => PayoutProof::ROLE_FINANCE,
            'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
            'file_path' => "payout-proofs/raw/{$payout->id}/raw_only.png",
            'masked_file_path' => null,
            'mime_type' => 'image/png',
            'file_hash' => hash('sha256', 'unmasked-only-proof'),
            'metadata_status' => PayoutProof::METADATA_CLEAN_NO_EXIF,
            'content_match_status' => PayoutProof::MATCH_NEEDS_OVERRIDE,
        ]);

        $service = app(PayoutProofService::class);

        try {
            $service->getSignedProofUrl($unmaskedProof, $this->employee, false);
            $this->fail('Expected NotFoundHttpException when masked_file_path is null.');
        } catch (NotFoundHttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }

        // Mock an S3-capable FilesystemAdapter supporting temporaryUrl()
        $mockDisk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
        $mockDisk->shouldReceive('providesTemporaryUrls')->once()->andReturn(true);
        $mockDisk->shouldReceive('temporaryUrl')
            ->once()
            ->with("payout-proofs/raw/{$payout->id}/raw_only.png", Mockery::type(\DateTimeInterface::class))
            ->andReturn('https://supabase.s3.test/signed/raw_only.png?token=xyz');

        Storage::shouldReceive('disk')
            ->with('supabase')
            ->once()
            ->andReturn($mockDisk);

        $signedUrl = $service->getSignedProofUrl($unmaskedProof, $this->finance, true);
        $this->assertSame('https://supabase.s3.test/signed/raw_only.png?token=xyz', $signedUrl);
    }

    public function test_generate_masked_proof_job_skips_unverified_proof_and_falls_back_to_summary_pdf_without_redaction_boxes(): void
    {
        [$reimbursement, $payout] = $this->createClaimAndPayout();
        $rawPath = "payout-proofs/raw/{$payout->id}/no_boxes.png";
        Storage::disk('supabase')->put($rawPath, $this->buildWhitePngBytes());

        $pendingProof = PayoutProof::create([
            'payout_id' => $payout->id,
            'uploaded_by' => $this->finance->id,
            'uploader_role' => PayoutProof::ROLE_FINANCE,
            'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
            'file_path' => $rawPath,
            'mime_type' => 'image/png',
            'file_hash' => hash('sha256', 'pending-guard-proof'),
            'metadata_status' => PayoutProof::METADATA_CLEAN_NO_EXIF,
            'content_match_status' => PayoutProof::MATCH_PENDING,
        ]);
        $payout->update(['status' => Payout::STATUS_VERIFYING]);

        // Must skip non-passed/non-overridden proofs
        (new GenerateMaskedProofJob($pendingProof->id))->handle(
            app(BusinessDayCalculator::class),
            app(\App\Modules\Shared\Services\ReportGeneratorService::class)
        );
        $this->assertNull($pendingProof->fresh()->masked_file_path);
        $this->assertSame(Payout::STATUS_VERIFYING, $payout->fresh()->status);

        // Once passed without source_account/source_balance boxes (only amount box), falls back to Summary PDF
        $pendingProof->update([
            'content_match_status' => PayoutProof::MATCH_PASSED,
            'reference_number' => 'GCASH-NOBOX-901',
            'extracted_fields_json' => [
                'amount' => 1500.00,
                'bounding_boxes' => [
                    'amount' => ['x' => 10, 'y' => 10, 'width' => 50, 'height' => 20],
                ],
            ],
        ]);

        (new GenerateMaskedProofJob($pendingProof->id))->handle(
            app(BusinessDayCalculator::class),
            app(\App\Modules\Shared\Services\ReportGeneratorService::class)
        );

        $fresh = $pendingProof->fresh();
        $this->assertNotNull($fresh->masked_file_path);
        $this->assertStringEndsWith('.pdf', $fresh->masked_file_path);
        $this->assertSame(Payout::STATUS_DISBURSED, $payout->fresh()->status);
        Storage::disk('supabase')->assertExists($fresh->masked_file_path);
    }

    public function test_sync_queue_job_exception_preserves_committed_raw_proof_in_storage(): void
    {
        [$reimbursement, $payout] = $this->createClaimAndPayout();
        $pngBytes = $this->buildWhitePngBytes();
        $file = UploadedFile::fake()->createWithContent('sync_fail_proof.png', $pngBytes);

        $mockEngine = Mockery::mock(AsyncOcrEngineInterface::class);
        $mockEngine->shouldReceive('sendPayoutProofForProcessing')
            ->once()
            ->andThrow(new AiServiceException('Simulated AI pipeline outage'));
        $this->app->instance(AsyncOcrEngineInterface::class, $mockEngine);

        try {
            app(PayoutProofService::class)->submitDisbursementProof($this->finance, $payout, $file, '10.10.1.5');
            $this->fail('Expected AiServiceException from sync queue job.');
        } catch (AiServiceException $e) {
            $this->assertSame('Simulated AI pipeline outage', $e->getMessage());
        }

        $proof = PayoutProof::where('payout_id', $payout->id)->first();
        $this->assertNotNull($proof);
        $this->assertSame(PayoutProof::MATCH_VERIFICATION_ERROR, $proof->content_match_status);
        $this->assertSame(Payout::STATUS_PENDING_PROOF, $payout->fresh()->status);
        Storage::disk('supabase')->assertExists($proof->file_path);
    }

    public function test_jpeg_upload_with_client_pjpeg_mime_trusts_finfo_and_succeeds(): void
    {
        Queue::fake();

        [, $payout] = $this->createClaimAndPayout();
        $im = imagecreatetruecolor(60, 40);
        $tmpPath = tempnam(sys_get_temp_dir(), 'serms_pjpeg_');
        $this->assertNotFalse($tmpPath);

        try {
            imagejpeg($im, $tmpPath, 90);
            imagedestroy($im);

            // Real UploadedFile carrying legacy client MIME 'image/pjpeg' over valid JPEG bytes
            $uploaded = new UploadedFile($tmpPath, 'bank_slip.jpg', 'image/pjpeg', null, true);
            $result = app(PayoutProofService::class)->submitDisbursementProof($this->finance, $payout, $uploaded, '10.10.1.5');

            $this->assertSame('image/jpeg', $result['proof']->mime_type);
            $this->assertSame(Payout::STATUS_VERIFYING, $result['payout']->status);
            Queue::assertPushed(DispatchPayoutProofToAiService::class);
        } finally {
            @unlink($tmpPath);
        }
    }

    public function test_ocr_callback_defaults_missing_confidence_to_zero_triggering_needs_override(): void
    {
        [, $payout] = $this->createClaimAndPayout();
        $rawPath = "payout-proofs/raw/{$payout->id}/no_conf.png";
        Storage::disk('supabase')->put($rawPath, $this->buildWhitePngBytes());

        $proof = PayoutProof::create([
            'payout_id' => $payout->id,
            'uploaded_by' => $this->finance->id,
            'uploader_role' => PayoutProof::ROLE_FINANCE,
            'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
            'file_path' => $rawPath,
            'mime_type' => 'image/png',
            'file_hash' => hash('sha256', 'missing-confidence-proof'),
            'metadata_status' => PayoutProof::METADATA_CLEAN_NO_EXIF,
            'content_match_status' => PayoutProof::MATCH_PENDING,
        ]);
        $payout->update(['status' => Payout::STATUS_VERIFYING]);

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $this->aiApiKey])
            ->postJson("/api/reimbursements/payout-proofs/{$proof->id}/ocr-callback", [
                'amount' => 1500.00,
                'transfer_date' => '2026-12-09',
                'reference_number' => 'GCASH-NOCONF-01',
                'recipient_name' => 'Juan Dela Cruz',
                'account_last4' => '1234',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.content_match_status', PayoutProof::MATCH_NEEDS_OVERRIDE)
            ->assertJsonPath('data.payout_status', Payout::STATUS_PENDING_PROOF);
        $this->assertSame(0.0, (float) ($proof->fresh()->extracted_fields_json['confidence'] ?? -1));
    }

    public function test_generate_masked_proof_job_is_idempotent_when_re_invoked_on_disbursed_payout(): void
    {
        [$reimbursement, $payout] = $this->createClaimAndPayout();
        $pdfBytes = $this->buildNativePdf($this->buildCleanBankPdfStream('BPI-IDEMP-01'));
        $file = UploadedFile::fake()->createWithContent('idempotent.pdf', $pdfBytes);

        $result = app(PayoutProofService::class)->submitDisbursementProof($this->finance, $payout, $file, '10.10.1.5');
        $proof = $result['proof'];
        $originalMaskedPath = $proof->masked_file_path;

        // Re-running GenerateMaskedProofJob must not create duplicate PAYOUT_DISBURSED audit logs or notifications
        (new GenerateMaskedProofJob($proof->id))->handle(
            app(BusinessDayCalculator::class),
            app(\App\Modules\Shared\Services\ReportGeneratorService::class)
        );

        $this->assertSame($originalMaskedPath, $proof->fresh()->masked_file_path);
        Storage::disk('supabase')->assertExists($originalMaskedPath);
        $this->assertSame(1, DB::table('audit_logs')
            ->where('entity_type', 'reimbursement')
            ->where('entity_id', $reimbursement->id)
            ->where('action_type', 'PAYOUT_DISBURSED')
            ->count());
        $this->assertSame(1, Notification::where('user_id', $this->employee->id)
            ->where('type', 'payout_disbursed')
            ->where('record_id', $reimbursement->id)
            ->count());
    }

    public function test_ocr_callback_route_requires_numeric_id(): void
    {
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->aiApiKey])
            ->postJson('/api/reimbursements/payout-proofs/not-an-id/ocr-callback', [
                'amount' => 1500.00,
            ])
            ->assertStatus(404);
    }
}
