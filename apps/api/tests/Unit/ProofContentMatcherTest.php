<?php

namespace Tests\Unit;

use App\Modules\Reimbursements\Models\Payout;
use App\Modules\Reimbursements\Models\PayoutProof;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Reimbursements\Services\PdfTextExtractor;
use App\Modules\Reimbursements\Services\ProofContentMatcher;
use Carbon\Carbon;
use Tests\TestCase;

class ProofContentMatcherTest extends TestCase
{
    private PdfTextExtractor $extractor;
    private ProofContentMatcher $matcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->extractor = new PdfTextExtractor();
        $this->matcher = new ProofContentMatcher();
    }

    private function makeClaim(array $reimbursementOverrides = [], array $payoutOverrides = []): array
    {
        $approvedAt = Carbon::parse('2026-12-09 09:00:00', 'Asia/Manila')->utc();

        $reimbursement = new Reimbursement(array_merge([
            'user_id' => 1,
            'amount' => 1500.00,
            'penalty_deduction_amount' => 0.00,
            'net_payout_amount' => 1500.00,
            'status' => 'approved',
            'approved_at' => $approvedAt,
            'payout_channel_type' => 'bank',
            'payout_provider' => 'BPI',
            'payout_account_name' => 'Juan Dela Cruz',
            'payout_account_last4' => '1234',
        ], $reimbursementOverrides));

        $payout = new Payout(array_merge([
            'reimbursement_id' => 1,
            'amount' => 1500.00,
            'gross_amount' => 1500.00,
            'penalty_deduction_amount' => 0.00,
            'approved_at' => $approvedAt,
            'status' => Payout::STATUS_PENDING_PROOF,
        ], $payoutOverrides));

        return [$reimbursement, $payout];
    }

    private function buildCompressedPdf(string $contentStream): string
    {
        $compressed = gzcompress($contentStream);

        return "%PDF-1.4\n"
            . "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
            . "2 0 obj\n<< /Type /Pages /Count 1 /Kids [3 0 R] >>\nendobj\n"
            . "3 0 obj\n<< /Type /Page /Parent 2 0 R /Contents 4 0 R >>\nendobj\n"
            . "4 0 obj\n<< /Filter /FlateDecode /Length " . strlen($compressed) . " >>\n"
            . "stream\n{$compressed}\nendstream\nendobj\n"
            . "%%EOF\n";
    }

    public function test_pdf_text_extractor_decompresses_streams_and_parses_ph_bank_fields(): void
    {
        $stream = "BT\n"
            . "/F1 10 Tf 50 700 Td (InstaPay Fund Transfer Receipt) Tj\n"
            . "0 -20 Td (From Account: SBSI Corp ****9999) Tj\n"
            . "0 -20 Td [(To: Juan ) -15 (Dela Cruz) -250 (****1234)] TJ\n"
            . "0 -20 Td (Amount: PHP 1,485.00) Tj\n"
            . "0 -20 Td (Convenience Fee: PHP 15.00) Tj\n"
            . "0 -20 Td (Reference No.: INSTA-20261209-7788) Tj\n"
            . "0 -20 Td (Date: Dec 9, 2026) Tj\n"
            . "ET";

        $pdf = $this->buildCompressedPdf($stream);
        $text = $this->extractor->extractText($pdf);

        $this->assertNotNull($text);
        $fields = $this->extractor->parseFields($text);

        $this->assertSame(1485.00, $fields['amount']);
        $this->assertSame(15.00, $fields['transfer_fee']);
        $this->assertSame('2026-12-09', $fields['transfer_date']);
        $this->assertSame('INSTA-20261209-7788', $fields['reference_number']);
        $this->assertSame('Juan Dela Cruz', $fields['recipient_name']);
        $this->assertSame('1234', $fields['account_last4']);
        $this->assertGreaterThanOrEqual(0.80, $fields['confidence']);
    }

    public function test_pdf_text_extractor_returns_null_for_scanned_or_malformed_pdf(): void
    {
        $scannedPdf = $this->buildCompressedPdf("BT /F1 10 Tf (OK) Tj ET");
        $this->assertNull($this->extractor->extractText($scannedPdf));

        $malformedPdf = "%PDF-1.4\n1 0 obj\n<< /Filter /FlateDecode >>\nstream\n\x00\xFFnot-valid-zlib\nendstream\nendobj\n%%EOF";
        $this->assertNull($this->extractor->extractText($malformedPdf));

        $this->assertNull($this->extractor->extractText('not a pdf binary'));
    }

    public function test_exact_net_payout_unique_ref_valid_date_and_matching_recipient_passes(): void
    {
        [$reimbursement, $payout] = $this->makeClaim();

        $result = $this->matcher->match([
            'amount' => 1500.00,
            'transfer_fee' => null,
            'transfer_date' => '2026-12-09',
            'reference_number' => 'BPI-20261209-1001',
            'recipient_name' => 'Juan Dela Cruz',
            'account_last4' => '1234',
            'confidence' => 0.98,
        ], $payout, $reimbursement, false);

        $this->assertSame(PayoutProof::MATCH_PASSED, $result['status']);
        $this->assertSame([], $result['hard_errors']);
        $this->assertSame([], $result['soft_flags']);
    }

    public function test_net_payout_minus_valid_transfer_fee_passes(): void
    {
        [$reimbursement, $payout] = $this->makeClaim();

        $result = $this->matcher->match([
            'amount' => 1485.00,
            'transfer_fee' => 15.00,
            'transfer_date' => '2026-12-09 10:30:00',
            'reference_number' => 'GCASH-88990011',
            'recipient_name' => 'DELA CRUZ, JUAN',
            'account_last4' => '1234',
            'confidence' => 0.95,
        ], $payout, $reimbursement, false);

        $this->assertSame(PayoutProof::MATCH_PASSED, $result['status']);
        $this->assertSame([], $result['hard_errors']);
        $this->assertSame([], $result['soft_flags']);
    }

    public function test_wrong_amount_or_excessive_fee_fails_hard(): void
    {
        [$reimbursement, $payout] = $this->makeClaim();

        $wrongAmount = $this->matcher->match([
            'amount' => 1400.00,
            'transfer_fee' => 15.00,
            'transfer_date' => '2026-12-09',
            'reference_number' => 'REF-WRONG-AMT',
            'recipient_name' => 'Juan Dela Cruz',
            'account_last4' => '1234',
            'confidence' => 0.99,
        ], $payout, $reimbursement, false);

        $this->assertSame(PayoutProof::MATCH_FAILED_HARD, $wrongAmount['status']);
        $this->assertNotEmpty($wrongAmount['hard_errors']);

        $excessiveFee = $this->matcher->match([
            'amount' => 1425.00,
            'transfer_fee' => 75.00,
            'transfer_date' => '2026-12-09',
            'reference_number' => 'REF-HIGH-FEE',
            'recipient_name' => 'Juan Dela Cruz',
            'account_last4' => '1234',
            'confidence' => 0.99,
        ], $payout, $reimbursement, false);

        $this->assertSame(PayoutProof::MATCH_FAILED_HARD, $excessiveFee['status']);
        $this->assertNotEmpty($excessiveFee['hard_errors']);
    }

    public function test_duplicate_reference_number_fails_hard(): void
    {
        [$reimbursement, $payout] = $this->makeClaim();

        $result = $this->matcher->match([
            'amount' => 1500.00,
            'transfer_fee' => null,
            'transfer_date' => '2026-12-09',
            'reference_number' => 'REF-DUP-0001',
            'recipient_name' => 'Juan Dela Cruz',
            'account_last4' => '1234',
            'confidence' => 0.99,
        ], $payout, $reimbursement, true);

        $this->assertSame(PayoutProof::MATCH_FAILED_HARD, $result['status']);
        $this->assertNotEmpty($result['hard_errors']);
    }

    public function test_transfer_date_before_reimbursement_approved_at_or_in_future_fails_hard(): void
    {
        [$reimbursement, $payout] = $this->makeClaim();

        $beforeApproval = $this->matcher->match([
            'amount' => 1500.00,
            'transfer_fee' => null,
            'transfer_date' => '2026-12-08',
            'reference_number' => 'REF-EARLY-DATE',
            'recipient_name' => 'Juan Dela Cruz',
            'account_last4' => '1234',
            'confidence' => 0.99,
        ], $payout, $reimbursement, false);

        $this->assertSame(PayoutProof::MATCH_FAILED_HARD, $beforeApproval['status']);
        $this->assertNotEmpty($beforeApproval['hard_errors']);

        $futureDate = $this->matcher->match([
            'amount' => 1500.00,
            'transfer_fee' => null,
            'transfer_date' => now()->addDays(3)->format('Y-m-d'),
            'reference_number' => 'REF-FUTURE-DATE',
            'recipient_name' => 'Juan Dela Cruz',
            'account_last4' => '1234',
            'confidence' => 0.99,
        ], $payout, $reimbursement, false);

        $this->assertSame(PayoutProof::MATCH_FAILED_HARD, $futureDate['status']);
        $this->assertNotEmpty($futureDate['hard_errors']);
    }

    public function test_recipient_name_is_not_checked_but_missing_last4_triggers_needs_override(): void
    {
        [$reimbursement, $payout] = $this->makeClaim();

        $maskedNameResult = $this->matcher->match([
            'amount' => 1500.00,
            'transfer_fee' => null,
            'transfer_date' => '2026-12-09',
            'reference_number' => 'REF-MASKED-NAME',
            'recipient_name' => 'J*** D***',
            'account_last4' => '1234',
            'confidence' => 0.95,
        ], $payout, $reimbursement, false);

        $this->assertSame(PayoutProof::MATCH_PASSED, $maskedNameResult['status']);
        $this->assertSame([], $maskedNameResult['hard_errors']);
        $this->assertSame([], $maskedNameResult['soft_flags']);

        $missingLast4Result = $this->matcher->match([
            'amount' => 1500.00,
            'transfer_fee' => null,
            'transfer_date' => '2026-12-09',
            'reference_number' => 'REF-NO-LAST4',
            'recipient_name' => 'Juan Dela Cruz',
            'account_last4' => null,
            'confidence' => 0.95,
        ], $payout, $reimbursement, false);

        $this->assertSame(PayoutProof::MATCH_NEEDS_OVERRIDE, $missingLast4Result['status']);
        $this->assertSame([], $missingLast4Result['hard_errors']);
        $this->assertNotEmpty($missingLast4Result['soft_flags']);
    }

    public function test_low_confidence_on_non_amount_fields_triggers_needs_override(): void
    {
        [$reimbursement, $payout] = $this->makeClaim();

        $lowConfidence = $this->matcher->match([
            'amount' => 1500.00,
            'transfer_fee' => null,
            'transfer_date' => '2026-12-09',
            'reference_number' => 'REF-LOW-CONF',
            'recipient_name' => 'Juan Dela Cruz',
            'account_last4' => '1234',
            'confidence' => 0.72,
        ], $payout, $reimbursement, false);

        $this->assertSame(PayoutProof::MATCH_NEEDS_OVERRIDE, $lowConfidence['status']);
        $this->assertSame([], $lowConfidence['hard_errors']);
        $this->assertNotEmpty($lowConfidence['soft_flags']);
    }

    public function test_pdf_text_extractor_preserves_same_y_lines_across_bt_blocks_and_prioritizes_transfer_date(): void
    {
        $stream = "BT /F1 10 Tf 50 720 Td (Printed Date: Dec 12, 2026) Tj ET\n"
            . "BT /F1 10 Tf 50 700 Td (To:) Tj ET\n"
            . "BT /F1 10 Tf 180 700 Td (Juan Dela Cruz \\(****1234\\)) Tj ET\n"
            . "BT /F1 10 Tf 50 680 Td (Amount:) Tj ET\n"
            . "BT /F1 10 Tf 180 680 Td (PHP 1,500.00) Tj ET\n"
            . "BT /F1 10 Tf 50 660 Td (Reference No.:) Tj ET\n"
            . "BT /F1 10 Tf 180 660 Td (BDO-20261209-9911) Tj ET\n"
            . "BT /F1 10 Tf 50 640 Td (Transfer Date:) Tj ET\n"
            . "BT /F1 10 Tf 180 640 Td (Dec 9, 2026) Tj ET";

        $pdf = $this->buildCompressedPdf($stream);
        $text = $this->extractor->extractText($pdf);

        $this->assertNotNull($text);
        $fields = $this->extractor->parseFields($text);

        $this->assertSame(1500.00, $fields['amount']);
        $this->assertSame('2026-12-09', $fields['transfer_date']);
        $this->assertSame('BDO-20261209-9911', $fields['reference_number']);
        $this->assertSame('Juan Dela Cruz', $fields['recipient_name']);
        $this->assertSame('1234', $fields['account_last4']);
    }

    public function test_recipient_name_is_ignored_even_when_masked_or_mismatched(): void
    {
        [$reimbursement, $payout] = $this->makeClaim([
            'payout_account_name' => 'DELA CRUZ, JUAN',
        ]);

        $matchingMasked = $this->matcher->match([
            'amount' => 1500.00,
            'transfer_fee' => null,
            'transfer_date' => '2026-12-09',
            'reference_number' => 'REF-MASK-OK',
            'recipient_name' => 'J*** D***',
            'account_last4' => '1234',
            'confidence' => 0.95,
        ], $payout, $reimbursement, false);

        $this->assertSame(PayoutProof::MATCH_PASSED, $matchingMasked['status']);
        $this->assertSame([], $matchingMasked['soft_flags']);

        $mismatchedMasked = $this->matcher->match([
            'amount' => 1500.00,
            'transfer_fee' => null,
            'transfer_date' => '2026-12-09',
            'reference_number' => 'REF-MASK-BAD',
            'recipient_name' => 'X*** Y***',
            'account_last4' => '1234',
            'confidence' => 0.95,
        ], $payout, $reimbursement, false);

        $this->assertSame(PayoutProof::MATCH_PASSED, $mismatchedMasked['status']);
        $this->assertSame([], $mismatchedMasked['soft_flags']);

        $wrongName = $this->matcher->match([
            'amount' => 1500.00,
            'transfer_fee' => null,
            'transfer_date' => '2026-12-09',
            'reference_number' => 'REF-WRONG-NAME',
            'recipient_name' => 'Maria Clara Santos',
            'account_last4' => '1234',
            'confidence' => 0.95,
        ], $payout, $reimbursement, false);

        $this->assertSame(PayoutProof::MATCH_PASSED, $wrongName['status']);
    }

    public function test_pdf_text_extractor_handles_bullet_masks_nested_parens_and_scoped_object_dicts(): void
    {
        $contentStream = "BT\n"
            . "/F1 10 Tf 50 700 Td (To: Juan (Employee) Dela Cruz \xE2\x80\xA2\xE2\x80\xA2\xE2\x80\xA2\xE2\x80\xA21234) Tj\n"
            . "0 -20 Td (Amount: PHP 1,500.00) Tj\n"
            . "0 -20 Td (Reference No.: NEST-20261209-01) Tj\n"
            . "0 -20 Td (Transfer Date: Dec 9, 2026) Tj\n"
            . "ET";
        $compressed = gzcompress($contentStream);

        // Preceding Image object without a stream must not taint the later text content stream
        $pdf = "%PDF-1.4\n"
            . "1 0 obj\n<< /Type /XObject /Subtype /Image /Width 10 /Height 10 >>\nendobj\n"
            . "2 0 obj\n<< /Filter /FlateDecode /Length " . strlen($compressed) . " >>\nstream\n{$compressed}\nendstream\nendobj\n"
            . "%%EOF\n";

        $text = $this->extractor->extractText($pdf);
        $this->assertNotNull($text);

        $fields = $this->extractor->parseFields($text);
        $this->assertSame(1500.00, $fields['amount']);
        $this->assertSame('NEST-20261209-01', $fields['reference_number']);
        $this->assertSame('2026-12-09', $fields['transfer_date']);
        $this->assertSame('Juan (Employee) Dela Cruz', $fields['recipient_name']);
        $this->assertSame('1234', $fields['account_last4']);
    }

    public function test_pdf_text_extractor_finds_spaced_gcash_mobile_without_recipient_label(): void
    {
        $text = "11:13\n"
            . "Express Send\n"
            . "AN••••A L.\n"
            . "+63 917 123 4567\n"
            . "Sent via GCash\n"
            . "Amount 150.00\n"
            . "Total Amount Sent PHP 150.00\n"
            . "Ref No. 7777777777777 Dec 11, 2026 11:13 PM";

        $fields = $this->extractor->parseFields($text);

        $this->assertSame(150.00, $fields['amount']);
        $this->assertSame('4567', $fields['account_last4']);
    }

    public function test_pdf_text_extractor_finds_spaced_number_on_line_after_recipient_label(): void
    {
        $text = "To: Juan Dela Cruz\n"
            . "0917 123 4567\n"
            . "Amount: PHP 1,500.00\n"
            . "Reference No.: GCASH-REF-001\n"
            . "Transfer Date: Dec 9, 2026";

        $fields = $this->extractor->parseFields($text);

        $this->assertSame('4567', $fields['account_last4']);
    }

    public function test_pdf_text_extractor_does_not_leak_from_account_last4_when_recipient_last4_is_absent(): void
    {
        $text = "From Account: SBSI Corp ****9999\n"
            . "To: Juan Dela Cruz\n"
            . "Amount: PHP 1,500.00\n"
            . "Reference No.: REF-NO-LEAK-1\n"
            . "Date: Dec 9, 2026";

        $fields = $this->extractor->parseFields($text);

        $this->assertNull($fields['account_last4']);
    }

    public function test_utf8_names_and_bullet_masked_names_match_accurately(): void
    {
        [$reimbursement, $payout] = $this->makeClaim([
            'payout_account_name' => 'José O’Brien',
        ]);

        $utf8Match = $this->matcher->match([
            'amount' => 1500.00,
            'transfer_fee' => null,
            'transfer_date' => '2026-12-09',
            'reference_number' => 'REF-UTF8-1',
            'recipient_name' => "Jose O'Brien",
            'account_last4' => '1234',
            'confidence' => 0.96,
        ], $payout, $reimbursement, false);

        $this->assertSame(PayoutProof::MATCH_PASSED, $utf8Match['status']);
        $this->assertSame([], $utf8Match['soft_flags']);

        $bulletMasked = $this->matcher->match([
            'amount' => 1500.00,
            'transfer_fee' => null,
            'transfer_date' => '2026-12-09',
            'reference_number' => 'REF-UTF8-MASK',
            'recipient_name' => "J\xE2\x80\xA2\xE2\x80\xA2\xE2\x80\xA2 O\xE2\x80\xA2\xE2\x80\xA2\xE2\x80\xA2",
            'account_last4' => '1234',
            'confidence' => 0.96,
        ], $payout, $reimbursement, false);

        $this->assertSame(PayoutProof::MATCH_PASSED, $bulletMasked['status']);
        $this->assertSame([], $bulletMasked['soft_flags']);
    }

    public function test_naive_pht_transfer_timestamp_is_compared_against_utc_approved_at_in_manila_timezone(): void
    {
        // 06:00 UTC = 14:00 Asia/Manila
        [$reimbursement, $payout] = $this->makeClaim([
            'approved_at' => Carbon::parse('2026-12-09 06:00:00', 'UTC'),
        ], [
            'approved_at' => Carbon::parse('2026-12-09 06:00:00', 'UTC'),
        ]);

        // 09:30 naive PHT = 01:30 UTC (4.5h BEFORE 14:00 PHT approval) -> must fail hard
        $beforeInPht = $this->matcher->match([
            'amount' => 1500.00,
            'transfer_fee' => null,
            'transfer_date' => '2026-12-09 09:30:00',
            'reference_number' => 'REF-PHT-EARLY',
            'recipient_name' => 'Juan Dela Cruz',
            'account_last4' => '1234',
            'confidence' => 0.98,
        ], $payout, $reimbursement, false);

        $this->assertSame(PayoutProof::MATCH_FAILED_HARD, $beforeInPht['status']);
        $this->assertNotEmpty($beforeInPht['hard_errors']);

        // 14:30 naive PHT = 06:30 UTC (30m AFTER 14:00 PHT approval) -> must pass
        $afterInPht = $this->matcher->match([
            'amount' => 1500.00,
            'transfer_fee' => null,
            'transfer_date' => '2026-12-09 14:30:00',
            'reference_number' => 'REF-PHT-VALID',
            'recipient_name' => 'Juan Dela Cruz',
            'account_last4' => '1234',
            'confidence' => 0.98,
        ], $payout, $reimbursement, false);

        $this->assertSame(PayoutProof::MATCH_PASSED, $afterInPht['status']);
    }

    public function test_empty_reimbursement_payout_snapshot_last4_emits_soft_flag_instead_of_passing(): void
    {
        [$reimbursement, $payout] = $this->makeClaim([
            'payout_account_name' => null,
            'payout_account_last4' => null,
        ]);

        $result = $this->matcher->match([
            'amount' => 1500.00,
            'transfer_fee' => null,
            'transfer_date' => '2026-12-09',
            'reference_number' => 'REF-NO-SNAPSHOT',
            'recipient_name' => 'Juan Dela Cruz',
            'account_last4' => '1234',
            'confidence' => 0.99,
        ], $payout, $reimbursement, false);

        $this->assertSame(PayoutProof::MATCH_NEEDS_OVERRIDE, $result['status']);
        $this->assertCount(1, $result['soft_flags']);
    }

    public function test_manual_bank_snapshot_without_payout_account_name_falls_back_to_submitted_by_name(): void
    {
        [$reimbursement, $payout] = $this->makeClaim([
            'payout_account_name' => null,
            'payout_account_last4' => '3123',
            'submitted_by_name' => 'Juan Dela Cruz',
        ]);

        $result = $this->matcher->match([
            'amount' => 1500.00,
            'transfer_fee' => null,
            'transfer_date' => '2026-12-09 10:30:00',
            'reference_number' => 'REF-MANUAL-3123',
            'recipient_name' => 'Juan Dela Cruz',
            'account_last4' => '3123',
            'confidence' => 0.96,
        ], $payout, $reimbursement, false);

        $this->assertSame(PayoutProof::MATCH_PASSED, $result['status']);
    }
}
