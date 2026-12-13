<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Services\DocumentTextExtraction;

use DDD\Infrastructure\Untrusted\DocumentText;
use PHPUnit\Framework\TestCase;

/**
 * The limits of one extraction hold against hostile documents: many empty entries cost work and pile up nowhere, a
 * column written over and over stops at the page cap, only the referenced relationships are kept, foreign bytes never
 * make a parser throw past the boundary, a DOCTYPE is refused in any encoding, OCR stops at its budget and its
 * seconds, long flow text is cut into pages, and every cut is marked.
 */
class DocumentTextExtractionLimitsTest extends TestCase
{
    public function testEmptyWordParagraphsPileUpNowhere(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();
        $wordBytes = DocumentTextFixtures::buildDocxFromBodyXml(str_repeat('<w:p/>', 3_000_000) . '<w:p><w:r><w:t>Last paragraph</w:t></w:r></w:p>');
        memory_reset_peak_usage();
        $memoryBefore = memory_get_usage();

        $documentText = $documentTextExtractionService->extractDocumentText($wordBytes, 'Empty.docx');

        self::assertLessThan(40 * 1024 * 1024, memory_get_peak_usage() - $memoryBefore, 'no list of the empty paragraphs is built');
        self::assertStringContainsString('Last paragraph', implode("\n", $documentText->pageTexts), 'runs of empty paragraphs keep one empty line');
    }

    public function testEmptyParagraphsCostWork(): void
    {
        $documentTextExtractionService = new SmallWorkDocumentTextExtractionServiceDouble();

        $documentText = $documentTextExtractionService->extractDocumentText(
            DocumentTextFixtures::buildDocxFromBodyXml('<w:p><w:r><w:t>First</w:t></w:r></w:p>' . str_repeat('<w:p/>', 5_000) . '<w:p><w:r><w:t>Unreached</w:t></w:r></w:p>'),
            'Empty.docx'
        );

        self::assertStringContainsString('First', $documentText->pageTexts[0]);
        self::assertStringNotContainsString('Unreached', implode("\n", $documentText->pageTexts));
        self::assertTrue($documentText->isTruncated);
    }

    public function testAnOpenDocumentCellOfManyParagraphsIsJoinedWhileRead(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();
        $spreadsheetBytes = DocumentTextFixtures::buildOdsFromSpreadsheetXml(
            '<table:table table:name="Cells"><table:table-row><table:table-cell><text:p>start</text:p>' . str_repeat('<text:p/>', 2_000_000) . '</table:table-cell></table:table-row></table:table>'
        );
        memory_reset_peak_usage();
        $memoryBefore = memory_get_usage();

        $documentText = $documentTextExtractionService->extractDocumentText($spreadsheetBytes, 'Cells.ods');

        self::assertLessThan(40 * 1024 * 1024, memory_get_peak_usage() - $memoryBefore, 'the paragraphs of a cell are not buffered in a list');
        self::assertStringStartsWith("1\tstart", $documentText->pageTexts[0]);
        self::assertTrue($documentText->isTruncated);
    }

    public function testOnlyTheReferencedRelationshipsAreKept(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();
        $workbookBytes = DocumentTextFixtures::buildXlsxWithManySheetRelationships(200_000, 'Sheet text');
        memory_reset_peak_usage();
        $memoryBefore = memory_get_usage();

        $documentText = $documentTextExtractionService->extractDocumentText($workbookBytes, 'Sheets.xlsx');

        self::assertLessThan(30 * 1024 * 1024, memory_get_peak_usage() - $memoryBefore, 'neither all relationships nor all references are kept');
        self::assertSame(200_000, $documentText->totalPageCount);
        self::assertSame("1\tSheet text", $documentText->pageTexts[0]);
    }

    public function testAColumnWrittenOverAndOverStopsAtThePageCap(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();
        $workbookBytes = DocumentTextFixtures::buildXlsxFromXml(
            '<si><t>' . str_repeat('a', 100_000) . '</t></si>',
            '<row r="1">' . str_repeat('<c r="A1" t="s"><v>0</v></c>', 40_000) . '</row>'
        );
        $startedAt = microtime(true);

        $documentText = $documentTextExtractionService->extractDocumentText($workbookBytes, 'Overwrites.xlsx');

        self::assertLessThan(1.0, microtime(true) - $startedAt, 'the cells written over the same column count toward the page');
        self::assertStringStartsWith("1\taaaa", $documentText->pageTexts[0]);
        self::assertTrue($documentText->isTruncated);
    }

    public function testCellsCostWorkWhateverIsKept(): void
    {
        $documentTextExtractionService = new SmallWorkDocumentTextExtractionServiceDouble();

        $documentText = $documentTextExtractionService->extractDocumentText(
            DocumentTextFixtures::buildXlsxFromXml('', '<row r="1"><c r="A1" t="inlineStr"><is><t>kept</t></is></c></row>' . str_repeat('<row><c/></row>', 2_000) . '<row r="9999"><c r="A9999" t="inlineStr"><is><t>unreached</t></is></c></row>'),
            'Cells.xlsx'
        );

        self::assertStringStartsWith("1\tkept", $documentText->pageTexts[0]);
        self::assertStringNotContainsString('unreached', $documentText->pageTexts[0]);
        self::assertTrue($documentText->isTruncated);
    }

    public function testAnEmptyXmlPartIsNoText(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();

        $documentText = $documentTextExtractionService->extractDocumentText(DocumentTextFixtures::buildDocxFromDocumentXml(''), 'Empty.docx');

        self::assertSame(DocumentText::KIND_WORD, $documentText->documentKind);
        self::assertSame('The document holds no text.', $documentText->failureReason);
    }

    public function testAnOpenDocumentSheetWithoutNamespaceIsRead(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();

        $documentText = $documentTextExtractionService->extractDocumentText(
            DocumentTextFixtures::buildOpenDocumentFromContentXml(
                'application/vnd.oasis.opendocument.spreadsheet',
                '<?xml version="1.0" encoding="UTF-8"?><document><table name="Plain"><table-row number-rows-repeated="2"><table-cell><p>value</p></table-cell></table-row></table></document>'
            ),
            'Plain.ods'
        );

        self::assertNull($documentText->failureReason);
        self::assertSame(['Plain'], $documentText->pageNames);
        self::assertSame("1\tvalue\n2\tvalue", $documentText->pageTexts[0]);
    }

    public function testAReaderFailureOfItsOwnIsAFailureReason(): void
    {
        $documentTextExtractionService = new ThrowingReaderDocumentTextExtractionServiceDouble();

        $documentText = $documentTextExtractionService->extractDocumentText('plain words', 'Notes.txt');

        self::assertSame('The file could not be read: the reader failed on its content.', $documentText->failureReason);
    }

    public function testADoctypeWrittenInUtf16IsRefused(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();
        $documentXml = '<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE w:document [<!ENTITY secret "entity text">]>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Visible &secret;</w:t></w:r></w:p></w:body></w:document>';

        $documentText = $documentTextExtractionService->extractDocumentText(
            DocumentTextFixtures::buildDocxFromDocumentXml("\xFF\xFE" . mb_convert_encoding($documentXml, 'UTF-16LE', 'UTF-8')),
            'Utf16.docx'
        );

        self::assertStringContainsString('DOCTYPE', (string)$documentText->failureReason);
        self::assertFalse($documentText->hasText());
    }

    public function testOcrStopsOnceTheBudgetIsSpent(): void
    {
        $runCounterPath = tempnam(sys_get_temp_dir(), 'ocr-runs');
        $documentTextExtractionService = new ScriptedToolDocumentTextExtractionServiceDouble();
        $documentTextExtractionService->scriptsByBinary = [
            'pdfinfo' => 'echo "Pages: 10"',
            'pdftoppm' => 'for pageNumber in 1 2 3 4 5 6 7 8 9 10; do : > ocr-$pageNumber.png; done',
            'tesseract' => 'echo run >> ' . escapeshellarg($runCounterPath) . '; head -c 2000 /dev/zero | tr "\\000" a',
        ];
        try {
            $documentText = $documentTextExtractionService->extractDocumentText("%PDF-1.4\n%%EOF\n", 'Scan.pdf');

            self::assertTrue($documentText->readByOcr);
            self::assertSame(1, count(file($runCounterPath)), 'no page is read by OCR once the budget is spent');
            self::assertSame(1_000, mb_strlen(implode('', $documentText->pageTexts)));
            self::assertTrue($documentText->isTruncated);
            self::assertSame(10, $documentText->totalPageCount);
        } finally {
            unlink($runCounterPath);
        }
    }

    public function testOcrStopsWhenItsSecondsHavePassed(): void
    {
        $documentTextExtractionService = new ScriptedToolDocumentTextExtractionServiceDouble();
        $documentTextExtractionService->settingsByName = ['maxOcrSeconds' => 2];
        $documentTextExtractionService->scriptsByBinary = [
            'pdfinfo' => 'echo "Pages: 10"',
            'pdftoppm' => 'for pageNumber in 1 2 3 4 5 6 7 8 9 10; do : > ocr-$pageNumber.png; done',
            'tesseract' => 'sleep 0.5; echo "Scanned words of one page"',
        ];
        $startedAt = microtime(true);

        $documentText = $documentTextExtractionService->extractDocumentText("%PDF-1.4\n%%EOF\n", 'Slow scan.pdf');

        self::assertLessThan(4.0, microtime(true) - $startedAt);
        self::assertTrue($documentText->readByOcr);
        self::assertLessThan(10, count($documentText->pageTexts));
        self::assertTrue($documentText->isTruncated);
        self::assertSame(10, $documentText->totalPageCount);
    }

    public function testALongParagraphIsCutIntoFlowPages(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();
        $longParagraph = str_repeat('0123456789', 800);
        $wordBytes = DocumentTextFixtures::buildDocxFromBodyXml('<w:p><w:r><w:t>' . $longParagraph . '</w:t></w:r></w:p>');

        $documentTextExtractionService->settingsByName = ['maxExtractedPages' => 1];
        $onePage = $documentTextExtractionService->extractDocumentText($wordBytes, 'Long.docx');
        $documentTextExtractionService->settingsByName = ['maxExtractedPages' => 3];
        $threePages = $documentTextExtractionService->extractDocumentText($wordBytes, 'Long.docx');

        self::assertCount(1, $onePage->pageTexts);
        self::assertTrue($onePage->pageTexts[0] === mb_substr($longParagraph, 0, DocumentText::FLOW_PAGE_CHARACTERS), 'the first page holds the first 3 000 characters');
        self::assertSame(3, $onePage->totalPageCount, 'the rest is counted as pages, never cut silently');
        self::assertTrue($longParagraph === implode('', $threePages->pageTexts), 'three pages hold the whole paragraph');
        self::assertCount(3, $threePages->pageTexts);
        self::assertFalse($threePages->isTruncated);
    }

    public function testATextCutByTheDocumentBudgetIsMarked(): void
    {
        $documentTextExtractionService = new SmallBudgetDocumentTextExtractionServiceDouble();

        $documentText = $documentTextExtractionService->extractDocumentText(str_repeat('words', 400), 'Words.txt');

        self::assertSame(1_000, mb_strlen($documentText->pageTexts[0]));
        self::assertTrue($documentText->isTruncated);
    }
}
