<?php

namespace Tests\Feature;

use App\Modules\AuditLogs\Models\AuditLog;
use App\Modules\AuditLogs\Services\AuditLogService;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Penalties\Models\PenaltyStrike;
use App\Modules\Reimbursements\Jobs\UpdatePrsReimbursementStatusJob;
use App\Modules\Reimbursements\Jobs\UpdateTsReimbursementStatusJob;
use App\Modules\Reimbursements\Models\ExpenseCategory;
use App\Modules\Reimbursements\Models\Payout;
use App\Modules\Reimbursements\Models\PayoutDispute;
use App\Modules\Reimbursements\Models\PayoutProof;
use App\Modules\Reimbursements\Models\Receipt;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Reimbursements\Services\PayoutDisputeService;
use App\Modules\Shared\Services\BusinessDayCalculator;
use App\Modules\Shared\Services\PayloadDecryptionService;
use App\Modules\Reimbursements\Services\PdfTextExtractor;
use App\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PayoutDisputeTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;
    private User $otherEmployee;
    private User $financeDisburser;
    private User $financeReviewer;
    private User $financeManager;
    private ExpenseCategory $category;
    private string $privateKeyPath;
    private string $publicKeyPath;
    private string $aiApiKey = 'test-dispute-ai-key';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('supabase');
        Mail::fake();

        $this->privateKeyPath = storage_path('framework/testing/payout_dispute_private.pem');
        $this->publicKeyPath = storage_path('framework/testing/payout_dispute_public.pem');
        @unlink($this->privateKeyPath);
        @unlink($this->publicKeyPath);

        config([
            'services.crypto.private_key_path' => $this->privateKeyPath,
            'services.crypto.public_key_path' => $this->publicKeyPath,
            'services.capstone_auth.url' => 'http://auth.test',
            'services.ai_service.api_key' => $this->aiApiKey,
            'services.ai_service.url' => 'http://ocr-pipeline.test',
            'services.ai_service.callback_base_url' => 'http://serms.test',
            'filesystems.disks.supabase.url' => 'http://storage.test/supabase',
            'serms_holidays.timezone' => 'Asia/Manila',
            'serms_holidays.dates' => ['2026-12-08', '2026-12-25'],
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00:00', 'Asia/Manila'));

        $this->employee = User::create([
            'auth_id' => 901,
            'name' => 'Juan Dela Cruz',
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
            'email' => 'juan.dispute@sbsi.com',
            'role' => 'employee',
            'department' => 'Operations',
            'grade' => 'L2',
        ]);

        $this->otherEmployee = User::create([
            'auth_id' => 902,
            'name' => 'Maria Clara',
            'first_name' => 'Maria',
            'last_name' => 'Clara',
            'email' => 'maria.dispute@sbsi.com',
            'role' => 'employee',
            'department' => 'Sales',
            'grade' => 'L2',
        ]);

        $this->financeDisburser = User::create([
            'auth_id' => 903,
            'name' => 'Carlo Disburser',
            'first_name' => 'Carlo',
            'last_name' => 'Disburser',
            'email' => 'carlo.disburser@sbsi.com',
            'role' => 'admin',
            'department' => 'accounting',
            'grade' => 'L2',
        ]);

        $this->financeReviewer = User::create([
            'auth_id' => 904,
            'name' => 'Elena Reviewer',
            'first_name' => 'Elena',
            'last_name' => 'Reviewer',
            'email' => 'elena.reviewer@sbsi.com',
            'role' => 'admin',
            'department' => 'accounting',
            'grade' => 'L2',
        ]);

        $this->financeManager = User::create([
            'auth_id' => 905,
            'name' => 'Marco Manager',
            'first_name' => 'Marco',
            'last_name' => 'Manager',
            'email' => 'marco.manager@sbsi.com',
            'role' => 'admin',
            'department' => 'accounting',
            'grade' => 'L4',
        ]);

        $this->category = ExpenseCategory::firstOrCreate(['name' => 'Meals']);
    }

    protected function tearDown(): void
    {
        @unlink($this->privateKeyPath);
        @unlink($this->publicKeyPath);
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function authHeaders(User $user): array
    {
        $token = $this->generateMockToken([
            'sub' => 'auth_' . $user->auth_id,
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

    private function createDisbursedClaim(array $claimOverrides = [], array $payoutOverrides = [], bool $withProof = true): array
    {
        $disbursedAt = Carbon::parse('2026-12-09 09:00:00', 'Asia/Manila');
        $responseDueAt = app(BusinessDayCalculator::class)->addBusinessDays($disbursedAt->copy(), 3);

        $claim = Reimbursement::create(array_merge([
            'user_id' => $this->employee->id,
            'description' => 'Dispute Flow Claim',
            'amount' => 1500.00,
            'penalty_deduction_amount' => 0.00,
            'net_payout_amount' => 1500.00,
            'date' => '2026-12-08',
            'status' => 'granted',
            'submitted_by_name' => $this->employee->name,
            'approved_by' => $this->financeManager->name,
            'approved_at' => $disbursedAt->copy()->subHour()->utc(),
            'payout_channel_type' => 'bank',
            'payout_provider' => 'BPI',
            'payout_account_name' => 'Juan Dela Cruz',
            'payout_account_last4' => '1234',
        ], $claimOverrides));

        $payout = Payout::create(array_merge([
            'reimbursement_id' => $claim->id,
            'request_date' => '2026-12-08',
            'approved_at' => $disbursedAt->copy()->subHour()->utc(),
            'granted_at' => $disbursedAt->copy()->subMinutes(15)->utc(),
            'approved_by' => $this->financeManager->name,
            'granted_by' => $this->financeDisburser->name,
            'payout_method' => 'Bank Transfer',
            'amount' => 1500.00,
            'gross_amount' => 1500.00,
            'penalty_deduction_amount' => 0.00,
            'status' => Payout::STATUS_DISBURSED,
            'disbursed_at' => $disbursedAt->copy()->utc(),
            'response_due_at' => $responseDueAt->copy()->utc(),
        ], $payoutOverrides));

        $proof = null;
        if ($withProof) {
            $rawPath = "payout-proofs/raw/{$payout->id}/company_disbursement.pdf";
            $maskedPath = "payout-proofs/masked/{$payout->id}/company_summary.pdf";
            Storage::disk('supabase')->put($rawPath, $this->buildNativePdf($this->buildBankTransferPdfStream('BPI-ORIG-001')));
            Storage::disk('supabase')->put($maskedPath, '%PDF-1.4 masked summary');

            $proof = PayoutProof::create([
                'payout_id' => $payout->id,
                'uploaded_by' => $this->financeDisburser->id,
                'uploader_role' => PayoutProof::ROLE_FINANCE,
                'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
                'file_path' => $rawPath,
                'masked_file_path' => $maskedPath,
                'mime_type' => 'application/pdf',
                'file_hash' => hash('sha256', 'orig-' . $payout->id . '-' . uniqid('', true)),
                'reference_number' => 'BPI-ORIG-' . $payout->id,
                'metadata_status' => PayoutProof::METADATA_PASSED,
                'metadata_flags_json' => ['producer' => 'BPI eStatement Generator 2.0'],
                'content_match_status' => PayoutProof::MATCH_PASSED,
                'extracted_fields_json' => [
                    'amount' => 1500.00,
                    'reference_number' => 'BPI-ORIG-' . $payout->id,
                    'recipient_name' => 'Juan Dela Cruz',
                    'account_last4' => '1234',
                ],
            ]);
        }

        return [$claim, $payout, $proof];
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

    private function buildBankTransferPdfStream(
        string $ref = 'BPI-REDISB-001',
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

    private function encryptClientEnvelope(string $plaintext): array
    {
        $publicKeyPem = PayloadDecryptionService::getPublicKeyPem();
        $aesKey = random_bytes(32);
        $iv = random_bytes(12);
        $tag = '';

        $cipherRaw = openssl_encrypt(
            $plaintext,
            'aes-256-gcm',
            $aesKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );
        $this->assertNotFalse($cipherRaw);

        $encodedSeed = $this->oaepSha256Encode($aesKey, 256);
        $publicKey = openssl_pkey_get_public($publicKeyPem);
        $this->assertNotFalse($publicKey);

        $encryptedKey = '';
        $ok = openssl_public_encrypt($encodedSeed, $encryptedKey, $publicKey, OPENSSL_NO_PADDING);
        $this->assertTrue($ok);

        return [
            'encryptedKey' => base64_encode($encryptedKey),
            'iv' => base64_encode($iv),
            'ciphertext' => base64_encode($cipherRaw . $tag),
        ];
    }

    private function oaepSha256Encode(string $message, int $k): string
    {
        $hLen = 32;
        $lHash = hash('sha256', '', true);
        $ps = str_repeat("\x00", $k - strlen($message) - 2 * $hLen - 2);
        $db = $lHash . $ps . "\x01" . $message;
        $seed = random_bytes($hLen);
        $dbMask = $this->mgf1Sha256($seed, $k - $hLen - 1);
        $maskedDB = $db ^ $dbMask;
        $seedMask = $this->mgf1Sha256($maskedDB, $hLen);
        $maskedSeed = $seed ^ $seedMask;

        return "\x00" . $maskedSeed . $maskedDB;
    }

    private function mgf1Sha256(string $seed, int $length): string
    {
        $t = '';
        $counter = 0;
        while (strlen($t) < $length) {
            $t .= hash('sha256', $seed . pack('N', $counter), true);
            $counter++;
        }

        return substr($t, 0, $length);
    }

    public function test_employee_opens_dispute_with_clean_screenshot_freezes_timer_and_notifies_finance(): void
    {
        [$claim, $payout] = $this->createDisbursedClaim();
        $screenshot = UploadedFile::fake()->createWithContent('bpi_history.png', $this->buildCleanPngBytes());

        // Non-owner is blocked with 403
        $this->withHeaders($this->authHeaders($this->otherEmployee))
            ->post("/api/reimbursements/{$claim->id}/payout/dispute", [
                'reason_category' => 'not_credited',
                'reason' => 'Funds did not appear in my bank account.',
                'proof' => $screenshot,
            ])
            ->assertStatus(403);

        // Cannot open dispute on pending_proof payout (409)
        [$pendingClaim] = $this->createDisbursedClaim([], ['status' => Payout::STATUS_PENDING_PROOF, 'disbursed_at' => null, 'response_due_at' => null], false);
        $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$pendingClaim->id}/payout/dispute", [
                'reason_category' => 'not_credited',
                'reason' => 'Funds did not appear in my bank account.',
                'proof' => UploadedFile::fake()->createWithContent('pending.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(409);

        $expectedRemaining = app(BusinessDayCalculator::class)->remainingBusinessSeconds(
            now(),
            Carbon::instance($payout->response_due_at)
        );

        $response = $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$claim->id}/payout/dispute", [
                'reason_category' => 'not_credited',
                'reason' => 'Transaction reference is missing from my BPI transaction history.',
                'proof' => UploadedFile::fake()->createWithContent('bpi_history_clean.png', $this->buildCleanPngBytes()),
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.status', PayoutDispute::STATUS_OPEN)
            ->assertJsonPath('data.payout.status', Payout::STATUS_DISPUTED)
            ->assertJsonPath('data.payout.remaining_business_seconds', $expectedRemaining);

        $disputeId = (int) $response->json('data.id');
        $dispute = PayoutDispute::with(['initialProof', 'payout'])->findOrFail($disputeId);

        $this->assertSame(PayoutDispute::STATUS_OPEN, $dispute->status);
        $this->assertSame($this->employee->id, $dispute->opened_by);
        $this->assertSame(PayoutProof::STAGE_DISPUTE_INITIAL, $dispute->initialProof->proof_stage);
        $this->assertSame(PayoutProof::ROLE_EMPLOYEE, $dispute->initialProof->uploader_role);
        $this->assertSame(PayoutProof::METADATA_CLEAN_NO_EXIF, $dispute->initialProof->metadata_status);
        Storage::disk('supabase')->assertExists($dispute->initialProof->file_path);

        $payout->refresh();
        $this->assertSame(Payout::STATUS_DISPUTED, $payout->status);
        $this->assertNotNull($payout->timer_paused_at);
        $this->assertSame($expectedRemaining, $payout->remaining_business_seconds);
        $this->assertGreaterThan(0, $payout->remaining_business_seconds);

        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'reimbursement',
            'entity_id' => $claim->id,
            'actor_id' => $this->employee->id,
            'action_type' => 'PAYOUT_DISPUTE_OPENED',
        ]);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->financeDisburser->id,
            'type' => NotificationService::ADMIN_PAYOUT_DISPUTED,
            'record_id' => $claim->id,
        ]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->employee->id,
            'type' => NotificationService::PAYOUT_DISPUTED,
            'record_id' => $claim->id,
        ]);

        // Duplicate active dispute while already disputed returns 409
        $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$claim->id}/payout/dispute", [
                'reason_category' => 'not_credited',
                'reason' => 'Opening a second dispute concurrently.',
                'proof' => UploadedFile::fake()->createWithContent('dup.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(409);
    }

    public function test_opening_dispute_with_tampered_screenshot_is_rejected_422(): void
    {
        [$claim, $payout] = $this->createDisbursedClaim();
        $tamperedPng = UploadedFile::fake()->createWithContent('edited.png', $this->buildTamperedPhotoshopPngBytes());

        $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$claim->id}/payout/dispute", [
                'reason_category' => 'not_credited',
                'reason' => 'Funds never reflected in my account.',
                'proof' => $tamperedPng,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['proof']);

        $this->assertSame(Payout::STATUS_DISBURSED, $payout->fresh()->status);
        $this->assertNull($payout->fresh()->timer_paused_at);
        $this->assertDatabaseCount('payout_disputes', 0);
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'reimbursement',
            'entity_id' => $claim->id,
            'action_type' => 'PAYOUT_PROOF_REJECTED',
        ]);
    }

    public function test_opening_dispute_from_overdue_pauses_escalation_and_preserves_existing_penalty_strike_hold(): void
    {
        $pastDue = Carbon::parse('2026-12-08 10:00:00', 'Asia/Manila')->utc();
        [$claim, $payout] = $this->createDisbursedClaim([], [
            'status' => Payout::STATUS_OVERDUE,
            'response_due_at' => $pastDue,
        ]);

        $strike = PenaltyStrike::create([
            'user_id' => $this->employee->id,
            'cycle_number' => 1,
            'source_module' => 'reimbursement',
            'source_id' => $claim->id,
            'source_reference' => $claim->reference_no,
            'trigger_type' => 'rmb_unsigned_overdue',
            'reason' => 'Overdue confirmation past 3 business days.',
            'status' => 'active',
            'issued_by_name' => 'System',
        ]);

        $response = $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$claim->id}/payout/dispute", [
                'reason_category' => 'not_credited',
                'reason' => 'Was unable to confirm because funds never arrived.',
                'proof' => UploadedFile::fake()->createWithContent('late_dispute.png', $this->buildCleanPngBytes()),
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.payout.status', Payout::STATUS_DISPUTED)
            ->assertJsonPath('data.payout.remaining_business_seconds', 0);

        $this->assertSame('active', $strike->fresh()->status);

        // Scheduler must not escalate or clear while disputed
        $this->artisan('payouts:process-reminders')->assertSuccessful();
        $this->assertSame(Payout::STATUS_DISPUTED, $payout->fresh()->status);
        $this->assertSame('active', $strike->fresh()->status);

        // Employee remains blocked from submitting new reimbursement claims until dispute resolves
        $receipt = Receipt::create([
            'uploaded_by' => $this->employee->id,
            'expense_category_id' => $this->category->id,
            'file_path' => 'receipts/dispute_hold.png',
            'file_hash' => hash('sha256', 'dispute-hold-rcpt'),
            'file_type' => 'png',
            'file_size_bytes' => 512,
            'vendor_name' => 'Hold Vendor',
            'transaction_date' => '2026-12-09',
            'total_amount' => 300.00,
            'converted_php_amount' => 300.00,
            'currency' => 'PHP',
            'status' => 'processed',
        ]);

        $this->withHeaders($this->authHeaders($this->employee))
            ->post('/api/reimbursements', [
                'description' => 'Should still be blocked during overdue dispute',
                'expense_category_id' => $this->category->id,
                'event_type' => 'Client Meeting',
                'amount' => 300.00,
                'date' => '2026-12-09',
                'receipt_ids' => [$receipt->id],
                'report_file' => UploadedFile::fake()->create('report.pdf', 100, 'application/pdf'),
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'PENALTY_HOLD_ACTIVE');
    }

    public function test_side_by_side_comparison_isolates_company_raw_vs_masked_urls_and_enforces_access(): void
    {
        [$claim, $payout, $companyProof] = $this->createDisbursedClaim();

        $openRes = $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$claim->id}/payout/dispute", [
                'reason_category' => 'not_credited',
                'reason' => 'Missing credit in bank statement.',
                'proof' => UploadedFile::fake()->createWithContent('emp_shot.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(201);

        $disputeId = (int) $openRes->json('data.id');

        // Unrelated employee cannot view dispute
        $this->withHeaders($this->authHeaders($this->otherEmployee))
            ->getJson("/api/payout-disputes/{$disputeId}")
            ->assertStatus(403);

        // Non-numeric route segment fails 404 without hitting /{id}
        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->getJson('/api/payout-disputes/not-a-number')
            ->assertStatus(404);
        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->getJson('/api/reimbursements/payout-disputes/not-a-number')
            ->assertStatus(404);

        // Finance receives raw company proof URL + employee initial proof URL + Check #1/#2 metadata
        $finRes = $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->getJson("/api/payout-disputes/{$disputeId}")
            ->assertOk()
            ->assertJsonPath('data.id', $disputeId)
            ->assertJsonPath('data.company_proof.id', $companyProof->id)
            ->assertJsonPath('data.company_proof.visibility', 'raw')
            ->assertJsonPath('data.company_proof.metadata_status', PayoutProof::METADATA_PASSED)
            ->assertJsonPath('data.company_proof.content_match_status', PayoutProof::MATCH_PASSED)
            ->assertJsonPath('data.company_proof.extracted_fields.reference_number', $companyProof->reference_number)
            ->assertJsonPath('data.initial_proof.metadata_status', PayoutProof::METADATA_CLEAN_NO_EXIF);

        $this->assertStringContainsString('payout-proofs/raw/', (string) $finRes->json('data.company_proof.url'));
        $this->assertStringNotContainsString('payout-proofs/masked/', (string) $finRes->json('data.company_proof.url'));
        $this->assertNotEmpty($finRes->json('data.initial_proof.url'));

        // Owner employee receives ONLY masked company proof URL + their own uploaded proof URL
        $empRes = $this->withHeaders($this->authHeaders($this->employee))
            ->getJson("/api/payout-disputes/{$disputeId}")
            ->assertOk()
            ->assertJsonPath('data.company_proof.visibility', 'masked');

        $this->assertStringContainsString('payout-proofs/masked/', (string) $empRes->json('data.company_proof.url'));
        $this->assertStringNotContainsString('payout-proofs/raw/', (string) $empRes->json('data.company_proof.url'));
        $this->assertNotEmpty($empRes->json('data.initial_proof.url'));

        // Prefixed reimbursement alias also works cleanly
        $this->withHeaders($this->authHeaders($this->employee))
            ->getJson("/api/reimbursements/payout-disputes/{$disputeId}")
            ->assertOk()
            ->assertJsonPath('data.id', $disputeId);
    }

    public function test_official_pdf_request_and_upload_strictly_enforce_unedited_pdf(): void
    {
        [$claim] = $this->createDisbursedClaim();
        $openRes = $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$claim->id}/payout/dispute", [
                'reason_category' => 'not_credited',
                'reason' => 'No credit reflected in BPI.',
                'proof' => UploadedFile::fake()->createWithContent('emp_shot.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(201);
        $disputeId = (int) $openRes->json('data.id');

        // Employee cannot request official PDF
        $this->withHeaders($this->authHeaders($this->employee))
            ->postJson("/api/payout-disputes/{$disputeId}/request-official-pdf")
            ->assertStatus(403);

        // Finance requests official PDF -> awaiting_official_pdf
        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->postJson("/api/payout-disputes/{$disputeId}/request-official-pdf", [
                'note' => 'Please download your official BPI eStatement PDF covering Dec 9, 2026.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', PayoutDispute::STATUS_AWAITING_OFFICIAL_PDF);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->employee->id,
            'type' => NotificationService::PAYOUT_DISPUTE_AWAITING_PDF,
            'record_id' => $claim->id,
        ]);

        // Unrelated employee cannot upload official PDF
        $cleanPdfBytes = $this->buildNativePdf('BT /F1 10 Tf 50 700 Td (BPI Official Bank Statement Dec 1 - Dec 10 2026) Tj ET');
        $this->withHeaders($this->authHeaders($this->otherEmployee))
            ->post("/api/payout-disputes/{$disputeId}/official-statement", [
                'proof' => UploadedFile::fake()->createWithContent('statement.pdf', $cleanPdfBytes),
            ])
            ->assertStatus(403);

        // Rejects JPEG/PNG image on official-statement endpoint (422)
        $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/payout-disputes/{$disputeId}/official-statement", [
                'proof' => UploadedFile::fake()->createWithContent('statement.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['proof']);

        // Rejects Canva-edited PDF (422)
        $canvaPdfBytes = $this->buildNativePdf(
            'BT /F1 10 Tf 50 700 Td (Edited Bank Statement) Tj ET',
            producer: 'Canva'
        );
        $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/payout-disputes/{$disputeId}/official-statement", [
                'proof' => UploadedFile::fake()->createWithContent('canva_statement.pdf', $canvaPdfBytes),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['proof']);

        // Accepts clean official bank statement PDF -> awaiting_official_pdf -> open
        $uploadRes = $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/payout-disputes/{$disputeId}/official-statement", [
                'proof' => UploadedFile::fake()->createWithContent('bpi_statement.pdf', $cleanPdfBytes),
            ]);

        $uploadRes->assertOk()
            ->assertJsonPath('data.status', PayoutDispute::STATUS_OPEN)
            ->assertJsonPath('data.official_pdf_proof.proof_stage', PayoutProof::STAGE_DISPUTE_OFFICIAL_PDF)
            ->assertJsonPath('data.official_pdf_proof.metadata_status', PayoutProof::METADATA_PASSED)
            ->assertJsonPath('data.official_pdf_proof.mime_type', 'application/pdf');

        $this->assertNotNull($uploadRes->json('data.official_pdf_proof_id'));
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'reimbursement',
            'entity_id' => $claim->id,
            'actor_id' => $this->employee->id,
            'action_type' => 'PAYOUT_DISPUTE_PDF_UPLOADED',
        ]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->financeReviewer->id,
            'type' => NotificationService::ADMIN_PAYOUT_OFFICIAL_PDF_UPLOADED,
            'record_id' => $claim->id,
        ]);
    }

    public function test_segregation_of_duties_blocks_original_disburser_unless_l4_plus_and_blocks_self_resolution(): void
    {
        Http::fake([
            'http://auth.test/api/verify-password' => Http::sequence()
                ->push(['valid' => false], 200)
                ->push(['valid' => true], 200),
        ]);

        [$claim] = $this->createDisbursedClaim();
        $openRes = $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$claim->id}/payout/dispute", [
                'reason_category' => 'not_credited',
                'reason' => 'Funds never reflected in bank.',
                'proof' => UploadedFile::fake()->createWithContent('shot.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(201);
        $disputeId = (int) $openRes->json('data.id');

        // 1. Original disburser (L2, non-manager) gets 403
        $this->withHeaders($this->authHeaders($this->financeDisburser))
            ->postJson("/api/payout-disputes/{$disputeId}/resolve", array_merge([
                'outcome' => PayoutDispute::STATUS_RESOLVED_CONFIRMED,
                'resolution_notes' => 'Confirmed arrival in bank statement.',
            ], $this->encryptClientEnvelope('secret123')))
            ->assertStatus(403);

        // 2. Finance user cannot self-resolve their own disputed claim even with L4 grade (403)
        [$selfClaim] = $this->createDisbursedClaim([
            'user_id' => $this->financeManager->id,
            'submitted_by_name' => $this->financeManager->name,
        ], [
            'granted_by' => $this->financeDisburser->name,
        ]);
        $selfDisputeRes = $this->withHeaders($this->authHeaders($this->financeManager))
            ->post("/api/reimbursements/{$selfClaim->id}/payout/dispute", [
                'reason_category' => 'not_credited',
                'reason' => 'My own reimbursement payout did not arrive.',
                'proof' => UploadedFile::fake()->createWithContent('self_shot.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(201);
        $selfDisputeId = (int) $selfDisputeRes->json('data.id');

        $this->withHeaders($this->authHeaders($this->financeManager))
            ->postJson("/api/payout-disputes/{$selfDisputeId}/resolve", array_merge([
                'outcome' => PayoutDispute::STATUS_RESOLVED_CONFIRMED,
                'resolution_notes' => 'Attempting to self-resolve own dispute.',
            ], $this->encryptClientEnvelope('secret123')))
            ->assertStatus(403);

        // 3. Invalid password returns 422 for eligible reviewer
        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->postJson("/api/payout-disputes/{$disputeId}/resolve", array_merge([
                'outcome' => PayoutDispute::STATUS_RESOLVED_CONFIRMED,
                'resolution_notes' => 'Confirmed full transfer arrival.',
            ], $this->encryptClientEnvelope('wrong-pass')))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);

        // 4. L4 Finance Manager who ALSO granted the payout qualifies for fallback and can resolve
        [$mgrClaim] = $this->createDisbursedClaim([], [
            'granted_by' => $this->financeManager->name,
        ]);
        $mgrDisputeRes = $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$mgrClaim->id}/payout/dispute", [
                'reason_category' => 'not_credited',
                'reason' => 'Missing bank credit.',
                'proof' => UploadedFile::fake()->createWithContent('mgr_shot.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(201);
        $mgrDisputeId = (int) $mgrDisputeRes->json('data.id');

        $this->withHeaders($this->authHeaders($this->financeManager))
            ->postJson("/api/payout-disputes/{$mgrDisputeId}/resolve", array_merge([
                'outcome' => PayoutDispute::STATUS_RESOLVED_CONFIRMED,
                'resolution_notes' => 'L4 Manager verified InstaPay settlement posted.',
            ], $this->encryptClientEnvelope('secret123')))
            ->assertOk()
            ->assertJsonPath('data.status', PayoutDispute::STATUS_RESOLVED_CONFIRMED)
            ->assertJsonPath('data.decided_by', $this->financeManager->id);
    }

    public function test_resolve_redisbursed_enforces_official_pdf_gate_supports_difference_amount_and_resets_clock_and_hold(): void
    {
        Http::fake([
            'http://auth.test/api/verify-password' => Http::response(['valid' => true], 200),
        ]);

        $pastDue = Carbon::parse('2026-12-08 10:00:00', 'Asia/Manila')->utc();
        [$claim, $payout] = $this->createDisbursedClaim([], [
            'status' => Payout::STATUS_OVERDUE,
            'response_due_at' => $pastDue,
        ]);

        $strike = PenaltyStrike::create([
            'user_id' => $this->employee->id,
            'cycle_number' => 1,
            'source_module' => 'reimbursement',
            'source_id' => $claim->id,
            'source_reference' => $claim->reference_no,
            'trigger_type' => 'rmb_unsigned_overdue',
            'reason' => 'Overdue before dispute.',
            'status' => 'active',
            'issued_by_name' => 'System',
        ]);

        $openRes = $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$claim->id}/payout/dispute", [
                'reason_category' => 'wrong_amount',
                'actual_amount_received' => 1000.00,
                'reason' => 'Only PHP 1,000.00 arrived instead of PHP 1,500.00.',
                'proof' => UploadedFile::fake()->createWithContent('partial_shot.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(201);
        $disputeId = (int) $openRes->json('data.id');

        $partialPdf = UploadedFile::fake()->createWithContent(
            'redisburse_500.pdf',
            $this->buildNativePdf($this->buildBankTransferPdfStream('BPI-REDISB-500', 'PHP 500.00'))
        );

        // 1. Ruling resolved_redisbursed WITHOUT Official PDF returns 422
        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->post("/api/payout-disputes/{$disputeId}/resolve", array_merge([
                'outcome' => PayoutDispute::STATUS_RESOLVED_REDISBURSED,
                'difference_amount' => 500.00,
                'resolution_notes' => 'Re-disbursing PHP 500.00 underpayment.',
                'proof' => $partialPdf,
            ], $this->encryptClientEnvelope('secret123')))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['official_pdf_proof_id']);

        // Employee uploads clean official statement PDF
        $cleanPdfBytes = $this->buildNativePdf('BT /F1 10 Tf 50 700 Td (Official BPI Statement Showing PHP 1,000.00 Credit) Tj ET');
        $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/payout-disputes/{$disputeId}/official-statement", [
                'proof' => UploadedFile::fake()->createWithContent('bpi_official.pdf', $cleanPdfBytes),
            ])
            ->assertOk();

        // 2. Rejects difference_amount exceeding payout.amount (422)
        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->post("/api/payout-disputes/{$disputeId}/resolve", array_merge([
                'outcome' => PayoutDispute::STATUS_RESOLVED_REDISBURSED,
                'difference_amount' => 2000.00,
                'resolution_notes' => 'Invalid excess difference amount.',
                'proof' => $partialPdf,
            ], $this->encryptClientEnvelope('secret123')))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['difference_amount']);

        // 3. Rejects soft-flagged needs_override proof during redisbursement resolve (422) without corrupting dispute
        $maskedRedisbPdf = UploadedFile::fake()->createWithContent(
            'masked_redisb.pdf',
            $this->buildNativePdf($this->buildBankTransferPdfStream('BPI-MASKED-REDISB', 'PHP 500.00', 'J*** D***'))
        );
        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->post("/api/payout-disputes/{$disputeId}/resolve", array_merge([
                'outcome' => PayoutDispute::STATUS_RESOLVED_REDISBURSED,
                'difference_amount' => 500.00,
                'resolution_notes' => 'Attempting masked name proof during resolution.',
                'proof' => $maskedRedisbPdf,
            ], $this->encryptClientEnvelope('secret123')))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['proof']);
        $this->assertSame(PayoutDispute::STATUS_OPEN, PayoutDispute::findOrFail($disputeId)->status);
        $this->assertSame(Payout::STATUS_DISPUTED, $payout->fresh()->status);

        // 4. Valid partial re-disbursement (PHP 500.00) passes Checks #1 & #2, creates masked copy, resets 3-day clock & clears hold
        $resolveRes = $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->post("/api/payout-disputes/{$disputeId}/resolve", array_merge([
                'outcome' => PayoutDispute::STATUS_RESOLVED_REDISBURSED,
                'difference_amount' => 500.00,
                'resolution_notes' => 'Verified short transfer of PHP 500.00 via official statement; re-disbursed balance.',
                'proof' => UploadedFile::fake()->createWithContent(
                    'redisburse_500_ok.pdf',
                    $this->buildNativePdf($this->buildBankTransferPdfStream('BPI-REDISB-500-OK', 'PHP 500.00'))
                ),
            ], $this->encryptClientEnvelope('secret123')));

        $resolveRes->assertOk()
            ->assertJsonPath('data.status', PayoutDispute::STATUS_RESOLVED_REDISBURSED)
            ->assertJsonPath('data.decided_by', $this->financeReviewer->id)
            ->assertJsonPath('data.difference_amount', '500.00')
            ->assertJsonPath('data.payout.status', Payout::STATUS_DISBURSED);

        $freshPayout = $payout->fresh();
        $expectedDue = app(BusinessDayCalculator::class)->addBusinessDays(now(), 3);

        $this->assertSame(Payout::STATUS_DISBURSED, $freshPayout->status);
        $this->assertNull($freshPayout->timer_paused_at);
        $this->assertNull($freshPayout->remaining_business_seconds);
        $this->assertNotNull($freshPayout->disbursed_at);
        $this->assertSame($expectedDue->toDateString(), $freshPayout->response_due_at->toDateString());
        $this->assertSame('reset', $strike->fresh()->status);

        $latestProof = $freshPayout->latestDisbursementProof()->firstOrFail();
        $this->assertSame(PayoutProof::STAGE_REDISBURSEMENT, $latestProof->proof_stage);
        $this->assertSame(PayoutProof::MATCH_PASSED, $latestProof->content_match_status);
        $this->assertNotNull($latestProof->masked_file_path);
        Storage::disk('supabase')->assertExists($latestProof->masked_file_path);

        // Masked Summary PDF and PAYOUT_DISBURSED notification reflect the partial difference_amount (PHP 500.00)
        $maskedText = app(PdfTextExtractor::class)->extractText((string) Storage::disk('supabase')->get($latestProof->masked_file_path));
        $this->assertNotNull($maskedText);
        $this->assertStringContainsString('PHP 500.00', $maskedText);
        $this->assertStringNotContainsString('PHP 1,500.00', $maskedText);

        $disbursedNotif = Notification::where('user_id', $this->employee->id)
            ->where('type', NotificationService::PAYOUT_DISBURSED)
            ->where('record_id', $claim->id)
            ->latest('id')
            ->firstOrFail();
        $this->assertStringContainsString('PHP 500.00', $disbursedNotif->message);

        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'reimbursement',
            'entity_id' => $claim->id,
            'actor_id' => $this->financeReviewer->id,
            'action_type' => 'PAYOUT_DISPUTE_RESOLVED',
        ]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->employee->id,
            'type' => NotificationService::PAYOUT_DISPUTE_RESOLVED,
            'record_id' => $claim->id,
        ]);

        $resolvedNotif = Notification::where('user_id', $this->employee->id)
            ->where('type', NotificationService::PAYOUT_DISPUTE_RESOLVED)
            ->where('record_id', $claim->id)
            ->firstOrFail();
        $this->assertStringContainsString('PHP 500.00', $resolvedNotif->message);
    }

    public function test_async_image_redisbursement_keeps_hold_until_verified_and_supports_replacement_proof_upload(): void
    {
        Http::fake([
            'http://auth.test/api/verify-password' => Http::response(['valid' => true], 200),
            'http://ocr-pipeline.test/api/ocr/process' => Http::response(['job_id' => 'job-redisb-1', 'status' => 'queued'], 202),
        ]);

        [$claim, $payout] = $this->createDisbursedClaim([], [
            'status' => Payout::STATUS_OVERDUE,
            'response_due_at' => Carbon::parse('2026-12-08 10:00:00', 'Asia/Manila')->utc(),
        ]);

        $strike = PenaltyStrike::create([
            'user_id' => $this->employee->id,
            'cycle_number' => 1,
            'source_module' => 'reimbursement',
            'source_id' => $claim->id,
            'source_reference' => $claim->reference_no,
            'trigger_type' => 'rmb_unsigned_overdue',
            'reason' => 'Overdue before dispute.',
            'status' => 'active',
            'issued_by_name' => 'System',
        ]);

        $openRes = $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$claim->id}/payout/dispute", [
                'reason_category' => 'wrong_amount',
                'actual_amount_received' => 1100.00,
                'reason' => 'Underpaid by PHP 400.00.',
                'proof' => UploadedFile::fake()->createWithContent('underpaid.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(201);
        $disputeId = (int) $openRes->json('data.id');

        $cleanPdfBytes = $this->buildNativePdf('BT /F1 10 Tf 50 700 Td (Official Bank Statement PHP 1,100.00 Credit) Tj ET');
        $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/payout-disputes/{$disputeId}/official-statement", [
                'proof' => UploadedFile::fake()->createWithContent('bpi_official.pdf', $cleanPdfBytes),
            ])
            ->assertOk();

        $resolveRes = $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->post("/api/payout-disputes/{$disputeId}/resolve", array_merge([
                'outcome' => PayoutDispute::STATUS_RESOLVED_REDISBURSED,
                'difference_amount' => 400.00,
                'resolution_notes' => 'Re-disbursed PHP 400.00 balance via InstaPay screenshot.',
                'proof' => UploadedFile::fake()->createWithContent('redisb_400.png', $this->buildCleanPngBytes(150, 90)),
            ], $this->encryptClientEnvelope('secret123')));

        $resolveRes->assertOk()
            ->assertJsonPath('data.status', PayoutDispute::STATUS_RESOLVED_REDISBURSED)
            ->assertJsonPath('data.payout.status', Payout::STATUS_VERIFYING);

        // Strike MUST remain active while re-disbursement proof is still pending OCR verification!
        $this->assertSame('active', $strike->fresh()->status);

        $redisbProof = $payout->fresh()->latestDisbursementProof()->firstOrFail();
        $this->assertSame(PayoutProof::STAGE_REDISBURSEMENT, $redisbProof->proof_stage);
        $this->assertSame(PayoutProof::MATCH_PENDING, $redisbProof->content_match_status);

        Http::assertSent(fn ($request) => $request->url() === 'http://ocr-pipeline.test/api/ocr/process'
            && ($request['proof_id'] ?? null) === $redisbProof->id);

        // Simulate OCR pipeline failure -> payout reverts to pending_proof and strike stays active
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->aiApiKey])
            ->postJson("/api/reimbursements/payout-proofs/{$redisbProof->id}/ocr-callback", [
                'status' => 'failed',
                'error' => 'OCR timeout',
            ])
            ->assertOk()
            ->assertJsonPath('data.content_match_status', PayoutProof::MATCH_VERIFICATION_ERROR)
            ->assertJsonPath('data.payout_status', Payout::STATUS_PENDING_PROOF);

        $this->assertSame(Payout::STATUS_PENDING_PROOF, $payout->fresh()->status);
        $this->assertSame('active', $strike->fresh()->status);

        // Finance replaces failed partial re-disbursement proof via POST /api/reimbursements/{id}/payout/proof
        // Wrong amount (1500.00 instead of 400.00) is rejected 422 because controller auto-detects difference_amount = 400.00
        $wrongAmountPdf = UploadedFile::fake()->createWithContent(
            'wrong_full.pdf',
            $this->buildNativePdf($this->buildBankTransferPdfStream('BPI-WRONG-1500', 'PHP 1,500.00'))
        );
        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->post("/api/reimbursements/{$claim->id}/payout/proof", [
                'proof' => $wrongAmountPdf,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['proof']);

        // Replacement clean PDF matching PHP 400.00 auto-uses STAGE_REDISBURSEMENT, transitions to disbursed, and clears hold!
        $replacementPdf = UploadedFile::fake()->createWithContent(
            'replacement_400.pdf',
            $this->buildNativePdf($this->buildBankTransferPdfStream('BPI-REPLACE-400', 'PHP 400.00'))
        );
        $replaceRes = $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->post("/api/reimbursements/{$claim->id}/payout/proof", [
                'proof' => $replacementPdf,
            ]);

        $replaceRes->assertOk()
            ->assertJsonPath('data.payout.status', Payout::STATUS_DISBURSED)
            ->assertJsonPath('data.proof.proof_stage', PayoutProof::STAGE_REDISBURSEMENT)
            ->assertJsonPath('data.proof.content_match_status', PayoutProof::MATCH_PASSED);

        $this->assertSame('reset', $strike->fresh()->status);
    }

    public function test_async_image_redisbursement_verifies_against_difference_amount_on_ocr_callback_and_clears_hold(): void
    {
        Http::fake([
            'http://auth.test/api/verify-password' => Http::response(['valid' => true], 200),
            'http://ocr-pipeline.test/api/ocr/process' => Http::response(['job_id' => 'job-redisb-2', 'status' => 'queued'], 202),
        ]);

        [$claim, $payout] = $this->createDisbursedClaim([], [
            'status' => Payout::STATUS_OVERDUE,
            'response_due_at' => Carbon::parse('2026-12-08 10:00:00', 'Asia/Manila')->utc(),
        ]);

        $strike = PenaltyStrike::create([
            'user_id' => $this->employee->id,
            'cycle_number' => 1,
            'source_module' => 'reimbursement',
            'source_id' => $claim->id,
            'source_reference' => $claim->reference_no,
            'trigger_type' => 'rmb_unsigned_overdue',
            'reason' => 'Overdue before dispute.',
            'status' => 'active',
            'issued_by_name' => 'System',
        ]);

        $disputeId = (int) $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$claim->id}/payout/dispute", [
                'reason_category' => 'wrong_amount',
                'actual_amount_received' => 1100.00,
                'reason' => 'Underpaid by PHP 400.00.',
                'proof' => UploadedFile::fake()->createWithContent('underpaid_cb.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(201)
            ->json('data.id');

        $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/payout-disputes/{$disputeId}/official-statement", [
                'proof' => UploadedFile::fake()->createWithContent(
                    'bpi_official_cb.pdf',
                    $this->buildNativePdf('BT /F1 10 Tf 50 700 Td (Official Bank Statement PHP 1,100.00 Credit) Tj ET')
                ),
            ])
            ->assertOk();

        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->post("/api/payout-disputes/{$disputeId}/resolve", array_merge([
                'outcome' => PayoutDispute::STATUS_RESOLVED_REDISBURSED,
                'difference_amount' => 400.00,
                'resolution_notes' => 'Re-disbursed PHP 400.00 via GCash screenshot.',
                'proof' => UploadedFile::fake()->createWithContent('redisb_cb.png', $this->buildCleanPngBytes(150, 90)),
            ], $this->encryptClientEnvelope('secret123')))
            ->assertOk()
            ->assertJsonPath('data.payout.status', Payout::STATUS_VERIFYING);

        $this->assertSame('active', $strike->fresh()->status);

        $redisbProof = $payout->fresh()->latestDisbursementProof()->firstOrFail();

        // OCR callback returns 400.00 -> passes Check #2, masks summary PDF, transitions to disbursed, and clears hold!
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->aiApiKey])
            ->postJson("/api/reimbursements/payout-proofs/{$redisbProof->id}/ocr-callback", [
                'status' => 'completed',
                'amount' => 400.00,
                'transfer_date' => '2026-12-09 10:30:00',
                'reference_number' => 'INSTA-400-DIFF-01',
                'recipient_name' => 'Juan Dela Cruz',
                'account_last4' => '1234',
                'confidence' => 0.95,
            ])
            ->assertOk()
            ->assertJsonPath('data.content_match_status', PayoutProof::MATCH_PASSED)
            ->assertJsonPath('data.payout_status', Payout::STATUS_DISBURSED);

        $this->assertSame('reset', $strike->fresh()->status);
    }

    public function test_resolve_fee_only_confirmed_and_tampered_close_payout_clear_hold_and_sync_external(): void
    {
        Queue::fake();
        Http::fake([
            'http://auth.test/api/verify-password' => Http::response(['valid' => true], 200),
        ]);

        // 1. resolved_fee_only on an overdue PRS claim clears hold and dispatches UpdatePrsReimbursementStatusJob
        [$prsClaim, $prsPayout] = $this->createDisbursedClaim([
            'source_system' => 'prs',
            'source_submission_id' => '512',
            'prs_activity_id' => 512,
        ], [
            'status' => Payout::STATUS_OVERDUE,
            'response_due_at' => Carbon::parse('2026-12-08 10:00:00', 'Asia/Manila')->utc(),
        ]);

        $strike = PenaltyStrike::create([
            'user_id' => $this->employee->id,
            'cycle_number' => 1,
            'source_module' => 'reimbursement',
            'source_id' => $prsClaim->id,
            'source_reference' => $prsClaim->reference_no,
            'trigger_type' => 'rmb_unsigned_overdue',
            'reason' => 'Overdue confirmation.',
            'status' => 'active',
            'issued_by_name' => 'System',
        ]);

        $disputeFeeId = (int) $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$prsClaim->id}/payout/dispute", [
                'reason_category' => 'wrong_amount',
                'actual_amount_received' => 1485.00,
                'reason' => 'Received PHP 1,485.00 instead of PHP 1,500.00.',
                'proof' => UploadedFile::fake()->createWithContent('fee_shot.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(201)
            ->json('data.id');

        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->postJson("/api/payout-disputes/{$disputeFeeId}/resolve", array_merge([
                'outcome' => PayoutDispute::STATUS_RESOLVED_FEE_ONLY,
                'resolution_notes' => 'PHP 15.00 difference is standard InstaPay transfer fee borne by recipient.',
            ], $this->encryptClientEnvelope('secret123')))
            ->assertOk()
            ->assertJsonPath('data.status', PayoutDispute::STATUS_RESOLVED_FEE_ONLY)
            ->assertJsonPath('data.payout.status', Payout::STATUS_CONFIRMED);

        $prsPayout->refresh();
        $this->assertSame(Payout::STATUS_CONFIRMED, $prsPayout->status);
        $this->assertNotNull($prsPayout->confirmed_at);
        $this->assertNotNull($prsPayout->acknowledged_at);
        $this->assertNull($prsPayout->timer_paused_at);
        $this->assertSame('reset', $strike->fresh()->status);

        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'reimbursement',
            'entity_id' => $prsClaim->id,
            'action_type' => 'PAYOUT_DISPUTE_RESOLVED',
        ]);

        Queue::assertPushed(UpdatePrsReimbursementStatusJob::class, fn ($job) => $job->reimbursementId === $prsClaim->id);

        // Re-resolving an already-resolved dispute returns 409 Conflict
        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->postJson("/api/payout-disputes/{$disputeFeeId}/resolve", array_merge([
                'outcome' => PayoutDispute::STATUS_RESOLVED_CONFIRMED,
                'resolution_notes' => 'Duplicate resolution attempt.',
            ], $this->encryptClientEnvelope('secret123')))
            ->assertStatus(409);

        // 2. resolved_confirmed on TS claim dispatches UpdateTsReimbursementStatusJob
        [$tsClaim, $tsPayout] = $this->createDisbursedClaim([
            'source_system' => 'ts',
            'source_submission_id' => '777',
            'ticket_id' => 777,
            'ticket_number' => 'TKT-0777',
        ]);
        $disputeConfId = (int) $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$tsClaim->id}/payout/dispute", [
                'reason_category' => 'not_credited',
                'reason' => 'Thought transfer failed.',
                'proof' => UploadedFile::fake()->createWithContent('conf_shot.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(201)
            ->json('data.id');

        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->postJson("/api/payout-disputes/{$disputeConfId}/resolve", array_merge([
                'outcome' => PayoutDispute::STATUS_RESOLVED_CONFIRMED,
                'resolution_notes' => 'Confirmed credited in employee account after posting delay.',
            ], $this->encryptClientEnvelope('secret123')))
            ->assertOk()
            ->assertJsonPath('data.status', PayoutDispute::STATUS_RESOLVED_CONFIRMED)
            ->assertJsonPath('data.payout.status', Payout::STATUS_CONFIRMED);

        Queue::assertPushed(UpdateTsReimbursementStatusJob::class, fn ($job) => $job->reimbursementId === $tsClaim->id && $job->ticketId === 777);

        // 3. resolved_tampered closes payout as confirmed and logs finding
        [$tamperClaim, $tamperPayout] = $this->createDisbursedClaim();
        $disputeTamperId = (int) $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$tamperClaim->id}/payout/dispute", [
                'reason_category' => 'not_credited',
                'reason' => 'Claiming funds did not arrive.',
                'proof' => UploadedFile::fake()->createWithContent('tamper_shot.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(201)
            ->json('data.id');

        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->postJson("/api/payout-disputes/{$disputeTamperId}/resolve", array_merge([
                'outcome' => PayoutDispute::STATUS_RESOLVED_TAMPERED,
                'resolution_notes' => 'Cropped screenshot omitted posted credit entry; bank trace confirmed delivery.',
            ], $this->encryptClientEnvelope('secret123')))
            ->assertOk()
            ->assertJsonPath('data.status', PayoutDispute::STATUS_RESOLVED_TAMPERED)
            ->assertJsonPath('data.payout.status', Payout::STATUS_CONFIRMED);

        $this->assertSame(Payout::STATUS_CONFIRMED, $tamperPayout->fresh()->status);
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'reimbursement',
            'entity_id' => $tamperClaim->id,
            'action_type' => 'PAYOUT_DISPUTE_RESOLVED',
        ]);
    }

    public function test_segregation_checks_audit_log_disburser_allows_http_superadmin_and_finance_l4_fallback_and_guards_zero_amount(): void
    {
        Http::fake([
            'http://auth.test/api/verify-password' => Http::response(['valid' => true], 200),
        ]);

        // 1. Even if payout.granted_by differs, an L2 officer who logged CLAIM_GRANTED or PAYOUT_PROOF_UPLOADED is blocked 403
        [$auditClaim, $auditPayout] = $this->createDisbursedClaim([], [
            'granted_by' => 'Different Display Name',
        ]);

        AuditLog::create([
            'actor_id' => $this->financeDisburser->id,
            'actor_role' => 'admin',
            'action_type' => 'PAYOUT_PROOF_UPLOADED',
            'entity_type' => 'reimbursement',
            'entity_id' => $auditClaim->id,
            'before_state' => null,
            'after_state' => ['payout_id' => $auditPayout->id],
            'ip_address' => '127.0.0.1',
        ]);

        $disputeId = (int) $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$auditClaim->id}/payout/dispute", [
                'reason_category' => 'not_credited',
                'reason' => 'Funds never received.',
                'proof' => UploadedFile::fake()->createWithContent('audit_shot.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(201)
            ->json('data.id');

        $this->withHeaders($this->authHeaders($this->financeDisburser))
            ->postJson("/api/payout-disputes/{$disputeId}/resolve", array_merge([
                'outcome' => PayoutDispute::STATUS_RESOLVED_CONFIRMED,
                'resolution_notes' => 'Original uploader cannot resolve.',
            ], $this->encryptClientEnvelope('secret123')))
            ->assertStatus(403);

        // 2. Non-Finance L4 Operations user cannot view or resolve someone else's dispute (403)
        $opsL4User = User::create([
            'auth_id' => 998,
            'name' => 'Ops Senior Lead',
            'email' => 'ops.l4@sbsi.com',
            'role' => 'employee',
            'department' => 'Operations',
            'grade' => 'L4',
        ]);
        $this->withHeaders($this->authHeaders($opsL4User))
            ->getJson("/api/payout-disputes/{$disputeId}")
            ->assertStatus(403);
        $this->withHeaders($this->authHeaders($opsL4User))
            ->postJson("/api/payout-disputes/{$disputeId}/resolve", array_merge([
                'outcome' => PayoutDispute::STATUS_RESOLVED_CONFIRMED,
                'resolution_notes' => 'Ops L4 should not manage payouts.',
            ], $this->encryptClientEnvelope('secret123')))
            ->assertStatus(403);

        // 3. Whitespace-only reason_category or resolution_notes fail 422
        $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$auditClaim->id}/payout/dispute", [
                'reason_category' => '   ',
                'proof' => UploadedFile::fake()->createWithContent('ws_shot.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason_category']);

        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->postJson("/api/payout-disputes/{$disputeId}/resolve", array_merge([
                'outcome' => PayoutDispute::STATUS_RESOLVED_CONFIRMED,
                'resolution_notes' => '   ',
            ], $this->encryptClientEnvelope('secret123')))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['resolution_notes']);

        // 4. Super Admin (Executive / grade='Super Admin') works over HTTP even when granted_by matches Super Admin!
        $superAdmin = User::create([
            'auth_id' => 999,
            'name' => 'Alex SuperAdmin',
            'email' => 'alex.super@sbsi.com',
            'role' => 'admin',
            'department' => 'Executive',
            'grade' => 'Super Admin',
        ]);

        [$fullClaim, $fullPayout] = $this->createDisbursedClaim([], [
            'granted_by' => $superAdmin->name,
        ]);

        $fullDisputeId = (int) $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$fullClaim->id}/payout/dispute", [
                'reason_category' => 'not_credited',
                'reason' => 'Bounced transfer not credited.',
                'proof' => UploadedFile::fake()->createWithContent('full_shot.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(201)
            ->json('data.id');

        // Super Admin can view comparison payload (raw) and request official PDF over HTTP
        $this->withHeaders($this->authHeaders($superAdmin))
            ->getJson("/api/payout-disputes/{$fullDisputeId}")
            ->assertOk()
            ->assertJsonPath('data.company_proof.visibility', 'raw')
            ->assertJsonPath('data.can_resolve', true);

        $this->withHeaders($this->authHeaders($superAdmin))
            ->postJson("/api/payout-disputes/{$fullDisputeId}/request-official-pdf", [
                'note' => 'Please upload your BPI statement PDF.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', PayoutDispute::STATUS_AWAITING_OFFICIAL_PDF);

        $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/payout-disputes/{$fullDisputeId}/official-statement", [
                'proof' => UploadedFile::fake()->createWithContent(
                    'full_stmt.pdf',
                    $this->buildNativePdf('BT /F1 10 Tf 50 700 Td (Official BPI Statement Showing No Credit) Tj ET')
                ),
            ])
            ->assertOk();

        // Super Admin resolves over HTTP via POST /api/payout-disputes/{id}/resolve with full default payout.amount
        $resolveRes = $this->withHeaders($this->authHeaders($superAdmin))
            ->post("/api/payout-disputes/{$fullDisputeId}/resolve", array_merge([
                'outcome' => PayoutDispute::STATUS_RESOLVED_REDISBURSED,
                'resolution_notes' => 'SuperAdmin re-disbursed full PHP 1,500.00 amount.',
                'proof' => UploadedFile::fake()->createWithContent(
                    'full_redisb.pdf',
                    $this->buildNativePdf($this->buildBankTransferPdfStream('BPI-FULL-20261209', 'PHP 1,500.00'))
                ),
            ], $this->encryptClientEnvelope('secret123')));

        $resolveRes->assertOk()
            ->assertJsonPath('data.status', PayoutDispute::STATUS_RESOLVED_REDISBURSED)
            ->assertJsonPath('data.decided_by', $superAdmin->id)
            ->assertJsonPath('data.difference_amount', '1500.00')
            ->assertJsonPath('data.payout.status', Payout::STATUS_DISBURSED);

        // 5. Payout with amount <= 0 guards against resolved_redisbursed when difference_amount is omitted (422)
        [$zeroClaim] = $this->createDisbursedClaim(['amount' => 0.00, 'net_payout_amount' => 0.00], [
            'amount' => 0.00,
            'gross_amount' => 0.00,
        ]);
        $zeroDisputeId = (int) $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$zeroClaim->id}/payout/dispute", [
                'reason_category' => 'not_credited',
                'reason' => 'Zero payout edge check.',
                'proof' => UploadedFile::fake()->createWithContent('zero_shot.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(201)
            ->json('data.id');
        $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/payout-disputes/{$zeroDisputeId}/official-statement", [
                'proof' => UploadedFile::fake()->createWithContent(
                    'zero_stmt.pdf',
                    $this->buildNativePdf('BT /F1 10 Tf 50 700 Td (Official Bank Statement Dec 9 2026) Tj ET')
                ),
            ])
            ->assertOk();
        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->post("/api/payout-disputes/{$zeroDisputeId}/resolve", array_merge([
                'outcome' => PayoutDispute::STATUS_RESOLVED_REDISBURSED,
                'resolution_notes' => 'Should reject 0.00 re-disbursement.',
                'proof' => UploadedFile::fake()->createWithContent(
                    'zero_redisb.pdf',
                    $this->buildNativePdf($this->buildBankTransferPdfStream('BPI-ZERO-20261209', 'PHP 0.00'))
                ),
            ], $this->encryptClientEnvelope('secret123')))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['difference_amount']);

        // Audit trail enriches PAYOUT_DISPUTE_* events cleanly
        $enriched = AuditLogService::enrichReimbursement($fullClaim->fresh('payout'), true);
        $actionTypes = collect($enriched->getAttribute('audit_trail'))->pluck('action_type')->all();
        $this->assertContains('PAYOUT_DISPUTE_OPENED', $actionTypes);
        $this->assertContains('PAYOUT_DISPUTE_PDF_REQUESTED', $actionTypes);
        $this->assertContains('PAYOUT_DISPUTE_PDF_UPLOADED', $actionTypes);
        $this->assertContains('PAYOUT_DISPUTE_RESOLVED', $actionTypes);
    }

    public function test_supabase_storage_outage_returns_503_without_mutating_dispute_or_payout_state(): void
    {
        [$claim, $payout] = $this->createDisbursedClaim();

        Storage::shouldReceive('disk')
            ->with('supabase')
            ->andThrow(new \RuntimeException('Supabase outage'));

        $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$claim->id}/payout/dispute", [
                'reason_category' => 'not_credited',
                'reason' => 'Funds never received in bank.',
                'proof' => UploadedFile::fake()->createWithContent('outage.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(503);

        $this->assertSame(Payout::STATUS_DISBURSED, $payout->fresh()->status);
        $this->assertDatabaseCount('payout_disputes', 0);
    }

    public function test_dispute_requires_valid_reason_category_and_validates_wrong_amount_and_eager_loads_reimbursement_payout(): void
    {
        [$claim, $payout] = $this->createDisbursedClaim();

        // 1. Missing reason_category fails 422
        $this->withHeaders($this->authHeaders($this->employee))
            ->postJson("/api/reimbursements/{$claim->id}/payout/dispute", [
                'reason' => 'No category supplied.',
                'proof' => UploadedFile::fake()->createWithContent('missing_cat.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason_category']);

        // 2. Invalid reason_category fails 422
        $this->withHeaders($this->authHeaders($this->employee))
            ->postJson("/api/reimbursements/{$claim->id}/payout/dispute", [
                'reason_category' => 'other_invalid',
                'proof' => UploadedFile::fake()->createWithContent('bad_cat.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason_category']);

        // 3. wrong_amount without actual_amount_received fails 422
        $this->withHeaders($this->authHeaders($this->employee))
            ->postJson("/api/reimbursements/{$claim->id}/payout/dispute", [
                'reason_category' => 'wrong_amount',
                'proof' => UploadedFile::fake()->createWithContent('no_amt.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['actual_amount_received']);

        // 4. wrong_amount with actual_amount_received >= net payout fails 422
        $this->withHeaders($this->authHeaders($this->employee))
            ->postJson("/api/reimbursements/{$claim->id}/payout/dispute", [
                'reason_category' => 'wrong_amount',
                'actual_amount_received' => 1500.00,
                'proof' => UploadedFile::fake()->createWithContent('eq_amt.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['actual_amount_received']);

        // 5. wrong_amount with valid actual_amount_received (< 1500) and optional empty reason succeeds 201
        $res = $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$claim->id}/payout/dispute", [
                'reason_category' => 'wrong_amount',
                'actual_amount_received' => '1200.00',
                'proof' => UploadedFile::fake()->createWithContent('short_amt.png', $this->buildCleanPngBytes()),
            ]);

        $res->assertStatus(201)
            ->assertJsonPath('data.reason_category', 'wrong_amount')
            ->assertJsonPath('data.actual_amount_received', '1200.00');

        $disputeId = (int) $res->json('data.id');

        // 6. showDispute exposes reason_category, reason_category_label, actual_amount_received, and shortfall_amount
        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->getJson("/api/payout-disputes/{$disputeId}")
            ->assertOk()
            ->assertJsonPath('data.reason_category', 'wrong_amount')
            ->assertJsonPath('data.reason_category_label', 'Wrong Amount')
            ->assertJsonPath('data.actual_amount_received', '1200.00')
            ->assertJsonPath('data.shortfall_amount', '300.00');

        // 7. Reimbursements list & show eager-load payout.active_dispute and payout.latest_disbursement_proof
        $this->withHeaders($this->authHeaders($this->employee))
            ->getJson('/api/reimbursements')
            ->assertOk()
            ->assertJsonPath('0.payout.active_dispute.id', $disputeId)
            ->assertJsonPath('0.payout.active_dispute.reason_category', 'wrong_amount');

        $this->withHeaders($this->authHeaders($this->employee))
            ->getJson("/api/reimbursements/{$claim->id}")
            ->assertOk()
            ->assertJsonPath('payout.active_dispute.id', $disputeId);

        // 8. Penalty Offset payouts cannot be disputed (409)
        [$offsetClaim] = $this->createDisbursedClaim(['amount' => 100.00, 'penalty_deduction_amount' => 100.00, 'net_payout_amount' => 0.00], [
            'payout_method' => 'Penalty Offset',
            'amount' => 0.00,
            'gross_amount' => 100.00,
            'penalty_deduction_amount' => 100.00,
        ], false);

        $this->withHeaders($this->authHeaders($this->employee))
            ->postJson("/api/reimbursements/{$offsetClaim->id}/payout/dispute", [
                'reason_category' => 'not_credited',
                'proof' => UploadedFile::fake()->createWithContent('offset.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(409);
    }

    public function test_admin_can_revert_dispute_closed_confirmed_payout_to_disbursed_and_employee_can_dispute_again(): void
    {
        Queue::fake();
        Http::fake([
            'http://auth.test/api/verify-password' => Http::sequence()
                ->push(['valid' => true], 200)
                ->push(['valid' => false], 200)
                ->push(['valid' => true], 200),
        ]);

        // 1. Direct employee-confirmed payout (no closed dispute) cannot be reverted (409)
        [$directClaim] = $this->createDisbursedClaim([], [
            'status' => Payout::STATUS_CONFIRMED,
            'confirmed_at' => now(),
            'acknowledged_at' => now(),
        ]);

        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->postJson("/api/reimbursements/{$directClaim->id}/payout/revert-to-disbursed", array_merge([
                'reason' => 'Attempting revert on payout without any dispute.',
            ], $this->encryptClientEnvelope('secret123')))
            ->assertStatus(409);

        // 2. Open and close a dispute as resolved_confirmed
        [$claim, $payout] = $this->createDisbursedClaim([
            'source_system' => 'ts',
            'source_submission_id' => '888',
            'ticket_id' => 888,
            'ticket_number' => 'TKT-0888',
        ]);

        $disputeId = (int) $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$claim->id}/payout/dispute", [
                'reason_category' => 'not_credited',
                'reason' => 'First dispute: transfer not credited.',
                'proof' => UploadedFile::fake()->createWithContent('first_shot.png', $this->buildCleanPngBytes()),
            ])
            ->assertStatus(201)
            ->json('data.id');

        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->postJson("/api/payout-disputes/{$disputeId}/resolve", array_merge([
                'outcome' => PayoutDispute::STATUS_RESOLVED_CONFIRMED,
                'resolution_notes' => 'Initially marked confirmed.',
            ], $this->encryptClientEnvelope('secret123')))
            ->assertOk();

        // List & show expose payout.latest_resolved_dispute for confirmed payouts
        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->getJson("/api/reimbursements/{$claim->id}")
            ->assertOk()
            ->assertJsonPath('payout.status', Payout::STATUS_CONFIRMED)
            ->assertJsonPath('payout.latest_resolved_dispute.id', $disputeId)
            ->assertJsonPath('payout.latest_resolved_dispute.status', PayoutDispute::STATUS_RESOLVED_CONFIRMED);

        // 3. Employee cannot self-revert (403)
        $this->withHeaders($this->authHeaders($this->employee))
            ->postJson("/api/reimbursements/{$claim->id}/payout/revert-to-disbursed", array_merge([
                'reason' => 'Employee trying to reopen own payout.',
            ], $this->encryptClientEnvelope('secret123')))
            ->assertStatus(403);

        // 4. Short reason (< 10 chars) fails 422
        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->postJson("/api/reimbursements/{$claim->id}/payout/revert-to-disbursed", array_merge([
                'reason' => 'Too short',
            ], $this->encryptClientEnvelope('secret123')))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);

        // 5. Invalid password fails 422
        $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->postJson("/api/reimbursements/{$claim->id}/payout/revert-to-disbursed", array_merge([
                'reason' => 'Bank trace later showed transfer bounced back.',
            ], $this->encryptClientEnvelope('wrong-pass')))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);

        // 6. Valid Admin revert moves payout back to disbursed with fresh 3-business-day timer & audit log
        $revertReason = 'Bank later confirmed the original InstaPay transfer bounced back.';
        $revertRes = $this->withHeaders($this->authHeaders($this->financeReviewer))
            ->postJson("/api/reimbursements/{$claim->id}/payout/revert-to-disbursed", array_merge([
                'reason' => $revertReason,
            ], $this->encryptClientEnvelope('secret123')));

        $revertRes->assertOk()
            ->assertJsonPath('data.status', Payout::STATUS_DISBURSED)
            ->assertJsonPath('data.confirmed_at', null)
            ->assertJsonPath('data.acknowledged_at', null);

        $freshPayout = $payout->fresh();
        $expectedDue = app(BusinessDayCalculator::class)->addBusinessDays(now(), 3);
        $this->assertSame(Payout::STATUS_DISBURSED, $freshPayout->status);
        $this->assertNull($freshPayout->confirmed_at);
        $this->assertNull($freshPayout->acknowledged_at);
        $this->assertSame($expectedDue->toDateString(), $freshPayout->response_due_at->toDateString());

        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'reimbursement',
            'entity_id' => $claim->id,
            'actor_id' => $this->financeReviewer->id,
            'action_type' => 'PAYOUT_REVERTED_TO_DISBURSED',
        ]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->employee->id,
            'type' => NotificationService::PAYOUT_DISBURSED,
            'record_id' => $claim->id,
        ]);

        Queue::assertPushed(UpdateTsReimbursementStatusJob::class, fn ($job) => $job->reimbursementId === $claim->id);

        // 7. Employee can now open a 2nd Funds Not Received dispute
        $secondDisputeRes = $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$claim->id}/payout/dispute", [
                'reason_category' => 'not_credited',
                'reason' => 'Second dispute after bank bounce confirmed.',
                'proof' => UploadedFile::fake()->createWithContent('second_shot.png', $this->buildCleanPngBytes()),
            ]);

        $secondDisputeRes->assertStatus(201)
            ->assertJsonPath('data.payout.status', Payout::STATUS_DISPUTED);
        $this->assertNotSame($disputeId, (int) $secondDisputeRes->json('data.id'));
    }
}
