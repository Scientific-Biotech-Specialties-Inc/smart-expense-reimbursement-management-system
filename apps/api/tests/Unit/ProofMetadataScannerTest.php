<?php

namespace Tests\Unit;

use App\Modules\Reimbursements\Models\PayoutProof;
use App\Modules\Reimbursements\Services\ProofMetadataScanner;
use Tests\TestCase;

class ProofMetadataScannerTest extends TestCase
{
    private ProofMetadataScanner $scanner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scanner = new ProofMetadataScanner();
    }

    private function buildPdf(string $infoBody, string $extraObjects = '', int $eofCount = 1): string
    {
        $pdf = "%PDF-1.4\n";
        $pdf .= "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
        $pdf .= "2 0 obj\n<< /Type /Pages /Count 1 /Kids [3 0 R] >>\nendobj\n";
        $pdf .= "3 0 obj\n<< /Type /Page /Parent 2 0 R >>\nendobj\n";
        $pdf .= "4 0 obj\n<< {$infoBody} >>\nendobj\n";
        if ($extraObjects !== '') {
            $pdf .= $extraObjects . "\n";
        }
        $pdf .= "trailer\n<< /Root 1 0 R /Info 4 0 R >>\n";
        for ($i = 0; $i < $eofCount; $i++) {
            if ($i > 0) {
                $pdf .= "\n5 0 obj\n<< /Type /Page >>\nendobj\n";
            }
            $pdf .= "%%EOF\n";
        }

        return $pdf;
    }

    private function buildMinimalPng(array $extraChunks = []): string
    {
        $png = "\x89PNG\r\n\x1a\n";

        $ihdr = pack('NNCCCCC', 1, 1, 8, 2, 0, 0, 0);
        $png .= $this->packPngChunk('IHDR', $ihdr);

        foreach ($extraChunks as [$type, $data]) {
            $png .= $this->packPngChunk($type, $data);
        }

        $idat = gzcompress("\x00\xFF\xFF\xFF");
        $png .= $this->packPngChunk('IDAT', $idat);
        $png .= $this->packPngChunk('IEND', '');

        return $png;
    }

    private function packPngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data))
            . $type
            . $data
            . pack('N', crc32($type . $data));
    }

    private function buildJpegWithExif(?string $software = null, ?string $dateOriginal = null, ?string $dateTime = null): string
    {
        $im = imagecreatetruecolor(4, 4);
        ob_start();
        imagejpeg($im);
        $baseJpeg = (string) ob_get_clean();

        if ($software === null && $dateOriginal === null && $dateTime === null) {
            return $baseJpeg;
        }

        // Build minimal little-endian TIFF IFD0 segment inside JPEG APP1 (Exif\0\0)
        $entries = [];
        if ($software !== null) {
            $entries[] = [0x0131, $software . "\0"];
        }
        if ($dateTime !== null) {
            $entries[] = [0x0132, $dateTime . "\0"];
        }
        if ($dateOriginal !== null) {
            $entries[] = [0x9003, $dateOriginal . "\0"];
        }

        $count = count($entries);
        $ifdOffset = 8;
        $dataOffset = $ifdOffset + 2 + ($count * 12) + 4;

        $ifd = pack('v', $count);
        $payload = '';

        foreach ($entries as [$tag, $value]) {
            $len = strlen($value);
            if ($len <= 4) {
                $padded = str_pad($value, 4, "\0");
                $ifd .= pack('vvV', $tag, 2, $len) . $padded;
            } else {
                $ifd .= pack('vvVV', $tag, 2, $len, $dataOffset + strlen($payload));
                $payload .= $value;
            }
        }
        $ifd .= pack('V', 0);

        $tiff = "II" . pack('vV', 42, $ifdOffset) . $ifd . $payload;
        $app1Payload = "Exif\0\0" . $tiff;
        $app1Segment = "\xFF\xE1" . pack('n', strlen($app1Payload) + 2) . $app1Payload;

        // Insert APP1 immediately after SOI (\xFF\xD8)
        return "\xFF\xD8" . $app1Segment . substr($baseJpeg, 2);
    }

    public function test_clean_pdf_passes_metadata_scan(): void
    {
        $pdf = $this->buildPdf(
            "/Producer (BPI eStatement Generator 2.0) /Creator (BPI Online Banking) /CreationDate (D:20261209100000+08'00') /ModDate (D:20261209100000+08'00')"
        );

        $result = $this->scanner->scan($pdf, 'application/pdf', PayoutProof::STAGE_DISBURSEMENT);

        $this->assertSame(PayoutProof::METADATA_PASSED, $result['status']);
        $this->assertSame(hash('sha256', $pdf), $result['file_hash']);
        $this->assertNull($result['reason']);
        $this->assertSame([], $result['flags']['issues']);
    }

    public function test_pdf_with_canva_producer_or_photoshop_creator_fails_tamper(): void
    {
        $canvaPdf = $this->buildPdf(
            "/Producer (Canva) /CreationDate (D:20261209100000) /ModDate (D:20261209100000)"
        );
        $photoshopPdf = $this->buildPdf(
            "/Creator (Adobe Photoshop) /CreationDate (D:20261209100000) /ModDate (D:20261209100000)"
        );

        $canvaResult = $this->scanner->scan($canvaPdf, 'application/pdf', PayoutProof::STAGE_DISBURSEMENT);
        $photoshopResult = $this->scanner->scan($photoshopPdf, 'application/pdf', PayoutProof::STAGE_DISBURSEMENT);

        $this->assertSame(PayoutProof::METADATA_FAILED_TAMPER, $canvaResult['status']);
        $this->assertContains('canva', $canvaResult['flags']['matched_editors']);
        $this->assertNotNull($canvaResult['reason']);

        $this->assertSame(PayoutProof::METADATA_FAILED_TAMPER, $photoshopResult['status']);
        $this->assertContains('photoshop', $photoshopResult['flags']['matched_editors']);
        $this->assertNotNull($photoshopResult['reason']);
    }

    public function test_pdf_with_xmp_editor_tool_fails_tamper(): void
    {
        $xmp = "<x:xmpmeta><rdf:RDF><rdf:Description><xmp:CreatorTool>ILovePDF</xmp:CreatorTool></rdf:Description></rdf:RDF></x:xmpmeta>";
        $pdf = $this->buildPdf(
            "/Producer (Generic) /CreationDate (D:20261209100000) /ModDate (D:20261209100000)",
            "6 0 obj\n<< /Type /Metadata /Subtype /XML /Length " . strlen($xmp) . " >>\nstream\n{$xmp}\nendstream\nendobj"
        );

        $result = $this->scanner->scan($pdf, 'application/pdf', PayoutProof::STAGE_DISBURSEMENT);

        $this->assertSame(PayoutProof::METADATA_FAILED_TAMPER, $result['status']);
        $this->assertContains('ilovepdf', $result['flags']['matched_editors']);
    }

    public function test_pdf_with_mod_date_after_create_date_fails_tamper(): void
    {
        $pdf = $this->buildPdf(
            "/Producer (Bank Generator) /CreationDate (D:20261209100000+08'00') /ModDate (D:20261209100205+08'00')"
        );

        $result = $this->scanner->scan($pdf, 'application/pdf', PayoutProof::STAGE_DISBURSEMENT);

        $this->assertSame(PayoutProof::METADATA_FAILED_TAMPER, $result['status']);
        $this->assertContains('mod_date_after_create_date', $result['flags']['issues']);
        $this->assertNotNull($result['reason']);
    }

    public function test_pdf_with_multiple_eof_markers_and_no_signature_fails_tamper(): void
    {
        $pdf = $this->buildPdf(
            "/Producer (Bank Generator) /CreationDate (D:20261209100000) /ModDate (D:20261209100000)",
            '',
            2
        );

        $result = $this->scanner->scan($pdf, 'application/pdf', PayoutProof::STAGE_DISBURSEMENT);

        $this->assertSame(PayoutProof::METADATA_FAILED_TAMPER, $result['status']);
        $this->assertSame(2, $result['flags']['eof_count']);
        $this->assertFalse($result['flags']['has_digital_signature']);
        $this->assertContains('multiple_eof_without_signature', $result['flags']['issues']);
    }

    public function test_pdf_with_multiple_eof_markers_and_digital_signature_passes(): void
    {
        $sigObj = "6 0 obj\n<< /Type /Sig /Filter /Adobe.PPKLite /SubFilter /adbe.pkcs7.detached /ByteRange [0 120 340 500] >>\nendobj";
        $pdf = $this->buildPdf(
            "/Producer (Bank Signer) /CreationDate (D:20261209100000) /ModDate (D:20261209100000)",
            $sigObj,
            2
        );

        $result = $this->scanner->scan($pdf, 'application/pdf', PayoutProof::STAGE_DISPUTE_OFFICIAL_PDF);

        $this->assertSame(PayoutProof::METADATA_PASSED, $result['status']);
        $this->assertTrue($result['flags']['has_digital_signature']);
    }

    public function test_png_without_exif_is_clean_no_exif_for_disbursement_and_rejected_for_dispute_official_pdf(): void
    {
        $png = $this->buildMinimalPng();

        $disbursementResult = $this->scanner->scan($png, 'image/png', PayoutProof::STAGE_DISBURSEMENT);
        $officialPdfResult = $this->scanner->scan($png, 'image/png', PayoutProof::STAGE_DISPUTE_OFFICIAL_PDF);

        $this->assertSame(PayoutProof::METADATA_CLEAN_NO_EXIF, $disbursementResult['status']);
        $this->assertNull($disbursementResult['reason']);
        $this->assertFalse($disbursementResult['flags']['exif_present']);

        $this->assertSame(PayoutProof::METADATA_FAILED_TAMPER, $officialPdfResult['status']);
        $this->assertNotNull($officialPdfResult['reason']);
        $this->assertContains('official_pdf_required', $officialPdfResult['flags']['issues']);
    }

    public function test_png_with_photoshop_text_chunk_fails_tamper(): void
    {
        $png = $this->buildMinimalPng([
            ['tEXt', "Software\0Adobe Photoshop"],
        ]);

        $result = $this->scanner->scan($png, 'image/png', PayoutProof::STAGE_DISBURSEMENT);

        $this->assertSame(PayoutProof::METADATA_FAILED_TAMPER, $result['status']);
        $this->assertContains('photoshop', $result['flags']['matched_editors']);
        $this->assertNotNull($result['reason']);
    }

    public function test_png_with_ztxt_itxt_and_exif_chunk_editor_tags_fail_tamper(): void
    {
        $ztxtPng = $this->buildMinimalPng([
            ['zTXt', "Software\0\x00" . gzcompress('Created with GIMP 2.10')],
        ]);

        $ztxtResult = $this->scanner->scan($ztxtPng, 'image/png', PayoutProof::STAGE_DISBURSEMENT);
        $this->assertSame(PayoutProof::METADATA_FAILED_TAMPER, $ztxtResult['status']);
        $this->assertContains('gimp', $ztxtResult['flags']['matched_editors']);

        $itxtPng = $this->buildMinimalPng([
            ['iTXt', "XML:com.adobe.xmp\0\x00\x00\0\0<x:xmpmeta><xmp:CreatorTool>Figma</xmp:CreatorTool></x:xmpmeta>"],
        ]);

        $itxtResult = $this->scanner->scan($itxtPng, 'image/png', PayoutProof::STAGE_DISBURSEMENT);
        $this->assertSame(PayoutProof::METADATA_FAILED_TAMPER, $itxtResult['status']);
        $this->assertContains('figma', $itxtResult['flags']['matched_editors']);

        $software = "Canva\0";
        $tiff = "II" . pack('vV', 42, 8)
            . pack('v', 1)
            . pack('vvVV', 0x0131, 2, strlen($software), 26)
            . pack('V', 0)
            . $software;
        $exifPng = $this->buildMinimalPng([
            ['eXIf', $tiff],
        ]);

        $exifResult = $this->scanner->scan($exifPng, 'image/png', PayoutProof::STAGE_DISBURSEMENT);
        $this->assertSame(PayoutProof::METADATA_FAILED_TAMPER, $exifResult['status']);
        $this->assertContains('canva', $exifResult['flags']['matched_editors']);
    }

    public function test_jpeg_exif_software_and_datetime_checks(): void
    {
        $cleanJpegNoExif = $this->buildJpegWithExif();
        $cleanJpegWithExif = $this->buildJpegWithExif('GCash Mobile App', '2026:12:09 10:00:00', '2026:12:09 10:00:00');
        $tamperedSoftwareJpeg = $this->buildJpegWithExif('Adobe Photoshop CC', '2026:12:09 10:00:00', '2026:12:09 10:00:00');
        $tamperedDateJpeg = $this->buildJpegWithExif('Phone Camera', '2026:12:09 10:00:00', '2026:12:09 10:05:00');

        $this->assertSame(
            PayoutProof::METADATA_CLEAN_NO_EXIF,
            $this->scanner->scan($cleanJpegNoExif, 'image/jpeg', PayoutProof::STAGE_DISBURSEMENT)['status']
        );

        $this->assertSame(
            PayoutProof::METADATA_PASSED,
            $this->scanner->scan($cleanJpegWithExif, 'image/jpeg', PayoutProof::STAGE_DISBURSEMENT)['status']
        );

        $softwareResult = $this->scanner->scan($tamperedSoftwareJpeg, 'image/jpeg', PayoutProof::STAGE_DISBURSEMENT);
        $this->assertSame(PayoutProof::METADATA_FAILED_TAMPER, $softwareResult['status']);
        $this->assertContains('photoshop', $softwareResult['flags']['matched_editors']);

        $dateResult = $this->scanner->scan($tamperedDateJpeg, 'image/jpeg', PayoutProof::STAGE_DISBURSEMENT);
        $this->assertSame(PayoutProof::METADATA_FAILED_TAMPER, $dateResult['status']);
        $this->assertContains('exif_datetime_mismatch', $dateResult['flags']['issues']);
    }

    public function test_rejects_mime_mismatch_oversized_and_malformed_binaries_gracefully(): void
    {
        $pngBytes = $this->buildMinimalPng();
        $mismatch = $this->scanner->scan($pngBytes, 'application/pdf', PayoutProof::STAGE_DISBURSEMENT);
        $this->assertSame(PayoutProof::METADATA_FAILED_TAMPER, $mismatch['status']);
        $this->assertContains('mime_magic_mismatch', $mismatch['flags']['issues']);

        $oversized = "%PDF-1.4\n" . str_repeat('A', 2 * 1024 * 1024 + 64) . "\n%%EOF";
        $sizeResult = $this->scanner->scan($oversized, 'application/pdf', PayoutProof::STAGE_DISBURSEMENT);
        $this->assertSame(PayoutProof::METADATA_FAILED_TAMPER, $sizeResult['status']);
        $this->assertContains('file_too_large', $sizeResult['flags']['issues']);

        $malformedPdf = "%PDF-1.4\n\x00\xFF\xFEtruncated without eof";
        $malformedResult = $this->scanner->scan($malformedPdf, 'application/pdf', PayoutProof::STAGE_DISBURSEMENT);
        $this->assertSame(PayoutProof::METADATA_FAILED_TAMPER, $malformedResult['status']);
        $this->assertNotNull($malformedResult['reason']);
    }

    public function test_large_pdf_stream_exceeding_backtrack_limit_still_catches_tamper_and_unclosed_stream_fails_closed(): void
    {
        // >1.2MB stream exceeds default pcre.backtrack_limit (1,000,000) for lazy regexes
        $largePayload = str_repeat('X', 1200000);
        $largeTamperedPdf = "%PDF-1.4\n"
            . "1 0 obj\n<< /Length " . strlen($largePayload) . " >>\nstream\n{$largePayload}\nendstream\nendobj\n"
            . "2 0 obj\n<< /Producer (Canva) /CreationDate (D:20261209100000) /ModDate (D:20261209100000) >>\nendobj\n"
            . "%%EOF\n";

        $largeResult = $this->scanner->scan($largeTamperedPdf, 'application/pdf', PayoutProof::STAGE_DISBURSEMENT);
        $this->assertSame(PayoutProof::METADATA_FAILED_TAMPER, $largeResult['status']);
        $this->assertContains('canva', $largeResult['flags']['matched_editors']);

        $unclosedStreamPdf = "%PDF-1.4\n1 0 obj\n<< /Length 10 >>\nstream\nABCDE\n2 0 obj\n<< /Producer (BPI) >>\nendobj\n%%EOF\n";
        $unclosedResult = $this->scanner->scan($unclosedStreamPdf, 'application/pdf', PayoutProof::STAGE_DISBURSEMENT);
        $this->assertSame(PayoutProof::METADATA_FAILED_TAMPER, $unclosedResult['status']);
        $this->assertContains('malformed_pdf_stream', $unclosedResult['flags']['issues']);
    }

    public function test_pdf_with_nested_parentheses_incremental_info_update_and_xmp_attributes_fails_tamper(): void
    {
        $nestedParenPdf = $this->buildPdf(
            "/Producer (Bank (Export) via Canva (Web)) /CreationDate (D:20261209100000) /ModDate (D:20261209100000)"
        );
        $nestedResult = $this->scanner->scan($nestedParenPdf, 'application/pdf', PayoutProof::STAGE_DISBURSEMENT);
        $this->assertSame(PayoutProof::METADATA_FAILED_TAMPER, $nestedResult['status']);
        $this->assertContains('canva', $nestedResult['flags']['matched_editors']);

        // First /Info is clean, second incremental /Info tampers Producer & ModDate even with /Sig present
        $incrementalTamperPdf = $this->buildPdf(
            "/Producer (BPI eStatement) /CreationDate (D:20261209100000) /ModDate (D:20261209100000)",
            "6 0 obj\n<< /Type /Sig /ByteRange [0 100 200 300] >>\nendobj\n"
            . "7 0 obj\n<< /Producer (Foxit Editor) /ModDate (D:20261209100500) >>\nendobj",
            2
        );
        $incResult = $this->scanner->scan($incrementalTamperPdf, 'application/pdf', PayoutProof::STAGE_DISBURSEMENT);
        $this->assertSame(PayoutProof::METADATA_FAILED_TAMPER, $incResult['status']);
        $this->assertContains('foxit', $incResult['flags']['matched_editors']);
        $this->assertContains('mod_date_after_create_date', $incResult['flags']['issues']);

        $xmpAttr = '<x:xmpmeta><rdf:RDF><rdf:Description>'
            . '<xmp:CreatorTool xml:lang="en">Adobe Photoshop</xmp:CreatorTool>'
            . '<xmp:CreateDate rdf:datatype="http://www.w3.org/2001/XMLSchema#dateTime">2026-12-09T10:00:00Z</xmp:CreateDate>'
            . '<xmp:ModifyDate rdf:datatype="http://www.w3.org/2001/XMLSchema#dateTime">2026-12-09T10:05:00Z</xmp:ModifyDate>'
            . '</rdf:Description></rdf:RDF></x:xmpmeta>';
        $xmpAttrPdf = $this->buildPdf(
            "/Producer (Generic) /CreationDate (D:20261209100000) /ModDate (D:20261209100000)",
            "6 0 obj\n<< /Type /Metadata /Subtype /XML /Length " . strlen($xmpAttr) . " >>\nstream\n{$xmpAttr}\nendstream\nendobj"
        );
        $xmpResult = $this->scanner->scan($xmpAttrPdf, 'application/pdf', PayoutProof::STAGE_DISBURSEMENT);
        $this->assertSame(PayoutProof::METADATA_FAILED_TAMPER, $xmpResult['status']);
        $this->assertContains('photoshop', $xmpResult['flags']['matched_editors']);
        $this->assertContains('mod_date_after_create_date', $xmpResult['flags']['issues']);
    }

    public function test_unclosed_producer_padding_and_unclosed_xmp_packet_fail_closed_as_tamper(): void
    {
        $paddedProducerPdf = "%PDF-1.4\n"
            . "1 0 obj\n<< /Producer (" . str_repeat('A', 1100000) . " /Producer (Canva) >>\nendobj\n"
            . "%%EOF\n";

        $paddedResult = $this->scanner->scan($paddedProducerPdf, 'application/pdf', PayoutProof::STAGE_DISBURSEMENT);
        $this->assertSame(PayoutProof::METADATA_FAILED_TAMPER, $paddedResult['status']);

        $unclosedXmpPdf = $this->buildPdf(
            "/Producer (BPI eStatement) /CreationDate (D:20261209100000) /ModDate (D:20261209100000)",
            "6 0 obj\n<< /Type /Metadata /Subtype /XML >>\nstream\n<x:xmpmeta><xmp:CreatorTool>Canva</xmp:CreatorTool>\nendstream\nendobj"
        );

        $unclosedXmpResult = $this->scanner->scan($unclosedXmpPdf, 'application/pdf', PayoutProof::STAGE_DISBURSEMENT);
        $this->assertSame(PayoutProof::METADATA_FAILED_TAMPER, $unclosedXmpResult['status']);
        $this->assertContains('malformed_pdf_metadata', $unclosedXmpResult['flags']['issues']);

        $selfClosingXmp = '<x:xmpmeta><rdf:RDF><rdf:Description>'
            . '<xmp:CreatorTool xml:lang="en"/>'
            . '<dc:title>Canva Design Guide</dc:title>'
            . '<pdf:Producer>BPI</pdf:Producer>'
            . '<xmp:CreatorTool>BPI Web</xmp:CreatorTool>'
            . '</rdf:Description></rdf:RDF></x:xmpmeta>';
        $selfClosingPdf = $this->buildPdf(
            "/Producer (BPI) /CreationDate (D:20261209100000) /ModDate (D:20261209100000)",
            "6 0 obj\n<< /Type /Metadata /Subtype /XML /Length " . strlen($selfClosingXmp) . " >>\nstream\n{$selfClosingXmp}\nendstream\nendobj"
        );
        $selfClosingResult = $this->scanner->scan($selfClosingPdf, 'application/pdf', PayoutProof::STAGE_DISBURSEMENT);
        $this->assertSame(PayoutProof::METADATA_PASSED, $selfClosingResult['status']);
    }
}
