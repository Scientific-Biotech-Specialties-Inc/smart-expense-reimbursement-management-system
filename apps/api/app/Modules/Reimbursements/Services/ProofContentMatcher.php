<?php

namespace App\Modules\Reimbursements\Services;

use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\Reimbursements\Models\Payout;
use App\Modules\Reimbursements\Models\PayoutProof;
use App\Modules\Reimbursements\Models\Reimbursement;
use Carbon\Carbon;

/**
 * Deterministic Check #2 matcher validating extracted proof fields against Payout and Reimbursement snapshots.
 */
class ProofContentMatcher
{
    private const AMOUNT_TOLERANCE = 0.01;
    private const MAX_DEDUCTED_TRANSFER_FEE = 50.00;
    private const MIN_AUTO_PASS_CONFIDENCE = 0.80;

    /**
     * Match extracted PDF/OCR fields against expected payout amount, approval timeline,
     * reference uniqueness, and recipient account snapshot.
     *
     * @param array<string, mixed> $extracted
     * @return array{status: string, hard_errors: array<int, string>, soft_flags: array<int, string>}
     */
    public function match(
        array $extracted,
        Payout $payout,
        Reimbursement|CashAdvance $reimbursement,
        bool $referenceExists,
        ?float $expectedAmountOverride = null
    ): array {
        $hardErrors = [];
        $softFlags = [];

        $this->checkReferenceNumber($extracted, $referenceExists, $hardErrors, $softFlags);
        $this->checkAmount($extracted, $payout, $hardErrors, $expectedAmountOverride);
        $this->checkTransferDate($extracted, $payout, $reimbursement, $hardErrors, $softFlags);
        // Recipient name is intentionally not checked: payers may use a different
        // account/name (e.g. GCash) than the defined payout account holder.
        $this->checkAccountLast4($extracted, $reimbursement, $softFlags);
        $this->checkConfidence($extracted, $softFlags);

        if ($hardErrors !== []) {
            $status = PayoutProof::MATCH_FAILED_HARD;
        } elseif ($softFlags !== []) {
            $status = PayoutProof::MATCH_NEEDS_OVERRIDE;
        } else {
            $status = PayoutProof::MATCH_PASSED;
        }

        return [
            'status' => $status,
            'hard_errors' => $hardErrors,
            'soft_flags' => $softFlags,
        ];
    }

    /**
     * @param array<string, mixed> $extracted
     * @param array<int, string> $hardErrors
     * @param array<int, string> $softFlags
     */
    private function checkReferenceNumber(
        array $extracted,
        bool $referenceExists,
        array &$hardErrors,
        array &$softFlags
    ): void {
        $reference = trim((string) ($extracted['reference_number'] ?? ''));

        if ($referenceExists) {
            $hardErrors[] = $reference !== ''
                ? "Duplicate reference number '{$reference}' has already been used on another verified payout proof."
                : 'Duplicate reference number detected on another verified payout proof.';

            return;
        }

        if ($reference === '') {
            $softFlags[] = 'Reference number could not be extracted from proof; manual verification required.';
        }
    }

    /**
     * @param array<string, mixed> $extracted
     * @param array<int, string> $hardErrors
     */
    private function checkAmount(
        array $extracted,
        Payout $payout,
        array &$hardErrors,
        ?float $expectedAmountOverride = null
    ): void {
        $expectedAmount = round((float) ($expectedAmountOverride ?? $payout->amount), 2);
        $rawAmount = $extracted['amount'] ?? null;

        if ($rawAmount === null || !is_numeric($rawAmount)) {
            $hardErrors[] = sprintf(
                'Transfer amount is missing from proof (expected %s).',
                $this->formatPeso($expectedAmount)
            );

            return;
        }

        $parsedAmount = round((float) $rawAmount, 2);
        if (abs($parsedAmount - $expectedAmount) <= self::AMOUNT_TOLERANCE) {
            return;
        }

        $rawFee = $extracted['transfer_fee'] ?? null;
        if ($rawFee !== null && is_numeric($rawFee)) {
            $parsedFee = round((float) $rawFee, 2);
            $expectedMinusFee = round($expectedAmount - $parsedFee, 2);

            if (
                $parsedFee > 0.0
                && $parsedFee <= self::MAX_DEDUCTED_TRANSFER_FEE
                && abs($parsedAmount - $expectedMinusFee) <= self::AMOUNT_TOLERANCE
            ) {
                return;
            }

            if ($parsedFee > self::MAX_DEDUCTED_TRANSFER_FEE) {
                $hardErrors[] = sprintf(
                    'Extracted transfer fee (%s) exceeds the %s maximum allowed fee tolerance; extracted amount %s vs expected %s.',
                    $this->formatPeso($parsedFee),
                    $this->formatPeso(self::MAX_DEDUCTED_TRANSFER_FEE),
                    $this->formatPeso($parsedAmount),
                    $this->formatPeso($expectedAmount)
                );

                return;
            }
        }

        $hardErrors[] = sprintf(
            'Extracted amount (%s) does not match expected net payout (%s).',
            $this->formatPeso($parsedAmount),
            $this->formatPeso($expectedAmount)
        );
    }

    /**
     * @param array<string, mixed> $extracted
     * @param array<int, string> $hardErrors
     * @param array<int, string> $softFlags
     */
    private function checkTransferDate(
        array $extracted,
        Payout $payout,
        Reimbursement|CashAdvance $reimbursement,
        array &$hardErrors,
        array &$softFlags
    ): void {
        $rawDate = trim((string) ($extracted['transfer_date'] ?? ''));
        if ($rawDate === '') {
            $softFlags[] = 'Transfer date could not be extracted from proof; manual verification required.';

            return;
        }

        $proofTimezone = (string) config('serms_holidays.timezone', 'Asia/Manila');

        try {
            $normalized = (string) preg_replace('/\bSept\b\.?/i', 'Sep', $rawDate);
            $transferDt = Carbon::parse($normalized, $proofTimezone)->setTimezone($proofTimezone);
        } catch (\Throwable) {
            $softFlags[] = "Extracted transfer date ('{$rawDate}') could not be parsed; manual verification required.";

            return;
        }

        $hasTime = preg_match('/\d{1,2}:\d{2}/', $rawDate) === 1;
        $approvedAt = $reimbursement->approved_at ?? $payout->approved_at;

        if ($approvedAt !== null) {
            $approvedCarbon = Carbon::parse($approvedAt)->setTimezone($proofTimezone);
            $isBeforeApproval = $hasTime
                ? $transferDt->lt($approvedCarbon)
                : $transferDt->copy()->startOfDay()->lt($approvedCarbon->copy()->startOfDay());

            if ($isBeforeApproval) {
                $hardErrors[] = sprintf(
                    'Transfer date (%s) is earlier than approval date (%s).',
                    $transferDt->format('M j, Y'),
                    $approvedCarbon->format('M j, Y')
                );
            }
        }

        $maxAllowed = now()->setTimezone($proofTimezone)->addDay();
        $isTooFarInFuture = $hasTime
            ? $transferDt->gt($maxAllowed)
            : $transferDt->copy()->startOfDay()->gt($maxAllowed->copy()->startOfDay());

        if ($isTooFarInFuture) {
            $hardErrors[] = sprintf(
                'Transfer date (%s) is more than 1 day in the future.',
                $transferDt->format('M j, Y')
            );
        }
    }

    /**
     * @param array<string, mixed> $extracted
     * @param array<int, string> $softFlags
     */
    private function checkAccountLast4(array $extracted, Reimbursement|CashAdvance $reimbursement, array &$softFlags): void
    {
        $expectedLast4 = preg_replace('/\D/', '', (string) ($reimbursement->payout_account_last4 ?? '')) ?? '';
        if ($expectedLast4 === '') {
            $softFlags[] = 'Expected payout account last 4 digits are missing on reimbursement snapshot; Finance review required.';

            return;
        }

        $expectedLast4 = substr($expectedLast4, -4);
        $extractedLast4 = preg_replace('/\D/', '', (string) ($extracted['account_last4'] ?? '')) ?? '';

        if ($extractedLast4 === '') {
            $softFlags[] = "Recipient account last 4 digits missing from proof (expected ****{$expectedLast4}).";

            return;
        }

        $extractedLast4 = substr($extractedLast4, -4);
        if ($extractedLast4 !== $expectedLast4) {
            $softFlags[] = "Extracted account ending (****{$extractedLast4}) does not match expected account ending (****{$expectedLast4}).";
        }
    }

    /**
     * @param array<string, mixed> $extracted
     * @param array<int, string> $softFlags
     */
    private function checkConfidence(array $extracted, array &$softFlags): void
    {
        $confidence = $extracted['confidence'] ?? null;
        if ($confidence !== null && is_numeric($confidence) && (float) $confidence < self::MIN_AUTO_PASS_CONFIDENCE) {
            $softFlags[] = sprintf(
                'Extraction confidence (%.2f) is below %.2f; Finance review required.',
                (float) $confidence,
                self::MIN_AUTO_PASS_CONFIDENCE
            );
        }
    }

    private function formatPeso(float $amount): string
    {
        return 'PHP ' . number_format($amount, 2, '.', ',');
    }
}
