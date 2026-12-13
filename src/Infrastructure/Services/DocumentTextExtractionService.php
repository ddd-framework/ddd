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
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Infrastructure\Untrusted\SafeXml;
use DDD\Infrastructure\Untrusted\UntrustedContentException;
use DOMDocument;
use DOMElement;
use DOMNode;
use Symfony\Component\Process\Process;
use Throwable;
use ZipArchive;

/**
 * Reads the text of a document page by page — PDF (poppler `pdftotext`, OCR by `tesseract` for a PDF without a text
 * layer), Word, Excel and PowerPoint (OOXML), OpenDocument, plain text. The bytes are foreign: the kind is taken from
 * the bytes (never from the name or the type a client claimed), a PDF is handed to poppler as an
 * {@see IsolatedProcess}, an Office file is a ZIP checked by {@see ArchiveInspector} (entries, expanded size,
 * compression ratio) whose XML parts are parsed by {@see SafeXml} (no DTD, no entities, a size cap); nothing is
 * executed, macros are never read. Every kind but PDF is read in PHP alone. Caps: the document's bytes
 * ({@see DocumentTextExtractionSettings::$maxDocumentBytes}), the pages, the characters of a page
 * ({@see MAX_PAGE_CHARACTERS}), the columns of a sheet row, the repeats of an OpenDocument row or cell. The text is
 * kept by the sha256 of the bytes in the cache ({@see DocumentTextExtractionSettings::$cacheGroup}).
 */
class DocumentTextExtractionService extends Service
{
    /** @var string The settings (`config/app/Common/DocumentTextExtraction.php`), read per key */
    public const string CONFIG_PATH = 'Common.DocumentTextExtraction';

    /** @var int Seconds one poppler or tesseract process may run */
    public const int PROCESS_TIMEOUT_SECONDS = 60;

    /** @var int Fewer characters than this in a PDF's text layer: read by OCR */
    public const int MIN_TEXT_LAYER_CHARACTERS = 50;

    /** @var int The largest XML part of an Office or OpenDocument file that is read */
    public const int MAX_XML_PART_BYTES = 52_428_800;

    /** @var int The bytes of all sheet or slide parts of one Office file that are read; the sheets or slides past it stay unread */
    public const int MAX_TOTAL_PAGE_PART_BYTES = 209_715_200;

    /** @var int The bytes of `pdftotext` output that are read; the process is stopped past it */
    public const int MAX_PDF_TEXT_BYTES = 104_857_600;

    /** @var int The characters one page keeps at most (a huge sheet is cut) */
    public const int MAX_PAGE_CHARACTERS = 200_000;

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
     * file, a missing poppler) comes back with {@see DocumentText::$failureReason} set, never as an exception.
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
        try {
            if ($this->isPdf($bytes)) {
                $this->extractPdfText($bytes, $documentText, $settings);
            } elseif (str_starts_with($bytes, "PK\x03\x04")) {
                $this->extractZipDocumentText($bytes, $documentText, $settings->maxExtractedPages);
            } elseif (str_starts_with($bytes, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
                $documentText->failureReason = 'This is a legacy Office file (.doc, .xls or .ppt); only the current formats (.docx, .xlsx, .pptx) and OpenDocument are read. Ask the owner for the file in a current format or as a PDF.';
            } elseif ($this->isPlainTextAccepted($bytes, $fileName, $contentType, $settings)) {
                $documentText->documentKind = DocumentText::KIND_TEXT;
                $this->setFlowPages($documentText, $this->splitTextIntoParagraphs($bytes));
            } else {
                $documentText->failureReason = 'The file is no document whose text can be read (PDF, Word, Excel, PowerPoint, OpenDocument or plain text).';
            }
        } catch (UntrustedContentException $untrustedContentException) {
            $documentText->failureReason = 'The file could not be read: ' . $untrustedContentException->getMessage();
        } catch (InternalErrorException $internalErrorException) {
            $documentText->failureReason = 'The document reader is not available on this host (' . $internalErrorException->getMessage() . ').';
        }
        $this->limitPages($documentText, $settings);
        if ($documentText->failureReason === null && !$documentText->hasText()) {
            $documentText->failureReason = $documentText->documentKind === DocumentText::KIND_PDF
                ? 'The PDF has no readable text' . ($settings->ocrEnabled ? ', not even by OCR' : ' (OCR is switched off)') . '. Its pages can be looked at as images.'
                : 'The document holds no text.';
        }
        return $documentText;
    }

    /** @throws InternalErrorException poppler is not installed */
    protected function extractPdfText(string $pdfBytes, DocumentText $documentText, DocumentTextExtractionSettings $settings): void
    {
        $documentText->documentKind = DocumentText::KIND_PDF;
        $documentText->pageWord = 'page';
        $workingDirectory = IsolatedProcess::createWorkingDirectory('document-text');
        try {
            $pdfPath = $workingDirectory . '/input.pdf';
            file_put_contents($pdfPath, $pdfBytes);
            $documentText->totalPageCount = $this->readPdfPageCount($pdfPath, $workingDirectory);
            $textProcess = IsolatedProcess::create(
                'pdftotext',
                ['-enc', 'UTF-8', '-l', (string)$settings->maxExtractedPages, $pdfPath, '-'],
                $workingDirectory,
                static::PROCESS_TIMEOUT_SECONDS
            );
            $pdfTextOutput = $this->readProcessOutputUpTo($textProcess, static::MAX_PDF_TEXT_BYTES);
            if ($pdfTextOutput === null) {
                throw new UntrustedContentException('the PDF is damaged or encrypted');
            }
            $pageTexts = explode("\f", $pdfTextOutput);
            if (count($pageTexts) > 1 && trim((string)end($pageTexts)) === '') {
                array_pop($pageTexts);
            }
            foreach ($pageTexts as $pageIndex => $pageText) {
                $pageTexts[$pageIndex] = $this->normalizePdfPageText($pageText);
            }
            $documentText->pageTexts = $pageTexts;
            if (mb_strlen(trim(implode('', $pageTexts))) < static::MIN_TEXT_LAYER_CHARACTERS && $settings->ocrEnabled) {
                $ocrPageTexts = $this->readPdfPagesByOcr($pdfPath, $workingDirectory, $settings->maxOcrPages, $settings->ocrLanguages);
                if (mb_strlen(trim(implode('', $ocrPageTexts))) > mb_strlen(trim(implode('', $pageTexts)))) {
                    $documentText->pageTexts = $ocrPageTexts;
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
     * output read so far is kept: a PDF whose compressed text expands without bound cannot fill the memory).
     *
     * @return string|null null when the process failed (a process stopped at the cap is no failure)
     */
    protected function readProcessOutputUpTo(Process $process, int $maxBytes): ?string
    {
        $output = '';
        $process->start();
        foreach ($process->getIterator(Process::ITER_SKIP_ERR) as $outputChunk) {
            $output .= $outputChunk;
            if (strlen($output) > $maxBytes) {
                $process->stop(0);
                return substr($output, 0, $maxBytes);
            }
        }
        $process->wait();
        return $process->isSuccessful() ? $output : null;
    }

    /** The page count of a PDF (poppler `pdfinfo`); 0 when it cannot be read. */
    protected function readPdfPageCount(string $pdfPath, string $workingDirectory): int
    {
        try {
            $infoProcess = IsolatedProcess::create('pdfinfo', [$pdfPath], $workingDirectory, static::PROCESS_TIMEOUT_SECONDS);
            $infoProcess->run();
        } catch (InternalErrorException) {
            return 0;
        }
        if ($infoProcess->isSuccessful() && preg_match('/^Pages:\s+(\d+)/m', $infoProcess->getOutput(), $pageCountMatch) === 1) {
            return (int)$pageCountMatch[1];
        }
        return 0;
    }

    /**
     * @return string[] the OCR text of each page
     * @throws InternalErrorException poppler or tesseract is not installed
     */
    protected function readPdfPagesByOcr(string $pdfPath, string $workingDirectory, int $maxPages, array $ocrLanguages = []): array
    {
        $renderProcess = IsolatedProcess::create(
            'pdftoppm',
            ['-png', '-r', '200', '-f', '1', '-l', (string)$maxPages, $pdfPath, $workingDirectory . '/ocr'],
            $workingDirectory,
            static::PROCESS_TIMEOUT_SECONDS
        );
        $renderProcess->run();
        $pageImagePaths = glob($workingDirectory . '/ocr-*.png') ?: [];
        natsort($pageImagePaths);
        $ocrPageTexts = [];
        foreach ($pageImagePaths as $pageImagePath) {
            $ocrProcess = IsolatedProcess::create('tesseract', static::buildOcrArguments($pageImagePath, $ocrLanguages), $workingDirectory, static::PROCESS_TIMEOUT_SECONDS);
            $ocrProcess->run();
            $ocrPageTexts[] = $ocrProcess->isSuccessful() ? $this->normalizePdfPageText($ocrProcess->getOutput()) : '';
        }
        return $ocrPageTexts;
    }

    protected function normalizePdfPageText(string $pageText): string
    {
        $pageText = (string)preg_replace('/\.{4,}/', ' … ', $pageText);
        $pageText = (string)preg_replace("/[ \t]+\n/", "\n", $pageText);
        return (string)preg_replace("/\n{3,}/", "\n\n", $pageText);
    }

    /** An OOXML (Word, Excel, PowerPoint) or OpenDocument file: a ZIP whose XML parts are read as text. */
    protected function extractZipDocumentText(string $zipBytes, DocumentText $documentText, int $maxExtractedPages): void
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
                $this->extractWordText($zipPath, $documentText);
            } elseif ($archiveInspection->hasEntry('xl/workbook.xml')) {
                $this->extractSpreadsheetText($zipPath, $archiveInspection, $documentText, $maxExtractedPages);
            } elseif ($archiveInspection->hasEntry('ppt/presentation.xml')) {
                $this->extractPresentationText($zipPath, $documentText, $maxExtractedPages);
            } elseif ($archiveInspection->hasEntry('mimetype') && $archiveInspection->hasEntry('content.xml')) {
                $this->extractOpenDocumentText($zipPath, $documentText);
            } else {
                $documentText->failureReason = 'The file is a ZIP archive, not an Office or OpenDocument file; its entries are not read.';
            }
        } finally {
            IsolatedProcess::removeWorkingDirectory($workingDirectory);
        }
    }

    protected function readXmlPart(string $zipPath, string $entryName): ?DOMDocument
    {
        $xmlBytes = $this->readXmlPartBytes($zipPath, $entryName, static::MAX_XML_PART_BYTES);
        return $xmlBytes === null ? null : SafeXml::loadXml($xmlBytes, static::MAX_XML_PART_BYTES);
    }

    /** The bytes of one XML part, at most `$maxBytes` (larger: {@see UntrustedContentException}); null when missing. */
    protected function readXmlPartBytes(string $zipPath, string $entryName, int $maxBytes): ?string
    {
        return ArchiveInspector::readEntry($zipPath, $entryName, min($maxBytes, static::MAX_XML_PART_BYTES));
    }

    /**
     * The sheet or slide parts of an Office file, in the order the workbook or presentation names them: each part read
     * once (a second reference to it is an empty page), the first `$maxExtractedPages` only, all of them together at
     * most {@see MAX_TOTAL_PAGE_PART_BYTES} (the pages past it stay empty). A file of a few kilobytes cannot make the
     * same part be parsed thousands of times.
     *
     * @param array<int, string|null> $partPaths method-local list: page index => entry name (null = no part)
     * @param callable(DOMDocument): string $readPageText the text of one parsed part
     * @return string[] the text of each page read
     */
    protected function readPagePartTexts(string $zipPath, array $partPaths, int $maxExtractedPages, callable $readPageText): array
    {
        $pageTexts = [];
        $readPartPaths = [];
        $remainingPartBytes = static::MAX_TOTAL_PAGE_PART_BYTES;
        foreach (array_slice($partPaths, 0, max(0, $maxExtractedPages)) as $partPath) {
            if ($partPath === null || isset($readPartPaths[$partPath]) || $remainingPartBytes <= 0) {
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
            $pageTexts[] = $readPageText(SafeXml::loadXml($partBytes, static::MAX_XML_PART_BYTES));
            unset($partBytes);
        }
        return $pageTexts;
    }

    protected function extractWordText(string $zipPath, DocumentText $documentText): void
    {
        $documentText->documentKind = DocumentText::KIND_WORD;
        $documentXml = $this->readXmlPart($zipPath, 'word/document.xml');
        $paragraphTexts = [];
        foreach ($documentXml?->getElementsByTagNameNS('*', 'p') ?? [] as $paragraphElement) {
            $paragraphTexts[] = $this->readWordParagraphText($paragraphElement);
        }
        $this->setFlowPages($documentText, $paragraphTexts);
    }

    /** The text of one Word paragraph: its `w:t` runs, tabs and line breaks (a nested paragraph is read on its own). */
    protected function readWordParagraphText(DOMNode $paragraphNode): string
    {
        $paragraphText = '';
        foreach ($paragraphNode->childNodes as $childNode) {
            if (!$childNode instanceof DOMElement) {
                continue;
            }
            $paragraphText .= match ($childNode->localName) {
                't' => $childNode->textContent,
                'tab' => "\t",
                'br', 'cr' => "\n",
                'p' => '',
                default => $this->readWordParagraphText($childNode),
            };
        }
        return $paragraphText;
    }

    protected function extractSpreadsheetText(string $zipPath, ArchiveInspection $archiveInspection, DocumentText $documentText, int $maxExtractedPages): void
    {
        $documentText->documentKind = DocumentText::KIND_SPREADSHEET;
        $documentText->pageWord = 'sheet';
        $sharedStrings = [];
        if ($archiveInspection->hasEntry('xl/sharedStrings.xml')) {
            foreach ($this->readXmlPart($zipPath, 'xl/sharedStrings.xml')?->getElementsByTagNameNS('*', 'si') ?? [] as $sharedStringElement) {
                $sharedStrings[] = $this->readTextOfDescendants($sharedStringElement, 't');
            }
        }
        $sheetTargetsByRelationshipId = $this->readRelationshipTargets($zipPath, 'xl/_rels/workbook.xml.rels', 'xl');
        $workbookXml = $this->readXmlPart($zipPath, 'xl/workbook.xml');
        $sheetPaths = [];
        foreach ($workbookXml?->getElementsByTagNameNS('*', 'sheet') ?? [] as $sheetElement) {
            /** @var DOMElement $sheetElement */
            $relationshipId = $sheetElement->getAttributeNS(static::OOXML_RELATIONSHIPS_NAMESPACE, 'id');
            $sheetPaths[] = $sheetTargetsByRelationshipId[$relationshipId] ?? null;
            if (count($documentText->pageNames) < $maxExtractedPages) {
                $documentText->pageNames[] = $sheetElement->getAttribute('name');
            }
        }
        $documentText->pageTexts = $this->readPagePartTexts(
            $zipPath,
            $sheetPaths,
            $maxExtractedPages,
            fn(DOMDocument $sheetXml): string => $this->readSheetText($sheetXml, $sharedStrings)
        );
        $documentText->totalPageCount = count($sheetPaths);
    }

    /**
     * The rows of one sheet: the row number, then the cells tab-separated in their columns.
     *
     * @param string[] $sharedStrings
     */
    protected function readSheetText(DOMDocument $sheetXml, array $sharedStrings): string
    {
        $rowLines = [];
        $sheetCharacters = 0;
        foreach ($sheetXml->getElementsByTagNameNS('*', 'row') as $rowElement) {
            /** @var DOMElement $rowElement */
            $cellValuesByColumn = [];
            $rowCharacters = 0;
            foreach ($rowElement->childNodes as $cellElement) {
                if (!$cellElement instanceof DOMElement || $cellElement->localName !== 'c') {
                    continue;
                }
                $columnIndex = $this->readColumnIndexOfCellReference($cellElement->getAttribute('r'), count($cellValuesByColumn));
                if ($columnIndex >= static::MAX_SHEET_COLUMNS) {
                    continue;
                }
                $cellValue = $this->readSheetCellValue($cellElement, $sharedStrings);
                if ($cellValue !== '') {
                    $cellValue = str_replace(["\t", "\r", "\n"], ' ', mb_strcut($cellValue, 0, static::MAX_PAGE_CHARACTERS));
                    $rowCharacters = $rowCharacters + strlen($cellValue) - strlen($cellValuesByColumn[$columnIndex] ?? '');
                    $cellValuesByColumn[$columnIndex] = $cellValue;
                    if ($sheetCharacters + $rowCharacters > static::MAX_PAGE_CHARACTERS) {
                        break;
                    }
                }
            }
            if ($cellValuesByColumn === []) {
                continue;
            }
            $rowCells = array_fill(0, max(array_keys($cellValuesByColumn)) + 1, '');
            foreach ($cellValuesByColumn as $columnIndex => $cellValue) {
                $rowCells[$columnIndex] = $cellValue;
            }
            $rowLine = ($rowElement->getAttribute('r') !== '' ? $rowElement->getAttribute('r') : (string)(count($rowLines) + 1)) . "\t" . implode("\t", $rowCells);
            $rowLines[] = $rowLine;
            $sheetCharacters += strlen($rowLine);
            if ($sheetCharacters > static::MAX_PAGE_CHARACTERS) {
                break;
            }
        }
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

    /** @param string[] $sharedStrings */
    protected function readSheetCellValue(DOMElement $cellElement, array $sharedStrings): string
    {
        $cellType = $cellElement->getAttribute('t');
        if ($cellType === 'inlineStr') {
            return $this->readTextOfDescendants($cellElement, 't');
        }
        $rawValue = '';
        foreach ($cellElement->childNodes as $childNode) {
            if ($childNode instanceof DOMElement && $childNode->localName === 'v') {
                $rawValue = $childNode->textContent;
            }
        }
        return match ($cellType) {
            's' => $sharedStrings[(int)$rawValue] ?? '',
            'b' => $rawValue === '1' ? 'TRUE' : ($rawValue === '0' ? 'FALSE' : $rawValue),
            default => $rawValue,
        };
    }

    protected function extractPresentationText(string $zipPath, DocumentText $documentText, int $maxExtractedPages): void
    {
        $documentText->documentKind = DocumentText::KIND_PRESENTATION;
        $documentText->pageWord = 'slide';
        $slideTargetsByRelationshipId = $this->readRelationshipTargets($zipPath, 'ppt/_rels/presentation.xml.rels', 'ppt');
        $presentationXml = $this->readXmlPart($zipPath, 'ppt/presentation.xml');
        $slidePaths = [];
        foreach ($presentationXml?->getElementsByTagNameNS('*', 'sldId') ?? [] as $slideIdElement) {
            /** @var DOMElement $slideIdElement */
            $slidePaths[] = $slideTargetsByRelationshipId[$slideIdElement->getAttributeNS(static::OOXML_RELATIONSHIPS_NAMESPACE, 'id')] ?? null;
        }
        $documentText->pageTexts = $this->readPagePartTexts($zipPath, $slidePaths, $maxExtractedPages, fn(DOMDocument $slideXml): string => $this->readSlideText($slideXml));
        $documentText->totalPageCount = count($slidePaths);
    }

    /** The text of one slide: its non-empty paragraphs, one per line. */
    protected function readSlideText(DOMDocument $slideXml): string
    {
        $paragraphTexts = [];
        foreach ($slideXml->getElementsByTagNameNS('*', 'p') as $paragraphElement) {
            $paragraphText = $this->readTextOfDescendants($paragraphElement, 't');
            if (trim($paragraphText) !== '') {
                $paragraphTexts[] = $paragraphText;
            }
        }
        return implode("\n", $paragraphTexts);
    }

    /**
     * The targets of the relationships of an OOXML part, by relationship id, as archive entry names.
     *
     * @return array<string, string> method-local lookup: relationship id => entry name
     */
    protected function readRelationshipTargets(string $zipPath, string $relationshipsEntryName, string $baseDirectory): array
    {
        $targetsByRelationshipId = [];
        foreach ($this->readXmlPart($zipPath, $relationshipsEntryName)?->getElementsByTagNameNS('*', 'Relationship') ?? [] as $relationshipElement) {
            /** @var DOMElement $relationshipElement */
            if ($relationshipElement->getAttribute('TargetMode') === 'External') {
                continue;
            }
            $target = $relationshipElement->getAttribute('Target');
            $targetsByRelationshipId[$relationshipElement->getAttribute('Id')] = str_starts_with($target, '/')
                ? ltrim($target, '/')
                : $baseDirectory . '/' . $target;
        }
        return $targetsByRelationshipId;
    }

    protected function extractOpenDocumentText(string $zipPath, DocumentText $documentText): void
    {
        $mimeType = trim((string)ArchiveInspector::readEntry($zipPath, 'mimetype', 200));
        $contentXml = $this->readXmlPart($zipPath, 'content.xml');
        if ($contentXml === null) {
            return;
        }
        if (str_ends_with($mimeType, '.spreadsheet')) {
            $documentText->documentKind = DocumentText::KIND_SPREADSHEET;
            $documentText->pageWord = 'sheet';
            foreach ($contentXml->getElementsByTagNameNS('*', 'table') as $tableElement) {
                /** @var DOMElement $tableElement */
                if ($tableElement->parentNode instanceof DOMElement && $tableElement->parentNode->localName !== 'spreadsheet') {
                    continue;
                }
                $documentText->pageNames[] = $tableElement->getAttributeNS($tableElement->namespaceURI ?? '', 'name');
                $documentText->pageTexts[] = $this->readOpenDocumentTableText($tableElement);
            }
        } elseif (str_ends_with($mimeType, '.presentation')) {
            $documentText->documentKind = DocumentText::KIND_PRESENTATION;
            $documentText->pageWord = 'slide';
            foreach ($contentXml->getElementsByTagNameNS('*', 'page') as $pageElement) {
                $documentText->pageTexts[] = implode("\n", $this->readOpenDocumentParagraphs($pageElement));
            }
        } elseif (str_contains($mimeType, 'opendocument.text')) {
            $documentText->documentKind = DocumentText::KIND_WORD;
            $this->setFlowPages($documentText, $this->readOpenDocumentParagraphs($contentXml->documentElement));
            return;
        } else {
            $documentText->failureReason = 'This OpenDocument type is not read (only text, spreadsheet and presentation).';
            return;
        }
        $documentText->totalPageCount = count($documentText->pageTexts);
    }

    /** @return string[] the texts of the `text:p` and `text:h` elements below a node, in order */
    protected function readOpenDocumentParagraphs(?DOMNode $parentNode): array
    {
        $paragraphTexts = [];
        foreach ($parentNode?->childNodes ?? [] as $childNode) {
            if (!$childNode instanceof DOMElement) {
                continue;
            }
            if ($childNode->localName === 'p' || $childNode->localName === 'h') {
                $paragraphTexts[] = $childNode->textContent;
                continue;
            }
            array_push($paragraphTexts, ...$this->readOpenDocumentParagraphs($childNode));
        }
        return $paragraphTexts;
    }

    protected function readOpenDocumentTableText(DOMElement $tableElement): string
    {
        $rowLines = [];
        $tableCharacters = 0;
        $rowNumber = 0;
        foreach ($tableElement->getElementsByTagNameNS('*', 'table-row') as $rowElement) {
            /** @var DOMElement $rowElement */
            $rowRepeat = max(1, (int)$rowElement->getAttributeNS($rowElement->namespaceURI ?? '', 'number-rows-repeated'));
            $rowCells = [];
            $rowCharacters = 0;
            foreach ($rowElement->childNodes as $cellElement) {
                if (!$cellElement instanceof DOMElement || ($cellElement->localName !== 'table-cell' && $cellElement->localName !== 'covered-table-cell')) {
                    continue;
                }
                $cellRepeat = min(static::MAX_ODF_REPEAT, max(1, (int)$cellElement->getAttributeNS($cellElement->namespaceURI ?? '', 'number-columns-repeated')));
                $cellText = str_replace(["\t", "\r", "\n"], ' ', mb_strcut(implode(' ', $this->readOpenDocumentParagraphs($cellElement)), 0, static::MAX_PAGE_CHARACTERS));
                for ($repeatIndex = 0; $repeatIndex < $cellRepeat && count($rowCells) < static::MAX_SHEET_COLUMNS; $repeatIndex++) {
                    $rowCells[] = $cellText;
                    $rowCharacters += strlen($cellText) + 1;
                    if ($tableCharacters + $rowCharacters > static::MAX_PAGE_CHARACTERS) {
                        break 2;
                    }
                }
            }
            while ($rowCells !== [] && end($rowCells) === '') {
                array_pop($rowCells);
            }
            if ($rowCells === []) {
                $rowNumber += $rowRepeat;
                continue;
            }
            for ($repeatIndex = 0; $repeatIndex < min($rowRepeat, static::MAX_ODF_REPEAT); $repeatIndex++) {
                $rowNumber++;
                $rowLine = $rowNumber . "\t" . implode("\t", $rowCells);
                $rowLines[] = $rowLine;
                $tableCharacters += strlen($rowLine);
                if ($tableCharacters > static::MAX_PAGE_CHARACTERS) {
                    break;
                }
            }
            if ($tableCharacters > static::MAX_PAGE_CHARACTERS) {
                break;
            }
        }
        return implode("\n", $rowLines);
    }

    protected function readTextOfDescendants(DOMNode $parentNode, string $textLocalName): string
    {
        $text = '';
        if ($parentNode instanceof DOMElement || $parentNode instanceof DOMDocument) {
            foreach ($parentNode->getElementsByTagNameNS('*', $textLocalName) as $textElement) {
                $text .= $textElement->textContent;
            }
        }
        return $text;
    }

    /** @return string[] */
    protected function splitTextIntoParagraphs(string $text): array
    {
        $text = (string)preg_replace('/^\xEF\xBB\xBF/', '', str_replace(["\r\n", "\r"], "\n", $text));
        return explode("\n", $text);
    }

    /**
     * Pages of about {@see DocumentText::FLOW_PAGE_CHARACTERS} for a document without pages of its own; a page
     * breaks between paragraphs (a longer paragraph is a page of its own).
     *
     * @param string[] $paragraphTexts
     */
    protected function setFlowPages(DocumentText $documentText, array $paragraphTexts): void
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
        $documentText->totalPageCount = count($pageTexts);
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
