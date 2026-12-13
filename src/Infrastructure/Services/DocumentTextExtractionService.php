<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Services;

use DDD\Domain\Common\Entities\Files\Sources\FileContent;
use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Untrusted\ArchiveInspection;
use DDD\Infrastructure\Untrusted\ArchiveInspector;
use DDD\Infrastructure\Untrusted\DocumentText;
use DDD\Infrastructure\Untrusted\DocumentTextExtractionSettings;
use DDD\Infrastructure\Untrusted\DocumentTextOutputBudget;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Infrastructure\Untrusted\SafeXml;
use DDD\Infrastructure\Untrusted\UntrustedContentException;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessExceptionInterface;
use Symfony\Component\Process\Process;
use Throwable;
use XMLReader;
use ZipArchive;

/**
 * Reads the text of a document page by page — PDF (poppler `pdftotext`, OCR by `tesseract` for a PDF without a text
 * layer), Word, Excel and PowerPoint (OOXML), OpenDocument, plain text. The bytes are foreign: the kind is taken from
 * the bytes (never from the name or the type a client claimed), a PDF is handed to poppler as an
 * {@see IsolatedProcess} whose output is read while it runs and capped, an Office file is a ZIP checked by
 * {@see ArchiveInspector} (entries, expanded size, compression ratio) whose XML parts are streamed through a
 * {@see SafeXml} reader (no DTD, no entities, a size cap; no document tree is built); nothing is executed, macros are
 * never read. Every kind but PDF is read in PHP alone. Caps: the document's bytes
 * ({@see DocumentTextExtractionSettings::$maxDocumentBytes}), the pages read (later ones are only counted), the
 * characters kept for the whole document ({@see MAX_DOCUMENT_CHARACTERS}, a {@see DocumentTextOutputBudget}) and per
 * page ({@see MAX_PAGE_CHARACTERS}), the columns of a sheet row, the repeats of an OpenDocument row or cell. A foreign
 * document never makes it throw: every failure is {@see DocumentText::$failureReason}. The text is kept by the sha256
 * of the bytes in the cache ({@see DocumentTextExtractionSettings::$cacheGroup}).
 */
class DocumentTextExtractionService extends Service
{
    /** @var string The settings (`config/app/Common/DocumentTextExtraction.php`), read per key */
    public const string CONFIG_PATH = 'Common.DocumentTextExtraction';

    /** @var int Seconds one poppler or tesseract process may run */
    public const int PROCESS_TIMEOUT_SECONDS = 60;

    /** @var int Fewer characters than this in a PDF's text layer: read by OCR */
    public const int MIN_TEXT_LAYER_CHARACTERS = 50;

    /** @var int The largest XML part of an Office or OpenDocument file that is read (streamed, never a document tree) */
    public const int MAX_XML_PART_BYTES = 52_428_800;

    /** @var int The bytes of all sheet or slide parts of one Office file that are read; the sheets or slides past it stay unread */
    public const int MAX_TOTAL_PAGE_PART_BYTES = 209_715_200;

    /** @var int The bytes of `pdftotext` output that are read; the process is stopped past it */
    public const int MAX_PDF_TEXT_BYTES = 67_108_864;

    /** @var int The bytes of standard output read from `pdfinfo`, `pdftoppm` and `tesseract`; the process is stopped past it */
    public const int MAX_TOOL_OUTPUT_BYTES = 4_194_304;

    /** @var int The characters kept for one whole document (all pages); what follows is only counted */
    public const int MAX_DOCUMENT_CHARACTERS = 20_000_000;

    /** @var int The characters one page keeps at most (a huge sheet is cut); characters, not bytes */
    public const int MAX_PAGE_CHARACTERS = 200_000;

    /** @var int The characters of all shared strings of a workbook that are kept; later strings read as empty */
    public const int MAX_SHARED_STRINGS_CHARACTERS = 20_000_000;

    /** @var int The shared strings of a workbook that are kept; later ones read as empty */
    public const int MAX_SHARED_STRINGS = 1_000_000;

    /** @var int The columns of a sheet row that are read at most */
    public const int MAX_SHEET_COLUMNS = 200;

    /** @var int How often a repeated OpenDocument row or cell is written at most */
    public const int MAX_ODF_REPEAT = 100;

    /** @var int The entries an Office or OpenDocument ZIP may hold */
    public const int MAX_ARCHIVE_ENTRIES = ArchiveInspector::DEFAULT_MAX_ENTRIES;

    /** @var int The bytes all entries of an Office or OpenDocument ZIP may expand to */
    public const int MAX_ARCHIVE_UNCOMPRESSED_BYTES = ArchiveInspector::DEFAULT_MAX_UNCOMPRESSED_BYTES;

    /** @var int The compression ratio (expanded / compressed) of the whole ZIP above which it is refused as a bomb */
    public const int MAX_ARCHIVE_COMPRESSION_RATIO = ArchiveInspector::DEFAULT_MAX_COMPRESSION_RATIO;

    protected const string CACHE_KEY_PREFIX = 'documentText.';

    protected const string OOXML_RELATIONSHIPS_NAMESPACE = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** The settings: each key of `Common.DocumentTextExtraction` from the application, else the package default. */
    public function getSettings(): DocumentTextExtractionSettings
    {
        $configNode = [];
        foreach (DocumentTextExtractionSettings::SETTING_NAMES as $settingName) {
            $configNode[$settingName] = $this->readSetting($settingName);
        }
        return DocumentTextExtractionSettings::fromConfigNode($configNode);
    }

    /**
     * The text of a document, page by page. A document that cannot be read (too large, an unsupported type, a damaged
     * file, a missing poppler, a tool that timed out) comes back with {@see DocumentText::$failureReason} set, never as
     * an exception.
     *
     * @param string $bytes the document's bytes (foreign)
     * @param string $fileName its name; only its extension is used, to accept valid UTF-8 as plain text
     * @param string|null $contentType a type `text/*` accepts valid UTF-8 as plain text; it never decides another kind
     * @param DocumentTextExtractionSettings|null $settings null = {@see getSettings()}
     */
    public function extractDocumentText(string $bytes, string $fileName = '', ?string $contentType = null, ?DocumentTextExtractionSettings $settings = null): DocumentText
    {
        $settings ??= $this->getSettings();
        $sha256 = hash('sha256', $bytes);
        if (strlen($bytes) > $settings->maxDocumentBytes) {
            $documentText = new DocumentText();
            $documentText->sha256 = $sha256;
            $documentText->failureReason = sprintf('The document is larger than %d bytes and is not read.', $settings->maxDocumentBytes);
            return $documentText;
        }
        $cacheKey = static::CACHE_KEY_PREFIX . $sha256 . '.' . $settings->maxExtractedPages
            . ($settings->ocrEnabled ? 'o' . $settings->maxOcrPages . ($settings->ocrLanguages !== [] ? '-' . implode('+', $settings->ocrLanguages) : '') : '')
            . ($this->isPlainTextAccepted($bytes, $fileName, $contentType, $settings) ? '.t' : '');
        $cache = $settings->cacheTtlSeconds > 0 ? $this->resolveCacheGroupSafely($settings->cacheGroup) : null;
        if ($cache !== null) {
            try {
                $cachedDocumentText = $cache->get($cacheKey);
                if ($cachedDocumentText instanceof DocumentText) {
                    return $cachedDocumentText;
                }
            } catch (Throwable) {
                // a cache outage only costs the extraction
            }
        }
        $documentText = $this->extractDocumentTextUncached($bytes, $sha256, $fileName, $contentType, $settings);
        if ($cache !== null && ($documentText->hasText() || $documentText->documentKind === DocumentText::KIND_UNSUPPORTED)) {
            try {
                $cache->set($cacheKey, $documentText, $settings->cacheTtlSeconds);
            } catch (Throwable) {
                // not kept: the next read extracts again
            }
        }
        return $documentText;
    }

    /**
     * The text of a file read from a file source ({@see FileContent}): its measured name and type, its bytes.
     *
     * @param FileContent $fileContent
     * @param DocumentTextExtractionSettings|null $settings null = {@see getSettings()}
     */
    public function extractDocumentTextOfFileContent(FileContent $fileContent, ?DocumentTextExtractionSettings $settings = null): DocumentText
    {
        return $this->extractDocumentText($fileContent->getContent(), $fileContent->fileFacts->name, $fileContent->fileFacts->contentType, $settings);
    }

    /** Whether the bytes are a PDF (by their magic bytes). */
    public function isPdf(string $bytes): bool
    {
        return str_starts_with(ltrim(substr($bytes, 0, 1024)), '%PDF-');
    }

    /**
     * The arguments of one tesseract run: the page image, `stdout`, and `-l deu+eng` when languages are configured
     * ({@see DocumentTextExtractionSettings::$ocrLanguages}); without languages tesseract reads with its default (English).
     *
     * @param string[] $ocrLanguages
     * @return string[]
     */
    public static function buildOcrArguments(string $pageImagePath, array $ocrLanguages): array
    {
        $ocrArguments = [$pageImagePath, 'stdout'];
        if ($ocrLanguages !== []) {
            $ocrArguments[] = '-l';
            $ocrArguments[] = implode('+', $ocrLanguages);
        }
        return $ocrArguments;
    }

    protected function extractDocumentTextUncached(string $bytes, string $sha256, string $fileName, ?string $contentType, DocumentTextExtractionSettings $settings): DocumentText
    {
        $documentText = new DocumentText();
        $documentText->sha256 = $sha256;
        $documentTextOutputBudget = new DocumentTextOutputBudget(static::MAX_DOCUMENT_CHARACTERS);
        try {
            if ($this->isPdf($bytes)) {
                $this->extractPdfText($bytes, $documentText, $settings, $documentTextOutputBudget);
            } elseif (str_starts_with($bytes, "PK\x03\x04")) {
                $this->extractZipDocumentText($bytes, $documentText, $settings->maxExtractedPages, $documentTextOutputBudget);
            } elseif (str_starts_with($bytes, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
                $documentText->failureReason = 'This is a legacy Office file (.doc, .xls or .ppt); only the current formats (.docx, .xlsx, .pptx) and OpenDocument are read. Ask the owner for the file in a current format or as a PDF.';
            } elseif ($this->isPlainTextAccepted($bytes, $fileName, $contentType, $settings)) {
                $documentText->documentKind = DocumentText::KIND_TEXT;
                $this->extractPlainText($bytes, $documentText, $settings->maxExtractedPages, $documentTextOutputBudget);
            } else {
                $documentText->failureReason = 'The file is no document whose text can be read (PDF, Word, Excel, PowerPoint, OpenDocument or plain text).';
            }
        } catch (UntrustedContentException $untrustedContentException) {
            $documentText->failureReason = 'The file could not be read: ' . $untrustedContentException->getMessage();
        } catch (InternalErrorException $internalErrorException) {
            $documentText->failureReason = 'The document reader is not available on this host (' . $internalErrorException->getMessage() . ').';
        } catch (ProcessExceptionInterface $processException) {
            $documentText->failureReason = 'The document reader stopped before it finished (' . $this->describeProcessException($processException) . ').';
        }
        $this->limitPages($documentText, $settings);
        if ($documentText->failureReason === null && !$documentText->hasText()) {
            $documentText->failureReason = $documentText->documentKind === DocumentText::KIND_PDF
                ? 'The PDF has no readable text' . ($settings->ocrEnabled ? ', not even by OCR' : ' (OCR is switched off)') . '. Its pages can be looked at as images.'
                : 'The document holds no text.';
        }
        return $documentText;
    }

    /** A short reason of a process exception for a failure reason (no command line, no paths). */
    protected function describeProcessException(ProcessExceptionInterface $processException): string
    {
        return match (true) {
            $processException instanceof \Symfony\Component\Process\Exception\ProcessTimedOutException => 'a tool timed out',
            $processException instanceof \Symfony\Component\Process\Exception\ProcessSignaledException => 'a tool was ended by a signal',
            default => 'a tool could not be run',
        };
    }

    /**
     * The process of one poppler or tesseract run: an {@see IsolatedProcess} with {@see PROCESS_TIMEOUT_SECONDS}.
     *
     * @param string[] $arguments
     * @throws InternalErrorException the tool is not installed
     */
    protected function createToolProcess(string $binary, array $arguments, string $workingDirectory): Process
    {
        return IsolatedProcess::create($binary, $arguments, $workingDirectory, static::PROCESS_TIMEOUT_SECONDS);
    }

    /**
     * @throws InternalErrorException poppler is not installed
     * @throws ProcessExceptionInterface a tool timed out, could not start or was ended by a signal
     */
    protected function extractPdfText(string $pdfBytes, DocumentText $documentText, DocumentTextExtractionSettings $settings, DocumentTextOutputBudget $documentTextOutputBudget): void
    {
        $documentText->documentKind = DocumentText::KIND_PDF;
        $documentText->pageWord = 'page';
        $workingDirectory = IsolatedProcess::createWorkingDirectory('document-text');
        try {
            $pdfPath = $workingDirectory . '/input.pdf';
            file_put_contents($pdfPath, $pdfBytes);
            $documentText->totalPageCount = $this->readPdfPageCount($pdfPath, $workingDirectory);
            $textProcess = $this->createToolProcess('pdftotext', ['-enc', 'UTF-8', '-l', (string)$settings->maxExtractedPages, $pdfPath, '-'], $workingDirectory);
            $pdfTextOutput = $this->readProcessOutputUpTo($textProcess, static::MAX_PDF_TEXT_BYTES);
            if ($pdfTextOutput === null) {
                throw new UntrustedContentException('the PDF is damaged or encrypted');
            }
            $pageTexts = explode("\f", $pdfTextOutput);
            unset($pdfTextOutput);
            if (count($pageTexts) > 1 && trim((string)end($pageTexts)) === '') {
                array_pop($pageTexts);
            }
            $layerCharacters = 0;
            foreach ($pageTexts as $pageIndex => $pageText) {
                $pageTexts[$pageIndex] = $documentTextOutputBudget->takeText($this->normalizePdfPageText($pageText));
                $layerCharacters += mb_strlen(trim($pageTexts[$pageIndex]));
            }
            $documentText->pageTexts = $pageTexts;
            if ($layerCharacters < static::MIN_TEXT_LAYER_CHARACTERS && $settings->ocrEnabled) {
                $ocrPageTexts = $this->readPdfPagesByOcr($pdfPath, $workingDirectory, $settings->maxOcrPages, $settings->ocrLanguages);
                if (mb_strlen(trim(implode('', $ocrPageTexts))) > $layerCharacters) {
                    $documentText->pageTexts = array_map(static fn(string $ocrPageText): string => $documentTextOutputBudget->takeText($ocrPageText), $ocrPageTexts);
                    $documentText->readByOcr = true;
                }
            }
            $documentText->totalPageCount = max($documentText->totalPageCount, count($documentText->pageTexts));
        } finally {
            IsolatedProcess::removeWorkingDirectory($workingDirectory);
        }
    }

    /**
     * The standard output of a process, read while it runs, at most `$maxBytes` (the process is stopped past it and the
     * output read so far is kept: a PDF whose compressed text expands without bound cannot fill the memory). The error
     * output is read as it comes and discarded, so neither stream is buffered beyond one chunk (nothing spills into a
     * temporary file).
     *
     * @return string|null null when the process failed (a process stopped at the cap is no failure)
     * @throws ProcessExceptionInterface the process could not start, timed out or was ended by a signal
     */
    protected function readProcessOutputUpTo(Process $process, int $maxBytes): ?string
    {
        $output = '';
        $process->start();
        foreach ($process->getIterator() as $outputType => $outputChunk) {
            if ($outputType !== Process::OUT) {
                continue;
            }
            $output .= $outputChunk;
            if (strlen($output) > $maxBytes) {
                $process->stop(0);
                return substr($output, 0, $maxBytes);
            }
        }
        $process->wait();
        return $process->isSuccessful() ? $output : null;
    }

    /**
     * The page count of a PDF (poppler `pdfinfo`); 0 when it cannot be read.
     *
     * @throws ProcessExceptionInterface pdfinfo timed out, could not start or was ended by a signal
     */
    protected function readPdfPageCount(string $pdfPath, string $workingDirectory): int
    {
        try {
            $infoProcess = $this->createToolProcess('pdfinfo', [$pdfPath], $workingDirectory);
        } catch (InternalErrorException) {
            return 0;
        }
        $infoOutput = $this->readProcessOutputUpTo($infoProcess, static::MAX_TOOL_OUTPUT_BYTES);
        if ($infoOutput !== null && preg_match('/^Pages:\s+(\d+)/m', $infoOutput, $pageCountMatch) === 1) {
            return (int)$pageCountMatch[1];
        }
        return 0;
    }

    /**
     * The OCR text of each rendered page. A page whose tesseract run fails, times out or is ended reads as empty; a
     * render that stops early leaves the pages rendered so far.
     *
     * @return string[] the OCR text of each page
     * @throws InternalErrorException poppler or tesseract is not installed
     */
    protected function readPdfPagesByOcr(string $pdfPath, string $workingDirectory, int $maxPages, array $ocrLanguages = []): array
    {
        $renderProcess = $this->createToolProcess(
            'pdftoppm',
            ['-png', '-r', '200', '-f', '1', '-l', (string)$maxPages, $pdfPath, $workingDirectory . '/ocr'],
            $workingDirectory
        );
        try {
            $this->readProcessOutputUpTo($renderProcess, static::MAX_TOOL_OUTPUT_BYTES);
        } catch (ProcessExceptionInterface) {
            // the pages rendered before it stopped are still read
        }
        $pageImagePaths = glob($workingDirectory . '/ocr-*.png') ?: [];
        natsort($pageImagePaths);
        $ocrPageTexts = [];
        foreach ($pageImagePaths as $pageImagePath) {
            $ocrProcess = $this->createToolProcess('tesseract', static::buildOcrArguments($pageImagePath, $ocrLanguages), $workingDirectory);
            try {
                $ocrOutput = $this->readProcessOutputUpTo($ocrProcess, static::MAX_TOOL_OUTPUT_BYTES);
            } catch (ProcessExceptionInterface) {
                $ocrOutput = null;
            }
            $ocrPageTexts[] = $ocrOutput !== null ? $this->normalizePdfPageText($ocrOutput) : '';
        }
        return $ocrPageTexts;
    }

    protected function normalizePdfPageText(string $pageText): string
    {
        $pageText = (string)preg_replace('/\.{4,}/', ' … ', $pageText);
        $pageText = (string)preg_replace("/[ \t]+\n/", "\n", $pageText);
        return (string)preg_replace("/\n{3,}/", "\n\n", $pageText);
    }

    /** Plain text: its lines as paragraphs, cut into flow pages, at most what the budgets keep. */
    protected function extractPlainText(string $bytes, DocumentText $documentText, int $maxExtractedPages, DocumentTextOutputBudget $documentTextOutputBudget): void
    {
        $text = str_replace(["\r\n", "\r"], "\n", $bytes);
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }
        $totalCharacters = mb_strlen($text);
        $keptText = $this->createFlowOutputBudget($maxExtractedPages, $documentTextOutputBudget)->takeText($text);
        $this->setFlowPages($documentText, explode("\n", $keptText), $totalCharacters);
    }

    /**
     * The budget of a document without pages of its own (Word, OpenDocument text, plain text): what the document budget
     * has left, at most one page more than `$maxExtractedPages` flow pages (later pages are only counted).
     */
    protected function createFlowOutputBudget(int $maxExtractedPages, DocumentTextOutputBudget $documentTextOutputBudget): DocumentTextOutputBudget
    {
        return new DocumentTextOutputBudget(min($documentTextOutputBudget->remainingCharacters, ($maxExtractedPages + 1) * DocumentText::FLOW_PAGE_CHARACTERS));
    }

    /**
     * An OOXML (Word, Excel, PowerPoint) or OpenDocument file: a ZIP whose XML parts are read as text.
     *
     * @throws InternalErrorException PHP ext-zip is not installed
     * @throws UntrustedContentException not a readable ZIP, a bomb, a refused XML part
     */
    protected function extractZipDocumentText(string $zipBytes, DocumentText $documentText, int $maxExtractedPages, DocumentTextOutputBudget $documentTextOutputBudget): void
    {
        if (!class_exists(ZipArchive::class)) {
            throw new InternalErrorException('PHP ext-zip is not installed');
        }
        $workingDirectory = IsolatedProcess::createWorkingDirectory('document-zip');
        try {
            $zipPath = $workingDirectory . '/input.zip';
            file_put_contents($zipPath, $zipBytes);
            $archiveInspection = $this->inspectArchive($zipPath);
            if ($archiveInspection->hasEntry('word/document.xml')) {
                $this->extractWordText($zipPath, $documentText, $maxExtractedPages, $documentTextOutputBudget);
            } elseif ($archiveInspection->hasEntry('xl/workbook.xml')) {
                $this->extractSpreadsheetText($zipPath, $archiveInspection, $documentText, $maxExtractedPages, $documentTextOutputBudget);
            } elseif ($archiveInspection->hasEntry('ppt/presentation.xml')) {
                $this->extractPresentationText($zipPath, $documentText, $maxExtractedPages, $documentTextOutputBudget);
            } elseif ($archiveInspection->hasEntry('mimetype') && $archiveInspection->hasEntry('content.xml')) {
                $this->extractOpenDocumentText($zipPath, $documentText, $maxExtractedPages, $documentTextOutputBudget);
            } else {
                $documentText->failureReason = 'The file is a ZIP archive, not an Office or OpenDocument file; its entries are not read.';
            }
        } finally {
            IsolatedProcess::removeWorkingDirectory($workingDirectory);
        }
    }

    /** The bytes of one XML part, at most `$maxBytes` (larger: {@see UntrustedContentException}); null when missing. */
    protected function readXmlPartBytes(string $zipPath, string $entryName, int $maxBytes = self::MAX_XML_PART_BYTES): ?string
    {
        return ArchiveInspector::readEntry($zipPath, $entryName, min($maxBytes, static::MAX_XML_PART_BYTES));
    }

    /**
     * Streams one XML part node by node through a {@see SafeXml} reader (no document tree; a DOCTYPE or an entity is
     * refused); `$visitNode` answers false to stop. A part that is not well-formed ends the walk where it breaks; libxml
     * reports nothing and collects nothing.
     *
     * @param callable(XMLReader): (bool|null) $visitNode
     * @throws UntrustedContentException the part is too large or declares a DOCTYPE or entities
     */
    protected function walkXmlPart(string $xmlBytes, callable $visitNode): void
    {
        $xmlReader = SafeXml::createReader($xmlBytes, static::MAX_XML_PART_BYTES);
        $previousErrorHandling = libxml_use_internal_errors(false);
        set_error_handler(static fn(): bool => true, E_WARNING | E_NOTICE | E_DEPRECATED);
        try {
            while ($xmlReader->read()) {
                if ($visitNode($xmlReader) === false) {
                    break;
                }
            }
        } finally {
            restore_error_handler();
            libxml_use_internal_errors($previousErrorHandling);
            $xmlReader->close();
        }
    }

    /** Whether the reader stands on character data (text, CDATA or white space). */
    protected function isTextNode(XMLReader $xmlReader): bool
    {
        return in_array($xmlReader->nodeType, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::WHITESPACE, XMLReader::SIGNIFICANT_WHITESPACE], true);
    }

    /**
     * Word: the paragraphs of `word/document.xml` (`w:t` runs, tabs, line breaks; a paragraph nested in another one,
     * e.g. in a text box, is a paragraph of its own), each text node read once, kept up to the flow budget; the rest is
     * only counted for {@see DocumentText::$totalPageCount}.
     */
    protected function extractWordText(string $zipPath, DocumentText $documentText, int $maxExtractedPages, DocumentTextOutputBudget $documentTextOutputBudget): void
    {
        $documentText->documentKind = DocumentText::KIND_WORD;
        $xmlBytes = $this->readXmlPartBytes($zipPath, 'word/document.xml');
        if ($xmlBytes === null) {
            return;
        }
        $flowOutputBudget = $this->createFlowOutputBudget($maxExtractedPages, $documentTextOutputBudget);
        $paragraphTexts = [];
        $openParagraphTexts = [];
        $textElementDepth = 0;
        $tabStopsDepth = 0;
        $totalCharacters = 0;
        $appendText = static function (string $text) use (&$openParagraphTexts, &$totalCharacters, $flowOutputBudget): void {
            if ($openParagraphTexts === [] || $text === '') {
                return;
            }
            $totalCharacters += mb_strlen($text);
            $openParagraphTexts[array_key_last($openParagraphTexts)] .= $flowOutputBudget->takeText($text);
        };
        $closeParagraph = static function () use (&$openParagraphTexts, &$paragraphTexts, &$totalCharacters, $flowOutputBudget): void {
            $paragraphText = (string)array_pop($openParagraphTexts);
            $totalCharacters++;
            if (!$flowOutputBudget->isExhausted || $paragraphText !== '') {
                $paragraphTexts[] = $paragraphText;
            }
        };
        $this->walkXmlPart($xmlBytes, function (XMLReader $xmlReader) use (&$openParagraphTexts, &$textElementDepth, &$tabStopsDepth, $appendText, $closeParagraph): bool {
            if ($xmlReader->nodeType === XMLReader::ELEMENT) {
                $localName = $xmlReader->localName;
                if ($localName === 'p') {
                    $openParagraphTexts[] = '';
                    if ($xmlReader->isEmptyElement) {
                        $closeParagraph();
                    }
                } elseif ($localName === 't' && !$xmlReader->isEmptyElement) {
                    $textElementDepth++;
                } elseif ($localName === 'tabs' && !$xmlReader->isEmptyElement) {
                    $tabStopsDepth++;
                } elseif ($localName === 'tab' && $tabStopsDepth === 0) {
                    $appendText("\t");
                } elseif ($localName === 'br' || $localName === 'cr') {
                    $appendText("\n");
                }
            } elseif ($xmlReader->nodeType === XMLReader::END_ELEMENT) {
                if ($xmlReader->localName === 'p' && $openParagraphTexts !== []) {
                    $closeParagraph();
                } elseif ($xmlReader->localName === 't' && $textElementDepth > 0) {
                    $textElementDepth--;
                } elseif ($xmlReader->localName === 'tabs' && $tabStopsDepth > 0) {
                    $tabStopsDepth--;
                }
            } elseif ($textElementDepth > 0 && $this->isTextNode($xmlReader)) {
                $appendText($xmlReader->value);
            }
            return true;
        });
        unset($xmlBytes);
        $this->setFlowPages($documentText, $paragraphTexts, $totalCharacters);
    }

    /**
     * The targets of the relationships of an OOXML part, by relationship id, as archive entry names (external targets
     * skipped).
     *
     * @return array<string, string> method-local lookup: relationship id => entry name
     */
    protected function readRelationshipTargets(string $zipPath, string $relationshipsEntryName, string $baseDirectory): array
    {
        $targetsByRelationshipId = [];
        $xmlBytes = $this->readXmlPartBytes($zipPath, $relationshipsEntryName);
        if ($xmlBytes === null) {
            return [];
        }
        $this->walkXmlPart($xmlBytes, static function (XMLReader $xmlReader) use (&$targetsByRelationshipId, $baseDirectory): bool {
            if ($xmlReader->nodeType === XMLReader::ELEMENT && $xmlReader->localName === 'Relationship' && $xmlReader->getAttribute('TargetMode') !== 'External') {
                $target = (string)$xmlReader->getAttribute('Target');
                $targetsByRelationshipId[(string)$xmlReader->getAttribute('Id')] = str_starts_with($target, '/')
                    ? ltrim($target, '/')
                    : $baseDirectory . '/' . $target;
            }
            return true;
        });
        return $targetsByRelationshipId;
    }

    /**
     * The entry names of the parts the elements `$elementLocalName` of a part name through their relationship id
     * (sheets of a workbook, slides of a presentation), in order.
     *
     * @param array<string, string> $targetsByRelationshipId method-local lookup: relationship id => entry name
     * @return array<int, string|null> method-local list: page index => entry name (null = no part)
     */
    protected function readReferencedPartPaths(string $zipPath, string $entryName, string $elementLocalName, array $targetsByRelationshipId): array
    {
        $partPaths = [];
        $xmlBytes = $this->readXmlPartBytes($zipPath, $entryName);
        if ($xmlBytes === null) {
            return [];
        }
        $this->walkXmlPart($xmlBytes, static function (XMLReader $xmlReader) use (&$partPaths, $elementLocalName, $targetsByRelationshipId): bool {
            if ($xmlReader->nodeType === XMLReader::ELEMENT && $xmlReader->localName === $elementLocalName) {
                $partPaths[] = $targetsByRelationshipId[(string)$xmlReader->getAttributeNs('id', static::OOXML_RELATIONSHIPS_NAMESPACE)] ?? null;
            }
            return true;
        });
        return $partPaths;
    }

    /**
     * The `name` attributes of the first `$maxNames` elements `$elementLocalName` of a part (sheet names of a workbook).
     *
     * @return string[]
     */
    protected function readNamesOfElements(string $zipPath, string $entryName, string $elementLocalName, int $maxNames): array
    {
        $names = [];
        $xmlBytes = $this->readXmlPartBytes($zipPath, $entryName);
        if ($xmlBytes === null) {
            return [];
        }
        $this->walkXmlPart($xmlBytes, static function (XMLReader $xmlReader) use (&$names, $elementLocalName, $maxNames): bool {
            if ($xmlReader->nodeType === XMLReader::ELEMENT && $xmlReader->localName === $elementLocalName) {
                if (count($names) >= $maxNames) {
                    return false;
                }
                $names[] = (string)$xmlReader->getAttribute('name');
            }
            return true;
        });
        return $names;
    }

    /**
     * The sheet or slide parts of an Office file, in order: each part read once (a second reference to it is an empty
     * page), the first `$maxExtractedPages` only (the rest is only counted), all of them together at most
     * {@see MAX_TOTAL_PAGE_PART_BYTES} (the pages past it stay empty), and none once the document budget is spent.
     *
     * @param array<int, string|null> $partPaths method-local list: page index => entry name (null = no part)
     * @param callable(string): string $readPageText the text of one part's XML bytes
     * @return string[] the text of each page read
     */
    protected function readPagePartTexts(string $zipPath, array $partPaths, int $maxExtractedPages, DocumentTextOutputBudget $documentTextOutputBudget, callable $readPageText): array
    {
        $pageTexts = [];
        $readPartPaths = [];
        $remainingPartBytes = static::MAX_TOTAL_PAGE_PART_BYTES;
        foreach (array_slice($partPaths, 0, max(0, $maxExtractedPages)) as $partPath) {
            if ($partPath === null || isset($readPartPaths[$partPath]) || $remainingPartBytes <= 0 || $documentTextOutputBudget->isExhausted) {
                $pageTexts[] = '';
                continue;
            }
            $readPartPaths[$partPath] = true;
            try {
                $partBytes = $this->readXmlPartBytes($zipPath, $partPath, $remainingPartBytes);
            } catch (UntrustedContentException) {
                $remainingPartBytes = 0;
                $pageTexts[] = '';
                continue;
            }
            if ($partBytes === null) {
                $pageTexts[] = '';
                continue;
            }
            $remainingPartBytes -= strlen($partBytes);
            $pageTexts[] = $readPageText($partBytes);
            unset($partBytes);
        }
        return $pageTexts;
    }

    protected function extractSpreadsheetText(string $zipPath, ArchiveInspection $archiveInspection, DocumentText $documentText, int $maxExtractedPages, DocumentTextOutputBudget $documentTextOutputBudget): void
    {
        $documentText->documentKind = DocumentText::KIND_SPREADSHEET;
        $documentText->pageWord = 'sheet';
        $sharedStrings = $archiveInspection->hasEntry('xl/sharedStrings.xml') ? $this->readSharedStrings($zipPath) : [];
        $sheetTargetsByRelationshipId = $this->readRelationshipTargets($zipPath, 'xl/_rels/workbook.xml.rels', 'xl');
        $sheetPaths = $this->readReferencedPartPaths($zipPath, 'xl/workbook.xml', 'sheet', $sheetTargetsByRelationshipId);
        $documentText->pageNames = $this->readNamesOfElements($zipPath, 'xl/workbook.xml', 'sheet', max(0, $maxExtractedPages));
        $documentText->pageTexts = $this->readPagePartTexts(
            $zipPath,
            $sheetPaths,
            $maxExtractedPages,
            $documentTextOutputBudget,
            fn(string $sheetXmlBytes): string => $this->readSheetText($sheetXmlBytes, $sharedStrings, $documentTextOutputBudget)
        );
        $documentText->totalPageCount = count($sheetPaths);
    }

    /**
     * The shared strings of a workbook: the text nodes of each `si` (each read once), each cut at
     * {@see MAX_PAGE_CHARACTERS}; at most {@see MAX_SHARED_STRINGS} strings and {@see MAX_SHARED_STRINGS_CHARACTERS}
     * characters (later strings read as empty).
     *
     * @return string[] method-local list: index => text
     */
    protected function readSharedStrings(string $zipPath): array
    {
        $xmlBytes = $this->readXmlPartBytes($zipPath, 'xl/sharedStrings.xml');
        if ($xmlBytes === null) {
            return [];
        }
        $sharedStrings = [];
        $sharedStringsOutputBudget = new DocumentTextOutputBudget(static::MAX_SHARED_STRINGS_CHARACTERS);
        $currentString = null;
        $textElementDepth = 0;
        $maxStringBytes = 4 * static::MAX_PAGE_CHARACTERS;
        $this->walkXmlPart($xmlBytes, function (XMLReader $xmlReader) use (&$sharedStrings, &$currentString, &$textElementDepth, $sharedStringsOutputBudget, $maxStringBytes): bool {
            if ($xmlReader->nodeType === XMLReader::ELEMENT && $xmlReader->localName === 'si') {
                if (count($sharedStrings) >= static::MAX_SHARED_STRINGS) {
                    return false;
                }
                $currentString = '';
                if ($xmlReader->isEmptyElement) {
                    $sharedStrings[] = '';
                    $currentString = null;
                }
            } elseif ($xmlReader->nodeType === XMLReader::ELEMENT && $xmlReader->localName === 't' && !$xmlReader->isEmptyElement) {
                $textElementDepth++;
            } elseif ($xmlReader->nodeType === XMLReader::END_ELEMENT && $xmlReader->localName === 't' && $textElementDepth > 0) {
                $textElementDepth--;
            } elseif ($xmlReader->nodeType === XMLReader::END_ELEMENT && $xmlReader->localName === 'si' && $currentString !== null) {
                $sharedStrings[] = $sharedStringsOutputBudget->takeText(mb_substr($currentString, 0, static::MAX_PAGE_CHARACTERS));
                $currentString = null;
            } elseif ($currentString !== null && $textElementDepth > 0 && strlen($currentString) < $maxStringBytes && $this->isTextNode($xmlReader)) {
                $currentString .= $xmlReader->value;
            }
            return true;
        });
        return $sharedStrings;
    }

    /**
     * The rows of one sheet, streamed: the row number, then the cells tab-separated in their columns; the page stops at
     * {@see MAX_PAGE_CHARACTERS} characters (also inside a row) and when the document budget is spent.
     *
     * @param string[] $sharedStrings
     */
    protected function readSheetText(string $sheetXmlBytes, array $sharedStrings, DocumentTextOutputBudget $documentTextOutputBudget): string
    {
        $rowLines = [];
        $sheetCharacters = 0;
        $rowReference = '';
        $cellValuesByColumn = null;
        $rowCharacters = 0;
        $cellColumnIndex = null;
        $cellType = '';
        $cellValue = '';
        $valueElementDepth = 0;
        $maxCellBytes = 4 * static::MAX_PAGE_CHARACTERS;
        $closeCell = function () use (&$cellValuesByColumn, &$rowCharacters, &$cellColumnIndex, &$cellType, &$cellValue, &$sheetCharacters, $sharedStrings): bool {
            if ($cellColumnIndex === null || $cellValuesByColumn === null) {
                return true;
            }
            $cellText = match ($cellType) {
                's' => $sharedStrings[(int)$cellValue] ?? '',
                'b' => $cellValue === '1' ? 'TRUE' : ($cellValue === '0' ? 'FALSE' : $cellValue),
                default => $cellValue,
            };
            $cellText = str_replace(["\t", "\r", "\n"], ' ', mb_substr($cellText, 0, static::MAX_PAGE_CHARACTERS));
            if ($cellText !== '') {
                $rowCharacters += mb_strlen($cellText) + 1 - (isset($cellValuesByColumn[$cellColumnIndex]) ? mb_strlen($cellValuesByColumn[$cellColumnIndex]) + 1 : 0);
                $cellValuesByColumn[$cellColumnIndex] = $cellText;
            }
            $cellColumnIndex = null;
            return $sheetCharacters + $rowCharacters <= static::MAX_PAGE_CHARACTERS;
        };
        $closeRow = function () use (&$rowLines, &$sheetCharacters, &$rowReference, &$cellValuesByColumn, &$rowCharacters, $documentTextOutputBudget): bool {
            if ($cellValuesByColumn === null) {
                return true;
            }
            if ($cellValuesByColumn !== []) {
                $rowCells = array_fill(0, max(array_keys($cellValuesByColumn)) + 1, '');
                foreach ($cellValuesByColumn as $columnIndex => $cellText) {
                    $rowCells[$columnIndex] = $cellText;
                }
                $rowLine = $documentTextOutputBudget->takeText(($rowReference !== '' ? $rowReference : (string)(count($rowLines) + 1)) . "\t" . implode("\t", $rowCells));
                if ($rowLine !== '') {
                    $rowLines[] = $rowLine;
                    $sheetCharacters += mb_strlen($rowLine) + 1;
                }
            }
            $cellValuesByColumn = null;
            $rowCharacters = 0;
            return $sheetCharacters <= static::MAX_PAGE_CHARACTERS && !$documentTextOutputBudget->isExhausted;
        };
        $this->walkXmlPart($sheetXmlBytes, function (XMLReader $xmlReader) use (&$rowReference, &$cellValuesByColumn, &$cellColumnIndex, &$cellType, &$cellValue, &$valueElementDepth, $closeCell, $closeRow, $maxCellBytes): bool {
            if ($xmlReader->nodeType === XMLReader::ELEMENT) {
                switch ($xmlReader->localName) {
                    case 'row':
                        $rowReference = (string)$xmlReader->getAttribute('r');
                        $cellValuesByColumn = [];
                        return $xmlReader->isEmptyElement ? $closeRow() : true;
                    case 'c':
                        if ($cellValuesByColumn === null) {
                            return true;
                        }
                        $columnIndex = $this->readColumnIndexOfCellReference((string)$xmlReader->getAttribute('r'), $cellValuesByColumn === [] ? 0 : max(array_keys($cellValuesByColumn)) + 1);
                        $cellColumnIndex = $columnIndex < static::MAX_SHEET_COLUMNS ? $columnIndex : null;
                        $cellType = (string)$xmlReader->getAttribute('t');
                        $cellValue = '';
                        return $xmlReader->isEmptyElement ? $closeCell() : true;
                    case 'v':
                    case 't':
                        $valueElementDepth += $xmlReader->isEmptyElement ? 0 : 1;
                        return true;
                }
                return true;
            }
            if ($xmlReader->nodeType === XMLReader::END_ELEMENT) {
                if ($xmlReader->localName === 'v' || $xmlReader->localName === 't') {
                    $valueElementDepth = max(0, $valueElementDepth - 1);
                    return true;
                }
                return match ($xmlReader->localName) {
                    'c' => $closeCell(),
                    'row' => $closeRow(),
                    default => true,
                };
            }
            if ($cellColumnIndex !== null && $valueElementDepth > 0 && strlen($cellValue) < $maxCellBytes && $this->isTextNode($xmlReader)) {
                $cellValue .= $xmlReader->value;
            }
            return true;
        });
        $closeRow();
        return implode("\n", $rowLines);
    }

    /** The 0-based column of a cell reference such as `C7`; `$fallbackColumnIndex` when the cell names none. */
    protected function readColumnIndexOfCellReference(string $cellReference, int $fallbackColumnIndex): int
    {
        if (preg_match('/^([A-Z]{1,3})\d*$/', strtoupper($cellReference), $columnMatch) !== 1) {
            return $fallbackColumnIndex;
        }
        $columnIndex = 0;
        foreach (str_split($columnMatch[1]) as $columnLetter) {
            $columnIndex = $columnIndex * 26 + (ord($columnLetter) - 64);
        }
        return $columnIndex - 1;
    }

    protected function extractPresentationText(string $zipPath, DocumentText $documentText, int $maxExtractedPages, DocumentTextOutputBudget $documentTextOutputBudget): void
    {
        $documentText->documentKind = DocumentText::KIND_PRESENTATION;
        $documentText->pageWord = 'slide';
        $slideTargetsByRelationshipId = $this->readRelationshipTargets($zipPath, 'ppt/_rels/presentation.xml.rels', 'ppt');
        $slidePaths = $this->readReferencedPartPaths($zipPath, 'ppt/presentation.xml', 'sldId', $slideTargetsByRelationshipId);
        $documentText->pageTexts = $this->readPagePartTexts(
            $zipPath,
            $slidePaths,
            $maxExtractedPages,
            $documentTextOutputBudget,
            fn(string $slideXmlBytes): string => $this->readSlideText($slideXmlBytes, $documentTextOutputBudget)
        );
        $documentText->totalPageCount = count($slidePaths);
    }

    /**
     * The text of one slide, streamed: its non-empty paragraphs (`a:p` with their `a:t` text nodes, each read once),
     * one per line, up to {@see MAX_PAGE_CHARACTERS} and the document budget.
     */
    protected function readSlideText(string $slideXmlBytes, DocumentTextOutputBudget $documentTextOutputBudget): string
    {
        $paragraphTexts = [];
        $slideCharacters = 0;
        $paragraphText = null;
        $textElementDepth = 0;
        $maxParagraphBytes = 4 * static::MAX_PAGE_CHARACTERS;
        $this->walkXmlPart($slideXmlBytes, function (XMLReader $xmlReader) use (&$paragraphTexts, &$slideCharacters, &$paragraphText, &$textElementDepth, $maxParagraphBytes, $documentTextOutputBudget): bool {
            if ($xmlReader->nodeType === XMLReader::ELEMENT && $xmlReader->localName === 'p' && $paragraphText === null && !$xmlReader->isEmptyElement) {
                $paragraphText = '';
            } elseif ($xmlReader->nodeType === XMLReader::ELEMENT && $xmlReader->localName === 't' && !$xmlReader->isEmptyElement) {
                $textElementDepth++;
            } elseif ($xmlReader->nodeType === XMLReader::END_ELEMENT && $xmlReader->localName === 't' && $textElementDepth > 0) {
                $textElementDepth--;
            } elseif ($xmlReader->nodeType === XMLReader::END_ELEMENT && $xmlReader->localName === 'p' && $paragraphText !== null) {
                if (trim($paragraphText) !== '') {
                    $keptText = $documentTextOutputBudget->takeText(mb_substr($paragraphText, 0, static::MAX_PAGE_CHARACTERS));
                    $paragraphTexts[] = $keptText;
                    $slideCharacters += mb_strlen($keptText) + 1;
                }
                $paragraphText = null;
                return $slideCharacters <= static::MAX_PAGE_CHARACTERS && !$documentTextOutputBudget->isExhausted;
            } elseif ($paragraphText !== null && $textElementDepth > 0 && strlen($paragraphText) < $maxParagraphBytes && $this->isTextNode($xmlReader)) {
                $paragraphText .= $xmlReader->value;
            }
            return true;
        });
        return implode("\n", $paragraphTexts);
    }

    /**
     * OpenDocument text, spreadsheet or presentation: `content.xml` streamed once. Paragraphs (`text:p`, `text:h`) are
     * read with every text node once (a paragraph inside a paragraph, e.g. a note, joins the outer one); sheets
     * (top-level `table:table`) and slides (`draw:page`) are read up to `$maxExtractedPages` and only counted after.
     */
    protected function extractOpenDocumentText(string $zipPath, DocumentText $documentText, int $maxExtractedPages, DocumentTextOutputBudget $documentTextOutputBudget): void
    {
        $mimeType = trim((string)ArchiveInspector::readEntry($zipPath, 'mimetype', 200));
        if (str_ends_with($mimeType, '.spreadsheet')) {
            $documentText->documentKind = DocumentText::KIND_SPREADSHEET;
            $documentText->pageWord = 'sheet';
        } elseif (str_ends_with($mimeType, '.presentation')) {
            $documentText->documentKind = DocumentText::KIND_PRESENTATION;
            $documentText->pageWord = 'slide';
        } elseif (str_contains($mimeType, 'opendocument.text')) {
            $documentText->documentKind = DocumentText::KIND_WORD;
        } else {
            $documentText->failureReason = 'This OpenDocument type is not read (only text, spreadsheet and presentation).';
            return;
        }
        $xmlBytes = $this->readXmlPartBytes($zipPath, 'content.xml');
        if ($xmlBytes === null) {
            return;
        }
        match ($documentText->documentKind) {
            DocumentText::KIND_SPREADSHEET => $this->readOpenDocumentSheets($xmlBytes, $documentText, $maxExtractedPages, $documentTextOutputBudget),
            DocumentText::KIND_PRESENTATION => $this->readOpenDocumentSlides($xmlBytes, $documentText, $maxExtractedPages, $documentTextOutputBudget),
            default => $this->readOpenDocumentFlowText($xmlBytes, $documentText, $maxExtractedPages, $documentTextOutputBudget),
        };
    }

    /** OpenDocument text: every paragraph as a flow paragraph, kept up to the flow budget, the rest counted. */
    protected function readOpenDocumentFlowText(string $xmlBytes, DocumentText $documentText, int $maxExtractedPages, DocumentTextOutputBudget $documentTextOutputBudget): void
    {
        $flowOutputBudget = $this->createFlowOutputBudget($maxExtractedPages, $documentTextOutputBudget);
        $paragraphTexts = [];
        $totalCharacters = 0;
        $this->walkOpenDocumentParagraphs($xmlBytes, static function (string $paragraphText) use (&$paragraphTexts, &$totalCharacters, $flowOutputBudget): bool {
            $totalCharacters += mb_strlen($paragraphText) + 1;
            if (!$flowOutputBudget->isExhausted) {
                $paragraphTexts[] = $flowOutputBudget->takeText($paragraphText);
            }
            return true;
        });
        $this->setFlowPages($documentText, $paragraphTexts, $totalCharacters);
    }

    /**
     * Streams the paragraphs (`text:p`, `text:h`) of an OpenDocument part to `$visitParagraph` (false = stop): the text
     * nodes of each paragraph once, `text:s` / `text:tab` / `text:line-break` as space, tab and line end; a paragraph
     * inside a paragraph joins the outer one. `$visitElement` sees every other element start and end first (true for an
     * end) and may answer false to stop.
     *
     * @param callable(string): bool $visitParagraph
     * @param (callable(XMLReader, bool): bool)|null $visitElement
     */
    protected function walkOpenDocumentParagraphs(string $xmlBytes, callable $visitParagraph, ?callable $visitElement = null): void
    {
        $paragraphText = '';
        $paragraphDepth = 0;
        $maxParagraphBytes = 4 * static::MAX_PAGE_CHARACTERS;
        $this->walkXmlPart($xmlBytes, function (XMLReader $xmlReader) use (&$paragraphText, &$paragraphDepth, $maxParagraphBytes, $visitParagraph, $visitElement): bool {
            $isElement = $xmlReader->nodeType === XMLReader::ELEMENT;
            $isEndElement = $xmlReader->nodeType === XMLReader::END_ELEMENT;
            $isParagraphElement = ($isElement || $isEndElement) && ($xmlReader->localName === 'p' || $xmlReader->localName === 'h');
            if ($isParagraphElement && $isElement) {
                if ($paragraphDepth === 0) {
                    $paragraphText = '';
                }
                if (!$xmlReader->isEmptyElement) {
                    $paragraphDepth++;
                    return true;
                }
                return $paragraphDepth > 0 ? true : $visitParagraph('');
            }
            if ($isParagraphElement && $isEndElement && $paragraphDepth > 0) {
                $paragraphDepth--;
                return $paragraphDepth > 0 ? true : $visitParagraph(mb_substr($paragraphText, 0, static::MAX_PAGE_CHARACTERS));
            }
            if ($paragraphDepth > 0) {
                if (strlen($paragraphText) >= $maxParagraphBytes) {
                    return true;
                }
                if ($isElement) {
                    $paragraphText .= match ($xmlReader->localName) {
                        's' => ' ',
                        'tab' => "\t",
                        'line-break' => "\n",
                        default => '',
                    };
                } elseif ($this->isTextNode($xmlReader)) {
                    $paragraphText .= $xmlReader->value;
                }
                return true;
            }
            if ($visitElement !== null && ($isElement || $isEndElement)) {
                return $visitElement($xmlReader, $isEndElement || $xmlReader->isEmptyElement);
            }
            return true;
        });
    }

    /**
     * OpenDocument spreadsheet: each top-level `table:table` a sheet (the first `$maxExtractedPages` read, the rest
     * counted), its rows tab-separated with the repeats capped; a row stops at {@see MAX_PAGE_CHARACTERS} while it is
     * built, the sheet too.
     */
    protected function readOpenDocumentSheets(string $xmlBytes, DocumentText $documentText, int $maxExtractedPages, DocumentTextOutputBudget $documentTextOutputBudget): void
    {
        $sheetCount = 0;
        $tableDepth = 0;
        $isSheetRead = false;
        $sheetRowLines = [];
        $sheetCharacters = 0;
        $isSheetFull = false;
        $rowNumber = 0;
        $rowRepeat = 1;
        $rowCells = null;
        $rowCharacters = 0;
        $cellRepeat = 1;
        $cellParagraphs = null;
        $closeSheet = static function () use (&$sheetRowLines, $documentText): void {
            $documentText->pageTexts[] = implode("\n", $sheetRowLines);
            $sheetRowLines = [];
        };
        $closeCell = static function () use (&$rowCells, &$rowCharacters, &$cellRepeat, &$cellParagraphs, &$sheetCharacters): void {
            if ($rowCells === null || $cellParagraphs === null) {
                return;
            }
            $cellText = str_replace(["\t", "\r", "\n"], ' ', mb_substr(implode(' ', $cellParagraphs), 0, static::MAX_PAGE_CHARACTERS));
            $cellCharacters = mb_strlen($cellText) + 1;
            for ($repeatIndex = 0; $repeatIndex < $cellRepeat && count($rowCells) < static::MAX_SHEET_COLUMNS; $repeatIndex++) {
                if ($sheetCharacters + $rowCharacters + $cellCharacters > static::MAX_PAGE_CHARACTERS && $rowCells !== []) {
                    break;
                }
                $rowCells[] = $cellText;
                $rowCharacters += $cellCharacters;
            }
            $cellParagraphs = null;
        };
        $closeRow = static function () use (&$sheetRowLines, &$sheetCharacters, &$isSheetFull, &$rowNumber, &$rowRepeat, &$rowCells, &$rowCharacters, $documentTextOutputBudget): void {
            if ($rowCells === null) {
                return;
            }
            while ($rowCells !== [] && end($rowCells) === '') {
                array_pop($rowCells);
            }
            if ($rowCells === []) {
                $rowNumber += $rowRepeat;
            } else {
                $rowBody = "\t" . implode("\t", $rowCells);
                for ($repeatIndex = 0; $repeatIndex < min($rowRepeat, static::MAX_ODF_REPEAT); $repeatIndex++) {
                    $rowNumber++;
                    $rowLine = $documentTextOutputBudget->takeText($rowNumber . $rowBody);
                    if ($rowLine !== '') {
                        $sheetRowLines[] = $rowLine;
                        $sheetCharacters += mb_strlen($rowLine) + 1;
                    }
                    if ($sheetCharacters > static::MAX_PAGE_CHARACTERS || $documentTextOutputBudget->isExhausted) {
                        $isSheetFull = true;
                        break;
                    }
                }
            }
            $rowCells = null;
            $rowCharacters = 0;
        };
        $this->walkOpenDocumentParagraphs(
            $xmlBytes,
            static function (string $paragraphText) use (&$cellParagraphs, &$isSheetRead, &$isSheetFull): bool {
                if ($isSheetRead && !$isSheetFull && $cellParagraphs !== null) {
                    $cellParagraphs[] = $paragraphText;
                }
                return true;
            },
            static function (XMLReader $xmlReader, bool $isEnd) use (&$sheetCount, &$tableDepth, &$isSheetRead, &$sheetRowLines, &$sheetCharacters, &$isSheetFull, &$rowNumber, &$rowRepeat, &$rowCells, &$cellRepeat, &$cellParagraphs, $documentText, $maxExtractedPages, $closeSheet, $closeCell, $closeRow): bool {
                $localName = $xmlReader->localName;
                $isStart = $xmlReader->nodeType === XMLReader::ELEMENT;
                if ($localName === 'table' && $isStart) {
                    $tableDepth++;
                    if ($tableDepth === 1) {
                        $sheetCount++;
                        $isSheetRead = $sheetCount <= $maxExtractedPages;
                        $sheetRowLines = [];
                        $sheetCharacters = 0;
                        $isSheetFull = false;
                        $rowNumber = 0;
                        if ($isSheetRead) {
                            $documentText->pageNames[] = (string)$xmlReader->getAttributeNs('name', (string)$xmlReader->namespaceURI);
                        }
                    }
                    if (!$isEnd) {
                        return true;
                    }
                }
                if ($localName === 'table' && $isEnd) {
                    $tableDepth = max(0, $tableDepth - 1);
                    if ($tableDepth === 0 && $isSheetRead) {
                        $closeSheet();
                    }
                    return true;
                }
                if ($tableDepth !== 1 || !$isSheetRead || $isSheetFull) {
                    return true;
                }
                if ($localName === 'table-row') {
                    if ($isStart) {
                        $rowRepeat = max(1, (int)$xmlReader->getAttributeNs('number-rows-repeated', (string)$xmlReader->namespaceURI));
                        $rowCells = [];
                    }
                    if ($isEnd) {
                        $closeRow();
                    }
                } elseif ($localName === 'table-cell' || $localName === 'covered-table-cell') {
                    if ($isStart && $rowCells !== null) {
                        $cellRepeat = min(static::MAX_ODF_REPEAT, max(1, (int)$xmlReader->getAttributeNs('number-columns-repeated', (string)$xmlReader->namespaceURI)));
                        $cellParagraphs = [];
                    }
                    if ($isEnd) {
                        $closeCell();
                    }
                }
                return true;
            }
        );
        $documentText->totalPageCount = $sheetCount;
    }

    /** OpenDocument presentation: each `draw:page` a slide of its paragraphs (the first `$maxExtractedPages` read, the rest counted). */
    protected function readOpenDocumentSlides(string $xmlBytes, DocumentText $documentText, int $maxExtractedPages, DocumentTextOutputBudget $documentTextOutputBudget): void
    {
        $slideCount = 0;
        $slideParagraphs = null;
        $slideCharacters = 0;
        $this->walkOpenDocumentParagraphs(
            $xmlBytes,
            static function (string $paragraphText) use (&$slideParagraphs, &$slideCharacters, $documentTextOutputBudget): bool {
                if ($slideParagraphs !== null && $slideCharacters <= static::MAX_PAGE_CHARACTERS) {
                    $keptText = $documentTextOutputBudget->takeText($paragraphText);
                    $slideParagraphs[] = $keptText;
                    $slideCharacters += mb_strlen($keptText) + 1;
                }
                return true;
            },
            static function (XMLReader $xmlReader, bool $isEnd) use (&$slideCount, &$slideParagraphs, &$slideCharacters, $documentText, $maxExtractedPages): bool {
                if ($xmlReader->localName !== 'page') {
                    return true;
                }
                if ($xmlReader->nodeType === XMLReader::ELEMENT) {
                    $slideCount++;
                    $slideParagraphs = $slideCount <= $maxExtractedPages ? [] : null;
                    $slideCharacters = 0;
                }
                if ($isEnd && $slideParagraphs !== null) {
                    $documentText->pageTexts[] = implode("\n", $slideParagraphs);
                    $slideParagraphs = null;
                }
                return true;
            }
        );
        $documentText->totalPageCount = $slideCount;
    }

    /**
     * Pages of about {@see DocumentText::FLOW_PAGE_CHARACTERS} for a document without pages of its own; a page
     * breaks between paragraphs (a longer paragraph is a page of its own). `$totalCharacters` (all characters, also
     * those not kept) counts the pages past the kept ones.
     *
     * @param string[] $paragraphTexts
     */
    protected function setFlowPages(DocumentText $documentText, array $paragraphTexts, int $totalCharacters = 0): void
    {
        $pageTexts = [];
        $currentPageText = '';
        foreach ($paragraphTexts as $paragraphText) {
            $paragraphText = rtrim($paragraphText);
            if ($currentPageText !== '' && mb_strlen($currentPageText) + mb_strlen($paragraphText) > DocumentText::FLOW_PAGE_CHARACTERS) {
                $pageTexts[] = rtrim($currentPageText);
                $currentPageText = '';
            }
            $currentPageText .= ($currentPageText === '' ? '' : "\n") . $paragraphText;
        }
        if (trim($currentPageText) !== '') {
            $pageTexts[] = rtrim($currentPageText);
        }
        $documentText->pageTexts = $pageTexts;
        $documentText->totalPageCount = max(count($pageTexts), (int)ceil($totalCharacters / DocumentText::FLOW_PAGE_CHARACTERS));
    }

    /** Keeps at most {@see DocumentTextExtractionSettings::$maxExtractedPages} pages, each at most {@see MAX_PAGE_CHARACTERS}. */
    protected function limitPages(DocumentText $documentText, DocumentTextExtractionSettings $settings): void
    {
        $documentText->totalPageCount = max($documentText->totalPageCount, count($documentText->pageTexts));
        $documentText->pageTexts = array_slice($documentText->pageTexts, 0, $settings->maxExtractedPages);
        $documentText->pageNames = array_slice($documentText->pageNames, 0, $settings->maxExtractedPages);
        foreach ($documentText->pageTexts as $pageIndex => $pageText) {
            if (mb_strlen($pageText) > static::MAX_PAGE_CHARACTERS) {
                $documentText->pageTexts[$pageIndex] = mb_substr($pageText, 0, static::MAX_PAGE_CHARACTERS);
            }
        }
    }

    /** The entry list of an Office or OpenDocument ZIP under the archive caps (a bomb is refused). */
    protected function inspectArchive(string $zipPath): ArchiveInspection
    {
        return ArchiveInspector::inspectZip($zipPath, static::MAX_ARCHIVE_ENTRIES, static::MAX_ARCHIVE_UNCOMPRESSED_BYTES, static::MAX_ARCHIVE_COMPRESSION_RATIO);
    }

    /**
     * Valid UTF-8 without a NUL byte, named as text by its extension ({@see DocumentTextExtractionSettings::$textFileExtensions})
     * or its type (`text/*`).
     */
    protected function isPlainTextAccepted(string $bytes, string $fileName, ?string $contentType, DocumentTextExtractionSettings $settings): bool
    {
        if (str_contains($bytes, "\0") || !mb_check_encoding($bytes, 'UTF-8')) {
            return false;
        }
        $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        return in_array($fileExtension, $settings->textFileExtensions, true)
            || str_starts_with(strtolower((string)$contentType), 'text/');
    }

    /** One setting of `Common.DocumentTextExtraction` (null = the default of {@see DocumentTextExtractionSettings}). */
    protected function readSetting(string $settingName): mixed
    {
        return Config::getSetting(static::CONFIG_PATH . '.' . $settingName);
    }

    /** The Core cache of a group (null = Core's default group). */
    protected function resolveCacheGroup(?string $cacheGroup): ?Cache
    {
        return Cache::instance($cacheGroup);
    }

    protected function resolveCacheGroupSafely(?string $cacheGroup): ?Cache
    {
        try {
            return $this->resolveCacheGroup($cacheGroup);
        } catch (Throwable) {
            return null;
        }
    }
}
