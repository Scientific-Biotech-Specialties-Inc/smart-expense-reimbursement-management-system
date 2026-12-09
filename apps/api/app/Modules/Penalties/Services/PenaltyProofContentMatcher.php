<?php

namespace App\Modules\Penalties\Services;

use App\Modules\Penalties\Models\PenaltySettlement;
use Carbon\Carbon;

/**
 * Assistive Check #2 content matcher comparing extracted receipt fields against
 * the employee's entered penalty settlement fields and SBSI's receiving account.
 *
 * Never auto-approves or hard-blocks: produces structured comparison details and
 * flags (`matched` vs `flagged`) for Finance verification.
 */
class PenaltyProofContentMatcher
{
    private const AMOUNT_TOLERANCE = 0.01;
    private const MIN_AUTO_PASS_CONFIDENCE = 0.80;

    /**
     * @param array<string, mixed> $extracted
     * @return array{
     *   status: string,
     *   low_confidence: bool,
     *   confidence: ?float,
     *   flags: array<int, string>,
     *   comparisons: array<int, array<string, mixed>>
     * }
     */
    public function match(array $extracted, PenaltySettlement $settlement): array
    {
        $flags = [];
        $comparisons = [];

        // 1. Amount
        $expectedAmount = round((float) $settlement->amount_paid, 2);
        $rawAmount = $extracted['amount'] ?? ($extracted['total_amount'] ?? null);
        if ($rawAmount === null || !is_numeric($rawAmount)) {
            $flags[] = sprintf('Amount could not be extracted from proof (expected PHP %s).', number_format($expectedAmount, 2));
            $comparisons[] = [
                'field' => 'amount',
                'label' => 'Amount Paid',
                'expected' => 'PHP ' . number_format($expectedAmount, 2),
                'extracted' => null,
                'matched' => false,
                'note' => 'Missing from proof',
            ];
        } else {
            $parsedAmount = round((float) $rawAmount, 2);
            $matched = abs($parsedAmount - $expectedAmount) <= self::AMOUNT_TOLERANCE;
            if (!$matched) {
                $flags[] = sprintf(
                    'Extracted amount (PHP %s) differs from entered amount (PHP %s).',
                    number_format($parsedAmount, 2),
                    number_format($expectedAmount, 2)
                );
            }
            $comparisons[] = [
                'field' => 'amount',
                'label' => 'Amount Paid',
                'expected' => 'PHP ' . number_format($expectedAmount, 2),
                'extracted' => 'PHP ' . number_format($parsedAmount, 2),
                'matched' => $matched,
                'note' => $matched ? 'Exact match' : 'Amount mismatch',
            ];
        }

        // 2. Reference Number
        $expectedRef = $this->normalizeRef((string) $settlement->reference_number);
        $rawRef = trim((string) ($extracted['reference_number'] ?? ($extracted['invoice_number'] ?? '')));
        $extractedRefNorm = $this->normalizeRef($rawRef);
        if ($extractedRefNorm === '') {
            $flags[] = 'Reference number could not be extracted from proof; manual verification required.';
            $comparisons[] = [
                'field' => 'reference_number',
                'label' => 'Reference Number',
                'expected' => (string) $settlement->reference_number,
                'extracted' => null,
                'matched' => false,
                'note' => 'Missing from proof',
            ];
        } else {
            $matched = $extractedRefNorm === $expectedRef;
            if (!$matched) {
                $flags[] = "Extracted reference '{$rawRef}' does not match entered reference '{$settlement->reference_number}'.";
            }
            $comparisons[] = [
                'field' => 'reference_number',
                'label' => 'Reference Number',
                'expected' => (string) $settlement->reference_number,
                'extracted' => $rawRef,
                'matched' => $matched,
                'note' => $matched ? 'Exact match' : 'Reference mismatch',
            ];
        }

        // 3. Payment Date
        $tz = (string) config('serms_holidays.timezone', 'Asia/Manila');
        $expectedDate = $settlement->payment_date
            ? Carbon::parse($settlement->payment_date)->timezone($tz)->format('Y-m-d')
            : '';
        $expectedDateFormatted = $expectedDate !== ''
            ? Carbon::parse($expectedDate)->format('M j, Y')
            : '—';
        $rawDate = trim((string) ($extracted['transfer_date'] ?? ($extracted['transaction_date'] ?? '')));

        if ($rawDate === '') {
            $flags[] = 'Payment date could not be extracted from proof; manual verification required.';
            $comparisons[] = [
                'field' => 'payment_date',
                'label' => 'Payment Date',
                'expected' => $expectedDateFormatted,
                'extracted' => null,
                'matched' => false,
                'note' => 'Missing from proof',
            ];
        } else {
            try {
                $normalizedRaw = (string) preg_replace('/\bSept\b\.?/i', 'Sep', $rawDate);
                $parsedDt = Carbon::parse($normalizedRaw, $tz)->setTimezone($tz);
                $parsedDate = $parsedDt->format('Y-m-d');
                $matched = $parsedDate === $expectedDate;
                if (!$matched) {
                    $flags[] = sprintf(
                        'Extracted payment date (%s) does not match entered date (%s).',
                        $parsedDt->format('M j, Y'),
                        $expectedDateFormatted
                    );
                }
                $comparisons[] = [
                    'field' => 'payment_date',
                    'label' => 'Payment Date',
                    'expected' => $expectedDateFormatted,
                    'extracted' => $parsedDt->format('M j, Y'),
                    'matched' => $matched,
                    'note' => $matched ? 'Date matches' : 'Date mismatch',
                ];
            } catch (\Throwable) {
                $flags[] = "Extracted payment date ('{$rawDate}') could not be parsed.";
                $comparisons[] = [
                    'field' => 'payment_date',
                    'label' => 'Payment Date',
                    'expected' => $expectedDateFormatted,
                    'extracted' => $rawDate,
                    'matched' => false,
                    'note' => 'Unparseable date',
                ];
            }
        }

        // 4. Recipient Account (SBSI Account Name / Last 4 Digits)
        $expectedLast4 = substr(preg_replace('/\D/', '', (string) $settlement->recipient_account_number) ?? '', -4);
        $expectedName = trim((string) $settlement->recipient_account_name);
        $extractedLast4 = substr(preg_replace('/\D/', '', (string) ($extracted['account_last4'] ?? '')) ?? '', -4);
        $extractedName = trim((string) ($extracted['recipient_name'] ?? ($extracted['vendor_name'] ?? '')));

        $last4Matches = $expectedLast4 !== '' && $extractedLast4 !== '' && $extractedLast4 === $expectedLast4;
        $nameMatches = $expectedName !== '' && $extractedName !== '' && $this->namesRoughlyMatch($extractedName, $expectedName);

        if ($extractedLast4 === '' && $extractedName === '') {
            $flags[] = 'Recipient account details could not be extracted from proof; manual verification required.';
            $comparisons[] = [
                'field' => 'recipient_account',
                'label' => 'Recipient Account',
                'expected' => $expectedLast4 !== '' ? "{$expectedName} (****{$expectedLast4})" : $expectedName,
                'extracted' => null,
                'matched' => false,
                'note' => 'Missing from proof',
            ];
        } elseif ($expectedLast4 !== '' && $extractedLast4 !== '' && !$last4Matches) {
            $flags[] = "Extracted recipient ending (****{$extractedLast4}) does not match SBSI account ending (****{$expectedLast4}).";
            $comparisons[] = [
                'field' => 'recipient_account',
                'label' => 'Recipient Account',
                'expected' => "{$expectedName} (****{$expectedLast4})",
                'extracted' => trim("{$extractedName} ****{$extractedLast4}"),
                'matched' => false,
                'note' => 'Account mismatch',
            ];
        } elseif ($last4Matches || $nameMatches) {
            $comparisons[] = [
                'field' => 'recipient_account',
                'label' => 'Recipient Account',
                'expected' => $expectedLast4 !== '' ? "{$expectedName} (****{$expectedLast4})" : $expectedName,
                'extracted' => trim(($extractedName ?: 'SBSI') . ($extractedLast4 !== '' ? " (****{$extractedLast4})" : '')),
                'matched' => true,
                'note' => $last4Matches ? 'Account ending matched' : 'Account name matched',
            ];
        } else {
            $flags[] = "Extracted recipient ('{$extractedName}') does not clearly match SBSI account ('{$expectedName}').";
            $comparisons[] = [
                'field' => 'recipient_account',
                'label' => 'Recipient Account',
                'expected' => $expectedLast4 !== '' ? "{$expectedName} (****{$expectedLast4})" : $expectedName,
                'extracted' => $extractedName,
                'matched' => false,
                'note' => 'Needs manual confirmation',
            ];
        }

        // 5. Confidence (< 80% flagged for manual review)
        $rawConfidence = $extracted['confidence'] ?? ($extracted['ocr_confidence_score'] ?? null);
        $confidence = ($rawConfidence !== null && is_numeric($rawConfidence))
            ? round((float) $rawConfidence, 2)
            : null;
        $lowConfidence = $confidence !== null && $confidence < self::MIN_AUTO_PASS_CONFIDENCE;

        if ($lowConfidence) {
            $flags[] = sprintf(
                'OCR confidence (%.0f%%) is below 80%% — manual review required.',
                $confidence * 100
            );
        }

        return [
            'status' => ($flags === [] && !$lowConfidence)
                ? PenaltySettlement::MATCH_MATCHED
                : PenaltySettlement::MATCH_FLAGGED,
            'low_confidence' => $lowConfidence,
            'confidence' => $confidence,
            'flags' => $flags,
            'comparisons' => $comparisons,
        ];
    }

    private function normalizeRef(string $value): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', trim($value)));
    }

    private function namesRoughlyMatch(string $extracted, string $expected): bool
    {
        $a = strtolower((string) preg_replace('/[^a-z0-9\s]/i', '', $extracted));
        $b = strtolower((string) preg_replace('/[^a-z0-9\s]/i', '', $expected));

        if ($a === '' || $b === '') {
            return false;
        }

        if (str_contains($b, $a) || str_contains($a, $b)) {
            return true;
        }

        $tokensA = array_values(array_filter(explode(' ', $a)));
        $tokensB = array_values(array_filter(explode(' ', $b)));
        $shared = array_intersect($tokensA, $tokensB);

        return count($shared) >= 2 || (count($tokensA) === 1 && count($shared) === 1 && strlen($tokensA[0]) >= 3);
    }
}
