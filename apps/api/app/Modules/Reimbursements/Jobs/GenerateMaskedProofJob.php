<?php

namespace App\Modules\Reimbursements\Jobs;

use App\Modules\AuditLogs\Services\AuditLogService;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Penalties\Services\PenaltyStrikeService;
use App\Modules\Reimbursements\Models\Payout;
use App\Modules\Reimbursements\Models\PayoutDispute;
use App\Modules\Reimbursements\Models\PayoutProof;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Reimbursements\Services\PayoutProofService;
use App\Modules\Shared\Services\BusinessDayCalculator;
use App\Modules\Shared\Services\ReportGeneratorService;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class GenerateMaskedProofJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $proofId;

    /**
     * Exponential backoff delays (seconds) between retries.
     *
     * @return int[]
     */
    public function backoff(): array
    {
        return [30, 60, 120];
    }

    public function __construct(int|PayoutProof $proof)
    {
        $this->proofId = $proof instanceof PayoutProof ? (int) $proof->id : (int) $proof;
    }

    public function handle(
        BusinessDayCalculator $businessDayCalculator,
        ReportGeneratorService $reportGenerator
    ): void {
        $proof = PayoutProof::with(['payout.reimbursement.user', 'uploader'])->findOrFail($this->proofId);
        $payout = $proof->payout;
        $reimbursement = $payout?->reimbursement;

        if (!$payout || !$reimbursement) {
            throw new \RuntimeException("Payout or Reimbursement missing for PayoutProof #{$this->proofId}.");
        }

        if (!in_array($proof->content_match_status, [PayoutProof::MATCH_PASSED, PayoutProof::MATCH_OVERRIDDEN], true)) {
            Log::warning('GenerateMaskedProofJob: skipping proof that has not passed or been overridden.', [
                'proof_id' => $proof->id,
                'payout_id' => $payout->id,
                'content_match_status' => $proof->content_match_status,
            ]);

            return;
        }

        if (!empty($proof->masked_file_path) && $payout->status === Payout::STATUS_DISBURSED) {
            Log::info('GenerateMaskedProofJob: skipping already-masked proof.', [
                'proof_id' => $proof->id,
                'payout_id' => $payout->id,
            ]);

            return;
        }

        $disbursedAt = now();
        $responseDueAt = $businessDayCalculator->addBusinessDays($disbursedAt->copy(), 3);
        $displayAmount = $this->resolveDisbursementDisplayAmount($payout, $proof);

        $redactionBoxes = $this->extractRedactionBoxes($proof);

        if (
            in_array($proof->mime_type, ['image/png', 'image/jpeg'], true)
            && $redactionBoxes !== []
        ) {
            $ext = $proof->mime_type === 'image/png' ? 'png' : 'jpg';
            $maskedPath = "payout-proofs/masked/{$payout->id}/" . Str::uuid() . ".{$ext}";
            $maskedBytes = $this->renderRedactedImage($proof->file_path, $proof->mime_type, $redactionBoxes);
        } else {
            $maskedPath = "payout-proofs/masked/{$payout->id}/" . Str::uuid() . '.pdf';
            $maskedBytes = $this->renderDisbursementSummaryPdf(
                $reportGenerator,
                $reimbursement,
                $payout,
                $proof,
                $disbursedAt,
                $responseDueAt,
                $displayAmount
            );
        }

        try {
            $stored = Storage::disk('supabase')->put($maskedPath, $maskedBytes);
            if ($stored === false) {
                throw new \RuntimeException("Storage::disk('supabase')->put returned false for '{$maskedPath}'.");
            }
        } catch (\Throwable $e) {
            Log::error('GenerateMaskedProofJob: failed to upload masked proof to Supabase.', [
                'proof_id' => $proof->id,
                'payout_id' => $payout->id,
                'masked_path' => $maskedPath,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        $alreadyProcessed = false;
        $committedMaskedPath = null;

        try {
            DB::transaction(function () use (
                $proof,
                $payout,
                $reimbursement,
                $maskedPath,
                $disbursedAt,
                $responseDueAt,
                $displayAmount,
                &$alreadyProcessed,
                &$committedMaskedPath
            ) {
                $lockedProof = PayoutProof::where('id', $proof->id)->lockForUpdate()->firstOrFail();
                $lockedPayout = Payout::where('id', $payout->id)->lockForUpdate()->firstOrFail();

                if (!empty($lockedProof->masked_file_path) || $lockedPayout->status === Payout::STATUS_DISBURSED) {
                    $alreadyProcessed = true;
                    $committedMaskedPath = $lockedProof->masked_file_path;

                    return;
                }

                $beforePayout = $lockedPayout->toArray();

                $lockedProof->update(['masked_file_path' => $maskedPath]);

                $lockedPayout->update([
                    'status' => Payout::STATUS_DISBURSED,
                    'disbursed_at' => $disbursedAt,
                    'response_due_at' => $responseDueAt,
                    'timer_paused_at' => null,
                    'remaining_business_seconds' => null,
                    'day1_reminder_sent_at' => null,
                    'day3_reminder_sent_at' => null,
                ]);

                if ($lockedProof->proof_stage === PayoutProof::STAGE_REDISBURSEMENT) {
                    $resolvedActorId = $lockedProof->override_by ?: $lockedProof->uploaded_by;
                    app(PenaltyStrikeService::class)->autoResolveStrikeForSource(
                        userId: (int) $reimbursement->user_id,
                        sourceModule: 'reimbursement',
                        sourceId: (int) $reimbursement->id,
                        actorId: $resolvedActorId ? (int) $resolvedActorId : null,
                        sourceReference: $reimbursement->reference_no
                    );
                }

                $afterPayout = $lockedPayout->fresh()->toArray();
                $afterPayout['proof_id'] = $lockedProof->id;
                $afterPayout['masked_file_path'] = $lockedProof->masked_file_path;
                $afterPayout['reference_number'] = $lockedProof->reference_number;

                AuditLogService::log(
                    actorId: (int) ($lockedProof->uploaded_by ?? 0),
                    actorRole: (string) ($proof->uploader?->role ?? 'finance'),
                    actionType: 'PAYOUT_DISBURSED',
                    entityType: 'reimbursement',
                    entityId: (int) $reimbursement->id,
                    beforeState: $beforePayout,
                    afterState: $afterPayout,
                    ipAddress: request()?->ip() ?? '127.0.0.1'
                );

                NotificationService::notifyPayoutDisbursed(
                    userId: (int) $reimbursement->user_id,
                    reimbursementId: (int) $reimbursement->id,
                    referenceNo: (string) $reimbursement->reference_no,
                    amount: $displayAmount,
                    responseDueAt: $responseDueAt,
                    payoutId: (int) $lockedPayout->id,
                    proofId: (int) $lockedProof->id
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

        if ($alreadyProcessed) {
            Log::info('GenerateMaskedProofJob: skipping already-processed proof after acquiring lock.', [
                'proof_id' => $proof->id,
                'payout_id' => $payout->id,
            ]);

            if ($maskedPath !== $committedMaskedPath) {
                try {
                    Storage::disk('supabase')->delete($maskedPath);
                } catch (\Throwable) {
                    // Best-effort cleanup of redundant duplicate upload.
                }
            }
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('GenerateMaskedProofJob: all retries exhausted for masked proof generation.', [
            'proof_id' => $this->proofId,
            'error' => $exception->getMessage(),
        ]);

        app(PayoutProofService::class)->markVerificationError($this->proofId, $exception->getMessage());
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
            if (!is_array($rawContainer)) {
                continue;
            }

            foreach ($rawContainer as $key => $entry) {
                if (!is_array($entry)) {
                    continue;
                }

                // Associative map keyed by field name: ['source_account' => ['x' => ..., ...]] or list of boxes under key
                if (is_string($key)) {
                    $normalizedKey = strtolower(trim($key));
                    if (!in_array($normalizedKey, $allowedFields, true)) {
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
                if ($declaredField !== '' && !in_array($declaredField, $allowedFields, true)) {
                    continue;
                }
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
     * @param array<string, mixed> $box
     * @return array{x: float, y: float, width: float, height: float}|null
     */
    private function normalizeBoxCoordinates(array $box): ?array
    {
        if (isset($box['bbox']) && is_array($box['bbox']) && count($box['bbox']) === 4) {
            $x1 = (float) $box['bbox'][0];
            $y1 = (float) $box['bbox'][1];
            $x2 = (float) $box['bbox'][2];
            $y2 = (float) $box['bbox'][3];
            $width = $x2 - $x1;
            $height = $y2 - $y1;

            return ($width > 0 && $height > 0) ? ['x' => $x1, 'y' => $y1, 'width' => $width, 'height' => $height] : null;
        }

        $x = $box['x'] ?? null;
        $y = $box['y'] ?? null;
        $width = $box['width'] ?? $box['w'] ?? null;
        $height = $box['height'] ?? $box['h'] ?? null;

        if (!is_numeric($x) || !is_numeric($y) || !is_numeric($width) || !is_numeric($height)) {
            return null;
        }

        $w = (float) $width;
        $h = (float) $height;

        if ($w <= 0 || $h <= 0) {
            return null;
        }

        return [
            'x' => (float) $x,
            'y' => (float) $y,
            'width' => $w,
            'height' => $h,
        ];
    }

    /**
     * @param array<int, array{x: float, y: float, width: float, height: float}> $boxes
     */
    private function renderRedactedImage(string $rawPath, string $mimeType, array $boxes): string
    {
        if (!function_exists('imagecreatefromstring')) {
            throw new \RuntimeException('PHP GD extension is required for payout proof image redaction.');
        }

        try {
            $rawBytes = Storage::disk('supabase')->get($rawPath);
        } catch (\Throwable $e) {
            Log::error('GenerateMaskedProofJob: failed to download raw proof image from Supabase.', [
                'proof_id' => $this->proofId,
                'raw_path' => $rawPath,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        if (!is_string($rawBytes) || $rawBytes === '') {
            throw new \RuntimeException("Raw proof image '{$rawPath}' is empty or missing.");
        }

        $gd = @imagecreatefromstring($rawBytes);
        if ($gd === false) {
            throw new \RuntimeException("Unable to decode raw proof image '{$rawPath}' with PHP GD.");
        }

        try {
            if (!imageistruecolor($gd)) {
                imagepalettetotruecolor($gd);
            }

            $imgWidth = imagesx($gd);
            $imgHeight = imagesy($gd);
            $black = imagecolorallocate($gd, 0, 0, 0);

            foreach ($boxes as $box) {
                $x1 = max(0, min($imgWidth - 1, (int) floor($box['x'])));
                $y1 = max(0, min($imgHeight - 1, (int) floor($box['y'])));
                $x2 = max($x1, min($imgWidth - 1, (int) ceil($box['x'] + $box['width']) - 1));
                $y2 = max($y1, min($imgHeight - 1, (int) ceil($box['y'] + $box['height']) - 1));
                imagefilledrectangle($gd, $x1, $y1, $x2, $y2, $black);
            }

            ob_start();
            $encoded = $mimeType === 'image/png'
                ? imagepng($gd, null, 6)
                : imagejpeg($gd, null, 90);
            $output = (string) ob_get_clean();

            if (!$encoded || $output === '') {
                throw new \RuntimeException('Failed to encode redacted proof image.');
            }

            return $output;
        } finally {
            imagedestroy($gd);
        }
    }

    private function resolveDisbursementDisplayAmount(Payout $payout, PayoutProof $proof): float
    {
        if ($proof->proof_stage === PayoutProof::STAGE_REDISBURSEMENT) {
            $resolvedDispute = PayoutDispute::where('payout_id', $payout->id)
                ->where('status', PayoutDispute::STATUS_RESOLVED_REDISBURSED)
                ->latest('id')
                ->first();

            if ($resolvedDispute && $resolvedDispute->difference_amount !== null) {
                return round((float) $resolvedDispute->difference_amount, 2);
            }
        }

        return round((float) $payout->amount, 2);
    }

    private function renderDisbursementSummaryPdf(
        ReportGeneratorService $reportGenerator,
        Reimbursement $reimbursement,
        Payout $payout,
        PayoutProof $proof,
        Carbon $disbursedAt,
        Carbon $responseDueAt,
        ?float $displayAmount = null
    ): string {
        $timezone = (string) config('serms_holidays.timezone', 'Asia/Manila');
        $disbursedDateText = $reportGenerator->formatMediumDate($disbursedAt->copy()->setTimezone($timezone));
        $dueDateText = $reportGenerator->formatMediumDate($responseDueAt->copy()->setTimezone($timezone));
        $netPayoutText = $reportGenerator->formatPeso($displayAmount ?? $payout->amount);

        $extracted = is_array($proof->extracted_fields_json) ? $proof->extracted_fields_json : [];
        $referenceNumber = trim((string) ($proof->reference_number ?: ($extracted['reference_number'] ?? '--')));
        $last4 = preg_replace('/\D/', '', (string) ($reimbursement->payout_account_last4 ?: ($extracted['account_last4'] ?? ''))) ?? '';
        $maskedAccount = $last4 !== '' ? '****' . substr($last4, -4) : '----';
        $provider = trim((string) ($reimbursement->payout_provider ?: $payout->payout_method ?: 'Bank / E-wallet'));
        $recipientName = trim((string) ($reimbursement->payout_account_name ?: $reimbursement->user?->name ?: 'Employee'));

        $left = 36.0;
        $width = 540.0;
        $right = $left + $width;
        $esc = fn (string $value): string => $reportGenerator->escapePdfText($value);

        $ops = [];
        // Header
        $ops[] = "BT /F1 13 Tf 0.059 0.090 0.165 rg {$left} 736 Td (" . $esc('SCIENCE BIOTECH SPECIALTIES INC. (SBSI)') . ") Tj ET";
        $ops[] = "BT /F2 8.5 Tf 0.392 0.455 0.545 rg {$left} 722 Td (" . $esc('SERMS Verified Disbursement Summary') . ") Tj ET";
        $ops[] = "BT /F1 10 Tf 0.082 0.502 0.239 rg 430 736 Td (" . $esc('VERIFIED DISBURSEMENT') . ") Tj ET";
        $ops[] = "0.886 0.910 0.941 RG 0.5 w {$left} 708 m {$right} 708 l S";

        // Highlight Amount Card
        $ops[] = "0.973 0.980 0.988 rg {$left} 636 {$width} 54 re f";
        $ops[] = "0.886 0.910 0.941 RG 0.5 w {$left} 636 {$width} 54 re S";
        $ops[] = "BT /F1 7 Tf 0.392 0.455 0.545 rg " . ($left + 14) . " 672 Td (" . $esc('NET PAYOUT DISBURSED') . ") Tj ET";
        $ops[] = "BT /F1 16 Tf 0.059 0.090 0.165 rg " . ($left + 14) . " 650 Td (" . $esc($netPayoutText) . ") Tj ET";
        $ops[] = "BT /F1 7 Tf 0.392 0.455 0.545 rg 360 672 Td (" . $esc('CONFIRM RECEIPT BY') . ") Tj ET";
        $ops[] = "BT /F1 11 Tf 0.082 0.502 0.239 rg 360 652 Td (" . $esc($dueDateText) . ") Tj ET";

        // Details Box
        $ops[] = "1.0 1.0 1.0 rg {$left} 466 {$width} 150 re f";
        $ops[] = "0.886 0.910 0.941 RG 0.5 w {$left} 466 {$width} 150 re S";

        $rows = [
            ['Claim Reference', $reimbursement->reference_no, 'Payout Reference #', $referenceNumber],
            ['Disbursement Date', $disbursedDateText, 'Destination Channel', $provider],
            ['Recipient Name', $recipientName, 'Masked Account', $maskedAccount],
        ];

        $rowY = 594.0;
        foreach ($rows as [$lLabel, $lValue, $rLabel, $rValue]) {
            $ops[] = "BT /F1 7 Tf 0.392 0.455 0.545 rg " . ($left + 14) . " {$rowY} Td (" . $esc(strtoupper($lLabel)) . ") Tj ET";
            $ops[] = "BT /F2 9.5 Tf 0.059 0.090 0.165 rg " . ($left + 14) . " " . ($rowY - 13) . " Td (" . $esc($lValue) . ") Tj ET";

            $ops[] = "BT /F1 7 Tf 0.392 0.455 0.545 rg " . ($left + 280) . " {$rowY} Td (" . $esc(strtoupper($rLabel)) . ") Tj ET";
            $ops[] = "BT /F2 9.5 Tf 0.059 0.090 0.165 rg " . ($left + 280) . " " . ($rowY - 13) . " Td (" . $esc($rValue) . ") Tj ET";

            $rowY -= 44.0;
        }

        // Security Notice & Footer
        $ops[] = "BT /F3 8 Tf 0.392 0.455 0.545 rg {$left} 440 Td (" . $esc('Source company account numbers and balances are omitted from employee-facing disbursement summaries.') . ") Tj ET";
        $ops[] = "0.886 0.910 0.941 RG 0.5 w {$left} 42 m {$right} 42 l S";
        $ops[] = "BT /F2 7 Tf 0.58 0.64 0.72 rg {$left} 30 Td (" . $esc('SBSI Smart Expense & Reimbursement Management System (SERMS) - Confidential') . ") Tj ET";

        return $reportGenerator->compilePdfDocument([implode("\n", $ops)], 612.0, 792.0);
    }
}
