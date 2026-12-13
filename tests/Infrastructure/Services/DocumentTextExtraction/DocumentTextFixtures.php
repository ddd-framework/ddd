<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Services\DocumentTextExtraction;

use Dompdf\Dompdf;
use Dompdf\Options;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use ZipArchive;

/** Documents of the extraction tests, built in the test: a PDF, Word, Excel, PowerPoint, OpenDocument, a plain ZIP, hostile ZIPs. */
class DocumentTextFixtures
{
    /** A PDF with one page per text (Dompdf, page breaks between them). */
    public static function buildPdf(string ...$pageTexts): string
    {
        $temporaryDirectory = static::createTemporaryDirectory();
        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('fontDir', $temporaryDirectory);
        $options->set('fontCache', $temporaryDirectory);
        $options->set('tempDir', $temporaryDirectory);
        $options->set('chroot', $temporaryDirectory);
        $dompdf = new Dompdf($options);
        $pageParts = [];
        foreach ($pageTexts as $pageText) {
            $pageParts[] = '<p>' . htmlspecialchars($pageText) . '</p>';
        }
        $dompdf->loadHtml('<html><body>' . implode('<div style="page-break-after: always"></div>', $pageParts) . '</body></html>');
        $dompdf->render();
        $pdfBytes = (string)$dompdf->output();
        exec('rm -rf ' . escapeshellarg($temporaryDirectory));
        return $pdfBytes;
    }

    /** @param string[] $paragraphTexts */
    public static function buildDocx(array $paragraphTexts): string
    {
        $paragraphsXml = '';
        foreach ($paragraphTexts as $paragraphText) {
            $paragraphsXml .= '<w:p><w:r><w:t xml:space="preserve">' . htmlspecialchars($paragraphText, ENT_XML1) . '</w:t></w:r></w:p>';
        }
        return static::buildZip([
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>',
            'word/document.xml' => '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
                . $paragraphsXml . '<w:p><w:r><w:t>Tab</w:t><w:tab/><w:t>after</w:t></w:r></w:p></w:body></w:document>',
            'word/vbaProject.bin' => 'MACRO-BYTES-NEVER-READ',
        ]);
    }

    /** @param string[] $slideTexts one text per slide, in order */
    public static function buildPptx(array $slideTexts): string
    {
        $slideIds = '';
        $relationships = '';
        $zipEntries = ['[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>'];
        // the slides are named in reverse so the order must come from the presentation, not the entry names
        foreach (array_values($slideTexts) as $slideIndex => $slideText) {
            $slideNumber = count($slideTexts) - $slideIndex;
            $slideIds .= '<p:sldId id="' . (256 + $slideIndex) . '" r:id="rId' . ($slideIndex + 1) . '"/>';
            $relationships .= '<Relationship Id="rId' . ($slideIndex + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slide" Target="slides/slide' . $slideNumber . '.xml"/>';
            $zipEntries['ppt/slides/slide' . $slideNumber . '.xml'] = '<?xml version="1.0" encoding="UTF-8"?><p:sld xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><p:cSld><p:spTree><p:sp><p:txBody><a:p><a:r><a:t>'
                . htmlspecialchars($slideText, ENT_XML1) . '</a:t></a:r></a:p></p:txBody></p:sp></p:spTree></p:cSld></p:sld>';
        }
        $zipEntries['ppt/presentation.xml'] = '<?xml version="1.0" encoding="UTF-8"?><p:presentation xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><p:sldIdLst>' . $slideIds . '</p:sldIdLst></p:presentation>';
        $zipEntries['ppt/_rels/presentation.xml.rels'] = '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $relationships . '</Relationships>';
        return static::buildZip($zipEntries);
    }

    /** An Excel workbook with the sheets "Plan" and "Costs" (PhpSpreadsheet). */
    public static function buildXlsx(): string
    {
        $spreadsheet = new Spreadsheet();
        $planSheet = $spreadsheet->getActiveSheet();
        $planSheet->setTitle('Plan');
        $planSheet->setCellValue('A1', 'Task');
        $planSheet->setCellValue('B1', 'Owner');
        $planSheet->setCellValue('A2', 'Launch');
        $planSheet->setCellValue('C2', 42);
        $costsSheet = $spreadsheet->createSheet();
        $costsSheet->setTitle('Costs');
        $costsSheet->setCellValue('A1', 'Rent');
        $costsSheet->setCellValue('B1', 1200);
        $temporaryPath = tempnam(sys_get_temp_dir(), 'xlsx');
        (new Xlsx($spreadsheet))->save($temporaryPath);
        $xlsxBytes = (string)file_get_contents($temporaryPath);
        unlink($temporaryPath);
        return $xlsxBytes;
    }

    /** @param string[] $paragraphTexts */
    public static function buildOdt(array $paragraphTexts): string
    {
        $paragraphsXml = '';
        foreach ($paragraphTexts as $paragraphText) {
            $paragraphsXml .= '<text:p>' . htmlspecialchars($paragraphText, ENT_XML1) . '</text:p>';
        }
        return static::buildZip([
            'mimetype' => 'application/vnd.oasis.opendocument.text',
            'content.xml' => '<?xml version="1.0" encoding="UTF-8"?><office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"><office:body><office:text><text:h>Heading</text:h>'
                . $paragraphsXml . '</office:text></office:body></office:document-content>',
        ]);
    }

    /** An OpenDocument spreadsheet with one sheet "Stock": a header row and a row repeated far beyond the cap. */
    public static function buildOds(): string
    {
        return static::buildZip([
            'mimetype' => 'application/vnd.oasis.opendocument.spreadsheet',
            'content.xml' => '<?xml version="1.0" encoding="UTF-8"?><office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0"><office:body><office:spreadsheet>'
                . '<table:table table:name="Stock"><table:table-row><table:table-cell><text:p>Item</text:p></table:table-cell><table:table-cell table:number-columns-repeated="3"><text:p>x</text:p></table:table-cell></table:table-row>'
                . '<table:table-row table:number-rows-repeated="1000000"><table:table-cell><text:p>same</text:p></table:table-cell></table:table-row>'
                . '<table:table-row table:number-rows-repeated="1048000"><table:table-cell/></table:table-row></table:table>'
                . '</office:spreadsheet></office:body></office:document-content>',
        ]);
    }

    /**
     * A workbook whose workbook part names the same sheet `$sheetReferenceCount` times; the sheet has `$rowCount` rows
     * of `$columnCount` cells that all show shared string 0 (`$sharedString`).
     */
    public static function buildXlsxWithRepeatedSheetAndSharedString(int $sheetReferenceCount, string $sharedString, int $rowCount, int $columnCount): string
    {
        $namespaces = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
        $sheetsXml = '';
        for ($sheetIndex = 0; $sheetIndex < $sheetReferenceCount; $sheetIndex++) {
            $sheetsXml .= '<sheet name="Sheet' . ($sheetIndex + 1) . '" sheetId="' . ($sheetIndex + 1) . '" r:id="rId1"/>';
        }
        $rowsXml = '';
        for ($rowNumber = 1; $rowNumber <= $rowCount; $rowNumber++) {
            $rowsXml .= '<row r="' . $rowNumber . '">' . str_repeat('<c t="s"><v>0</v></c>', $columnCount) . '</row>';
        }
        return static::buildZip([
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?><workbook ' . $namespaces . '><sheets>' . $sheetsXml . '</sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>',
            'xl/sharedStrings.xml' => '<?xml version="1.0" encoding="UTF-8"?><sst ' . $namespaces . '><si><t>' . htmlspecialchars($sharedString, ENT_XML1) . '</t></si></sst>',
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8"?><worksheet ' . $namespaces . '><sheetData>' . $rowsXml . '</sheetData></worksheet>',
        ]);
    }

    /** An OpenDocument spreadsheet with one cell of `$cellText` repeated over many columns and rows. */
    public static function buildOdsWithRepeatedLargeCell(string $cellText): string
    {
        return static::buildZip([
            'mimetype' => 'application/vnd.oasis.opendocument.spreadsheet',
            'content.xml' => '<?xml version="1.0" encoding="UTF-8"?><office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0"><office:body><office:spreadsheet>'
                . '<table:table table:name="Wide"><table:table-row table:number-rows-repeated="1000"><table:table-cell table:number-columns-repeated="1000"><text:p>'
                . htmlspecialchars($cellText, ENT_XML1) . '</text:p></table:table-cell></table:table-row></table:table>'
                . '</office:spreadsheet></office:body></office:document-content>',
        ]);
    }

    /**
     * A workbook of one sheet from raw XML: the `si` elements of the shared strings and the rows of the sheet.
     */
    public static function buildXlsxFromXml(string $sharedStringItemsXml, string $rowsXml): string
    {
        $namespaces = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
        return static::buildZipUnderRatioCap([
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?><workbook ' . $namespaces . '><sheets><sheet name="Data" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>',
            'xl/sharedStrings.xml' => '<?xml version="1.0" encoding="UTF-8"?><sst ' . $namespaces . '>' . $sharedStringItemsXml . '</sst>',
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8"?><worksheet ' . $namespaces . '><sheetData>' . $rowsXml . '</sheetData></worksheet>',
        ]);
    }

    /** A presentation of one slide whose shape tree is `$shapeTreeXml` (DrawingML prefix `a`). */
    public static function buildPptxFromSlideXml(string $shapeTreeXml): string
    {
        return static::buildZip([
            'ppt/presentation.xml' => '<?xml version="1.0" encoding="UTF-8"?><p:presentation xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><p:sldIdLst><p:sldId id="256" r:id="rId1"/></p:sldIdLst></p:presentation>',
            'ppt/_rels/presentation.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="slides/slide1.xml"/></Relationships>',
            'ppt/slides/slide1.xml' => '<?xml version="1.0" encoding="UTF-8"?><p:sld xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><p:cSld><p:spTree>' . $shapeTreeXml . '</p:spTree></p:cSld></p:sld>',
        ]);
    }

    /**
     * An OpenDocument spreadsheet of `$sheetCount` sheets, each a row repeated 100 times of 200 cells with a text of
     * its own: every sheet alone fills a page; a random padding entry keeps the archive under the ratio cap.
     */
    public static function buildOdsWithManyFullSheets(int $sheetCount): string
    {
        $tablesXml = '';
        for ($sheetIndex = 0; $sheetIndex < $sheetCount; $sheetIndex++) {
            $tablesXml .= '<table:table table:name="Sheet' . ($sheetIndex + 1) . '"><table:table-row table:number-rows-repeated="100"><table:table-cell table:number-columns-repeated="200"><text:p>'
                . bin2hex(random_bytes(6)) . '</text:p></table:table-cell></table:table-row></table:table>';
        }
        return static::buildZip([
            'mimetype' => 'application/vnd.oasis.opendocument.spreadsheet',
            'content.xml' => '<?xml version="1.0" encoding="UTF-8"?><office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0"><office:body><office:spreadsheet>'
                . $tablesXml . '</office:spreadsheet></office:body></office:document-content>',
            'Pictures/padding.bin' => random_bytes(200_000),
        ]);
    }

    /** A Word file whose document part is `$documentXml` as given (any encoding, even empty). */
    public static function buildDocxFromDocumentXml(string $documentXml): string
    {
        return static::buildZipUnderRatioCap([
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>',
            'word/document.xml' => $documentXml,
        ]);
    }

    /** A Word file whose body is `$bodyXml` (prefix `w`). */
    public static function buildDocxFromBodyXml(string $bodyXml): string
    {
        return static::buildDocxFromDocumentXml('<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>' . $bodyXml . '</w:body></w:document>');
    }

    /** An OpenDocument file of the type `$mimeType` whose `content.xml` is `$contentXml` as given. */
    public static function buildOpenDocumentFromContentXml(string $mimeType, string $contentXml): string
    {
        return static::buildZipUnderRatioCap(['mimetype' => $mimeType, 'content.xml' => $contentXml]);
    }

    /** An OpenDocument spreadsheet whose `office:spreadsheet` holds `$spreadsheetXml` (prefixes `table`, `text`). */
    public static function buildOdsFromSpreadsheetXml(string $spreadsheetXml): string
    {
        return static::buildOpenDocumentFromContentXml(
            'application/vnd.oasis.opendocument.spreadsheet',
            '<?xml version="1.0" encoding="UTF-8"?><office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0"><office:body><office:spreadsheet>'
                . $spreadsheetXml . '</office:spreadsheet></office:body></office:document-content>'
        );
    }

    /**
     * A workbook whose workbook part names `$sheetCount` sheets, each through a relationship of its own, all of them
     * targets of one sheet part holding `$sheetText`.
     */
    public static function buildXlsxWithManySheetRelationships(int $sheetCount, string $sheetText): string
    {
        $namespaces = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
        $sheetsXml = '';
        $relationshipsXml = '';
        for ($sheetIndex = 1; $sheetIndex <= $sheetCount; $sheetIndex++) {
            $sheetsXml .= '<sheet name="S' . $sheetIndex . '" sheetId="' . $sheetIndex . '" r:id="rId' . $sheetIndex . '"/>';
            $relationshipsXml .= '<Relationship Id="rId' . $sheetIndex . '" Type="worksheet" Target="worksheets/sheet1.xml"/>';
        }
        return static::buildZipUnderRatioCap([
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?><workbook ' . $namespaces . '><sheets>' . $sheetsXml . '</sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $relationshipsXml . '</Relationships>',
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8"?><worksheet ' . $namespaces . '><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>'
                . htmlspecialchars($sheetText, ENT_XML1) . '</t></is></c></row></sheetData></worksheet>',
        ]);
    }

    /** A Word file whose document part declares an external entity (XXE): the parser must refuse it. */
    public static function buildDocxWithExternalEntity(): string
    {
        return static::buildZip([
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>',
            'word/document.xml' => '<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE w:document [<!ENTITY secret SYSTEM "file:///etc/hosts">]>'
                . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Leak &secret;</w:t></w:r></w:p></w:body></w:document>',
        ]);
    }

    /** A Word file with a padding entry of `$paddingBytes` zeros: compressed far beyond the allowed ratio. */
    public static function buildDocxZipBomb(int $paddingBytes): string
    {
        return static::buildZip([
            'word/document.xml' => '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Bomb</w:t></w:r></w:p></w:body></w:document>',
            'word/media/padding.bin' => str_repeat("\0", $paddingBytes),
        ]);
    }

    public static function buildPlainZip(): string
    {
        return static::buildZip(['notes.txt' => 'hello']);
    }

    /** The first bytes of a legacy Office (OLE compound) file. */
    public static function buildLegacyOfficeBytes(): string
    {
        return "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 504);
    }

    /**
     * A ZIP of the entries and a random padding entry that keeps the whole archive under the compression-ratio cap
     * (repetitive XML alone compresses far beyond it).
     *
     * @param array<string, string> $entriesByName
     */
    public static function buildZipUnderRatioCap(array $entriesByName): string
    {
        $uncompressedBytes = array_sum(array_map('strlen', $entriesByName));
        $entriesByName['padding/random.bin'] = random_bytes(max(1_000, intdiv($uncompressedBytes, 100)));
        return static::buildZip($entriesByName);
    }

    /** @param array<string, string> $entriesByName */
    public static function buildZip(array $entriesByName): string
    {
        $temporaryPath = tempnam(sys_get_temp_dir(), 'zip');
        $zipArchive = new ZipArchive();
        $zipArchive->open($temporaryPath, ZipArchive::OVERWRITE);
        foreach ($entriesByName as $entryName => $entryBytes) {
            $zipArchive->addFromString($entryName, $entryBytes);
        }
        $zipArchive->close();
        $zipBytes = (string)file_get_contents($temporaryPath);
        unlink($temporaryPath);
        return $zipBytes;
    }

    protected static function createTemporaryDirectory(): string
    {
        $temporaryDirectory = sys_get_temp_dir() . '/document-text-fixture-' . bin2hex(random_bytes(6));
        mkdir($temporaryDirectory, 0777, true);
        return $temporaryDirectory;
    }
}
