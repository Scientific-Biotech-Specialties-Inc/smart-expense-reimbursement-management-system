<?php

namespace App\Modules\Reimbursements\Services;

use App\Modules\Reimbursements\Models\PayoutProof;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Synchronous Check #1 metadata and tamper scanner for PDF, PNG, and JPEG payout proofs.
 */
class ProofMetadataScanner
{
    public const MAX_FILE_BYTES = 2097152; // 2MB
    private const MAX_MOD_DATE_DRIFT_SECONDS = 60;

    /**
     * @var array<int, string>
     */
    public const EDITOR_BLOCKLIST = [
        'photoshop',
        'canva',
        'ilovepdf',
        'smallpdf',
        'sejda',
        'foxit',
        'microsoft word',
        'libreoffice',
        'figma',
        'gimp',
        'acrobat pro',
    ];

    /**
     * Inspect uploaded proof bytes for format integrity and tampering metadata.
     *
     * @return array{status: string, flags: array, file_hash: string, reason: ?string}
     */
    public function scan(string $binaryContent, string $mimeType, string $proofStage): array
    {
        $fileHash = hash('sha256', $binaryContent);
        $normalizedMime = $this->normalizeMimeType($mimeType);

        $flags = [
            'mime_type' => $normalizedMime,
            'proof_stage' => $proofStage,
            'size_bytes' => strlen($binaryContent),
            'matched_editors' => [],
            'issues' => [],
        ];

        if ($binaryContent === '') {
            $flags['issues'][] = 'empty_file';

            return $this->tamperResult($flags, $fileHash, 'Uploaded proof file is empty.');
        }

        if (strlen($binaryContent) > self::MAX_FILE_BYTES) {
            $flags['issues'][] = 'file_too_large';

            return $this->tamperResult($flags, $fileHash, 'Uploaded proof exceeds the 2MB maximum file size.');
        }

        if (!in_array($normalizedMime, ['application/pdf', 'image/png', 'image/jpeg'], true)) {
            $flags['issues'][] = 'unsupported_mime_type';

            return $this->tamperResult($flags, $fileHash, "Unsupported proof file type '{$normalizedMime}'.");
        }

        if ($proofStage === PayoutProof::STAGE_DISPUTE_OFFICIAL_PDF && $normalizedMime !== 'application/pdf') {
            $flags['issues'][] = 'official_pdf_required';

            return $this->tamperResult(
                $flags,
                $fileHash,
                'Official bank or e-wallet statement disputes strictly require an unedited PDF file.'
            );
        }

        if (!$this->matchesMagicBytes($binaryContent, $normalizedMime)) {
            $flags['issues'][] = 'mime_magic_mismatch';

            return $this->tamperResult(
                $flags,
                $fileHash,
                "File signature does not match declared MIME type '{$normalizedMime}'."
            );
        }

        try {
            return match ($normalizedMime) {
                'application/pdf' => $this->scanPdf($binaryContent, $flags, $fileHash),
                'image/png' => $this->scanPng($binaryContent, $flags, $fileHash),
                'image/jpeg' => $this->scanJpeg($binaryContent, $flags, $fileHash),
            };
        } catch (\Throwable $e) {
            Log::warning('ProofMetadataScanner: unexpected error scanning proof metadata.', [
                'mime_type' => $normalizedMime,
                'proof_stage' => $proofStage,
                'file_hash' => $fileHash,
                'error' => $e->getMessage(),
            ]);

            $flags['issues'][] = 'malformed_file';

            return $this->tamperResult($flags, $fileHash, 'Uploaded proof file is malformed and could not be verified.');
        }
    }

    private function normalizeMimeType(string $mimeType): string
    {
        $clean = strtolower(trim(explode(';', $mimeType)[0]));

        return $clean === 'image/jpg' ? 'image/jpeg' : $clean;
    }

    private function matchesMagicBytes(string $binaryContent, string $mimeType): bool
    {
        return match ($mimeType) {
            'application/pdf' => preg_match('/^(?:\xEF\xBB\xBF)?\s*%PDF-\d\.\d/', substr($binaryContent, 0, 32)) === 1,
            'image/png' => str_starts_with($binaryContent, "\x89PNG\r\n\x1a\n"),
            'image/jpeg' => str_starts_with($binaryContent, "\xFF\xD8\xFF"),
            default => false,
        };
    }

    /**
     * @param array<string, mixed> $flags
     * @return array{status: string, flags: array, file_hash: string, reason: ?string}
     */
    private function scanPdf(string $binaryContent, array $flags, string $fileHash): array
    {
        $reasons = [];

        $eofCount = substr_count($binaryContent, '%%EOF');
        $flags['eof_count'] = $eofCount;

        // Strip binary stream payloads in O(n) without regex backtracking so large/unclosed streams fail closed.
        $dictionaryText = $this->stripPdfStreams($binaryContent);
        if ($dictionaryText === null) {
            $flags['issues'][] = 'malformed_pdf_stream';

            return $this->tamperResult($flags, $fileHash, 'Malformed PDF: unclosed stream block.');
        }

        $hasDigitalSignature = preg_match('/\/(?:Type\s*\/Sig|FT\s*\/Sig|Sig)\b/', $dictionaryText) === 1
            || preg_match('/\/ByteRange\b/', $dictionaryText) === 1;
        $flags['has_digital_signature'] = $hasDigitalSignature;

        if ($eofCount === 0) {
            $flags['issues'][] = 'missing_eof_marker';
            $reasons[] = 'Malformed PDF: missing %%EOF marker.';
        } elseif ($eofCount > 1 && !$hasDigitalSignature) {
            $flags['issues'][] = 'multiple_eof_without_signature';
            $reasons[] = "PDF contains {$eofCount} incremental saves (%%EOF) without a digital signature.";
        }

        try {
            $softwareValues = [];
            foreach (['Producer', 'Creator'] as $key) {
                $values = $this->extractPdfInfoFields($dictionaryText, $key);
                if ($values !== []) {
                    foreach ($values as $value) {
                        $softwareValues[] = $value;
                    }
                    $flags[strtolower($key)] = count($values) === 1 ? $values[0] : $values;
                }
            }

            $xmpPackets = $this->extractXmpPackets($binaryContent);
            $this->inspectXmpPackets($xmpPackets, $softwareValues, $flags, $reasons);

            $matchedEditors = $this->matchEditorBlocklist($softwareValues);
            if ($matchedEditors !== []) {
                $flags['matched_editors'] = $matchedEditors;
                $flags['issues'][] = 'editor_signature_detected';
                $reasons[] = 'Disallowed editing software detected in PDF metadata: ' . implode(', ', $matchedEditors) . '.';
            }

            $rawCreateDates = $this->extractPdfInfoFields($dictionaryText, 'CreationDate');
            $rawModDates = $this->extractPdfInfoFields($dictionaryText, 'ModDate');
            $flags['create_date'] = $rawCreateDates === [] ? null : end($rawCreateDates);
            $flags['mod_date'] = $rawModDates === [] ? null : end($rawModDates);

            $this->evaluateDateDrift($rawCreateDates, $rawModDates, $flags, $reasons, 'PDF');
        } catch (\RuntimeException $e) {
            Log::warning('ProofMetadataScanner: malformed PDF metadata encountered.', [
                'file_hash' => $fileHash,
                'error' => $e->getMessage(),
            ]);

            if (!in_array('malformed_pdf_metadata', $flags['issues'], true)) {
                $flags['issues'][] = 'malformed_pdf_metadata';
            }

            return $this->tamperResult($flags, $fileHash, $e->getMessage());
        }

        if ($flags['issues'] !== []) {
            return $this->tamperResult($flags, $fileHash, implode(' ', $reasons));
        }

        return [
            'status' => PayoutProof::METADATA_PASSED,
            'flags' => $flags,
            'file_hash' => $fileHash,
            'reason' => null,
        ];
    }

    /**
     * @param array<string, mixed> $flags
     * @return array{status: string, flags: array, file_hash: string, reason: ?string}
     */
    private function scanPng(string $binaryContent, array $flags, string $fileHash): array
    {
        $length = strlen($binaryContent);
        $offset = 8;
        $sawIend = false;
        $exifPresent = false;
        $reasons = [];
        $candidateTexts = [];
        $xmpPackets = [];

        while ($offset + 12 <= $length) {
            $header = unpack('Nlen', substr($binaryContent, $offset, 4));
            $chunkLen = $header['len'] ?? -1;
            $chunkType = substr($binaryContent, $offset + 4, 4);

            if (
                $chunkLen < 0
                || $chunkLen > self::MAX_FILE_BYTES
                || preg_match('/^[A-Za-z]{4}$/', $chunkType) !== 1
                || ($offset + 12 + $chunkLen) > $length
            ) {
                $flags['issues'][] = 'malformed_png_chunks';

                return $this->tamperResult($flags, $fileHash, 'Malformed PNG chunk structure detected.');
            }

            $chunkData = substr($binaryContent, $offset + 8, $chunkLen);
            $offset += 12 + $chunkLen;

            if ($chunkType === 'tEXt') {
                $candidateTexts[] = str_replace("\0", ' ', $chunkData);
            } elseif ($chunkType === 'zTXt') {
                $decoded = $this->decodePngZtxt($chunkData);
                if ($decoded !== null) {
                    $candidateTexts[] = $decoded;
                }
            } elseif ($chunkType === 'iTXt') {
                $decoded = $this->decodePngItxt($chunkData);
                if ($decoded !== null) {
                    $candidateTexts[] = $decoded;
                    if (str_contains($decoded, 'xmpmeta') || str_contains($decoded, 'xmp:')) {
                        $xmpPackets[] = $decoded;
                    }
                }
            } elseif ($chunkType === 'eXIf') {
                $exifPresent = true;
                $exifResult = $this->readExifFromBytes($chunkData);
                if ($exifResult !== null) {
                    $this->inspectExifArray($exifResult, $flags, $candidateTexts, $reasons);
                }
            } elseif ($chunkType === 'IEND') {
                $sawIend = true;
                break;
            }
        }

        if (!$sawIend) {
            $flags['issues'][] = 'malformed_png_chunks';

            return $this->tamperResult($flags, $fileHash, 'Malformed PNG: missing IEND chunk.');
        }

        $flags['exif_present'] = $exifPresent;
        $this->inspectXmpPackets($xmpPackets, $candidateTexts, $flags, $reasons);

        return $this->finalizeImageScan($candidateTexts, $exifPresent, 'PNG', $flags, $reasons, $fileHash);
    }

    /**
     * @param array<string, mixed> $flags
     * @return array{status: string, flags: array, file_hash: string, reason: ?string}
     */
    private function scanJpeg(string $binaryContent, array $flags, string $fileHash): array
    {
        $reasons = [];
        $candidateTexts = [];
        $exifPresent = false;

        $exif = $this->readExifFromBytes($binaryContent);
        if ($exif !== null) {
            $sections = strtoupper((string) ($exif['FILE']['SectionsFound'] ?? ''));
            $hasIfdOrExif = str_contains($sections, 'IFD0') || str_contains($sections, 'EXIF');
            $hasExifFields = isset($exif['IFD0']['Software'])
                || isset($exif['IFD0']['DateTime'])
                || isset($exif['EXIF']['DateTimeOriginal'])
                || isset($exif['IFD0']['Make'])
                || isset($exif['IFD0']['Model']);

            $exifPresent = $hasIfdOrExif || $hasExifFields;
            $this->inspectExifArray($exif, $flags, $candidateTexts, $reasons);
        }

        $this->inspectXmpPackets($this->extractXmpPackets($binaryContent), $candidateTexts, $flags, $reasons);
        $flags['exif_present'] = $exifPresent;

        return $this->finalizeImageScan($candidateTexts, $exifPresent, 'JPEG', $flags, $reasons, $fileHash);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readExifFromBytes(string $bytes): ?array
    {
        $stream = @fopen('php://temp', 'r+b');
        if ($stream === false) {
            return null;
        }

        try {
            fwrite($stream, $bytes);
            rewind($stream);
            $data = @exif_read_data($stream, 'ANY_TAG', true);

            return is_array($data) ? $data : null;
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param array<string, mixed> $exif
     * @param array<string, mixed> $flags
     * @param array<int, string> $candidateTexts
     * @param array<int, string> $reasons
     */
    private function inspectExifArray(array $exif, array &$flags, array &$candidateTexts, array &$reasons): void
    {
        foreach (['IFD0', 'EXIF', 'COMMENT', 'COMPUTED'] as $section) {
            if (!isset($exif[$section]) || !is_array($exif[$section])) {
                continue;
            }
            foreach ($exif[$section] as $key => $val) {
                if (is_string($val) && trim($val) !== '') {
                    // Ignore GD's harmless built-in JPEG encoder comment
                    if ($section === 'COMMENT' && str_contains($val, 'CREATOR: gd-jpeg')) {
                        continue;
                    }
                    $candidateTexts[] = $val;
                    if (in_array((string) $key, ['Software', 'ProcessingSoftware', 'DateTime', 'DateTimeOriginal'], true)) {
                        $flags['exif_' . strtolower((string) $key)] = trim($val);
                    }
                }
            }
        }

        $dateOriginal = $exif['EXIF']['DateTimeOriginal'] ?? $exif['IFD0']['DateTimeOriginal'] ?? null;
        $dateTime = $exif['IFD0']['DateTime'] ?? $exif['EXIF']['DateTime'] ?? null;

        if (is_string($dateOriginal) && is_string($dateTime)) {
            $origTs = $this->parseExifDate($dateOriginal);
            $modTs = $this->parseExifDate($dateTime);
            if ($origTs !== null && $modTs !== null && ($modTs - $origTs) > self::MAX_MOD_DATE_DRIFT_SECONDS) {
                $flags['issues'][] = 'exif_datetime_mismatch';
                $reasons[] = 'Image EXIF DateTime exceeds DateTimeOriginal by more than ' . self::MAX_MOD_DATE_DRIFT_SECONDS . ' seconds.';
            }
        }
    }

    private function decodePngZtxt(string $data): ?string
    {
        $nullPos = strpos($data, "\0");
        if ($nullPos === false || $nullPos + 2 > strlen($data)) {
            return null;
        }

        $keyword = substr($data, 0, $nullPos);
        $compressed = substr($data, $nullPos + 2);
        $decompressed = @gzuncompress($compressed, self::MAX_FILE_BYTES);

        return is_string($decompressed) ? ($keyword . ' ' . $decompressed) : null;
    }

    private function decodePngItxt(string $data): ?string
    {
        $firstNull = strpos($data, "\0");
        if ($firstNull === false || $firstNull + 3 > strlen($data)) {
            return null;
        }

        $keyword = substr($data, 0, $firstNull);
        $compressionFlag = ord($data[$firstNull + 1]);
        $pos = $firstNull + 3; // skip compression flag + compression method

        $langNull = strpos($data, "\0", $pos);
        if ($langNull === false) {
            return null;
        }
        $pos = $langNull + 1;

        $transNull = strpos($data, "\0", $pos);
        if ($transNull === false) {
            return null;
        }
        $text = substr($data, $transNull + 1);

        if ($compressionFlag === 1) {
            $decompressed = @gzuncompress($text, self::MAX_FILE_BYTES);
            $text = is_string($decompressed) ? $decompressed : '';
        }

        return trim($keyword . ' ' . $text);
    }

    /**
     * Strip PDF `stream ... endstream` payloads in linear time without regex backtracking.
     * Returns null when a stream opening lacks a matching `endstream` (fail-closed).
     */
    private function stripPdfStreams(string $binaryContent): ?string
    {
        $length = strlen($binaryContent);
        $cursor = 0;
        $output = '';

        while ($cursor < $length) {
            $pos = strpos($binaryContent, 'stream', $cursor);
            if ($pos === false) {
                $output .= substr($binaryContent, $cursor);
                break;
            }

            $validBefore = $pos === 0 || in_array($binaryContent[$pos - 1], ["\r", "\n", ' ', "\t", '>', ']'], true);
            $afterPos = $pos + 6;
            $bodyStart = null;

            if ($validBefore && $afterPos < $length) {
                if (substr($binaryContent, $afterPos, 2) === "\r\n") {
                    $bodyStart = $afterPos + 2;
                } elseif ($binaryContent[$afterPos] === "\n") {
                    $bodyStart = $afterPos + 1;
                }
            }

            if ($bodyStart === null) {
                $output .= substr($binaryContent, $cursor, $afterPos - $cursor);
                $cursor = $afterPos;
                continue;
            }

            $endPos = strpos($binaryContent, 'endstream', $bodyStart);
            if ($endPos === false) {
                return null;
            }

            $output .= substr($binaryContent, $cursor, $pos - $cursor) . "\n";
            $cursor = $endPos + 9;
        }

        return $output;
    }

    /**
     * @param array<int, string> $candidateTexts
     * @param array<string, mixed> $flags
     * @param array<int, string> $reasons
     * @return array{status: string, flags: array, file_hash: string, reason: ?string}
     */
    private function finalizeImageScan(
        array $candidateTexts,
        bool $exifPresent,
        string $formatLabel,
        array $flags,
        array $reasons,
        string $fileHash
    ): array {
        $matchedEditors = $this->matchEditorBlocklist($candidateTexts);
        if ($matchedEditors !== []) {
            $flags['matched_editors'] = array_values(array_unique(array_merge($flags['matched_editors'], $matchedEditors)));
            $flags['issues'][] = 'editor_signature_detected';
            $reasons[] = "Disallowed editing software detected in {$formatLabel} metadata: " . implode(', ', $flags['matched_editors']) . '.';
        }

        if ($flags['issues'] !== []) {
            return $this->tamperResult($flags, $fileHash, implode(' ', $reasons));
        }

        return [
            'status' => $exifPresent ? PayoutProof::METADATA_PASSED : PayoutProof::METADATA_CLEAN_NO_EXIF,
            'flags' => $flags,
            'file_hash' => $fileHash,
            'reason' => null,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function extractPdfInfoFields(string $dictionaryText, string $key): array
    {
        $pattern = '/\/' . preg_quote($key, '/') . '\s*((?<paren>\((?:[^()\\\\]++|\\\\.|(?&paren))*\))|<[0-9A-Fa-f\s]+>)/';
        $matchResult = @preg_match_all($pattern, $dictionaryText, $matches);
        if ($matchResult === false || preg_last_error() !== PREG_NO_ERROR) {
            throw new \RuntimeException("Malformed PDF metadata while scanning /{$key}.");
        }

        if ($matchResult === 0) {
            return [];
        }

        $values = [];
        foreach ($matches[1] as $rawToken) {
            $decoded = trim(PdfTextExtractor::decodePdfString($rawToken));
            if ($decoded !== '') {
                $values[] = $decoded;
            }
        }

        return $values;
    }

    /**
     * Extract `<x:xmpmeta ...>...</x:xmpmeta>` packets in linear time (fail-closed on unclosed packet).
     *
     * @return array<int, string>
     */
    private function extractXmpPackets(string $binary): array
    {
        $packets = [];
        $cursor = 0;
        $length = strlen($binary);
        $openTag = '<x:xmpmeta';
        $closeTag = '</x:xmpmeta>';

        while ($cursor < $length) {
            $pos = strpos($binary, $openTag, $cursor);
            if ($pos === false) {
                break;
            }

            $afterTagPos = $pos + strlen($openTag);
            if ($afterTagPos >= $length) {
                throw new \RuntimeException('Malformed metadata: truncated <x:xmpmeta> packet.');
            }

            $nextChar = $binary[$afterTagPos];
            if (!in_array($nextChar, ['>', ' ', "\t", "\r", "\n"], true)) {
                $cursor = $afterTagPos;
                continue;
            }

            $endPos = strpos($binary, $closeTag, $afterTagPos);
            if ($endPos === false) {
                throw new \RuntimeException('Malformed metadata: unclosed <x:xmpmeta> packet.');
            }

            $packetEnd = $endPos + strlen($closeTag);
            $packets[] = substr($binary, $pos, $packetEnd - $pos);
            $cursor = $packetEnd;
        }

        return $packets;
    }

    /**
     * @param array<int, string> $xmpPackets
     * @param array<int, string> $softwareCandidates
     * @param array<string, mixed> $flags
     * @param array<int, string> $reasons
     */
    private function inspectXmpPackets(
        array $xmpPackets,
        array &$softwareCandidates,
        array &$flags,
        array &$reasons
    ): void {
        foreach ($xmpPackets as $xmp) {
            foreach ($this->extractXmpSoftwareValues($xmp) as $val) {
                $softwareCandidates[] = $val;
            }
            $this->checkXmpDates($xmp, $flags, $reasons);
        }
    }

    /**
     * @return array<int, string>
     */
    private function extractXmpSoftwareValues(string $xmp): array
    {
        $values = [];
        foreach (['xmp:CreatorTool', 'pdf:Producer', 'tiff:Software'] as $tag) {
            foreach ($this->extractXmpTagValues($xmp, $tag) as $val) {
                $values[] = $val;
            }
        }

        return $values;
    }

    /**
     * @return array<int, string>
     */
    private function extractXmpTagValues(string $xmp, string $tag): array
    {
        $quoted = preg_quote($tag, '/');
        $values = [];

        $elemResult = @preg_match_all('/<' . $quoted . '(?:\s[^>]*(?<!\/))?>(.*?)<\/' . $quoted . '>/s', $xmp, $matches);
        if ($elemResult === false || preg_last_error() !== PREG_NO_ERROR) {
            throw new \RuntimeException("Malformed XMP metadata while scanning <{$tag}>.");
        }
        if ($elemResult > 0) {
            foreach ($matches[1] as $inner) {
                $val = trim(strip_tags($inner));
                if ($val !== '') {
                    $values[] = $val;
                }
            }
        }

        $attrResult = @preg_match_all('/\b' . $quoted . '=["\']([^"\']+)["\']/', $xmp, $attrMatches);
        if ($attrResult === false || preg_last_error() !== PREG_NO_ERROR) {
            throw new \RuntimeException("Malformed XMP attributes while scanning {$tag}.");
        }
        if ($attrResult > 0) {
            foreach ($attrMatches[1] as $attrVal) {
                $val = trim($attrVal);
                if ($val !== '') {
                    $values[] = $val;
                }
            }
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $flags
     * @param array<int, string> $reasons
     */
    private function checkXmpDates(string $xmp, array &$flags, array &$reasons): void
    {
        $creates = $this->extractXmpTagValues($xmp, 'xmp:CreateDate');
        $modifies = $this->extractXmpTagValues($xmp, 'xmp:ModifyDate');

        $this->evaluateDateDrift($creates, $modifies, $flags, $reasons, 'XMP');
    }

    /**
     * @param array<int, string> $rawCreateDates
     * @param array<int, string> $rawModDates
     * @param array<string, mixed> $flags
     * @param array<int, string> $reasons
     */
    private function evaluateDateDrift(
        array $rawCreateDates,
        array $rawModDates,
        array &$flags,
        array &$reasons,
        string $sourceLabel = 'PDF'
    ): void {
        if ($rawCreateDates === [] || $rawModDates === []) {
            return;
        }

        $createTimestamps = array_values(array_filter(array_map(
            fn (string $raw): ?int => $this->parsePdfDate($raw),
            $rawCreateDates
        ), fn (?int $ts): bool => $ts !== null));

        $modTimestamps = array_values(array_filter(array_map(
            fn (string $raw): ?int => $this->parsePdfDate($raw),
            $rawModDates
        ), fn (?int $ts): bool => $ts !== null));

        if (
            $createTimestamps !== []
            && $modTimestamps !== []
            && (max($modTimestamps) - min($createTimestamps)) > self::MAX_MOD_DATE_DRIFT_SECONDS
        ) {
            if (!in_array('mod_date_after_create_date', $flags['issues'], true)) {
                $flags['issues'][] = 'mod_date_after_create_date';
            }
            $reasons[] = "{$sourceLabel} modification timestamp exceeds creation timestamp by more than "
                . self::MAX_MOD_DATE_DRIFT_SECONDS . ' seconds.';
        }
    }

    /**
     * @param array<int, string> $candidates
     * @return array<int, string>
     */
    private function matchEditorBlocklist(array $candidates): array
    {
        $matched = [];

        foreach ($candidates as $candidate) {
            $lower = mb_strtolower($candidate);
            foreach (self::EDITOR_BLOCKLIST as $editor) {
                if (str_contains($lower, $editor)) {
                    $matched[] = $editor;
                }
            }
        }

        return array_values(array_unique($matched));
    }

    private function parsePdfDate(string $raw): ?int
    {
        $clean = trim($raw);
        if (preg_match("/^D:(\d{4})(\d{2})?(\d{2})?(\d{2})?(\d{2})?(\d{2})?(Z|[+\-]\d{2}'?\d{2}'?)?/i", $clean, $m)) {
            $year = $m[1];
            $month = $m[2] ?? '01';
            $day = $m[3] ?? '01';
            $hour = $m[4] ?? '00';
            $minute = $m[5] ?? '00';
            $second = $m[6] ?? '00';
            $tzRaw = $m[7] ?? 'UTC';
            $tz = $tzRaw === 'Z' || $tzRaw === 'z'
                ? 'UTC'
                : (str_replace("'", ':', rtrim($tzRaw, "'")) ?: 'UTC');

            try {
                return Carbon::parse("{$year}-{$month}-{$day} {$hour}:{$minute}:{$second}", $tz)->getTimestamp();
            } catch (\Throwable) {
                return null;
            }
        }

        return $this->parseIsoTimestamp($clean);
    }

    private function parseExifDate(string $raw): ?int
    {
        $normalized = (string) preg_replace('/^(\d{4}):(\d{2}):(\d{2})/', '$1-$2-$3', trim($raw));

        return $this->parseIsoTimestamp($normalized);
    }

    private function parseIsoTimestamp(string $raw): ?int
    {
        try {
            return Carbon::parse($raw)->getTimestamp();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $flags
     * @return array{status: string, flags: array, file_hash: string, reason: ?string}
     */
    private function tamperResult(array $flags, string $fileHash, string $reason): array
    {
        return [
            'status' => PayoutProof::METADATA_FAILED_TAMPER,
            'flags' => $flags,
            'file_hash' => $fileHash,
            'reason' => $reason,
        ];
    }
}
