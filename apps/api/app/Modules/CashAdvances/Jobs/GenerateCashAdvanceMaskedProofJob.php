<?php

namespace App\Modules\CashAdvances\Jobs;

use App\Modules\AuditLogs\Services\AuditLogService;
use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\Reimbursements\Models\PayoutDispute;
use App\Modules\Reimbursements\Models\PayoutProof;
use App\Modules\Shared\Services\ReportGeneratorService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Generates the employee-facing masked copy for a passed cash advance
 * disbursement/re-disbursement proof. CA proofs have no Payout row, so the
 * reimbursement GenerateMaskedProofJob cannot handle them; this job only
 * renders + stores the masked copy and stamps masked_file_path.
 */
class GenerateCashAdvanceMaskedProofJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $proofId;

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [30, 60, 120];
    }

    public function __construct(int|PayoutProof $proof)
    {
        $this->proofId = $proof instanceof PayoutProof ? (int) $proof->id : (int) $proof;
    }

    public function handle(ReportGeneratorService $reportGenerator): void
    {
        $proof = PayoutProof::with(['cashAdvance.requester', 'uploader'])->findOrFail($this->proofId);
        $advance = $proof->cashAdvance;

        if (! $advance || ! $proof->cash_advance_id || $proof->payout_id !== null) {
            Log::warning('GenerateCashAdvanceMaskedProofJob: skipping proof without a cash advance.', [
                'proof_id' => $proof->id,
            ]);

            return;
        }

        if (! in_array($proof->content_match_status, [PayoutProof::MATCH_PASSED, PayoutProof::MATCH_OVERRIDDEN], true)) {
            Log::warning('GenerateCashAdvanceMaskedProofJob: skipping proof that has not passed or been overridden.', [
                'proof_id' => $proof->id,
                'content_match_status' => $proof->content_match_status,
            ]);

            return;
        }

        if (! empty($proof->masked_file_path)) {
            Log::info('GenerateCashAdvanceMaskedProofJob: skipping already-masked proof.', [
                'proof_id' => $proof->id,
            ]);

            return;
        }

        $redactionBoxes = $this->extractRedactionBoxes($proof);

        if (in_array($proof->mime_type, ['image/png', 'image/jpeg'], true) && $redactionBoxes !== []) {
            $ext = $proof->mime_type === 'image/png' ? 'png' : 'jpg';
            $maskedPath = "payout-proofs/masked-ca/{$advance->id}/".Str::uuid().".{$ext}";
            $maskedBytes = $this->renderRedactedImage($proof->file_path, $proof->mime_type, $redactionBoxes);
        } else {
            $maskedPath = "payout-proofs/masked-ca/{$advance->id}/".Str::uuid().'.pdf';
            $maskedBytes = $this->renderCashAdvanceSummaryPdf($reportGenerator, $advance, $proof);
        }

        try {
            $stored = Storage::disk('supabase')->put($maskedPath, $maskedBytes);
            if ($stored === false) {
                throw new \RuntimeException("Storage::disk('supabase')->put returned false for '{$maskedPath}'.");
            }
        } catch (\Throwable $e) {
            Log::error('GenerateCashAdvanceMaskedProofJob: failed to upload masked proof to Supabase.', [
                'proof_id' => $proof->id,
                'masked_path' => $maskedPath,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        $alreadyProcessed = false;
        $committedMaskedPath = null;

        try {
            DB::transaction(function () use ($proof, $advance, $maskedPath, &$alreadyProcessed, &$committedMaskedPath): void {
                $lockedProof = PayoutProof::where('id', $proof->id)->lockForUpdate()->firstOrFail();

                if (! empty($lockedProof->masked_file_path)) {
                    $alreadyProcessed = true;
                    $committedMaskedPath = $lockedProof->masked_file_path;

                    return;
                }

                $lockedProof->update(['masked_file_path' => $maskedPath]);

                AuditLogService::log(
                    actorId: (int) ($lockedProof->uploaded_by ?? 0),
                    actorRole: (string) ($proof->uploader?->role ?? 'finance'),
                    actionType: 'CASH_ADVANCE_PROOF_MASKED',
                    entityType: 'cash_advance',
                    entityId: (int) $advance->id,
                    beforeState: null,
                    afterState: [
                        'proof_id' => $lockedProof->id,
                        'masked_file_path' => $maskedPath,
                        'reference_number' => $lockedProof->reference_number,
                    ],
                    ipAddress: request()?->ip() ?? '127.0.0.1',
                );
            });
        } catch (\Throwable $e) {
            try {
                Storage::disk('supabase')->delete($maskedPath);
            } catch (\Throwable) {
                // Best-effort cleanup; original DB exception is rethrown below.
            }

            throw $e;
        }

        if ($alreadyProcessed && $maskedPath !== $committedMaskedPath) {
            try {
                Storage::disk('supabase')->delete($maskedPath);
            } catch (\Throwable) {
                // Best-effort cleanup of redundant duplicate upload.
            }
        }
    }

    public function failed(\Throwable $exception): void
    {
        // Never flip content_match_status: a passed CA proof must stay disbursable.
        Log::error('GenerateCashAdvanceMaskedProofJob: all retries exhausted for masked proof generation.', [
            'proof_id' => $this->proofId,
            'error' => $exception->getMessage(),
        ]);
    }

    /**
     * @return array<int, array{x: float, y: float, width: float, height: float}>
     */
    private function extractRedactionBoxes(PayoutProof $proof): array
    {
        $fields = is_array($proof->extracted_fields_json) ? $proof->extracted_fields_json : [];
        $allowedFields = ['source_account', 'source_balance'];
        $boxes = [];

        foreach (['redaction_boxes' => false, 'bounding_boxes' => true] as $containerKey => $requireAllowedField) {
            $rawContainer = $fields[$containerKey] ?? null;
            if (! is_array($rawContainer)) {
                continue;
            }

            foreach ($rawContainer as $key => $entry) {
                if (! is_array($entry)) {
                    continue;
                }

                if (is_string($key)) {
                    $normalizedKey = strtolower(trim((string) $key));
                    if (! in_array($normalizedKey, $allowedFields, true)) {
                        continue;
                    }

                    $items = isset($entry['x']) || isset($entry['bbox']) ? [$entry] : $entry;
                    foreach ($items as $item) {
                        if (is_array($item)) {
                            $parsed = $this->normalizeBoxCoordinates($item);
                            if ($parsed !== null) {
                                $boxes[] = $parsed;
                            }
                        }
                    }

                    continue;
                }

                $declaredField = strtolower(trim((string) ($entry['field'] ?? $entry['label'] ?? '')));
                if ($requireAllowedField && $declaredField === '') {
                    continue;
                }

                $parsed = $this->normalizeBoxCoordinates($entry);
                if ($parsed !== null) {
                    $boxes[] = $parsed;
                }
            }
        }

        return $boxes;
    }

    /**
     * @param  array<int, mixed>  $entry
     * @return array{x: float, y: float, width: float, height: float}|null
     */
    private function normalizeBoxCoordinates(array $entry): ?array
    {
        if (isset($entry['bbox']) && is_array($entry['bbox']) && count($entry['bbox']) === 4) {
            $x1 = (float) $entry['bbox'][0];
            $y1 = (float) $entry['bbox'][1];
            $x2 = (float) $entry['bbox'][2];
            $y2 = (float) $entry['bbox'][3];
            $height = $y2 - $y1;
            $width = $x2 - $x1;

            return ($width > 0 && $height > 0) ? ['x' => $x1, 'y' => $y1, 'width' => $width, 'height' => $height] : null;
        }

        $x = $entry['x'] ?? null;
        $y = $entry['y'] ?? null;
        $width = $entry['width'] ?? $entry['w'] ?? null;
        $height = $entry['height'] ?? $entry['h'] ?? null;

        if (! is_numeric($x) || ! is_numeric($y) || ! is_numeric($width) || ! is_numeric($height)) {
            return null;
        }

        $w = (float) $width;
        $h = (float) $height;

        return [
            'x' => (float) $x,
            'y' => (float) $y,
            'width' => $w,
            'height' => $h,
        ];
    }

    /**
     * @param  array<int, array{x: float, y: float, width: float, height: float}>  $boxes
     */
    private function renderRedactedImage(string $rawPath, string $mimeType, array $boxes): string
    {
        if (! function_exists('imagecreatefromstring')) {
            throw new \RuntimeException('PHP GD extension is required for payout proof image redaction.');
        }

        try {
            $rawBytes = Storage::disk('supabase')->get($rawPath);
        } catch (\Throwable $e) {
            Log::error('GenerateCashAdvanceMaskedProofJob: failed to download raw proof image from Supabase.', [
                'proof_id' => $this->proofId,
                'raw_path' => $rawPath,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        if (! is_string($rawBytes) || $rawBytes === '') {
            throw new \RuntimeException("Raw proof image '{$rawPath}' is empty or missing.");
        }

        $gd = @imagecreatefromstring($rawBytes);
        if ($gd === false) {
            throw new \RuntimeException("Unable to decode raw proof image '{$rawPath}' with PHP GD.");
        }

        try {
            if (! imagetruecolor($gd)) {
                imagepalettetotruecolor($gd);
            }

            $imgWidth = imagesx($gd);
            $imgHeight = imagesy($gd);
            $black = imagecolorallocate($gd, 0, 0, 0);

            foreach ($boxes as $box) {
                $x1 = max(0, min($imgWidth - 1, (int) floor($box['x'])));
                $y1 = max(0, min($imgHeight - 1, (int) floor($box['y'])));
                $x2 = max($x1, min($imgWidth - 1, (int) floor($box['x'] + $box['width']) - 1));
                $y2 = max($y1, min($imgHeight - 1, (int) floor($box['y'] + $box['height']) - 1));

                imagefilledrectangle($gd, $x1, $y1, $x2, $y2, $black);
            }

            ob_start();
            $encoded = $mimeType === 'image/png'
                ? imagepng($gd, null, 6)
                : imagejpeg($gd, null, 90);
            $maskedBytes = ob_get_clean();

            if (! $encoded || ! is_string($maskedBytes) || $maskedBytes === '') {
                throw new \RuntimeException('Failed to encode redacted proof image.');
            }

            return $maskedBytes;
        } finally {
            imagedestroy($gd);
        }
    }

    private function renderCashAdvanceSummaryPdf(ReportGeneratorService $reportGenerator, CashAdvance $advance, PayoutProof $proof): string
    {
        $timezone = (string) config('serms_holidays.timezone', 'Asia/Manila');
        $disbursement = $advance->disbursement()->first();
        $disbursedAt = $disbursement?->disbursement_date
            ? \Carbon\Carbon::parse($disbursement->disbursement_date)
            : ($proof->created_at ?? now());
        $disbursedDateText = $reportGenerator->formatMediumDate($disbursedAt->copy()->setTimezone($timezone));

        $displayAmount = round((float) $advance->amount, 2);
        if ($proof->proof_stage === PayoutProof::STAGE_REDISBURSEMENT) {
            $resolvedDispute = PayoutDispute::where('cash_advance_id', $advance->id)
                ->whereNull('payout_id')
                ->where('status', PayoutDispute::STATUS_RESOLVED_REDISBURSED)
                ->latest('id')
                ->first();
            if ($resolvedDispute && $resolvedDispute->difference_amount !== null) {
                $displayAmount = round((float) $resolvedDispute->difference_amount, 2);
            }
        }
        $netPayoutText = $reportGenerator->formatPeso($displayAmount);

        $extracted = is_array($proof->extracted_fields_json) ? $proof->extracted_fields_json : [];
        $referenceNumber = trim((string) ($proof->reference_number ?: ($extracted['reference_number'] ?? '--')));
        $last4 = preg_replace('/\D/', '', (string) ($advance->payout_account_last4 ?: ($extracted['account_last4'] ?? ''))) ?? '';
        $maskedAccount = $last4 !== '' ? '****'.substr($last4, -4) : '----';
        $provider = trim((string) ($advance->payout_provider ?: ($disbursement?->payout_method ?: ($disbursement?->channel ?: 'Bank / E-wallet'))));
        $recipientName = trim((string) ($advance->payout_account_name ?: ($advance->requester?->name ?: 'Employee')));

        $left = 36.0;
        $width = 540.0;
        $right = $left + $width;
        $esc = fn (string $value): string => $reportGenerator->escapePdfText($value);

        $ops = [];
        $ops[] = "BT /F1 13 Tf 0.059 0.090 0.165 rg {$left} 736 Td (" . $esc('SCIENCE BIOTECH SPECIALTIES INC. (SBSI)') . ") Tj ET";
        $ops[] = "BT /F2 8.5 Tf 0.392 0.455 0.545 rg {$left} 722 Td (" . $esc('SERMS Verified Disbursement Summary') . ") Tj ET";
        $ops[] = "BT /F1 10 Tf 0.082 0.502 0.239 rg 430 736 Td (" . $esc('VERIFIED DISBURSEMENT') . ") Tj ET";
        $ops[] = "0.886 0.910 0.941 RG 0.5 w {$left} 708 m {$right} 708 l S";

        $ops[] = "0.973 0.980 0.988 rg {$left} 636 {$width} 54 re f";
        $ops[] = "0.886 0.910 0.941 RG 0.5 w {$left} 636 {$width} 54 re S";
        $ops[] = "BT /F1 7 Tf 0.392 0.455 0.545 rg " . ($left + 14) . " 672 Td (" . $esc('NET ADVANCE DISBURSED') . ") Tj ET";
        $ops[] = "BT /F1 16 Tf 0.059 0.090 0.165 rg " . ($left + 14) . " 650 Td (" . $esc($netPayoutText) . ") Tj ET";
        $ops[] = "BT /F1 7 Tf 0.392 0.455 0.545 rg 360 672 Td (" . $esc('DISBURSEMENT DATE') . ") Tj ET";
        $ops[] = "BT /F1 11 Tf 0.082 0.502 0.239 rg 360 652 Td (" . $esc($disbursedDateText) . ") Tj ET";

        $ops[] = "1.0 1.0 1.0 rg {$left} 466 {$width} 150 re f";
        $ops[] = "0.886 0.910 0.941 RG 0.5 w {$left} 466 {$width} 150 re S";

        $rows = [
            ['Advance Reference', (string) $advance->reference_no, 'Payout Reference #', $referenceNumber],
            ['Disbursement Date', $disbursedDateText, 'Destination Channel', $provider],
            ['Recipient Name', $recipientName, 'Masked Account', $maskedAccount],
        ];

        $rowY = 594.0;
        foreach ($rows as [$lLabel, $lValue, $rLabel, $rValue]) {
            $ops[] = "BT /F1 7 Tf 0.392 0.455 0.545 rg " . ($left + 14) . " {$rowY} Td (" . $esc($lLabel) . ") Tj ET";
            $ops[] = "BT /F2 9.5 Tf 0.059 0.090 0.165 rg " . ($left + 14) . " " . ($rowY - 13) . " Td (" . $esc($lValue) . ") Tj ET";

            $ops[] = "BT /F1 7 Tf 0.392 0.455 0.545 rg " . ($left + 280) . " {$rowY} Td (" . $esc($rLabel) . ") Tj ET";
            $ops[] = "BT /F2 9.5 Tf 0.059 0.090 0.165 rg " . ($left + 280) . " " . ($rowY - 13) . " Td (" . $esc($rValue) . ") Tj ET";

            $rowY -= 44.0;
        }

        $ops[] = "BT /F3 8 Tf 0.392 0.455 0.545 rg {$left} 440 Td (" . $esc('Source company account numbers and balances are omitted from employee-facing disbursement summaries.') . ") Tj ET";
        $ops[] = "0.886 0.910 0.941 RG 0.5 w {$left} 42 m {$right} 42 l S";
        $ops[] = "BT /F2 7 Tf 0.58 0.64 0.72 rg {$left} 30 Td (" . $esc('SBSI Smart Expense & Reimbursement Management System (SERMS) - Confidential') . ") Tj ET";

        return $reportGenerator->compilePdfDocument([implode("\n", $ops)], 612.0, 792.0);
    }
}
