<?php

namespace App\Modules\Shared\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Pure-PHP native PDF text extractor and PH bank/e-wallet field parser.
 *
 * Returns null from extractText() when a PDF lacks an embedded text layer (< 20 chars)
 * or is malformed so the caller can fall back to the async ocr-pipeline queue.
 */
class PdfTextExtractor
{
    private const MAX_DECOMPRESSED_STREAM_BYTES = 10485760; // 10MB guard against zlib bombs
    private const MIN_TEXT_LENGTH = 20;
    private const MIN_ALNUM_CHARS = 8;

    /**
     * Extract embedded text operators from a PDF binary without external binaries.
     */
    public function extractText(string $pdfBinary): ?string
    {
        if ($pdfBinary === '' || preg_match('/^(?:\xEF\xBB\xBF)?\s*%PDF-/s', $pdfBinary) !== 1) {
            return null;
        }

        try {
            $streams = $this->extractPdfStreams($pdfBinary);
            if ($streams === []) {
                return null;
            }

            $chunks = [];

            foreach ($streams as [$dict, $rawStream]) {
                if ($rawStream === '' || $this->isBinaryAssetStream($dict)) {
                    continue;
                }

                $decodedStream = $this->decodeStreamPayload($rawStream, $dict);
                if ($decodedStream === null) {
                    continue;
                }

                $streamText = $this->extractTextOperatorsFromStream($decodedStream);
                if ($streamText !== '') {
                    $chunks[] = $streamText;
                }
            }

            $combined = $this->normalizeExtractedText(implode("\n", $chunks));

            if (mb_strlen($combined) < self::MIN_TEXT_LENGTH) {
                return null;
            }

            $alnumCount = preg_match_all('/[A-Za-z0-9]/', $combined);
            if ($alnumCount === false || $alnumCount < self::MIN_ALNUM_CHARS) {
                return null;
            }

            return $combined;
        } catch (\Throwable $e) {
            Log::warning('PdfTextExtractor: failed to extract embedded PDF text.', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Parse structured Philippine bank and e-wallet transfer fields from extracted text.
     *
     * @return array{
     *     amount: ?float,
     *     transfer_fee: ?float,
     *     transfer_date: ?string,
     *     reference_number: ?string,
     *     recipient_name: ?string,
     *     account_last4: ?string,
     *     confidence: float
     * }
     */
    public function parseFields(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $lines = array_values(array_filter(array_map('trim', $lines), fn (string $line) => $line !== ''));

        $transferFee = $this->parseTransferFee($lines, $text);
        $amount = $this->parseAmount($lines, $text);
        $transferDate = $this->parseTransferDate($lines, $text);
        $referenceNumber = $this->parseReferenceNumber($text);
        $recipientName = $this->parseRecipientName($lines);
        $accountLast4 = $this->parseAccountLast4($lines, $text);

        $confidence = 0.0;
        if ($amount !== null) {
            $confidence += 0.35;
        }
        if ($referenceNumber !== null) {
            $confidence += 0.25;
        }
        if ($transferDate !== null) {
            $confidence += 0.20;
        }
        if ($recipientName !== null) {
            $confidence += 0.10;
        }
        if ($accountLast4 !== null) {
            $confidence += 0.10;
        }

        return [
            'amount' => $amount,
            'transfer_fee' => $transferFee,
            'transfer_date' => $transferDate,
            'reference_number' => $referenceNumber,
            'recipient_name' => $recipientName,
            'account_last4' => $accountLast4,
            'confidence' => round($confidence, 2),
        ];
    }

    /**
     * Decode a PDF literal `(...)` or hex `<...>` string token to UTF-8.
     */
    public static function decodePdfString(string $rawToken): string
    {
        $token = trim($rawToken);
        if ($token === '') {
            return '';
        }

        $decoded = '';

        if (str_starts_with($token, '(') && str_ends_with($token, ')')) {
            $inner = substr($token, 1, -1);
            $decoded = (string) preg_replace_callback(
                '/\\\\(\r\n|\n|\r|[0-7]{1,3}|n|r|t|b|f|\(|\)|\\\\)/',
                static function (array $m): string {
                    $seq = $m[1];

                    return match ($seq) {
                        "\r\n", "\n", "\r" => '',
                        'n' => "\n",
                        'r' => "\r",
                        't' => "\t",
                        'b' => "\x08",
                        'f' => "\f",
                        '(' => '(',
                        ')' => ')',
                        '\\' => '\\',
                        default => chr((int) octdec($seq) & 0xFF),
                    };
                },
                $inner
            );
        } elseif (str_starts_with($token, '<') && str_ends_with($token, '>')) {
            $hex = preg_replace('/\s+/', '', substr($token, 1, -1)) ?? '';
            if ($hex !== '' && preg_match('/^[0-9A-Fa-f]+$/', $hex) === 1) {
                if (strlen($hex) % 2 === 1) {
                    $hex .= '0';
                }
                $bin = @hex2bin($hex);
                $decoded = $bin === false ? '' : $bin;
            }
        } else {
            $decoded = $token;
        }

        if ($decoded === '') {
            return '';
        }

        if (str_starts_with($decoded, "\xFE\xFF")) {
            $decoded = (string) mb_convert_encoding(substr($decoded, 2), 'UTF-8', 'UTF-16BE');
        } elseif (str_starts_with($decoded, "\xFF\xFE")) {
            $decoded = (string) mb_convert_encoding(substr($decoded, 2), 'UTF-8', 'UTF-16LE');
        } elseif ($decoded !== '' && strlen($decoded) % 2 === 0 && substr_count($decoded, "\x00") >= strlen($decoded) / 4) {
            // Handle BOM-less UTF-16BE ASCII strings occasionally emitted in PDF Info/TJ hex tokens.
            $decoded = (string) mb_convert_encoding($decoded, 'UTF-8', 'UTF-16BE');
        }

        $clean = @iconv('UTF-8', 'UTF-8//IGNORE', $decoded);

        return $clean === false ? $decoded : $clean;
    }

    /**
     * Extract `[objectDict, streamBytes]` pairs in linear time without crossing `endobj` boundaries.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private function extractPdfStreams(string $pdfBinary): array
    {
        $length = strlen($pdfBinary);
        $cursor = 0;
        $streams = [];

        while ($cursor < $length) {
            $pos = strpos($pdfBinary, 'stream', $cursor);
            if ($pos === false) {
                break;
            }

            $validBefore = $pos === 0 || in_array($pdfBinary[$pos - 1], ["\r", "\n", ' ', "\t", '>', ']'], true);
            $afterPos = $pos + 6;
            $bodyStart = null;

            if ($validBefore && $afterPos < $length) {
                if (substr($pdfBinary, $afterPos, 2) === "\r\n") {
                    $bodyStart = $afterPos + 2;
                } elseif ($pdfBinary[$afterPos] === "\n") {
                    $bodyStart = $afterPos + 1;
                }
            }

            if ($bodyStart === null) {
                $cursor = $afterPos;
                continue;
            }

            $endPos = strpos($pdfBinary, 'endstream', $bodyStart);
            if ($endPos === false) {
                break;
            }

            $rawStream = substr($pdfBinary, $bodyStart, $endPos - $bodyStart);

            // Scope the preceding dictionary to the current object so earlier `endobj` dicts never leak across.
            $headerSlice = substr($pdfBinary, $cursor, $pos - $cursor);
            $lastEndObj = strrpos($headerSlice, 'endobj');
            if ($lastEndObj !== false) {
                $headerSlice = substr($headerSlice, $lastEndObj + 6);
            }
            if (preg_match('/.*\b\d+\s+\d+\s+obj\b/s', $headerSlice, $objMatch, PREG_OFFSET_CAPTURE)) {
                $headerSlice = substr($headerSlice, $objMatch[0][1] + strlen($objMatch[0][0]));
            }

            $dict = '';
            if (preg_match_all('/<<.*?>>/s', $headerSlice, $dictMatches)) {
                $dict = (string) end($dictMatches[0]);
            }

            // Respect declared /Length when stripping the PDF EOL marker so zlib streams ending in 0x0D are preserved.
            if (preg_match('/\/Length\s+(\d+)\b/', $dict, $lenMatch)) {
                $declaredLen = (int) $lenMatch[1];
                $rawLen = strlen($rawStream);
                if ($declaredLen > 0 && $declaredLen <= $rawLen && ($rawLen - $declaredLen) <= 2) {
                    $rawStream = substr($rawStream, 0, $declaredLen);
                } else {
                    $rawStream = (string) preg_replace('/(?:\r\n|\n|\r)$/', '', $rawStream);
                }
            } else {
                $rawStream = (string) preg_replace('/(?:\r\n|\n|\r)$/', '', $rawStream);
            }

            $streams[] = [$dict, $rawStream];
            $cursor = $endPos + 9;
        }

        return $streams;
    }

    private function isBinaryAssetStream(string $dict): bool
    {
        if ($dict === '') {
            return false;
        }

        return preg_match('/\/Subtype\s*\/Image\b|\/(?:DCTDecode|JPXDecode|JBIG2Decode|CCITTFaxDecode)\b/i', $dict) === 1;
    }

    private function decodeStreamPayload(string $rawStream, string $dict): ?string
    {
        $hasFlate = preg_match('/\/FlateDecode\b/i', $dict) === 1;

        $uncompressed = @gzuncompress($rawStream, self::MAX_DECOMPRESSED_STREAM_BYTES);
        if (is_string($uncompressed)) {
            return $uncompressed;
        }

        $inflated = @gzinflate($rawStream, self::MAX_DECOMPRESSED_STREAM_BYTES);
        if (is_string($inflated)) {
            return $inflated;
        }

        if ($hasFlate) {
            return null;
        }

        // Uncompressed PDF content streams contain readable text operators (Tj / TJ).
        if (preg_match('/\bT[jJ]\b|\bBT\b/', $rawStream) === 1) {
            return $rawStream;
        }

        return null;
    }

    private function extractTextOperatorsFromStream(string $stream): string
    {
        $pattern = '/(?<tj_str>(?<paren>\((?:[^()\\\\]|\\\\.|(?&paren))*\))|<[0-9A-Fa-f\s]+>)\s*(?<tj_op>Tj|\'|")'
            . '|(?<tj_arr>\[(?:[^\[\]()<>]|(?&paren)|<[0-9A-Fa-f\s]+>)*\])\s*TJ'
            . '|(?<td_dx>-?\d+(?:\.\d+)?)\s+(?<td_dy>-?\d+(?:\.\d+)?)\s+T[dD]'
            . '|(?<tm>(?:-?\d+(?:\.\d+)?\s+){5}-?\d+(?:\.\d+)?)\s+Tm'
            . '|\b(?<ctrl>BT|T\*)\b/s';

        if (!preg_match_all($pattern, $stream, $ops, PREG_SET_ORDER)) {
            return '';
        }

        $buffer = '';
        $currentY = 0.0;
        $lastPrintedY = null;

        $appendSeparator = static function (string &$buf, ?float $prevY, float $currY): void {
            if ($buf === '' || $prevY === null) {
                return;
            }
            if (abs($currY - $prevY) > 1.0) {
                if (!str_ends_with($buf, "\n")) {
                    $buf .= "\n";
                }
            } elseif (!preg_match('/[\s\n]$/', $buf)) {
                $buf .= ' ';
            }
        };

        foreach ($ops as $op) {
            if (!empty($op['tj_str'])) {
                $operator = $op['tj_op'] ?? 'Tj';
                if ($operator === "'" || $operator === '"') {
                    $currentY -= 12.0;
                }
                $appendSeparator($buffer, $lastPrintedY, $currentY);
                $decoded = self::decodePdfString($op['tj_str']);
                if ($decoded !== '') {
                    $buffer .= $decoded;
                    $lastPrintedY = $currentY;
                }
                continue;
            }

            if (!empty($op['tj_arr'])) {
                $appendSeparator($buffer, $lastPrintedY, $currentY);
                $decoded = $this->decodeTjArray($op['tj_arr'], $buffer);
                if ($decoded !== '') {
                    $buffer .= $decoded;
                    $lastPrintedY = $currentY;
                }
                continue;
            }

            if (isset($op['td_dy']) && $op['td_dy'] !== '') {
                $currentY += (float) $op['td_dy'];
                continue;
            }

            if (!empty($op['tm'])) {
                $coords = preg_split('/\s+/', trim($op['tm'])) ?: [];
                if (isset($coords[5])) {
                    $currentY = (float) $coords[5];
                }
                continue;
            }

            if (!empty($op['ctrl'])) {
                if ($op['ctrl'] === 'BT') {
                    $currentY = 0.0;
                } elseif ($op['ctrl'] === 'T*') {
                    $currentY -= 12.0;
                }
            }
        }

        return $buffer;
    }

    private function decodeTjArray(string $arrayToken, string $existingBuffer): string
    {
        $pattern = '/(?<item>(?<paren>\((?:[^()\\\\]|\\\\.|(?&paren))*\))|<[0-9A-Fa-f\s]+>|(?<kern>-?\d+(?:\.\d+)?))/s';
        if (!preg_match_all($pattern, $arrayToken, $items, PREG_SET_ORDER)) {
            return '';
        }

        $segment = '';

        foreach ($items as $item) {
            if (isset($item['kern']) && $item['kern'] !== '') {
                $kerning = (float) $item['kern'];
                $current = $existingBuffer . $segment;
                if ($kerning <= -200.0 && $current !== '' && !preg_match('/[\s\n]$/', $current)) {
                    $segment .= ' ';
                }
                continue;
            }

            $segment .= self::decodePdfString($item['item']);
        }

        return $segment;
    }

    private function normalizeExtractedText(string $raw): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
        $normalized = [];

        foreach ($lines as $line) {
            $clean = trim((string) preg_replace('/[ \t]+/', ' ', $line));
            if ($clean !== '') {
                $normalized[] = $clean;
            }
        }

        return implode("\n", $normalized);
    }

    /**
     * @param array<int, string> $lines
     */
    private function parseTransferFee(array $lines, string $text): ?float
    {
        foreach ($lines as $line) {
            if (preg_match('/\b(?:Transfer|Convenience|Service|Transaction|InstaPay|PESONet|Bank)?\s*Fee\b\s*[:\-]?\s*(?:PHP|Php|PhP|₱|P)?\s*([0-9]{1,3}(?:,[0-9]{3})*(?:\.[0-9]{1,2})?|[0-9]+(?:\.[0-9]{1,2})?)/i', $line, $m)) {
                return round((float) str_replace(',', '', $m[1]), 2);
            }
            if (preg_match('/\b(?:Transfer|Convenience|Service|Transaction|InstaPay|PESONet|Bank)?\s*Fee\b\s*[:\-]?\s*(?:Free|Waived)\b/i', $line)) {
                return 0.0;
            }
        }

        if (preg_match('/\b(?:Transfer|Convenience|Service|Transaction|InstaPay|PESONet|Bank)?\s*Fee\b\s*[:\-]?\s*(?:PHP|Php|PhP|₱|P)?\s*([0-9]{1,3}(?:,[0-9]{3})*(?:\.[0-9]{1,2})?|[0-9]+(?:\.[0-9]{1,2})?)/i', $text, $m)) {
            return round((float) str_replace(',', '', $m[1]), 2);
        }

        return null;
    }

    /**
     * @param array<int, string> $lines
     */
    private function parseAmount(array $lines, string $text): ?float
    {
        foreach ($lines as $line) {
            if (preg_match('/\b(?:Fee|Charge|Balance)\b/i', $line)) {
                continue;
            }
            if (preg_match('/\b(?:Transfer\s+Amount|Amount\s+(?:Sent|Transferred|Paid|Credited)|Net\s+Amount|Amount)\b\s*[:\-]?\s*(?:PHP|Php|PhP|₱|P)?\s*([0-9]{1,3}(?:,[0-9]{3})*(?:\.[0-9]{1,2})?|[0-9]+(?:\.[0-9]{1,2})?)/i', $line, $m)) {
                return round((float) str_replace(',', '', $m[1]), 2);
            }
        }

        foreach ($lines as $line) {
            if (preg_match('/\b(?:Fee|Charge|Balance)\b/i', $line)) {
                continue;
            }
            if (preg_match('/\bTotal(?:\s+Amount)?\b\s*[:\-]?\s*(?:PHP|Php|PhP|₱|P)?\s*([0-9]{1,3}(?:,[0-9]{3})*(?:\.[0-9]{1,2})?|[0-9]+(?:\.[0-9]{1,2})?)/i', $line, $m)) {
                return round((float) str_replace(',', '', $m[1]), 2);
            }
        }

        foreach ($lines as $line) {
            if (preg_match('/\b(?:Fee|Charge|Balance)\b/i', $line)) {
                continue;
            }
            if (preg_match('/(?:PHP|Php|PhP|₱)\s*([0-9]{1,3}(?:,[0-9]{3})*(?:\.[0-9]{2}))/', $line, $m)) {
                return round((float) str_replace(',', '', $m[1]), 2);
            }
        }

        if (preg_match('/\bAmount\b\s*[:\-]?\s*(?:PHP|Php|PhP|₱|P)?\s*([0-9]{1,3}(?:,[0-9]{3})*(?:\.[0-9]{1,2})?|[0-9]+(?:\.[0-9]{1,2})?)/i', $text, $m)) {
            return round((float) str_replace(',', '', $m[1]), 2);
        }

        return null;
    }

    /**
     * @param array<int, string> $lines
     */
    private function parseTransferDate(array $lines, string $text): ?string
    {
        $datePatterns = [
            '/\b(\d{4}[-\/]\d{2}[-\/]\d{2}(?:\s+\d{1,2}:\d{2}(?::\d{2})?(?:\s*[AP]M)?)?)\b/i',
            '/\b((?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sept?|Oct|Nov|Dec)[a-z]*\.?\s+\d{1,2},?\s+\d{4}(?:\s+(?:at\s+)?\d{1,2}:\d{2}(?::\d{2})?(?:\s*[AP]M)?)?)\b/i',
            '/\b(\d{1,2}\s+(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sept?|Oct|Nov|Dec)[a-z]*\.?\s+\d{4}(?:\s+\d{1,2}:\d{2}(?::\d{2})?(?:\s*[AP]M)?)?)\b/i',
            '/\b(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4}(?:\s+\d{1,2}:\d{2}(?::\d{2})?(?:\s*[AP]M)?)?)\b/i',
        ];

        // Pass 1: explicit transfer/transaction date labels take priority over generic/printed dates.
        foreach ($lines as $line) {
            if (!preg_match('/\b(?:Transfer\s+Date|Transaction\s+Date|Value\s+Date|Posting\s+Date|Date\s*&\s*Time|Timestamp|Processed\s+On)\b/i', $line)) {
                continue;
            }
            $parsed = $this->matchDatePatterns($line, $datePatterns);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        // Pass 2: generic Date / Created On labels (excluding Printed/Generated/Exported dates).
        foreach ($lines as $line) {
            if (preg_match('/\b(?:Printed|Generated|Exported)\s+Date\b/i', $line)) {
                continue;
            }
            if (!preg_match('/\b(?:Created\s+On|Date)\b/i', $line)) {
                continue;
            }
            $parsed = $this->matchDatePatterns($line, $datePatterns);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        return $this->matchDatePatterns($text, $datePatterns);
    }

    /**
     * @param array<int, string> $patterns
     */
    private function matchDatePatterns(string $subject, array $patterns): ?string
    {
        foreach ($patterns as $pattern) {
            if (!preg_match($pattern, $subject, $m)) {
                continue;
            }

            $raw = $m[1];
            $normalized = (string) preg_replace(['/\bSept\b\.?/i', '/\s+at\s+/i'], ['Sep', ' '], $raw);

            try {
                if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})(.*)$/', $normalized, $slash)) {
                    $first = (int) $slash[1];
                    $second = (int) $slash[2];
                    $year = $slash[3];
                    $timePart = trim($slash[4]);
                    $isoDate = $first > 12
                        ? sprintf('%04d-%02d-%02d', (int) $year, $second, $first)
                        : sprintf('%04d-%02d-%02d', (int) $year, $first, $second);
                    $normalized = $timePart !== '' ? "{$isoDate} {$timePart}" : $isoDate;
                }

                $dt = Carbon::parse($normalized);

                return preg_match('/\d{1,2}:\d{2}/', $raw) === 1
                    ? $dt->format('Y-m-d H:i:s')
                    : $dt->format('Y-m-d');
            } catch (\Throwable) {
                continue;
            }
        }

        return null;
    }

    private function parseReferenceNumber(string $text): ?string
    {
        $pattern = '/\b(?:Reference\s*(?:No\.?|Number|#)|Ref\.?\s*(?:No\.?|Number|#)|Ref(?=\s*[:#])|Trace\s*(?:No\.?|Number)|Transaction\s*(?:ID|No\.?|Ref)|Confirmation\s*(?:No\.?|Number))\s*[:\-#]*\s*([A-Z0-9][A-Z0-9\-_]{4,60})/i';

        if (!preg_match_all($pattern, $text, $matches, PREG_SET_ORDER)) {
            return null;
        }

        foreach ($matches as $match) {
            $candidate = trim($match[1], " \t\r\n.,;:");
            if (preg_match('/\d/', $candidate) === 1) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param array<int, string> $lines
     */
    private function parseRecipientName(array $lines): ?string
    {
        foreach ($lines as $line) {
            if (!preg_match('/^(?:Recipient(?:\s+Name)?|Beneficiary(?:\s+Name)?|Account\s+Name|Receiver(?:\s+Name)?|Sent\s+To|Paid\s+To|To)\s*[:\-]\s*(.+)$/i', $line, $m)) {
                continue;
            }

            $value = trim($m[1]);
            $value = trim((string) preg_replace('/\s*(?:[\(\[]?\s*(?:\*{2,}|x{2,}|X{2,}|•{2,})[\-\s]*\d{4}\s*[\)\]]?|\-\s*(?:\*{2,}|x{2,}|X{2,}|•{2,})\d{4})\s*$/u', '', $value));
            $value = trim($value, " \t\r\n-|");

            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param array<int, string> $lines
     */
    private function parseAccountLast4(array $lines, string $text): ?string
    {
        $senderLinePattern = '/^(?:From|Sender|Source(?:\s+Account)?|Debit\s+Account)\b/iu';
        $maskedLast4Pattern = '/(?:\*{2,}|x{2,}|X{2,}|•{2,}|ending\s+in)[\-\s]*(\d{4})\b/iu';

        foreach ($lines as $line) {
            if (preg_match($senderLinePattern, $line)) {
                continue;
            }
            if (preg_match('/\b(?:To|Recipient|Beneficiary|Destination|Credit\s+Account|Account\s+No\.?|Account\s+Number)\b/iu', $line)) {
                if (preg_match($maskedLast4Pattern, $line, $m)) {
                    return $m[1];
                }
                if (preg_match('/\b\d{4,16}(\d{4})\b/', $line, $m)) {
                    return $m[1];
                }
            }
        }

        // Section-aware scan (mirrors ocr-pipeline _find_recipient): number may
        // sit on following lines under a recipient label, spaced in groups.
        $recipientSectionPattern = '/^\s*(?:You\s+have\s+sent\s+money\s+to|Sent\s+money\s+to|To\s+Account|Recipient(?:\s+Name)?|Beneficiary(?:\s+Name)?|Account\s+Name|Receiver(?:\s+Name)?|Sent\s+To|Paid\s+To|Destination|To)\b\s*[:\-]?\s*(.*)$/iu';
        $sectionStopPattern = '/^\s*(?:Amount|Fee|Charge|Reference|Ref\.?|Transaction\s+Date|Date\s*&\s*Time|Balance)\b/iu';
        foreach ($lines as $idx => $line) {
            if (!preg_match($recipientSectionPattern, $line, $sectionMatch)) {
                continue;
            }

            $candidates = [trim((string) ($sectionMatch[1] ?? ''))];
            $lineCount = count($lines);
            for ($j = $idx + 1; $j < $lineCount && $j <= $idx + 4; $j++) {
                $following = $lines[$j];
                if (preg_match('/^\s*[-_=]{3,}\s*$/', $following)
                    || preg_match($sectionStopPattern, $following) === 1
                    || preg_match($senderLinePattern, $following) === 1) {
                    break;
                }
                $candidates[] = $following;
            }

            $maskedFallback = null;
            foreach ($candidates as $candidate) {
                if ($candidate === '') {
                    continue;
                }
                // Money/date lines are never the recipient account number.
                if (preg_match('/(?:PHP|Php|PhP|₱)/u', $candidate) === 1
                    || preg_match('/\b\d{1,3}(?:,\d{3})*\.\d{2}\b/', $candidate) === 1
                    || preg_match('/\b(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sept?|Oct|Nov|Dec)[a-z]*\.?\s+\d{1,2}/i', $candidate) === 1) {
                    continue;
                }
                $joinedDigits = preg_replace('/\D/', '', $candidate) ?? '';
                if (strlen($joinedDigits) >= 7) {
                    return substr($joinedDigits, -4);
                }
                if ($maskedFallback === null && preg_match($maskedLast4Pattern, $candidate, $maskMatch) === 1) {
                    $maskedFallback = $maskMatch[1];
                }
            }

            return $maskedFallback;
        }

        // Standalone local mobile (GCash Express Send: masked-name line, then a
        // spaced "+63 ..." number, then "Sent via GCash" — no recipient label
        // and no masked ending). Strict mobile shape only, before any
        // Amount/Fee/Reference/Date stop line, outside a From section.
        $mobileStopPattern = '/^\s*(?:Amount|Total\s+Amount|Fee|Charge|Reference|Ref\.?|Transaction\s+Date|Date\s*&\s*Time|Balance)\b/iu';
        $inFromSection = false;
        foreach ($lines as $line) {
            if (preg_match($senderLinePattern, $line) === 1) {
                $inFromSection = true;
                continue;
            }
            if (preg_match($recipientSectionPattern, $line) === 1) {
                $inFromSection = false;
                continue;
            }
            if ($inFromSection) {
                continue;
            }
            if (preg_match($mobileStopPattern, $line) === 1) {
                break;
            }
            $mobileLast4 = $this->standaloneMobileLast4($line);
            if ($mobileLast4 !== null) {
                return $mobileLast4;
            }
        }

        foreach ($lines as $line) {
            if (preg_match($senderLinePattern, $line)) {
                continue;
            }
            if (preg_match($maskedLast4Pattern, $line, $m)) {
                return $m[1];
            }
        }

        $nonSenderLines = array_values(array_filter(
            $lines,
            fn (string $line): bool => preg_match($senderLinePattern, $line) !== 1
        ));
        $filteredText = implode("\n", $nonSenderLines);
        if ($filteredText !== '' && preg_match($maskedLast4Pattern, $filteredText, $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * Last 4 of a standalone PH mobile line (spaced/contiguous/dashed), else null.
     */
    private function standaloneMobileLast4(string $line): ?string
    {
        $trimmed = trim($line);
        if (preg_match('/^\+?[\d\s\-]+$/', $trimmed) !== 1) {
            return null;
        }

        $joined = preg_replace('/\D/', '', $trimmed) ?? '';

        return preg_match('/^(?:63|0)9\d{9}$/', $joined) === 1 ? substr($joined, -4) : null;
    }
}
