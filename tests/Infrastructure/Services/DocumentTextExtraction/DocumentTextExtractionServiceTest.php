<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Services\DocumentTextExtraction;

use DDD\Domain\Common\Entities\Files\Sources\FileContent;
use DDD\Domain\Common\Entities\Files\Sources\FileFacts;
use DDD\Infrastructure\Services\DocumentTextExtractionService;
use DDD\Infrastructure\Untrusted\DocumentText;
use DDD\Infrastructure\Untrusted\DocumentTextExtractionSettings;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;

/**
 * The text of every supported kind, page by page, with the kind taken from the bytes; legacy Office, a plain ZIP,
 * binary bytes, an XXE document and a ZIP bomb are refused with a reason; the caps on bytes, pages, characters and
 * OpenDocument repeats hold; the text is cached by sha256.
 */
class DocumentTextExtractionServiceTest extends TestCase
{
    protected int $memoryAtStart = 0;

    protected function setUp(): void
    {
        memory_reset_peak_usage();
        $this->memoryAtStart = memory_get_usage();
    }

    public function testAPdfIsReadPageByPage(): void
    {
        $this->skipWithoutPoppler();
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();

        $documentText = $documentTextExtractionService->extractDocumentText(
            DocumentTextFixtures::buildPdf('Offer for the summer festival with all positions listed', 'Second page about the delivery terms and the prices'),
            'Offer.bin'
        );

        self::assertNull($documentText->failureReason);
        self::assertSame(DocumentText::KIND_PDF, $documentText->documentKind);
        self::assertSame(2, $documentText->countExtractedPages());
        self::assertSame(2, $documentText->totalPageCount);
        self::assertStringContainsString('summer festival', $documentText->pageTexts[0]);
        self::assertStringContainsString('delivery terms', $documentText->pageTexts[1]);
        self::assertFalse($documentText->readByOcr);
    }

    public function testThePageCapKeepsTheFirstPagesAndCountsAll(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();
        $documentTextExtractionService->settingsByName = ['maxExtractedPages' => 2];

        $documentText = $documentTextExtractionService->extractDocumentText(DocumentTextFixtures::buildPptx(['One', 'Two', 'Three']), 'Deck.pptx');

        self::assertSame(['One', 'Two'], $documentText->pageTexts);
        self::assertSame(3, $documentText->totalPageCount);
    }

    public function testAWordDocumentIsReadAsFlowPagesAndMacrosAreNeverRead(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();
        $paragraphs = [];
        for ($paragraphNumber = 1; $paragraphNumber <= 40; $paragraphNumber++) {
            $paragraphs[] = "Paragraph {$paragraphNumber}: " . str_repeat('lorem ipsum ', 12);
        }

        $documentText = $documentTextExtractionService->extractDocumentText(DocumentTextFixtures::buildDocx($paragraphs), 'Contract.docx');

        self::assertSame(DocumentText::KIND_WORD, $documentText->documentKind);
        self::assertGreaterThan(1, $documentText->countExtractedPages(), 'about 6000 characters make more than one flow page');
        $wholeText = implode("\n", $documentText->pageTexts);
        self::assertStringContainsString('Paragraph 1:', $documentText->pageTexts[0]);
        self::assertStringContainsString('Paragraph 40:', $wholeText);
        self::assertStringContainsString("Tab\tafter", $wholeText);
        self::assertStringNotContainsString('MACRO', $wholeText);
        foreach ($documentText->pageTexts as $pageText) {
            self::assertLessThanOrEqual(DocumentText::FLOW_PAGE_CHARACTERS + 200, mb_strlen($pageText));
        }
    }

    public function testAWorkbookIsReadSheetBySheetWithRowNumbersAndColumns(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();

        $documentText = $documentTextExtractionService->extractDocumentText(DocumentTextFixtures::buildXlsx(), 'Plan.xlsx');

        self::assertSame(DocumentText::KIND_SPREADSHEET, $documentText->documentKind);
        self::assertSame('sheet', $documentText->pageWord);
        self::assertSame(['Plan', 'Costs'], $documentText->pageNames);
        self::assertSame("1\tTask\tOwner\n2\tLaunch\t\t42", $documentText->pageTexts[0]);
        self::assertSame("1\tRent\t1200", $documentText->pageTexts[1]);
    }

    public function testAPresentationIsReadInSlideOrder(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();

        $documentText = $documentTextExtractionService->extractDocumentText(DocumentTextFixtures::buildPptx(['Opening', 'Numbers', 'Closing']), 'Deck.pptx');

        self::assertSame(DocumentText::KIND_PRESENTATION, $documentText->documentKind);
        self::assertSame('slide', $documentText->pageWord);
        self::assertSame(['Opening', 'Numbers', 'Closing'], $documentText->pageTexts);
    }

    public function testOpenDocumentTextAndSheetsAreRead(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();

        $textDocument = $documentTextExtractionService->extractDocumentText(DocumentTextFixtures::buildOdt(['First line', 'Second line']), 'Notes.odt');
        $sheetDocument = $documentTextExtractionService->extractDocumentText(DocumentTextFixtures::buildOds(), 'Stock.ods');

        self::assertSame(DocumentText::KIND_WORD, $textDocument->documentKind);
        self::assertSame("Heading\nFirst line\nSecond line", $textDocument->pageTexts[0]);
        self::assertSame(DocumentText::KIND_SPREADSHEET, $sheetDocument->documentKind);
        self::assertSame(['Stock'], $sheetDocument->pageNames);
        $rowLines = explode("\n", $sheetDocument->pageTexts[0]);
        self::assertSame("1\tItem\tx\tx\tx", $rowLines[0]);
        self::assertCount(1 + DocumentTextExtractionService::MAX_ODF_REPEAT, $rowLines, 'a repeated row is written at most 100 times; empty repeated rows not at all');
    }

    public function testPlainTextIsReadAndBinaryBytesAreRefused(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();

        $textDocument = $documentTextExtractionService->extractDocumentText("\xEF\xBB\xBFname;city\r\nAnna;Köln\r\n", 'people.csv');
        $typedTextDocument = $documentTextExtractionService->extractDocumentText('typed words', 'blob', 'text/plain; charset=utf-8');
        $binaryDocument = $documentTextExtractionService->extractDocumentText("\x00\x01\x02binary", 'blob.txt');
        $unknownTextDocument = $documentTextExtractionService->extractDocumentText('plain words', 'program.exe');

        self::assertSame(DocumentText::KIND_TEXT, $textDocument->documentKind);
        self::assertSame("name;city\nAnna;Köln", $textDocument->pageTexts[0]);
        self::assertSame(['typed words'], $typedTextDocument->pageTexts);
        self::assertSame(DocumentText::KIND_UNSUPPORTED, $binaryDocument->documentKind);
        self::assertNotNull($binaryDocument->failureReason);
        self::assertSame(DocumentText::KIND_UNSUPPORTED, $unknownTextDocument->documentKind, 'the extension or the type must say text');
    }

    public function testLegacyOfficeAndAPlainZipAreRefusedWithAReason(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();

        $legacyDocument = $documentTextExtractionService->extractDocumentText(DocumentTextFixtures::buildLegacyOfficeBytes(), 'Old.doc');
        $zipDocument = $documentTextExtractionService->extractDocumentText(DocumentTextFixtures::buildPlainZip(), 'Archive.zip');
        $damagedDocument = $documentTextExtractionService->extractDocumentText("PK\x03\x04damaged", 'Broken.docx');

        self::assertStringContainsString('legacy Office', (string)$legacyDocument->failureReason);
        self::assertStringContainsString('ZIP archive', (string)$zipDocument->failureReason);
        self::assertStringContainsString('could not be read', (string)$damagedDocument->failureReason);
        self::assertFalse($damagedDocument->hasText());
    }

    public function testAnExternalEntityIsNeverResolved(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();

        $documentText = $documentTextExtractionService->extractDocumentText(DocumentTextFixtures::buildDocxWithExternalEntity(), 'Leak.docx');

        self::assertFalse($documentText->hasText());
        self::assertStringContainsString('could not be read', (string)$documentText->failureReason);
        self::assertStringContainsString('DOCTYPE', (string)$documentText->failureReason);
        self::assertStringNotContainsString('localhost', implode("\n", $documentText->pageTexts));
    }

    public function testAZipBombIsRefusedBeforeAnyEntryIsRead(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();
        $zipBombBytes = DocumentTextFixtures::buildDocxZipBomb(20_000_000);

        $documentText = $documentTextExtractionService->extractDocumentText($zipBombBytes, 'Bomb.docx');

        self::assertLessThan(200_000, strlen($zipBombBytes));
        self::assertFalse($documentText->hasText());
        self::assertStringContainsString('compressed beyond the allowed ratio', (string)$documentText->failureReason);
    }

    public function testASheetNamedManyTimesIsReadOnceAndOnlyUpToThePageCap(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();
        $documentTextExtractionService->settingsByName = ['maxExtractedPages' => 50];

        $documentText = $documentTextExtractionService->extractDocumentText(
            DocumentTextFixtures::buildXlsxWithRepeatedSheetAndSharedString(5_000, 'Shared value', 3, 2),
            'Repeated.xlsx'
        );

        self::assertSame(5_000, $documentText->totalPageCount);
        self::assertSame(50, $documentText->countExtractedPages());
        self::assertCount(50, $documentText->pageNames);
        self::assertSame("1\tShared value\tShared value\n2\tShared value\tShared value\n3\tShared value\tShared value", $documentText->pageTexts[0]);
        self::assertSame('', $documentText->pageTexts[1], 'a second reference to the same sheet part is not parsed again');
    }

    public function testASharedStringRepeatedOverColumnsAndRowsStaysWithinThePageCap(): void
    {
        $documentTextExtractionService = new SmallPageDocumentTextExtractionServiceDouble();

        $documentText = $documentTextExtractionService->extractDocumentText(
            DocumentTextFixtures::buildXlsxWithRepeatedSheetAndSharedString(1, bin2hex(random_bytes(2_500)), 200, 200),
            'Wide.xlsx'
        );

        self::assertSame(1, $documentText->countExtractedPages());
        self::assertSame(100, mb_strlen($documentText->pageTexts[0]));
    }

    public function testARepeatedLargeOpenDocumentCellStaysWithinThePageCap(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();

        $documentText = $documentTextExtractionService->extractDocumentText(DocumentTextFixtures::buildOdsWithRepeatedLargeCell(bin2hex(random_bytes(50_000))), 'Wide.ods');

        self::assertSame(DocumentText::KIND_SPREADSHEET, $documentText->documentKind);
        self::assertLessThanOrEqual(DocumentTextExtractionService::MAX_PAGE_CHARACTERS, mb_strlen($documentText->pageTexts[0]));
        self::assertLessThan(64 * 1024 * 1024, memory_get_peak_usage() - $this->memoryAtStart);
    }

    public function testTheOutputOfAProcessIsReadOnlyUpToTheCap(): void
    {
        if ((new ExecutableFinder())->find('yes') === null) {
            self::markTestSkipped('yes is not installed');
        }
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();
        $workingDirectory = IsolatedProcess::createWorkingDirectory('document-text-test');
        try {
            $endlessProcess = IsolatedProcess::create('yes', ['page text'], $workingDirectory, 10);

            $output = $documentTextExtractionService->readProcessOutputUpToForTest($endlessProcess, 1_000_000);

            self::assertSame(1_000_000, strlen((string)$output));
            self::assertFalse($endlessProcess->isRunning());
        } finally {
            IsolatedProcess::removeWorkingDirectory($workingDirectory);
        }
    }

    public function testOpenDocumentSheetsPastThePageCapAreCountedNotExtracted(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();
        $documentTextExtractionService->settingsByName = ['maxExtractedPages' => 3];

        $documentText = $documentTextExtractionService->extractDocumentText(DocumentTextFixtures::buildOdsWithManyFullSheets(600), 'Many.ods');

        self::assertNull($documentText->failureReason);
        self::assertSame(600, $documentText->totalPageCount);
        self::assertSame(3, $documentText->countExtractedPages());
        self::assertSame(['Sheet1', 'Sheet2', 'Sheet3'], $documentText->pageNames);
        self::assertLessThan(32 * 1024 * 1024, memory_get_peak_usage() - $this->memoryAtStart, 'sheets past the cap are never built');
    }

    public function testAWordDocumentStopsAtTheDocumentBudgetAndCountsTheRest(): void
    {
        $documentTextExtractionService = new SmallBudgetDocumentTextExtractionServiceDouble();
        $paragraphs = [];
        for ($paragraphNumber = 1; $paragraphNumber <= 200; $paragraphNumber++) {
            $paragraphs[] = str_pad("Paragraph {$paragraphNumber} ", 100, 'w');
        }

        $documentText = $documentTextExtractionService->extractDocumentText(DocumentTextFixtures::buildDocx($paragraphs), 'Long.docx');

        self::assertLessThanOrEqual(1_000 + 20, mb_strlen(implode("\n", $documentText->pageTexts)));
        self::assertStringContainsString('Paragraph 1 ', $documentText->pageTexts[0]);
        self::assertGreaterThanOrEqual(7, $documentText->totalPageCount, 'the paragraphs past the budget are still counted');
    }

    public function testNestedTextElementsAreReadOnce(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();

        $workbook = $documentTextExtractionService->extractDocumentText(
            DocumentTextFixtures::buildXlsxFromXml('<si><t>ab<t>cd</t></t></si>', '<row r="1"><c r="A1" t="s"><v>0</v></c></row>'),
            'Nested.xlsx'
        );
        $presentation = $documentTextExtractionService->extractDocumentText(
            DocumentTextFixtures::buildPptxFromSlideXml('<a:p><a:r><a:t>one<a:t>two</a:t></a:t></a:r></a:p>'),
            'Nested.pptx'
        );

        self::assertSame("1\tabcd", $workbook->pageTexts[0]);
        self::assertSame('onetwo', $presentation->pageTexts[0]);
    }

    public function testSharedStringsPastTheirBudgetReadAsEmpty(): void
    {
        $documentTextExtractionService = new SmallBudgetDocumentTextExtractionServiceDouble();
        $sharedStringItemsXml = '';
        for ($stringIndex = 0; $stringIndex < 100; $stringIndex++) {
            $sharedStringItemsXml .= '<si><t>' . str_pad("String{$stringIndex}", 50, 's') . '</t></si>';
        }

        $documentText = $documentTextExtractionService->extractDocumentText(
            DocumentTextFixtures::buildXlsxFromXml($sharedStringItemsXml, '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>99</v></c></row>'),
            'Strings.xlsx'
        );

        self::assertStringStartsWith("1\tString0", $documentText->pageTexts[0]);
        self::assertStringNotContainsString('String99', $documentText->pageTexts[0]);
    }

    public function testThePageCapCountsCharactersNotBytes(): void
    {
        $documentTextExtractionService = new SmallPageDocumentTextExtractionServiceDouble();
        $umlautText = str_repeat('ä', 80);

        $documentText = $documentTextExtractionService->extractDocumentText(
            DocumentTextFixtures::buildXlsxFromXml('', '<row r="1"><c r="A1" t="inlineStr"><is><t>' . $umlautText . '</t></is></c></row>'),
            'Umlauts.xlsx'
        );

        self::assertSame("1\t" . $umlautText, $documentText->pageTexts[0], '82 characters fit a page of 100 characters (164 bytes)');
    }

    public function testTheErrorOutputOfAProcessIsReadAndDiscarded(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();
        $workingDirectory = IsolatedProcess::createWorkingDirectory('document-text-test');
        try {
            $noisyProcess = IsolatedProcess::create(PHP_BINARY, ['-r', 'fwrite(STDERR, str_repeat("e", 20000000)); echo "done";'], $workingDirectory, 30);

            $output = $documentTextExtractionService->readProcessOutputUpToForTest($noisyProcess, 1_000);

            self::assertSame('done', $output);
            self::assertSame('', $noisyProcess->getErrorOutput(), 'no error output is kept in a buffer or a temporary file');
            self::assertLessThan(8 * 1024 * 1024, memory_get_peak_usage() - $this->memoryAtStart);
        } finally {
            IsolatedProcess::removeWorkingDirectory($workingDirectory);
        }
    }

    public function testAToolThatTimesOutOrCannotStartIsAFailureReason(): void
    {
        $timingOutService = new FailingToolDocumentTextExtractionServiceDouble();
        $notStartingService = new FailingToolDocumentTextExtractionServiceDouble();
        $notStartingService->toolCommand = ['/nonexistent/document-tool'];

        $timedOutDocument = $timingOutService->extractDocumentText("%PDF-1.4\n%%EOF\n", 'Slow.pdf');
        $notStartedDocument = $notStartingService->extractDocumentText("%PDF-1.4\n%%EOF\n", 'Missing.pdf');

        self::assertSame(DocumentText::KIND_PDF, $timedOutDocument->documentKind);
        self::assertStringContainsString('timed out', (string)$timedOutDocument->failureReason);
        self::assertNotNull($notStartedDocument->failureReason);
        self::assertFalse($notStartedDocument->hasText());
    }

    public function testADocumentOverTheByteCapIsNotRead(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();
        $documentTextExtractionService->settingsByName = ['maxDocumentBytes' => 1_000];

        $documentText = $documentTextExtractionService->extractDocumentText(str_repeat('words ', 500), 'Long.txt');

        self::assertFalse($documentText->hasText());
        self::assertStringContainsString('larger than 1000 bytes', (string)$documentText->failureReason);
        self::assertSame([], $documentTextExtractionService->cacheGroup->valuesByKey, 'a refused document is not cached');
    }

    public function testAPageIsCutAtItsCharacterCap(): void
    {
        $documentTextExtractionService = new SmallPageDocumentTextExtractionServiceDouble();

        $documentText = $documentTextExtractionService->extractDocumentText(DocumentTextFixtures::buildPptx([str_repeat('slide text ', 50)]), 'Deck.pptx');

        self::assertSame(100, mb_strlen($documentText->pageTexts[0]));
    }

    public function testTheTextIsCachedBySha256(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();
        $documentTextExtractionService->settingsByName = ['cacheTtlSeconds' => 600];
        $pptxBytes = DocumentTextFixtures::buildPptx(['Cached']);

        $firstRead = $documentTextExtractionService->extractDocumentText($pptxBytes, 'Deck.pptx');
        $cacheKeys = array_keys($documentTextExtractionService->cacheGroup->valuesByKey);
        $cachedDocumentText = clone $documentTextExtractionService->cacheGroup->valuesByKey[$cacheKeys[0]];
        $cachedDocumentText->pageTexts = ['From the cache'];
        $documentTextExtractionService->cacheGroup->valuesByKey[$cacheKeys[0]] = $cachedDocumentText;
        $secondRead = $documentTextExtractionService->extractDocumentText($pptxBytes, 'Deck.pptx');

        self::assertSame(['Cached'], $firstRead->pageTexts);
        self::assertSame(hash('sha256', $pptxBytes), $firstRead->sha256);
        self::assertCount(1, $cacheKeys);
        self::assertStringContainsString($firstRead->sha256, $cacheKeys[0]);
        self::assertSame(600, $documentTextExtractionService->cacheGroup->ttlSecondsByKey[$cacheKeys[0]]);
        self::assertSame(['From the cache'], $secondRead->pageTexts);
    }

    public function testATtlOfZeroKeepsNothing(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();
        $documentTextExtractionService->settingsByName = ['cacheTtlSeconds' => 0];

        $documentText = $documentTextExtractionService->extractDocumentText(DocumentTextFixtures::buildPptx(['Uncached']), 'Deck.pptx');

        self::assertSame(['Uncached'], $documentText->pageTexts);
        self::assertSame([], $documentTextExtractionService->cacheGroup->valuesByKey);
    }

    public function testAFailingCacheOnlyCostsTheExtraction(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();
        $documentTextExtractionService->cacheGroup->failsEveryCall = true;

        $documentText = $documentTextExtractionService->extractDocumentText(DocumentTextFixtures::buildPptx(['Still read']), 'Deck.pptx');

        self::assertSame(['Still read'], $documentText->pageTexts);
    }

    public function testAFileContentOfAFileSourceIsReadWithItsMeasuredNameAndType(): void
    {
        $documentTextExtractionService = new DocumentTextExtractionServiceDouble();
        $fileFacts = new FileFacts();
        $fileFacts->name = 'Notes';
        $fileFacts->contentType = 'text/markdown';

        $documentText = $documentTextExtractionService->extractDocumentTextOfFileContent(FileContent::fromFactsAndContent($fileFacts, "# Notes\nline"));

        self::assertSame(DocumentText::KIND_TEXT, $documentText->documentKind);
        self::assertSame("# Notes\nline", $documentText->pageTexts[0]);
    }

    public function testSettingsKeepTheirDefaultsForMissingOrInvalidKeys(): void
    {
        $settings = DocumentTextExtractionSettings::fromConfigNode([
            'maxExtractedPages' => 10,
            'maxOcrPages' => 99,
            'ocrLanguages' => ['deu', 'eng; rm -rf /', 'chi_sim'],
            'textFileExtensions' => ['.MD', 'bad ext'],
            'cacheTtlSeconds' => -5,
        ]);

        self::assertSame(26_214_400, $settings->maxDocumentBytes);
        self::assertSame(10, $settings->maxOcrPages, 'OCR never reads more pages than are kept');
        self::assertSame(['deu', 'chi_sim'], $settings->ocrLanguages);
        self::assertSame(['md'], $settings->textFileExtensions);
        self::assertSame(86_400, $settings->cacheTtlSeconds);
        self::assertSame(['/p.png', 'stdout', '-l', 'deu+chi_sim'], DocumentTextExtractionService::buildOcrArguments('/p.png', $settings->ocrLanguages));
    }

    public function testPagesAreRenderedForAModelWithinTheCharacterLimit(): void
    {
        $documentText = new DocumentText();
        $documentText->pageWord = 'sheet';
        $documentText->pageTexts = ['alpha', 'beta', 'gamma'];
        $documentText->pageNames = ['A', '', 'C'];

        $documentTextPagesRead = $documentText->renderPagesForModel(1, null, 40);

        self::assertSame("--- sheet 1 \"A\" ---\nalpha", $documentTextPagesRead->text);
        self::assertSame(1, $documentTextPagesRead->toPage);
        self::assertSame(2, $documentTextPagesRead->nextPage);
    }

    protected function skipWithoutPoppler(): void
    {
        if ((new ExecutableFinder())->find('pdftotext') === null) {
            self::markTestSkipped('poppler-utils (pdftotext) are not installed');
        }
    }
}
