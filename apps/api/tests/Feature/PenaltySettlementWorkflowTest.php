<?php

namespace Tests\Feature;

use App\Modules\AuditLogs\Models\AuditLog;
use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\Liquidations\Models\PenaltyRecord;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Penalties\Jobs\DispatchPenaltyProofToAiService;
use App\Modules\Penalties\Models\CompanyPaymentAccount;
use App\Modules\Penalties\Models\PenaltyPayment;
use App\Modules\Penalties\Models\PenaltySettlement;
use App\Modules\Reimbursements\Models\ExpenseCategory;
use App\Modules\Reimbursements\Models\Receipt;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Shared\Services\PenaltyPaymentService;
use App\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PenaltySettlementWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;
    private User $finance;
    private string $aiApiKey = 'test-ai-key-penalty';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('supabase');
        config([
            'services.ai_service.api_key' => $this->aiApiKey,
            'services.ai_service.url' => 'http://ocr-pipeline.test',
            'services.ai_service.callback_base_url' => 'http://serms.test',
            'services.capstone_auth.url' => 'http://auth.test',
            'filesystems.disks.supabase.url' => 'http://storage.test/supabase',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00:00', 'Asia/Manila'));

        $this->employee = User::create([
            'auth_id' => 701,
            'name' => 'Juan Employee',
            'email' => 'juan.settlement@sbsi.com',
            'role' => 'employee',
            'grade' => 'L2',
            'department' => 'Operations',
        ]);

        $this->finance = User::create([
            'auth_id' => 702,
            'name' => 'Elena Finance',
            'email' => 'elena.settlement@sbsi.com',
            'role' => 'admin',
            'grade' => 'L4',
            'department' => 'accounting',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function authHeaders(User $user): array
    {
        $token = $this->generateMockToken([
            'email' => $user->email,
            'role' => $user->role,
            'department' => $user->department,
            'first_name' => explode(' ', $user->name)[0],
            'last_name' => explode(' ', $user->name)[1] ?? 'User',
        ]);

        return [
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
        ];
    }

    private function createOverdueAdvanceWithPenalties(User $owner, int $days = 3): CashAdvance
    {
        $advance = CashAdvance::create([
            'user_id' => $owner->id,
            'purpose' => 'Field Diagnostics Travel',
            'amount' => 5000.00,
            'outstanding_balance' => 5000.00 + ($days * 50.00),
            'expected_disbursement_date' => '2026-11-10',
            // Exactly $days past the 7-day grace period at the frozen test-now,
            // so a penalty sync accrues nothing beyond the seeded rows.
            'expected_liquidation_date' => Carbon::now()->subDays(7 + $days)->toDateString(),
            'status' => 'overdue',
        ]);

        for ($d = 1; $d <= $days; $d++) {
            PenaltyRecord::create([
                'cash_advance_id' => $advance->id,
                'days_overdue' => $d,
                'penalty_amount' => 50.00,
            ]);
        }

        return $advance;
    }

    private function createOverdueAdvanceWithoutPenalties(User $owner): CashAdvance
    {
        // Past the 7-day grace period relative to the frozen test-now (2026-12-09),
        // but PenaltySyncService has not run yet, so no penalty rows exist.
        return CashAdvance::create([
            'user_id' => $owner->id,
            'purpose' => 'Unsynced Overdue Field Work',
            'amount' => 5000.00,
            'outstanding_balance' => 5000.00,
            'expected_disbursement_date' => '2026-11-10',
            'expected_liquidation_date' => '2026-11-20',
            'status' => 'signed',
        ]);
    }

    private function makeCleanPng(string $label = 'clean'): UploadedFile
    {
        $img = imagecreatetruecolor(24, 24);
        $bg = imagecolorallocate($img, 245, 245, 245);
        $fg = imagecolorallocate($img, 20, 40, 80);
        imagefill($img, 0, 0, $bg);
        imagestring($img, 1, 2, 2, $label, $fg);
        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return UploadedFile::fake()->createWithContent("{$label}.png", $bytes);
    }

    private function makeTamperedPng(): UploadedFile
    {
        $img = imagecreatetruecolor(16, 16);
        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        $chunkData = "Software\0Adobe Photoshop CC";
        $chunk = pack('N', strlen($chunkData)) . 'tEXt' . $chunkData . pack('N', crc32('tEXt' . $chunkData));
        $iendPos = strpos($bytes, 'IEND') - 4;
        $tampered = substr($bytes, 0, $iendPos) . $chunk . substr($bytes, $iendPos);

        return UploadedFile::fake()->createWithContent('edited.png', $tampered);
    }

    private function makeNativePdf(string $textBody): UploadedFile
    {
        $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $textBody);
        $stream = "BT /F1 12 Tf 72 720 Td ({$escaped}) Tj ET";
        $pdf = "%PDF-1.4\n"
            . "1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n"
            . "2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj\n"
            . "3 0 obj << /Type /Page /Parent 2 0 R /Contents 4 0 R >> endobj\n"
            . "4 0 obj << /Length " . strlen($stream) . " >>\nstream\n{$stream}\nendstream\nendobj\n"
            . "xref\n0 5\n0000000000 65535 f \n"
            . "trailer << /Root 1 0 R /Size 5 >>\nstartxref\n0\n%%EOF\n";

        return UploadedFile::fake()->createWithContent('bank-receipt.pdf', $pdf);
    }

    public function test_employee_me_returns_4_metrics_and_monetary_hold_blocks_only_cash_advances(): void
    {
        $advance = $this->createOverdueAdvanceWithPenalties($this->employee, 3); // PHP 150.00

        $meRes = $this->getJson('/api/penalties/me', $this->authHeaders($this->employee));
        $meRes->assertOk()
            ->assertJsonPath('data.has_monetary_hold', true)
            ->assertJsonPath('data.is_cash_advance_blocked', true)
            ->assertJsonPath('data.is_penalized', false)
            ->assertJsonPath('data.overdue_monetary_penalties.accrued_total', 150)
            ->assertJsonPath('data.overdue_monetary_penalties.paid_total', 0)
            ->assertJsonPath('data.overdue_monetary_penalties.unpaid_total', 150)
            ->assertJsonPath('data.overdue_monetary_penalties.overdue_requests_count', 1)
            ->assertJsonPath('data.overdue_monetary_penalties.overdue_requests.0.cash_advance_id', $advance->id)
            ->assertJsonPath('data.overdue_monetary_penalties.overdue_requests.0.settlement_status', 'unsettled');

        $this->assertGreaterThanOrEqual(4, count($meRes->json('data.payment_channels')));

        // New Cash Advance is blocked immediately with 403 MONETARY_PENALTY_HOLD_ACTIVE
        $caRes = $this->post('/api/cash-advances', [
            'purpose' => 'Another Trip',
            'amount' => 1000,
            'expected_disbursement_date' => '2026-12-10',
            'expected_liquidation_date' => '2026-12-20',
            'payout_method' => 'Bank Transfer',
            'payout_provider' => 'BDO',
            'payout_account_number' => '1234567890',
            'documents' => [UploadedFile::fake()->create('budget.pdf', 100, 'application/pdf')],
        ], $this->authHeaders($this->employee));

        $caRes->assertStatus(403)
            ->assertJsonPath('code', 'MONETARY_PENALTY_HOLD_ACTIVE');

        // Reimbursements remain open so employee can still use automatic offset
        $cat = ExpenseCategory::create(['name' => 'Travel', 'code' => 'TRV']);
        $receipt = Receipt::create([
            'uploaded_by' => $this->employee->id,
            'file_path' => 'receipts/test-open.jpg',
            'file_hash' => hash('sha256', 'open-rmb'),
            'file_type' => 'image/jpeg',
            'vendor_name' => 'Shell',
            'receipt_date' => '2026-12-08',
            'total_amount' => 400,
            'currency' => 'PHP',
            'converted_php_amount' => 400,
            'status' => 'processed',
            'is_draft' => true,
        ]);

        $rmbRes = $this->post('/api/reimbursements', [
            'amount' => 400,
            'description' => 'Fuel reimbursement',
            'event_type' => 'Travel',
            'date' => '2026-12-08',
            'expense_category_id' => $cat->id,
            'receipt_ids' => [$receipt->id],
            'report_file' => UploadedFile::fake()->create('report.pdf', 100, 'application/pdf'),
            'payout_method' => 'Card',
            'payout_provider' => 'Visa',
            'payout_account_number' => '4111222233334444',
        ], $this->authHeaders($this->employee));

        $rmbRes->assertStatus(201);
    }

    public function test_cash_advance_request_syncs_penalties_and_blocks_before_nightly_job(): void
    {
        $advance = $this->createOverdueAdvanceWithoutPenalties($this->employee);
        $this->assertSame(0, PenaltyRecord::where('cash_advance_id', $advance->id)->count());

        $caRes = $this->post('/api/cash-advances', [
            'purpose' => 'Another Trip',
            'amount' => 1000,
            'expected_disbursement_date' => '2026-12-10',
            'expected_liquidation_date' => '2026-12-20',
            'payout_method' => 'Bank Transfer',
            'payout_provider' => 'BDO',
            'payout_account_number' => '1234567890',
            'documents' => [UploadedFile::fake()->create('budget.pdf', 100, 'application/pdf')],
        ], $this->authHeaders($this->employee));

        $caRes->assertStatus(403)
            ->assertJsonPath('code', 'MONETARY_PENALTY_HOLD_ACTIVE');
        $this->assertGreaterThan(0, PenaltyRecord::where('cash_advance_id', $advance->id)->count());
    }

    public function test_employee_me_reports_monetary_hold_for_unsynced_overdue_advance(): void
    {
        $this->createOverdueAdvanceWithoutPenalties($this->employee);

        $this->getJson('/api/penalties/me', $this->authHeaders($this->employee))
            ->assertOk()
            ->assertJsonPath('data.has_monetary_hold', true)
            ->assertJsonPath('data.is_cash_advance_blocked', true);
    }

    public function test_upload_blocks_tampered_partial_and_duplicate_proofs(): void
    {
        $advance = $this->createOverdueAdvanceWithPenalties($this->employee, 4); // PHP 200.00
        $maya = CompanyPaymentAccount::where('channel_type', 'maya')->firstOrFail();

        // 1. Partial payment rejected (422)
        $partialRes = $this->post('/api/penalties/settlements', [
            'cash_advance_id' => $advance->id,
            'company_payment_account_id' => $maya->id,
            'payment_method' => 'maya',
            'amount_paid' => 100.00,
            'payment_date' => '2026-12-09',
            'reference_number' => 'MAYA-REF-100',
            'proof' => $this->makeCleanPng('partial'),
        ], $this->authHeaders($this->employee));
        $partialRes->assertStatus(422);

        // 2. Tampered Photoshop image rejected (422)
        $tamperRes = $this->post('/api/penalties/settlements', [
            'cash_advance_id' => $advance->id,
            'company_payment_account_id' => $maya->id,
            'payment_method' => 'maya',
            'amount_paid' => 200.00,
            'payment_date' => '2026-12-09',
            'reference_number' => 'MAYA-REF-200',
            'proof' => $this->makeTamperedPng(),
        ], $this->authHeaders($this->employee));
        $tamperRes->assertStatus(422);

        // 3. Clean proof succeeds and queues OCR
        Queue::fake();
        $cleanFile = $this->makeCleanPng('valid-200');
        $cleanRes = $this->post('/api/penalties/settlements', [
            'cash_advance_id' => $advance->id,
            'company_payment_account_id' => $maya->id,
            'payment_method' => 'maya',
            'amount_paid' => 200.00,
            'payment_date' => '2026-12-09',
            'reference_number' => 'MAYA-REF-200',
            'proof' => $cleanFile,
        ], $this->authHeaders($this->employee));
        $cleanRes->assertStatus(201)
            ->assertJsonPath('data.status', 'pending_verification')
            ->assertJsonPath('data.content_match_status', 'pending');

        Queue::assertPushed(DispatchPenaltyProofToAiService::class);

        // 4. Duplicate reference or duplicate file hash on another overdue CA returns 409
        $advance2 = $this->createOverdueAdvanceWithPenalties($this->employee, 2); // PHP 100.00
        $dupRefRes = $this->post('/api/penalties/settlements', [
            'cash_advance_id' => $advance2->id,
            'company_payment_account_id' => $maya->id,
            'payment_method' => 'maya',
            'amount_paid' => 100.00,
            'payment_date' => '2026-12-09',
            'reference_number' => 'MAYA-REF-200',
            'proof' => $this->makeCleanPng('different-file'),
        ], $this->authHeaders($this->employee));
        $dupRefRes->assertStatus(409);

        $dupHashRes = $this->post('/api/penalties/settlements', [
            'cash_advance_id' => $advance2->id,
            'company_payment_account_id' => $maya->id,
            'payment_method' => 'maya',
            'amount_paid' => 100.00,
            'payment_date' => '2026-12-09',
            'reference_number' => 'MAYA-REF-201',
            'proof' => $cleanFile,
        ], $this->authHeaders($this->employee));
        $dupHashRes->assertStatus(409);
    }

    public function test_ocr_callback_flags_low_confidence_and_finance_verify_lifts_hold(): void
    {
        Queue::fake();
        Http::fake([
            'http://auth.test/api/verify-password' => Http::sequence()
                ->push(['message' => 'Invalid password'], 422)
                ->push(['valid' => true], 200),
        ]);

        $advance = $this->createOverdueAdvanceWithPenalties($this->employee, 2); // PHP 100.00
        $gcash = CompanyPaymentAccount::where('channel_type', 'gcash')->firstOrFail();

        $submitRes = $this->post('/api/penalties/settlements', [
            'cash_advance_id' => $advance->id,
            'company_payment_account_id' => $gcash->id,
            'payment_method' => 'gcash',
            'amount_paid' => 100.00,
            'payment_date' => '2026-12-09',
            'reference_number' => 'GCASH-778899',
            'proof' => $this->makeCleanPng('gcash-100'),
        ], $this->authHeaders($this->employee));

        $submitRes->assertStatus(201);
        $settlementId = (int) $submitRes->json('data.id');

        // Async OCR callback with <80% confidence flags for manual review (never auto-approves)
        $cbRes = $this->postJson(
            "/api/penalties/settlement-proofs/{$settlementId}/ocr-callback",
            [
                'proof_id' => $settlementId,
                'amount' => 100.00,
                'reference_number' => 'GCASH-778899',
                'transfer_date' => '2026-12-09',
                'recipient_name' => 'Science Biotech Specialties Inc.',
                'account_last4' => substr($gcash->account_number, -4),
                'confidence' => 0.72,
            ],
            ['Authorization' => 'Bearer ' . $this->aiApiKey]
        );
        $cbRes->assertOk()
            ->assertJsonPath('data.content_match_status', 'flagged')
            ->assertJsonPath('data.extracted_fields.low_confidence', true);

        $this->assertSame('pending_verification', PenaltySettlement::findOrFail($settlementId)->status);

        // Self-verification blocked (403)
        $this->postJson("/api/penalties/admin/settlements/{$settlementId}/verify", [
            'password' => 'secret',
        ], $this->authHeaders($this->employee))->assertStatus(403);

        // Wrong password blocked (422)
        $this->postJson("/api/penalties/admin/settlements/{$settlementId}/verify", [
            'password' => 'wrong-pass',
        ], $this->authHeaders($this->finance))->assertStatus(422);

        // Valid Finance verification records payment, reduces balance, logs audit, and lifts CA hold
        $verifyRes = $this->postJson("/api/penalties/admin/settlements/{$settlementId}/verify", [
            'password' => 'correct-pass',
        ], $this->authHeaders($this->finance));

        $verifyRes->assertOk()
            ->assertJsonPath('data.status', 'verified');

        $this->assertDatabaseHas('penalty_payments', [
            'cash_advance_id' => $advance->id,
            'penalty_settlement_id' => $settlementId,
            'payment_method' => 'gcash',
            'reference_number' => 'GCASH-778899',
            'amount' => 100.00,
        ]);

        $this->assertSame(5000.00, (float) $advance->fresh()->outstanding_balance);
        $this->assertTrue(
            AuditLog::where('action_type', 'PENALTY_SETTLEMENT_VERIFIED')
                ->where('entity_id', $settlementId)
                ->exists()
        );
        $this->assertTrue(
            Notification::where('user_id', $this->employee->id)
                ->where('type', 'penalty_settlement_verified')
                ->exists()
        );

        // Hold is now lifted -> new Cash Advance succeeds
        $this->post('/api/cash-advances', [
            'purpose' => 'Post-Settlement Trip',
            'amount' => 1500,
            'expected_disbursement_date' => '2026-12-10',
            'expected_liquidation_date' => '2026-12-20',
            'payout_method' => 'Bank Transfer',
            'payout_provider' => 'BDO',
            'payout_account_number' => '1234567890',
            'documents' => [UploadedFile::fake()->create('budget2.pdf', 100, 'application/pdf')],
        ], $this->authHeaders($this->employee))->assertStatus(201);
    }

    public function test_finance_rejection_notifies_employee_and_allows_reupload(): void
    {
        $advance = $this->createOverdueAdvanceWithPenalties($this->employee, 2); // PHP 100.00
        $bdo = CompanyPaymentAccount::where('provider_name', 'BDO')->firstOrFail();

        $nativePdf = $this->makeNativePdf(
            "Payment Receipt Amount: PHP 100.00 Reference Number: BDO-REF-001 Date: Dec 9, 2026 To: Science Biotech Specialties Inc. ****7890"
        );

        $firstRes = $this->post('/api/penalties/settlements', [
            'cash_advance_id' => $advance->id,
            'company_payment_account_id' => $bdo->id,
            'payment_method' => 'bank_transfer',
            'amount_paid' => 100.00,
            'payment_date' => '2026-12-09',
            'reference_number' => 'BDO-REF-001',
            'proof' => $nativePdf,
        ], $this->authHeaders($this->employee));

        $firstRes->assertStatus(201)
            ->assertJsonPath('data.content_match_status', 'matched');
        $firstId = (int) $firstRes->json('data.id');

        // Reject with too-short reason fails (422)
        $this->postJson("/api/penalties/admin/settlements/{$firstId}/reject", [
            'reason' => 'blurry',
        ], $this->authHeaders($this->finance))->assertStatus(422);

        // Reject with valid reason succeeds and frees employee to re-upload
        $this->postJson("/api/penalties/admin/settlements/{$firstId}/reject", [
            'reason' => 'Uploaded screenshot is cut off and missing bank validation stamp.',
        ], $this->authHeaders($this->finance))
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected');

        $this->assertTrue(
            Notification::where('user_id', $this->employee->id)
                ->where('type', 'penalty_settlement_rejected')
                ->exists()
        );

        // Re-upload succeeds cleanly
        Queue::fake();
        $reuploadRes = $this->post('/api/penalties/settlements', [
            'cash_advance_id' => $advance->id,
            'company_payment_account_id' => $bdo->id,
            'payment_method' => 'bank_transfer',
            'amount_paid' => 100.00,
            'payment_date' => '2026-12-09',
            'reference_number' => 'BDO-REF-002',
            'proof' => $this->makeCleanPng('reupload-clear'),
        ], $this->authHeaders($this->employee));

        $reuploadRes->assertStatus(201)
            ->assertJsonPath('data.status', 'pending_verification');
    }

    public function test_verify_blocks_double_payment_if_reimbursement_auto_offset_cleared_balance(): void
    {
        Queue::fake();
        Http::fake(['http://auth.test/api/verify-password' => Http::response(['valid' => true], 200)]);

        $advance = $this->createOverdueAdvanceWithPenalties($this->employee, 2); // PHP 100.00
        $maya = CompanyPaymentAccount::where('channel_type', 'maya')->firstOrFail();

        $res = $this->post('/api/penalties/settlements', [
            'cash_advance_id' => $advance->id,
            'company_payment_account_id' => $maya->id,
            'payment_method' => 'maya',
            'amount_paid' => 100.00,
            'payment_date' => '2026-12-09',
            'reference_number' => 'MAYA-RACE-01',
            'proof' => $this->makeCleanPng('race'),
        ], $this->authHeaders($this->employee));
        $settlementId = (int) $res->json('data.id');

        // Simulate reimbursement auto-offset settling the same advance while settlement is pending
        $rmb = Reimbursement::create([
            'user_id' => $this->employee->id,
            'amount' => 500.00,
            'description' => 'Auto offset',
            'date' => '2026-12-09',
            'status' => 'granted',
        ]);
        app(PenaltyPaymentService::class)->settleViaReimbursement($rmb, $this->finance, '127.0.0.1');

        // Finance verification now returns 409 Conflict instead of double-recording payment
        $this->postJson("/api/penalties/admin/settlements/{$settlementId}/verify", [
            'password' => 'correct-pass',
        ], $this->authHeaders($this->finance))->assertStatus(409);

        $this->assertSame(1, PenaltyPayment::where('cash_advance_id', $advance->id)->count());
    }

    public function test_admin_can_manage_company_payment_accounts_and_employee_is_forbidden(): void
    {
        $this->postJson('/api/penalties/admin/payment-channels', [
            'channel_type' => 'bank_transfer',
            'provider_name' => 'UnionBank',
            'account_name' => 'SBSI Corp',
            'account_number' => '109988776655',
        ], $this->authHeaders($this->employee))->assertStatus(403);

        $createRes = $this->postJson('/api/penalties/admin/payment-channels', [
            'channel_type' => 'bank_transfer',
            'provider_name' => 'UnionBank',
            'account_name' => 'SBSI Corp',
            'account_number' => '109988776655',
        ], $this->authHeaders($this->finance));

        $createRes->assertStatus(201)
            ->assertJsonPath('data.provider_name', 'UnionBank');

        $channelId = (int) $createRes->json('data.id');

        $this->patchJson("/api/penalties/admin/payment-channels/{$channelId}", [
            'channel_type' => 'bank_transfer',
            'provider_name' => 'UnionBank',
            'account_name' => 'Science Biotech Specialties Inc.',
            'account_number' => '109988776699',
            'is_active' => true,
        ], $this->authHeaders($this->finance))
            ->assertOk()
            ->assertJsonPath('data.account_number', '109988776699');
    }

    public function test_extract_proof_draft_auto_extracts_reference_and_submits_to_pending_verification(): void
    {
        $advance = $this->createOverdueAdvanceWithPenalties($this->employee, 3); // PHP 150.00
        $bpi = CompanyPaymentAccount::where('provider_name', 'BPI')->firstOrFail();

        // 1. Native PDF extract-proof synchronously extracts reference_number into draft
        $pdf = $this->makeNativePdf(
            "BPI Transfer Receipt Amount: PHP 150.00 Reference Number: BPI-AUTO-7788 Date: Dec 8, 2026 To: Science Biotech Specialties Inc. ****4567"
        );

        $extractRes = $this->post('/api/penalties/settlements/extract-proof', [
            'cash_advance_id' => $advance->id,
            'company_payment_account_id' => $bpi->id,
            'payment_method' => 'bank_transfer',
            'amount_paid' => 150.00,
            'proof' => $pdf,
        ], $this->authHeaders($this->employee));

        $extractRes->assertStatus(201)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.content_match_status', 'extracted')
            ->assertJsonPath('data.reference_number', 'BPI-AUTO-7788')
            ->assertJsonPath('data.extracted_fields_json.reference_number', 'BPI-AUTO-7788');

        $draftId = (int) $extractRes->json('data.id');

        // Draft must not appear in Admin verification queue yet
        $this->getJson('/api/penalties/admin/settlements', $this->authHeaders($this->finance))
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // 2. Finalize draft -> transitions to pending_verification and appears in Admin queue
        $submitRes = $this->postJson("/api/penalties/settlements/{$draftId}/submit", [
            'amount_paid' => 150.00,
            'payment_date' => '2026-12-08',
            'reference_number' => 'BPI-AUTO-7788',
        ], $this->authHeaders($this->employee));

        $submitRes->assertOk()
            ->assertJsonPath('data.status', 'pending_verification')
            ->assertJsonPath('data.content_match_status', 'matched');

        $this->getJson('/api/penalties/admin/settlements', $this->authHeaders($this->finance))
            ->assertOk()
            ->assertJsonCount(1, 'data');

        // 3. Async image extract-proof -> OCR callback using invoice_number populates draft
        Queue::fake();
        $advance2 = $this->createOverdueAdvanceWithPenalties($this->employee, 2); // PHP 100.00
        $maya = CompanyPaymentAccount::where('channel_type', 'maya')->firstOrFail();

        $imgExtractRes = $this->post('/api/penalties/settlements/extract-proof', [
            'cash_advance_id' => $advance2->id,
            'company_payment_account_id' => $maya->id,
            'payment_method' => 'maya',
            'amount_paid' => 100.00,
            'proof' => $this->makeCleanPng('maya-ocr-draft'),
        ], $this->authHeaders($this->employee));

        $imgExtractRes->assertStatus(201)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.content_match_status', 'pending');

        $draft2Id = (int) $imgExtractRes->json('data.id');

        $this->postJson(
            "/api/penalties/settlement-proofs/{$draft2Id}/ocr-callback",
            [
                'proof_id' => $draft2Id,
                'total_amount' => 100.00,
                'invoice_number' => 'MAYA-OCR-9911',
                'transaction_date' => '2026-12-09',
                'vendor_name' => 'Science Biotech Specialties Inc.',
                'ocr_confidence_score' => 0.91,
            ],
            ['Authorization' => 'Bearer ' . $this->aiApiKey]
        )->assertOk()
            ->assertJsonPath('data.content_match_status', 'extracted')
            ->assertJsonPath('data.extracted_fields.reference_number', 'MAYA-OCR-9911');

        $this->getJson("/api/penalties/settlements/{$draft2Id}", $this->authHeaders($this->employee))
            ->assertOk()
            ->assertJsonPath('data.extracted_fields_json.reference_number', 'MAYA-OCR-9911');
    }

    public function test_image_extract_proof_dispatches_ocr_on_configured_ocr_queue_connection(): void
    {
        // Default queue is `database` (needs a worker); OCR dispatch must honor
        // AI_SERVICE_OCR_QUEUE_CONNECTION=sync like receipt OCR does, otherwise the
        // job sits pending forever in deployments without a queue worker.
        config([
            'queue.default' => 'database',
            'services.ai_service.ocr_queue_connection' => 'sync',
        ]);
        Queue::fake();

        $advance = $this->createOverdueAdvanceWithPenalties($this->employee, 2); // PHP 100.00
        $maya = CompanyPaymentAccount::where('channel_type', 'maya')->firstOrFail();

        $this->post('/api/penalties/settlements/extract-proof', [
            'cash_advance_id' => $advance->id,
            'company_payment_account_id' => $maya->id,
            'payment_method' => 'maya',
            'amount_paid' => 100.00,
            'proof' => $this->makeCleanPng('ocr-connection-sync'),
        ], $this->authHeaders($this->employee))
            ->assertStatus(201)
            ->assertJsonPath('data.content_match_status', 'pending');

        Queue::assertPushed(
            DispatchPenaltyProofToAiService::class,
            fn (DispatchPenaltyProofToAiService $job) => $job->connection === 'sync'
        );
    }
}
