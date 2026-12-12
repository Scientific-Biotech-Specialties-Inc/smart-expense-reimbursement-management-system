<?php

namespace Tests\Feature;

use App\Modules\AuditLogs\Models\AuditLog;
use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\Liquidations\Models\PenaltyRecord;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Penalties\Models\PenaltyStrike;
use App\Modules\Reimbursements\Jobs\DispatchPayoutProofToAiService;
use App\Modules\Reimbursements\Jobs\GenerateMaskedProofJob;
use App\Modules\Reimbursements\Jobs\UpdatePrsReimbursementStatusJob;
use App\Modules\Reimbursements\Jobs\UpdateTsReimbursementStatusJob;
use App\Modules\Reimbursements\Models\ExpenseCategory;
use App\Modules\Reimbursements\Models\Payout;
use App\Modules\Reimbursements\Models\PayoutProof;
use App\Modules\Reimbursements\Models\Receipt;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Shared\Services\BusinessDayCalculator;
use App\Modules\Shared\Services\PayloadDecryptionService;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\UserPayoutAccount;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PayoutWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;
    private User $otherEmployee;
    private User $finance;
    private ExpenseCategory $category;
    private string $privateKeyPath;
    private string $publicKeyPath;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('supabase');

        $this->privateKeyPath = storage_path('framework/testing/payout_workflow_private.pem');
        $this->publicKeyPath = storage_path('framework/testing/payout_workflow_public.pem');
        @unlink($this->privateKeyPath);
        @unlink($this->publicKeyPath);

        config([
            'services.crypto.private_key_path' => $this->privateKeyPath,
            'services.crypto.public_key_path' => $this->publicKeyPath,
            'services.capstone_auth.url' => 'http://auth.test',
            'filesystems.disks.supabase.url' => 'http://storage.test/supabase',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00:00', 'Asia/Manila'));

        $this->employee = User::create([
            'auth_id' => 701,
            'name' => 'Juan Dela Cruz',
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
            'email' => 'juan.workflow@sbsi.com',
            'role' => 'employee',
            'department' => 'Operations',
            'grade' => 'L2',
        ]);

        $this->otherEmployee = User::create([
            'auth_id' => 702,
            'name' => 'Maria Clara',
            'first_name' => 'Maria',
            'last_name' => 'Clara',
            'email' => 'maria.workflow@sbsi.com',
            'role' => 'employee',
            'department' => 'Sales',
            'grade' => 'L2',
        ]);

        $this->finance = User::create([
            'auth_id' => 703,
            'name' => 'Elena Finance',
            'first_name' => 'Elena',
            'last_name' => 'Finance',
            'email' => 'elena.workflow@sbsi.com',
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

    private function createReceiptFor(User $user, float $amount = 1500.00, ?string $hashSeed = null): Receipt
    {
        return Receipt::create([
            'uploaded_by' => $user->id,
            'expense_category_id' => $this->category->id,
            'file_path' => 'receipts/' . uniqid('rcpt_', true) . '.png',
            'file_hash' => hash('sha256', $hashSeed ?? uniqid('hash_', true)),
            'file_type' => 'png',
            'file_size_bytes' => 1024,
            'vendor_name' => 'Jollibee Corp',
            'transaction_date' => '2026-12-08',
            'total_amount' => $amount,
            'converted_php_amount' => $amount,
            'currency' => 'PHP',
            'status' => 'processed',
        ]);
    }

    private function createPayoutAccount(User $user, array $overrides = []): UserPayoutAccount
    {
        return UserPayoutAccount::create(array_merge([
            'user_id' => $user->id,
            'channel_type' => 'bank',
            'provider_name' => 'BPI',
            'account_name' => $user->name,
            'account_number_encrypted' => '123456781234',
            'account_last4' => '1234',
            'is_default' => true,
        ], $overrides));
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
        string $ref = 'BPI-WF-20261209-01',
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

    public function test_submission_snapshots_payout_account_and_survives_profile_edits_or_deletes(): void
    {
        $account = $this->createPayoutAccount($this->employee);
        $otherAccount = $this->createPayoutAccount($this->otherEmployee, [
            'channel_type' => 'ewallet',
            'provider_name' => 'GCash',
            'account_last4' => '9876',
        ]);
        $secondAccount = $this->createPayoutAccount($this->employee, [
            'channel_type' => 'ewallet',
            'provider_name' => 'GCash',
            'account_name' => 'Juan D. Cruz',
            'account_number_encrypted' => '09171235555',
            'account_last4' => '5555',
            'is_default' => false,
        ]);

        $receipt = $this->createReceiptFor($this->employee, 1500.00);

        // Cannot submit using another user's payout_account_id
        $this->withHeaders($this->authHeaders($this->employee))
            ->post('/api/reimbursements', [
                'description' => 'Forbidden Account Claim',
                'expense_category_id' => $this->category->id,
                'event_type' => 'Client Meeting',
                'amount' => 1500.00,
                'date' => '2026-12-08',
                'receipt_ids' => [$receipt->id],
                'payout_account_id' => $otherAccount->id,
                'report_file' => UploadedFile::fake()->create('report.pdf', 100, 'application/pdf'),
            ])
            ->assertStatus(403);

        // Submit with own payout_account_id
        $submitRes = $this->withHeaders($this->authHeaders($this->employee))
            ->post('/api/reimbursements', [
                'description' => 'Team Meal Claim',
                'expense_category_id' => $this->category->id,
                'event_type' => 'Client Meeting',
                'amount' => 1500.00,
                'date' => '2026-12-08',
                'receipt_ids' => [$receipt->id],
                'payout_account_id' => $account->id,
                'report_file' => UploadedFile::fake()->create('report.pdf', 100, 'application/pdf'),
            ]);

        $submitRes->assertStatus(201)
            ->assertJsonPath('data.payout_account_id', $account->id)
            ->assertJsonPath('data.payout_channel_type', 'bank')
            ->assertJsonPath('data.payout_provider', 'BPI')
            ->assertJsonPath('data.payout_account_name', 'Juan Dela Cruz')
            ->assertJsonPath('data.payout_account_last4', '1234');

        $claimId = (int) $submitRes->json('data.id');

        // Mutating or soft-deleting the profile payout account must NOT alter the claim's snapshot
        $account->update([
            'provider_name' => 'UnionBank',
            'account_name' => 'Changed Name',
            'account_last4' => '9999',
        ]);
        $account->delete();

        $claim = Reimbursement::findOrFail($claimId);
        $this->assertSame('bank', $claim->payout_channel_type);
        $this->assertSame('BPI', $claim->payout_provider);
        $this->assertSame('Juan Dela Cruz', $claim->payout_account_name);
        $this->assertSame('1234', $claim->payout_account_last4);

        // Employee can edit payout_account_id while pending
        $updateRes = $this->withHeaders($this->authHeaders($this->employee))
            ->patchJson("/api/reimbursements/{$claimId}", [
                'payout_account_id' => $secondAccount->id,
            ]);

        $updateRes->assertOk()
            ->assertJsonPath('data.payout_account_id', $secondAccount->id)
            ->assertJsonPath('data.payout_channel_type', 'ewallet')
            ->assertJsonPath('data.payout_provider', 'GCash')
            ->assertJsonPath('data.payout_account_name', 'Juan D. Cruz')
            ->assertJsonPath('data.payout_account_last4', '5555');

        // Soft-deleted payout_account_id cannot be selected on a new submission (422)
        $receipt2 = $this->createReceiptFor($this->employee, 500.00);
        $this->withHeaders($this->authHeaders($this->employee))
            ->post('/api/reimbursements', [
                'description' => 'Deleted Account Claim',
                'expense_category_id' => $this->category->id,
                'event_type' => 'Client Meeting',
                'amount' => 500.00,
                'date' => '2026-12-08',
                'receipt_ids' => [$receipt2->id],
                'payout_account_id' => $account->id,
                'report_file' => UploadedFile::fake()->create('report2.pdf', 100, 'application/pdf'),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payout_account_id']);

        // Mismatched payout_channel_type vs payout_account_id is rejected (422)
        $this->withHeaders($this->authHeaders($this->employee))
            ->post('/api/reimbursements', [
                'description' => 'Mismatched Channel Claim',
                'expense_category_id' => $this->category->id,
                'event_type' => 'Client Meeting',
                'amount' => 500.00,
                'date' => '2026-12-08',
                'receipt_ids' => [$receipt2->id],
                'payout_account_id' => $secondAccount->id,
                'payout_channel_type' => 'bank',
                'report_file' => UploadedFile::fake()->create('report3.pdf', 100, 'application/pdf'),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payout_channel_type']);

        // Admin cannot mutate employee's payout_account_id via PATCH
        $this->withHeaders($this->authHeaders($this->finance))
            ->patchJson("/api/reimbursements/{$claimId}", [
                'payout_account_id' => $secondAccount->id,
            ])
            ->assertStatus(403);

        // Updating with invalid/unauthorized payout_account_id + new report_file must NOT delete existing report file
        $existingReportPath = $claim->fresh()->report_file_path;
        $this->assertNotNull($existingReportPath);
        Storage::disk('supabase')->assertExists($existingReportPath);
        $filesBeforeFailedUpdate = Storage::disk('supabase')->allFiles('reports');

        $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$claimId}", [
                '_method' => 'PATCH',
                'payout_account_id' => $otherAccount->id,
                'report_file' => UploadedFile::fake()->create('replacement_should_not_upload.pdf', 100, 'application/pdf'),
            ])
            ->assertStatus(403);

        Storage::disk('supabase')->assertExists($existingReportPath);
        $this->assertSame($filesBeforeFailedUpdate, Storage::disk('supabase')->allFiles('reports'));
    }

    public function test_granting_bank_or_ewallet_creates_pending_proof_while_cash_and_penalty_offset_disburse_immediately(): void
    {
        $account = $this->createPayoutAccount($this->employee);

        // 1. Bank Transfer with net > 0 -> pending_proof (3-day timer not started yet)
        $bankClaim = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Bank Claim',
            'amount' => 1500.00,
            'date' => '2026-12-08',
            'status' => 'approved',
            'submitted_by_name' => $this->employee->name,
            'approved_by' => $this->finance->name,
            'approved_at' => now()->subHour(),
            'payout_account_id' => $account->id,
            'payout_channel_type' => 'bank',
            'payout_provider' => 'BPI',
            'payout_account_name' => 'Juan Dela Cruz',
            'payout_account_last4' => '1234',
        ]);

        $bankGrant = $this->withHeaders($this->authHeaders($this->finance))
            ->postJson("/api/reimbursements/{$bankClaim->id}/grant", [
                'granted_by' => $this->finance->name,
                'payout_method' => 'Bank Transfer',
                'granter_signature' => 'data:image/png;base64,sig',
            ]);

        $bankGrant->assertOk()
            ->assertJsonPath('data.status', 'granted')
            ->assertJsonPath('data.payout.status', Payout::STATUS_PENDING_PROOF)
            ->assertJsonPath('data.payout.disbursed_at', null)
            ->assertJsonPath('data.payout.response_due_at', null);

        $bankNotif = Notification::where('user_id', $this->employee->id)
            ->where('type', 'reimbursement_granted')
            ->where('record_id', $bankClaim->id)
            ->latest('id')
            ->firstOrFail();
        $this->assertStringContainsString('PHP 1,500.00', $bankNotif->message);

        // 1b. E-wallet with net > 0 -> also pending_proof
        $ewalletClaim = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Ewallet Claim',
            'amount' => 950.00,
            'date' => '2026-12-08',
            'status' => 'approved',
            'submitted_by_name' => $this->employee->name,
            'approved_by' => $this->finance->name,
            'approved_at' => now()->subHour(),
            'payout_channel_type' => 'ewallet',
        ]);

        $this->withHeaders($this->authHeaders($this->finance))
            ->postJson("/api/reimbursements/{$ewalletClaim->id}/grant", [
                'granted_by' => $this->finance->name,
                'payout_method' => 'E-wallet',
                'granter_signature' => 'data:image/png;base64,sig',
            ])
            ->assertOk()
            ->assertJsonPath('data.payout.status', Payout::STATUS_PENDING_PROOF)
            ->assertJsonPath('data.payout.disbursed_at', null)
            ->assertJsonPath('data.payout.response_due_at', null);

        // 2. Cash is rejected with 422; Card/Visa/Other require reference_number and disburse immediately
        $cardClaim = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Card Claim',
            'amount' => 800.00,
            'date' => '2026-12-08',
            'status' => 'approved',
            'submitted_by_name' => $this->employee->name,
            'approved_by' => $this->finance->name,
            'approved_at' => now()->subHour(),
            'payout_method' => 'Card',
        ]);

        $this->withHeaders($this->authHeaders($this->finance))
            ->postJson("/api/reimbursements/{$cardClaim->id}/grant", [
                'granted_by' => $this->finance->name,
                'payout_method' => 'Cash',
                'granter_signature' => 'data:image/png;base64,sig',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payout_method']);

        $this->withHeaders($this->authHeaders($this->finance))
            ->postJson("/api/reimbursements/{$cardClaim->id}/grant", [
                'granted_by' => $this->finance->name,
                'payout_method' => 'Card',
                'granter_signature' => 'data:image/png;base64,sig',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reference_number']);

        $expectedDue = app(BusinessDayCalculator::class)->addBusinessDays(now()->copy(), 3);

        $cardGrant = $this->withHeaders($this->authHeaders($this->finance))
            ->postJson("/api/reimbursements/{$cardClaim->id}/grant", [
                'granted_by' => $this->finance->name,
                'payout_method' => 'Card',
                'reference_number' => 'CARD-TXN-20261209',
                'granter_signature' => 'data:image/png;base64,sig',
            ]);

        $cardGrant->assertOk()
            ->assertJsonPath('data.payout.status', Payout::STATUS_DISBURSED)
            ->assertJsonPath('data.payout.reference_number', 'CARD-TXN-20261209');

        $cardPayout = Payout::where('reimbursement_id', $cardClaim->id)->firstOrFail();
        $this->assertNotNull($cardPayout->disbursed_at);
        $this->assertNotNull($cardPayout->response_due_at);
        $this->assertSame($expectedDue->toDateString(), $cardPayout->response_due_at->toDateString());

        // 3. Full PHP 0.00 Penalty Offset -> disbursed immediately even if Bank Transfer was submitted
        $advance = CashAdvance::create([
            'user_id' => $this->employee->id,
            'purpose' => 'Overdue Advance',
            'amount' => 2000.00,
            'outstanding_balance' => 2500.00,
            'expected_disbursement_date' => now()->subDays(25)->toDateString(),
            'expected_liquidation_date' => now()->subDays(18)->toDateString(),
            'status' => 'liquidated',
        ]);
        for ($d = 1; $d <= 10; $d++) {
            PenaltyRecord::create([
                'cash_advance_id' => $advance->id,
                'days_overdue' => $d,
                'penalty_amount' => 50.00,
            ]);
        }

        $offsetClaim = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Penalty Offset Claim',
            'amount' => 300.00,
            'date' => '2026-12-08',
            'status' => 'approved',
            'submitted_by_name' => $this->employee->name,
            'approved_by' => $this->finance->name,
            'approved_at' => now()->subHour(),
            'payout_account_id' => $account->id,
            'payout_channel_type' => 'bank',
            'payout_provider' => 'BPI',
            'payout_account_name' => 'Juan Dela Cruz',
            'payout_account_last4' => '1234',
        ]);

        $offsetGrant = $this->withHeaders($this->authHeaders($this->finance))
            ->postJson("/api/reimbursements/{$offsetClaim->id}/grant", [
                'granted_by' => $this->finance->name,
                'payout_method' => 'Bank Transfer',
                'granter_signature' => 'data:image/png;base64,sig',
            ]);

        $offsetGrant->assertOk()
            ->assertJsonPath('data.penalty_deduction_amount', '300.00')
            ->assertJsonPath('data.net_payout_amount', '0.00')
            ->assertJsonPath('data.payout.payout_method', 'Penalty Offset')
            ->assertJsonPath('data.payout.status', Payout::STATUS_DISBURSED);

        $offsetPayout = Payout::where('reimbursement_id', $offsetClaim->id)->firstOrFail();
        $this->assertNotNull($offsetPayout->disbursed_at);
        $this->assertNotNull($offsetPayout->response_due_at);
    }

    public function test_grant_cannot_skip_step2_proof_or_reference(): void
    {
        $bankClaim = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Unverified Bank Claim',
            'amount' => 1500.00,
            'date' => '2026-12-08',
            'status' => 'approved',
            'submitted_by_name' => $this->employee->name,
            'approved_by' => $this->finance->name,
            'approved_at' => now()->subHour(),
            'payout_channel_type' => 'bank',
        ]);
        $this->withHeaders($this->authHeaders($this->finance))
            ->postJson("/api/reimbursements/{$bankClaim->id}/grant", [
                'granted_by' => $this->finance->name,
                'payout_method' => 'Bank Transfer',
                'proof_skipped' => true,
                'granter_signature' => 'data:image/png;base64,sig',
            ])
            ->assertOk()
            ->assertJsonPath('data.payout.status', Payout::STATUS_PENDING_PROOF)
            ->assertJsonPath('data.payout.reference_number', null);
        $this->assertNull(Payout::where('reimbursement_id', $bankClaim->id)->firstOrFail()->disbursed_at);

        $cardClaim = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'No-reference Card Claim',
            'amount' => 800.00,
            'date' => '2026-12-08',
            'status' => 'approved',
            'submitted_by_name' => $this->employee->name,
            'approved_by' => $this->finance->name,
            'approved_at' => now()->subHour(),
            'payout_method' => 'Card',
        ]);
        $this->withHeaders($this->authHeaders($this->finance))
            ->postJson("/api/reimbursements/{$cardClaim->id}/grant", [
                'granted_by' => $this->finance->name,
                'payout_method' => 'Card',
                'proof_skipped' => true,
                'granter_signature' => 'data:image/png;base64,sig',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reference_number');
        $this->assertNull(Payout::where('reimbursement_id', $cardClaim->id)->first());
    }

    public function test_finance_uploads_proof_and_role_scoped_proof_url_isolates_raw_vs_masked(): void
    {
        $claim = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Proof Upload Claim',
            'amount' => 1500.00,
            'penalty_deduction_amount' => 0.00,
            'net_payout_amount' => 1500.00,
            'date' => '2026-12-08',
            'status' => 'granted',
            'submitted_by_name' => $this->employee->name,
            'approved_by' => $this->finance->name,
            'approved_at' => now()->subHour(),
            'payout_channel_type' => 'bank',
            'payout_provider' => 'BPI',
            'payout_account_name' => 'Juan Dela Cruz',
            'payout_account_last4' => '1234',
        ]);

        $payout = Payout::create([
            'reimbursement_id' => $claim->id,
            'request_date' => '2026-12-08',
            'approved_at' => now()->subHour(),
            'granted_at' => now(),
            'approved_by' => $this->finance->name,
            'granted_by' => $this->finance->name,
            'payout_method' => 'Bank Transfer',
            'amount' => 1500.00,
            'gross_amount' => 1500.00,
            'penalty_deduction_amount' => 0.00,
            'status' => Payout::STATUS_PENDING_PROOF,
        ]);

        $cleanPdf = UploadedFile::fake()->createWithContent(
            'bpi_transfer.pdf',
            $this->buildNativePdf($this->buildBankTransferPdfStream('BPI-API-001'))
        );

        // Employee cannot upload disbursement proof
        $this->withHeaders($this->authHeaders($this->employee))
            ->post("/api/reimbursements/{$claim->id}/payout/proof", [
                'proof' => $cleanPdf,
            ])
            ->assertStatus(403);

        // Admin cannot self-upload disbursement proof for their own reimbursement (403)
        $adminClaim = Reimbursement::create([
            'user_id' => $this->finance->id,
            'description' => 'Finance Own Claim',
            'amount' => 1500.00,
            'penalty_deduction_amount' => 0.00,
            'net_payout_amount' => 1500.00,
            'date' => '2026-12-08',
            'status' => 'granted',
            'submitted_by_name' => $this->finance->name,
            'approved_by' => 'Other Admin',
            'approved_at' => now()->subHour(),
            'payout_channel_type' => 'bank',
            'payout_provider' => 'BPI',
            'payout_account_name' => $this->finance->name,
            'payout_account_last4' => '1234',
        ]);
        Payout::create([
            'reimbursement_id' => $adminClaim->id,
            'request_date' => '2026-12-08',
            'approved_at' => now()->subHour(),
            'granted_at' => now(),
            'approved_by' => 'Other Admin',
            'granted_by' => 'Other Admin',
            'payout_method' => 'Bank Transfer',
            'amount' => 1500.00,
            'gross_amount' => 1500.00,
            'penalty_deduction_amount' => 0.00,
            'status' => Payout::STATUS_PENDING_PROOF,
        ]);

        $this->withHeaders($this->authHeaders($this->finance))
            ->post("/api/reimbursements/{$adminClaim->id}/payout/proof", [
                'proof' => $cleanPdf,
            ])
            ->assertStatus(403);

        // Endpoint must reject 'redisbursement' proof_stage with 422
        $this->withHeaders($this->authHeaders($this->finance))
            ->post("/api/reimbursements/{$claim->id}/payout/proof", [
                'proof' => $cleanPdf,
                'proof_stage' => PayoutProof::STAGE_REDISBURSEMENT,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['proof_stage']);

        // Employee gets 404 before masked proof exists
        $this->withHeaders($this->authHeaders($this->employee))
            ->getJson("/api/reimbursements/{$claim->id}/payout/proof-url")
            ->assertStatus(404);

        // Tampered Canva PDF rejected with 422 before payout leaves pending_proof
        $tamperedPdf = UploadedFile::fake()->createWithContent(
            'canva_fake.pdf',
            $this->buildNativePdf($this->buildBankTransferPdfStream('BPI-TAMPER-001'), producer: 'Canva')
        );
        $this->withHeaders($this->authHeaders($this->finance))
            ->post("/api/reimbursements/{$claim->id}/payout/proof", [
                'proof' => $tamperedPdf,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['proof']);
        $this->assertSame(Payout::STATUS_PENDING_PROOF, $payout->fresh()->status);

        // Finance uploads clean PDF -> disbursed + masked copy generated
        $uploadRes = $this->withHeaders($this->authHeaders($this->finance))
            ->post("/api/reimbursements/{$claim->id}/payout/proof", [
                'proof' => $cleanPdf,
            ]);

        $uploadRes->assertOk()
            ->assertJsonPath('data.payout.status', Payout::STATUS_DISBURSED)
            ->assertJsonPath('data.proof.content_match_status', PayoutProof::MATCH_PASSED);

        // Re-using identical PDF bytes on another pending_proof payout returns 409 Conflict
        $otherClaim = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Duplicate Proof Claim',
            'amount' => 1500.00,
            'penalty_deduction_amount' => 0.00,
            'net_payout_amount' => 1500.00,
            'date' => '2026-12-08',
            'status' => 'granted',
            'submitted_by_name' => $this->employee->name,
            'approved_by' => $this->finance->name,
            'approved_at' => now()->subHour(),
            'payout_channel_type' => 'bank',
            'payout_provider' => 'BPI',
            'payout_account_name' => 'Juan Dela Cruz',
            'payout_account_last4' => '1234',
        ]);
        Payout::create([
            'reimbursement_id' => $otherClaim->id,
            'request_date' => '2026-12-08',
            'approved_at' => now()->subHour(),
            'granted_at' => now(),
            'approved_by' => $this->finance->name,
            'granted_by' => $this->finance->name,
            'payout_method' => 'Bank Transfer',
            'amount' => 1500.00,
            'gross_amount' => 1500.00,
            'penalty_deduction_amount' => 0.00,
            'status' => Payout::STATUS_PENDING_PROOF,
        ]);

        $this->withHeaders($this->authHeaders($this->finance))
            ->post("/api/reimbursements/{$otherClaim->id}/payout/proof", [
                'proof' => UploadedFile::fake()->createWithContent(
                    'bpi_transfer_dup.pdf',
                    $this->buildNativePdf($this->buildBankTransferPdfStream('BPI-API-001'))
                ),
            ])
            ->assertStatus(409);

        // Role-scoped proof URL
        $empUrlRes = $this->withHeaders($this->authHeaders($this->employee))
            ->getJson("/api/reimbursements/{$claim->id}/payout/proof-url")
            ->assertOk()
            ->assertJsonPath('data.visibility', 'masked');

        $this->assertStringContainsString('payout-proofs/masked/', $empUrlRes->json('data.url'));
        $this->assertStringNotContainsString('payout-proofs/raw/', $empUrlRes->json('data.url'));

        $finUrlRes = $this->withHeaders($this->authHeaders($this->finance))
            ->getJson("/api/reimbursements/{$claim->id}/payout/proof-url")
            ->assertOk()
            ->assertJsonPath('data.visibility', 'raw');

        $this->assertStringContainsString('payout-proofs/raw/', $finUrlRes->json('data.url'));

        // Unrelated employee gets 403
        $this->withHeaders($this->authHeaders($this->otherEmployee))
            ->getJson("/api/reimbursements/{$claim->id}/payout/proof-url")
            ->assertStatus(403);

        // Raw PNG proof masked via Summary PDF fallback must report mime_type 'application/pdf' for employee
        $pngClaim = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Image Summary Fallback Claim',
            'amount' => 1500.00,
            'penalty_deduction_amount' => 0.00,
            'net_payout_amount' => 1500.00,
            'date' => '2026-12-08',
            'status' => 'granted',
            'submitted_by_name' => $this->employee->name,
        ]);
        $pngPayout = Payout::create([
            'reimbursement_id' => $pngClaim->id,
            'request_date' => '2026-12-08',
            'approved_at' => now()->subHour(),
            'granted_at' => now(),
            'approved_by' => $this->finance->name,
            'granted_by' => $this->finance->name,
            'payout_method' => 'E-wallet',
            'amount' => 1500.00,
            'gross_amount' => 1500.00,
            'penalty_deduction_amount' => 0.00,
            'status' => Payout::STATUS_DISBURSED,
            'disbursed_at' => now(),
            'response_due_at' => now()->addDays(3),
        ]);
        $rawPngPath = "payout-proofs/raw/{$pngPayout->id}/gcash.png";
        $maskedPdfPath = "payout-proofs/masked/{$pngPayout->id}/summary.pdf";
        Storage::disk('supabase')->put($rawPngPath, 'png-bytes');
        Storage::disk('supabase')->put($maskedPdfPath, '%PDF-1.4 summary');
        PayoutProof::create([
            'payout_id' => $pngPayout->id,
            'uploaded_by' => $this->finance->id,
            'uploader_role' => PayoutProof::ROLE_FINANCE,
            'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
            'file_path' => $rawPngPath,
            'masked_file_path' => $maskedPdfPath,
            'mime_type' => 'image/png',
            'file_hash' => hash('sha256', 'png-summary-fallback'),
            'metadata_status' => PayoutProof::METADATA_CLEAN_NO_EXIF,
            'content_match_status' => PayoutProof::MATCH_PASSED,
        ]);

        $this->withHeaders($this->authHeaders($this->employee))
            ->getJson("/api/reimbursements/{$pngClaim->id}/payout/proof-url")
            ->assertOk()
            ->assertJsonPath('data.visibility', 'masked')
            ->assertJsonPath('data.mime_type', 'application/pdf');

        $this->withHeaders($this->authHeaders($this->finance))
            ->getJson("/api/reimbursements/{$pngClaim->id}/payout/proof-url")
            ->assertOk()
            ->assertJsonPath('data.visibility', 'raw')
            ->assertJsonPath('data.mime_type', 'image/png');
    }

    public function test_finance_override_requires_20_char_reason_encrypted_password_and_blocks_failed_hard(): void
    {
        Http::fake([
            'http://auth.test/api/verify-password' => Http::sequence()
                ->push(['valid' => false], 200)
                ->push(['valid' => true], 200),
        ]);

        $claim = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Override Flow Claim',
            'amount' => 1500.00,
            'penalty_deduction_amount' => 0.00,
            'net_payout_amount' => 1500.00,
            'date' => '2026-12-08',
            'status' => 'granted',
            'submitted_by_name' => $this->employee->name,
            'approved_by' => $this->finance->name,
            'approved_at' => now()->subHour(),
            'payout_channel_type' => 'bank',
            'payout_provider' => 'BPI',
            'payout_account_name' => 'Juan Dela Cruz',
            'payout_account_last4' => '1234',
        ]);

        $payout = Payout::create([
            'reimbursement_id' => $claim->id,
            'request_date' => '2026-12-08',
            'approved_at' => now()->subHour(),
            'granted_at' => now(),
            'approved_by' => $this->finance->name,
            'granted_by' => $this->finance->name,
            'payout_method' => 'Bank Transfer',
            'amount' => 1500.00,
            'gross_amount' => 1500.00,
            'penalty_deduction_amount' => 0.00,
            'status' => Payout::STATUS_PENDING_PROOF,
        ]);

        // Upload proof with mismatched account last4 -> needs_override (recipient name alone no longer flags)
        $maskedPdf = UploadedFile::fake()->createWithContent(
            'masked_bpi.pdf',
            $this->buildNativePdf($this->buildBankTransferPdfStream('BPI-OVR-001', 'PHP 1,500.00', 'Juan Dela Cruz', '5678'))
        );

        $uploadRes = $this->withHeaders($this->authHeaders($this->finance))
            ->post("/api/reimbursements/{$claim->id}/payout/proof", [
                'proof' => $maskedPdf,
            ]);

        $uploadRes->assertOk()
            ->assertJsonPath('data.proof.content_match_status', PayoutProof::MATCH_NEEDS_OVERRIDE)
            ->assertJsonPath('data.payout.status', Payout::STATUS_PENDING_PROOF);

        $proofId = (int) $uploadRes->json('data.proof.id');

        // Employee cannot override (403)
        $this->withHeaders($this->authHeaders($this->employee))
            ->postJson("/api/reimbursements/{$claim->id}/payout/override", array_merge([
                'proof_id' => $proofId,
                'reason' => 'Attempting unauthorized override of proof.',
            ], $this->encryptClientEnvelope('secret123')))
            ->assertStatus(403);

        // Reason < 20 trimmed chars fails 422
        $this->withHeaders($this->authHeaders($this->finance))
            ->postJson("/api/reimbursements/{$claim->id}/payout/override", array_merge([
                'proof_id' => $proofId,
                'reason' => '   too short   ',
            ], $this->encryptClientEnvelope('secret123')))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);

        // Wrong password fails 422
        $this->withHeaders($this->authHeaders($this->finance))
            ->postJson("/api/reimbursements/{$claim->id}/payout/override", array_merge([
                'proof_id' => $proofId,
                'reason' => 'Account ending mismatch reviewed manually against bank confirmation.',
            ], $this->encryptClientEnvelope('wrong-pass')))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);

        // Valid >= 20 char reason + encrypted password envelope succeeds
        $overrideRes = $this->withHeaders($this->authHeaders($this->finance))
            ->postJson("/api/reimbursements/{$claim->id}/payout/override", array_merge([
                'proof_id' => $proofId,
                'reason' => 'Account ending mismatch reviewed manually against bank confirmation and reference.',
            ], $this->encryptClientEnvelope('secret123')));

        $overrideRes->assertOk()
            ->assertJsonPath('data.proof.content_match_status', PayoutProof::MATCH_OVERRIDDEN)
            ->assertJsonPath('data.proof.override_by', $this->finance->id)
            ->assertJsonPath('data.payout.status', Payout::STATUS_DISBURSED);

        $freshProof = PayoutProof::findOrFail($proofId);
        $this->assertNotNull($freshProof->masked_file_path);
        Storage::disk('supabase')->assertExists($freshProof->masked_file_path);

        $freshPayout = $payout->fresh();
        $this->assertNotNull($freshPayout->disbursed_at);
        $this->assertNotNull($freshPayout->response_due_at);

        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'reimbursement',
            'entity_id' => $claim->id,
            'actor_id' => $this->finance->id,
            'action_type' => 'PAYOUT_PROOF_OVERRIDDEN',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'reimbursement',
            'entity_id' => $claim->id,
            'action_type' => 'PAYOUT_DISBURSED',
        ]);

        // failed_hard proof cannot be overridden (blocked with 422)
        $hardClaim = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Failed Hard Claim',
            'amount' => 1500.00,
            'date' => '2026-12-08',
            'status' => 'granted',
            'submitted_by_name' => $this->employee->name,
        ]);
        $hardPayout = Payout::create([
            'reimbursement_id' => $hardClaim->id,
            'request_date' => '2026-12-08',
            'approved_at' => now()->subHour(),
            'granted_at' => now(),
            'approved_by' => $this->finance->name,
            'granted_by' => $this->finance->name,
            'payout_method' => 'Bank Transfer',
            'amount' => 1500.00,
            'gross_amount' => 1500.00,
            'penalty_deduction_amount' => 0.00,
            'status' => Payout::STATUS_PENDING_PROOF,
        ]);
        $hardProof = PayoutProof::create([
            'payout_id' => $hardPayout->id,
            'uploaded_by' => $this->finance->id,
            'uploader_role' => PayoutProof::ROLE_FINANCE,
            'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
            'file_path' => "payout-proofs/raw/{$hardPayout->id}/hard.pdf",
            'mime_type' => 'application/pdf',
            'file_hash' => hash('sha256', 'failed-hard-workflow'),
            'metadata_status' => PayoutProof::METADATA_PASSED,
            'content_match_status' => PayoutProof::MATCH_FAILED_HARD,
        ]);

        $this->withHeaders($this->authHeaders($this->finance))
            ->postJson("/api/reimbursements/{$hardClaim->id}/payout/override", array_merge([
                'proof_id' => $hardProof->id,
                'reason' => 'Attempting to override a failed_hard proof must be blocked.',
            ], $this->encryptClientEnvelope('secret123')))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['proof']);

        // Stale needs_override proof cannot be overridden once a newer proof exists or payout is verifying
        $staleClaim = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Stale Override Race Claim',
            'amount' => 1500.00,
            'date' => '2026-12-08',
            'status' => 'granted',
            'submitted_by_name' => $this->employee->name,
        ]);
        $stalePayout = Payout::create([
            'reimbursement_id' => $staleClaim->id,
            'request_date' => '2026-12-08',
            'approved_at' => now()->subHour(),
            'granted_at' => now(),
            'approved_by' => $this->finance->name,
            'granted_by' => $this->finance->name,
            'payout_method' => 'Bank Transfer',
            'amount' => 1500.00,
            'gross_amount' => 1500.00,
            'penalty_deduction_amount' => 0.00,
            'status' => Payout::STATUS_PENDING_PROOF,
        ]);
        $staleProof = PayoutProof::create([
            'payout_id' => $stalePayout->id,
            'uploaded_by' => $this->finance->id,
            'uploader_role' => PayoutProof::ROLE_FINANCE,
            'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
            'file_path' => "payout-proofs/raw/{$stalePayout->id}/stale.png",
            'mime_type' => 'image/png',
            'file_hash' => hash('sha256', 'stale-override-proof'),
            'metadata_status' => PayoutProof::METADATA_CLEAN_NO_EXIF,
            'content_match_status' => PayoutProof::MATCH_NEEDS_OVERRIDE,
        ]);
        $newerPendingProof = PayoutProof::create([
            'payout_id' => $stalePayout->id,
            'uploaded_by' => $this->finance->id,
            'uploader_role' => PayoutProof::ROLE_FINANCE,
            'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
            'file_path' => "payout-proofs/raw/{$stalePayout->id}/newer.png",
            'mime_type' => 'image/png',
            'file_hash' => hash('sha256', 'newer-pending-proof'),
            'metadata_status' => PayoutProof::METADATA_CLEAN_NO_EXIF,
            'content_match_status' => PayoutProof::MATCH_PENDING,
        ]);

        // Blocked when newer proof exists even if payout status is pending_proof (409)
        $this->withHeaders($this->authHeaders($this->finance))
            ->postJson("/api/reimbursements/{$staleClaim->id}/payout/override", array_merge([
                'proof_id' => $staleProof->id,
                'reason' => 'Attempting to override an older proof when newer proof exists.',
            ], $this->encryptClientEnvelope('secret123')))
            ->assertStatus(409);

        // Blocked when payout status is verifying (409)
        $stalePayout->update(['status' => Payout::STATUS_VERIFYING]);
        $this->withHeaders($this->authHeaders($this->finance))
            ->postJson("/api/reimbursements/{$staleClaim->id}/payout/override", array_merge([
                'proof_id' => $staleProof->id,
                'reason' => 'Attempting to override while payout is currently verifying.',
            ], $this->encryptClientEnvelope('secret123')))
            ->assertStatus(409);

        // AI callback ignored if payout status is not verifying
        config(['services.ai_service.api_key' => 'test-ai-key']);
        $stalePayout->update(['status' => Payout::STATUS_PENDING_PROOF]);
        $this->withHeaders(['Authorization' => 'Bearer test-ai-key'])
            ->postJson("/api/reimbursements/payout-proofs/{$newerPendingProof->id}/ocr-callback", [
                'amount' => 1500.00,
                'transfer_date' => '2026-12-09',
                'reference_number' => 'GCASH-STALE-CB',
                'recipient_name' => 'Juan Dela Cruz',
                'account_last4' => '1234',
                'confidence' => 0.95,
            ])
            ->assertOk();
        $this->assertSame(PayoutProof::MATCH_PENDING, $newerPendingProof->fresh()->content_match_status);
        $this->assertSame(Payout::STATUS_PENDING_PROOF, $stalePayout->fresh()->status);
    }

    public function test_employee_one_click_confirm_receipt_updates_payout_clears_strike_logs_audit_and_syncs_external_jobs(): void
    {
        Queue::fake();

        $claim = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Confirmed PRS Claim',
            'amount' => 1250.00,
            'penalty_deduction_amount' => 0.00,
            'net_payout_amount' => 1250.00,
            'date' => '2026-12-05',
            'status' => 'granted',
            'submitted_by_name' => $this->employee->name,
            'source_system' => 'prs',
            'source_submission_id' => '401',
            'prs_activity_id' => 401,
        ]);

        $payout = Payout::create([
            'reimbursement_id' => $claim->id,
            'request_date' => '2026-12-05',
            'approved_at' => now()->subDays(5),
            'granted_at' => now()->subDays(4),
            'approved_by' => $this->finance->name,
            'granted_by' => $this->finance->name,
            'payout_method' => 'Bank Transfer',
            'amount' => 1250.00,
            'gross_amount' => 1250.00,
            'penalty_deduction_amount' => 0.00,
            'status' => Payout::STATUS_PENDING_PROOF,
        ]);

        // Blocked while pending_proof, verifying, disputed (for both /payout/confirm and legacy /acknowledge)
        foreach ([Payout::STATUS_PENDING_PROOF, Payout::STATUS_VERIFYING, Payout::STATUS_DISPUTED] as $blockedStatus) {
            $payout->update(['status' => $blockedStatus]);
            $this->withHeaders($this->authHeaders($this->employee))
                ->postJson("/api/reimbursements/{$claim->id}/payout/confirm")
                ->assertStatus(409);
            $this->withHeaders($this->authHeaders($this->employee))
                ->postJson("/api/reimbursements/{$claim->id}/acknowledge", [
                    'employee_signature' => 'data:image/png;base64,empSig',
                ])
                ->assertStatus(409);
        }

        // Transition to overdue with an active rmb_unsigned_overdue strike
        $payout->update([
            'status' => Payout::STATUS_OVERDUE,
            'disbursed_at' => now()->subDays(4),
            'response_due_at' => now()->subDay(),
        ]);

        $strike = PenaltyStrike::create([
            'user_id' => $this->employee->id,
            'cycle_number' => 1,
            'source_module' => 'reimbursement',
            'source_id' => $claim->id,
            'source_reference' => $claim->reference_no,
            'trigger_type' => 'rmb_unsigned_overdue',
            'reason' => 'Unsigned reimbursement payout exceeded 3 business days.',
            'status' => 'active',
            'issued_by_name' => 'System',
        ]);

        // Other user or finance cannot confirm employee's payout
        $this->withHeaders($this->authHeaders($this->otherEmployee))
            ->postJson("/api/reimbursements/{$claim->id}/payout/confirm")
            ->assertStatus(403);
        $this->withHeaders($this->authHeaders($this->finance))
            ->postJson("/api/reimbursements/{$claim->id}/payout/confirm")
            ->assertStatus(403);

        // Owner 1-click confirms receipt
        $confirmRes = $this->withHeaders($this->authHeaders($this->employee))
            ->postJson("/api/reimbursements/{$claim->id}/payout/confirm");

        $confirmRes->assertOk()
            ->assertJsonPath('data.payout.status', Payout::STATUS_CONFIRMED);

        $payout->refresh();
        $strike->refresh();

        $this->assertSame(Payout::STATUS_CONFIRMED, $payout->status);
        $this->assertNotNull($payout->confirmed_at);
        $this->assertNotNull($payout->acknowledged_at);
        $this->assertSame('reset', $strike->status);
        $this->assertSame($this->employee->id, $strike->resolved_by_id);

        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'reimbursement',
            'entity_id' => $claim->id,
            'actor_id' => $this->employee->id,
            'action_type' => 'PAYOUT_CONFIRMED',
        ]);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->finance->id,
            'type' => 'admin_payout_confirmed',
            'record_type' => 'reimbursement',
            'record_id' => $claim->id,
        ]);

        Queue::assertPushed(UpdatePrsReimbursementStatusJob::class, function (UpdatePrsReimbursementStatusJob $job) use ($claim) {
            return $job->reimbursementId === $claim->id && $job->status === 'granted';
        });
        Queue::assertNotPushed(UpdateTsReimbursementStatusJob::class);

        // Cannot confirm again once confirmed
        $this->withHeaders($this->authHeaders($this->employee))
            ->postJson("/api/reimbursements/{$claim->id}/payout/confirm")
            ->assertStatus(409);

        // Also verify disbursed (non-overdue) TS claim confirmation dispatches UpdateTsReimbursementStatusJob
        $tsClaim = Reimbursement::create([
            'user_id' => $this->employee->id,
            'description' => 'Confirmed TS Claim',
            'amount' => 750.00,
            'penalty_deduction_amount' => 0.00,
            'net_payout_amount' => 750.00,
            'date' => '2026-12-08',
            'status' => 'granted',
            'submitted_by_name' => $this->employee->name,
            'source_system' => 'ts',
            'source_submission_id' => '88',
            'ticket_id' => 88,
            'ticket_number' => 'TKT-0088',
        ]);
        Payout::create([
            'reimbursement_id' => $tsClaim->id,
            'request_date' => '2026-12-08',
            'approved_at' => now()->subHours(2),
            'granted_at' => now()->subHour(),
            'approved_by' => $this->finance->name,
            'granted_by' => $this->finance->name,
            'payout_method' => 'Cash',
            'amount' => 750.00,
            'gross_amount' => 750.00,
            'penalty_deduction_amount' => 0.00,
            'status' => Payout::STATUS_DISBURSED,
            'disbursed_at' => now()->subHour(),
            'response_due_at' => app(BusinessDayCalculator::class)->addBusinessDays(now(), 3),
        ]);

        $this->withHeaders($this->authHeaders($this->employee))
            ->postJson("/api/reimbursements/{$tsClaim->id}/payout/confirm")
            ->assertOk()
            ->assertJsonPath('data.payout.status', Payout::STATUS_CONFIRMED);

        Queue::assertPushed(UpdateTsReimbursementStatusJob::class, function (UpdateTsReimbursementStatusJob $job) use ($tsClaim) {
            return $job->reimbursementId === $tsClaim->id
                && $job->ticketId === 88
                && $job->status === 'granted';
        });
    }

    public function test_manual_payout_account_number_encryption_masking_and_finance_exposure(): void
    {
        $receipt = $this->createReceiptFor($this->employee, 920.00);

        // Manual non-profile method without payout_account_number fails validation
        $this->withHeaders($this->authHeaders($this->employee))
            ->post('/api/reimbursements', [
                'description' => 'Manual Visa Missing Account',
                'expense_category_id' => $this->category->id,
                'event_type' => 'Client Meeting',
                'amount' => 920.00,
                'date' => '2026-12-08',
                'receipt_ids' => [$receipt->id],
                'use_profile_default' => false,
                'payout_method' => 'Visa',
                'report_file' => UploadedFile::fake()->create('report.pdf', 100, 'application/pdf'),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payout_account_number']);

        // Client-encrypted envelope succeeds, encrypts at rest, masks for employee/audit, exposes to Finance
        $envelope = $this->encryptClientEnvelope('4532-0011-2233-8899');
        $submitRes = $this->withHeaders($this->authHeaders($this->employee))
            ->post('/api/reimbursements', [
                'description' => 'Manual Visa Encrypted Claim',
                'expense_category_id' => $this->category->id,
                'event_type' => 'Client Meeting',
                'amount' => 920.00,
                'date' => '2026-12-08',
                'receipt_ids' => [$receipt->id],
                'use_profile_default' => false,
                'payout_method' => 'Visa',
                'payout_provider' => 'BPI Visa',
                'payout_account_encrypted_key' => $envelope['encryptedKey'],
                'payout_account_iv' => $envelope['iv'],
                'payout_account_ciphertext' => $envelope['ciphertext'],
                'report_file' => UploadedFile::fake()->create('report.pdf', 100, 'application/pdf'),
            ]);

        $submitRes->assertStatus(201)
            ->assertJsonPath('data.payout_method', 'Visa')
            ->assertJsonPath('data.payout_provider', 'BPI Visa')
            ->assertJsonPath('data.payout_account_last4', '8899')
            ->assertJsonMissingPath('data.payout_account_number')
            ->assertJsonMissingPath('data.payout_account_number_encrypted');

        $claimId = (int) $submitRes->json('data.id');

        // Raw DB column is encrypted at rest and never exposed in audit_logs
        $rawEncrypted = \Illuminate\Support\Facades\DB::table('reimbursements')
            ->where('id', $claimId)
            ->value('payout_account_number_encrypted');
        $this->assertNotEmpty($rawEncrypted);
        $this->assertNotSame('4532-0011-2233-8899', $rawEncrypted);

        $auditPayloads = \App\Modules\AuditLogs\Models\AuditLog::where('entity_type', 'reimbursement')
            ->where('entity_id', $claimId)
            ->get()
            ->map(fn ($log) => json_encode($log->after_state))
            ->implode("\n");
        $this->assertStringNotContainsString('4532-0011-2233-8899', $auditPayloads);
        $this->assertStringNotContainsString('payout_account_number_encrypted', $auditPayloads);

        // Employee view only sees masked last4
        $empShow = $this->withHeaders($this->authHeaders($this->employee))
            ->getJson("/api/reimbursements/{$claimId}")
            ->assertOk()
            ->assertJsonPath('payout_account_last4', '8899');
        $this->assertArrayNotHasKey('payout_account_number', $empShow->json());
        $this->assertArrayNotHasKey('payout_account_number_encrypted', $empShow->json());

        // Authorized Finance receives decrypted full account number on show and list
        $this->withHeaders($this->authHeaders($this->finance))
            ->getJson("/api/reimbursements/{$claimId}")
            ->assertOk()
            ->assertJsonPath('payout_account_last4', '8899')
            ->assertJsonPath('payout_account_number', '4532-0011-2233-8899');

        $financeList = $this->withHeaders($this->authHeaders($this->finance))
            ->getJson('/api/reimbursements')
            ->assertOk();
        $found = collect($financeList->json())->firstWhere('id', $claimId);
        $this->assertSame('4532-0011-2233-8899', $found['payout_account_number'] ?? null);
    }

    public function test_three_step_pre_grant_proof_verification_blocks_soft_flags_and_grants_atomically_on_pass(): void
    {
        Queue::fake();
        Storage::fake('supabase');
        Http::fake([
            '*/api/verify-password' => Http::response(['valid' => true], 200),
        ]);

        $receipt = $this->createReceiptFor($this->employee, 1293.49);
        $submitRes = $this->withHeaders($this->authHeaders($this->employee))
            ->post('/api/reimbursements', [
                'description' => 'Pre-Grant Manual Bank Claim',
                'expense_category_id' => $this->category->id,
                'event_type' => 'Client Meeting',
                'amount' => 1293.49,
                'date' => '2026-12-08',
                'receipt_ids' => [$receipt->id],
                'use_profile_default' => false,
                'payout_method' => 'Bank Transfer',
                'payout_provider' => 'UnionBank',
                'payout_account_number' => '1231231233123',
                'report_file' => UploadedFile::fake()->create('report.pdf', 100, 'application/pdf'),
            ])
            ->assertStatus(201);

        $claim = Reimbursement::findOrFail((int) $submitRes->json('data.id'));

        $this->withHeaders($this->authHeaders($this->finance))
            ->postJson("/api/reimbursements/{$claim->id}/approve", ['password' => 'password'])
            ->assertOk();
        $claim->refresh();

        // 1. Scanned PNG upload -> stays approved, no payout row yet
        $pngUpload = $this->withHeaders($this->authHeaders($this->finance))
            ->post("/api/reimbursements/{$claim->id}/payout/pre-grant-proof", [
                'proof' => UploadedFile::fake()->image('scanned-proof.png', 640, 480),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.proof.payout_id', null)
            ->assertJsonPath('data.proof.content_match_status', PayoutProof::MATCH_PENDING);

        $pendingProofId = (int) $pngUpload->json('data.proof.id');
        $this->assertSame('approved', $claim->fresh()->status);
        $this->assertFalse($claim->payout()->exists());
        Queue::assertPushed(DispatchPayoutProofToAiService::class);

        // 2. Soft-flagged AI callback (low confidence / masked name) -> strictly failed_hard, blocks grant
        config(['services.ai_service.api_key' => 'test-ai-key']);
        $this->withHeaders(['Authorization' => 'Bearer test-ai-key'])
            ->postJson("/api/reimbursements/payout-proofs/{$pendingProofId}/ocr-callback", [
                'status' => 'completed',
                'amount' => 1293.49,
                'reference_number' => 'UB-SOFT-001',
                'transfer_date' => now()->setTimezone('Asia/Manila')->format('Y-m-d H:i:s'),
                'recipient_name' => $this->employee->name,
                'account_last4' => '3123',
                'confidence' => 0.65,
            ])
            ->assertOk()
            ->assertJsonPath('data.content_match_status', PayoutProof::MATCH_FAILED_HARD);

        $this->withHeaders($this->authHeaders($this->finance))
            ->postJson("/api/reimbursements/{$claim->id}/grant", [
                'granted_by' => $this->finance->name,
                'payout_method' => 'Bank Transfer',
                'payout_proof_id' => $pendingProofId,
                'granter_signature' => 'data:image/png;base64,sig',
                'password' => 'password',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payout_proof_id']);

        $this->assertSame('approved', $claim->fresh()->status);
        $this->assertFalse($claim->payout()->exists());

        // 3. Valid matching native PDF passes pre-grant verification cleanly (still approved until Step 3)
        $validPdf = $this->buildNativePdf(
            $this->buildBankTransferPdfStream(
                ref: 'UB-PRE-2026-99',
                amount: 'PHP 1,293.49',
                recipient: $this->employee->name,
                last4: '3123',
                date: now()->setTimezone('Asia/Manila')->format('M j, Y')
            )
        );

        $pdfUpload = $this->withHeaders($this->authHeaders($this->finance))
            ->post("/api/reimbursements/{$claim->id}/payout/pre-grant-proof", [
                'proof' => UploadedFile::fake()->createWithContent('transfer.pdf', $validPdf),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.proof.payout_id', null)
            ->assertJsonPath('data.proof.content_match_status', PayoutProof::MATCH_PASSED)
            ->assertJsonPath('data.proof.reference_number', 'UB-PRE-2026-99');

        $passedProofId = (int) $pdfUpload->json('data.proof.id');
        $this->assertSame('approved', $claim->fresh()->status);

        // 4. Step 3 Sign & Grant links passed proof atomically and schedules masking job
        $grantRes = $this->withHeaders($this->authHeaders($this->finance))
            ->postJson("/api/reimbursements/{$claim->id}/grant", [
                'granted_by' => $this->finance->name,
                'payout_method' => 'Bank Transfer',
                'payout_proof_id' => $passedProofId,
                'granter_signature' => 'data:image/png;base64,sig',
                'password' => 'password',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'granted')
            ->assertJsonPath('data.payout.status', Payout::STATUS_VERIFYING)
            ->assertJsonPath('data.payout.reference_number', 'UB-PRE-2026-99');

        $payoutId = (int) $grantRes->json('data.payout.id');
        $this->assertSame($payoutId, (int) PayoutProof::findOrFail($passedProofId)->payout_id);
        Queue::assertPushed(GenerateMaskedProofJob::class, fn ($job) => $job->proofId === $passedProofId);
    }
}
