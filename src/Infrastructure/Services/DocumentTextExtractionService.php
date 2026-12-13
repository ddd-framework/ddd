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
use DDD\Infrastructure\Untrusted\DocumentTextFlowPages;
use DDD\Infrastructure\Untrusted\DocumentTextOutputBudget;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Infrastructure\Untrusted\SafeXml;
use DDD\Infrastructure\Untrusted\UntrustedContentException;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessExceptionInterface;
use Psr\Log\LogLevel;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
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
 * page ({@see MAX_PAGE_CHARACTERS}), the work of one document ({@see MAX_DOCUMENT_WORK_UNITS}: paragraphs, cells,
 * rows, shared strings, lines, counted whatever is kept of them), the columns of a sheet row, the repeats of an
 * OpenDocument row or cell, the pages and seconds of OCR. Text a cap cut or left out sets
 * {@see DocumentText::$isTruncated}; text is never shortened silently. A foreign document never makes it throw: every
 * failure is {@see DocumentText::$failureReason}. The text is kept by the sha256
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

    /** @var int The resolution a PDF page is rendered at for OCR, unless the page would pass {@see MAX_OCR_PAGE_PIXELS} */
    public const int OCR_RESOLUTION_DPI = 200;

    /** @var int The pixels one rendered OCR page may have at most (width × height); a larger page is rendered at a lower resolution */
    public const int MAX_OCR_PAGE_PIXELS = 25_000_000;

    /** @var int The longest side in pixels of a page whose size `pdfinfo` does not tell (`-scale-to`; its square is {@see MAX_OCR_PAGE_PIXELS}) */
    public const int OCR_FALLBACK_LONGEST_SIDE_PIXELS = 5_000;

    /** @var int The bytes of one rendered page image that OCR reads at most; a larger image is skipped (and marks the cut) */
    public const int MAX_OCR_PAGE_IMAGE_BYTES = 67_108_864;

    /** @var int The characters kept for one whole document (all pages); what follows is only counted */
    public const int MAX_DOCUMENT_CHARACTERS = 20_000_000;

    /** @var int The characters one page keeps at most (a huge sheet is cut); characters, not bytes */
    public const int MAX_PAGE_CHARACTERS = 200_000;

    /**
     * @var int The units of work one document may cost: a paragraph, a sheet row or cell, a shared string, a line of
     *      text (a cell or a string also one unit per 100 characters it holds); counted whatever is kept, so neither
     *      many empty entries nor one value written over and over can make the work grow without bound
     */
    public const int MAX_DOCUMENT_WORK_UNITS = 10_000_000;

    /** @var int The characters of all shared strings of a workbook that are kept; later strings read as empty */
    public const int MAX_SHARED_STRINGS_CHARACTERS = 20_000_000;

    /** @var int The shared strings of a workbook that are kept; later ones read as empty */
    public const int MAX_SHARED_STRINGS = 1_000_000;

    /** @var int The columns of a sheet row that are read at most */
    public const int MAX_SHEET_COLUMNS = 200;

    /** @var int How often a repeated OpenDocument row is written at most (a repeated cell is bounded by {@see MAX_SHEET_COLUMNS}) */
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
            . ($settings->ocrEnabled ? 'o' . $settings->maxOcrPages . 's' . $settings->maxOcrSeconds . ($settings->ocrLanguages !== [] ? '-' . implode('+', $settings->ocrLanguages) : '') : '')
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
        $documentTextOutputBudget = new DocumentTextOutputBudget(static::MAX_DOCUMENT_CHARACTERS, static::MAX_DOCUMENT_WORK_UNITS);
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
        } catch (Throwable $throwable) {
            // foreign bytes reached a parser call that refused them in a way of its own (a ValueError, an Error): the
            // boundary still answers with a reason, and the case is logged, since it means a guard is missing
            $this->logUnexpectedReaderFailure($throwable);
            $documentText->failureReason = 'The file could not be read: the reader failed on its content.';
        }
        $this->limitPages($documentText, $settings);
        $documentText->isTruncated = $documentText->isTruncated || $documentTextOutputBudget->isTruncated();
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
            $processException instanceof ProcessTimedOutException => 'a tool timed out',
            $processException instanceof ProcessSignaledException => 'a tool was ended by a signal',
            default => 'a tool could not be run',
        };
    }

    /** An unexpected failure of a reader on foreign content into the issues log (never throws). */
    protected function logUnexpectedReaderFailure(Throwable $throwable): void
    {
        try {
            DDDService::instance()->getService(IssuesLogService::class)?->logThrowable($throwable, LogLevel::WARNING, ['documentTextReader' => static::class]);
        } catch (Throwable) {
            // the failure reason is answered either way
        }
    }

    /**
     * The process of one poppler or tesseract run: an {@see IsolatedProcess} with {@see PROCESS_TIMEOUT_SECONDS} (or
     * fewer seconds, when the OCR time budget has less left).
     *
     * @param string[] $arguments
     * @throws InternalErrorException the tool is not installed
     */
    protected function createToolProcess(string $binary, array $arguments, string $workingDirectory, ?int $timeoutSeconds = null): Process
    {
        return IsolatedProcess::create($binary, $arguments, $workingDirectory, $timeoutSeconds ?? static::PROCESS_TIMEOUT_SECONDS);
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
            if (strlen($pdfTextOutput) >= static::MAX_PDF_TEXT_BYTES) {
                $documentTextOutputBudget->markTruncated();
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
            unset($pageTexts);
            if ($layerCharacters < static::MIN_TEXT_LAYER_CHARACTERS && $settings->ocrEnabled) {
                $ocrOutputBudget = new DocumentTextOutputBudget($documentTextOutputBudget->remainingCharacters, $documentTextOutputBudget->remainingWorkUnits);
                $ocrPageTexts = $this->readPdfPagesByOcr($pdfPath, $workingDirectory, $settings, $ocrOutputBudget, $documentText->totalPageCount);
                $ocrCharacters = 0;
                foreach ($ocrPageTexts as $ocrPageText) {
                    $ocrCharacters += mb_strlen(trim($ocrPageText));
                }
                if ($ocrCharacters > $layerCharacters) {
                    $documentText->pageTexts = $ocrPageTexts;
                    $documentText->readByOcr = true;
                    $documentTextOutputBudget->takeBudgetStateOf($ocrOutputBudget);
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
     * The OCR text of the first {@see DocumentTextExtractionSettings::$maxOcrPages} pages, one page at a time: rendered
     * alone (`pdftoppm -f N -l N -singlefile`, grey, at {@see OCR_RESOLUTION_DPI} or lower so that the page stays at
     * most {@see MAX_OCR_PAGE_PIXELS}; a page of unknown size at most {@see OCR_FALLBACK_LONGEST_SIDE_PIXELS} on its
     * longest side), its image checked against {@see MAX_OCR_PAGE_IMAGE_BYTES}, read by tesseract and deleted before
     * the next page is rendered. Charged against `$ocrOutputBudget` page by page; OCR stops once the budget is spent or
     * {@see DocumentTextExtractionSettings::$maxOcrSeconds} have passed (each process gets at most the seconds left),
     * and a page left unread marks the budget truncated. A page whose render or tesseract run fails reads as empty.
     *
     * @return string[] the OCR text of each page read
     * @throws InternalErrorException poppler or tesseract is not installed
     */
    protected function readPdfPagesByOcr(string $pdfPath, string $workingDirectory, DocumentTextExtractionSettings $settings, DocumentTextOutputBudget $ocrOutputBudget, int $pageCount = 0): array
    {
        $ocrDeadline = microtime(true) + $settings->maxOcrSeconds;
        $lastPageNumber = $pageCount > 0 ? min($pageCount, $settings->maxOcrPages) : $settings->maxOcrPages;
        $pageAreasInSquarePoints = $this->readPdfPageAreas($pdfPath, $workingDirectory, $lastPageNumber);
        $pageImageRoot = $workingDirectory . '/ocr-page';
        $pageImagePath = $pageImageRoot . '.png';
        $ocrPageTexts = [];
        for ($pageNumber = 1; $pageNumber <= $lastPageNumber; $pageNumber++) {
            if (microtime(true) >= $ocrDeadline || $ocrOutputBudget->isSpent()) {
                $ocrOutputBudget->markTruncated();
                break;
            }
            $renderProcess = $this->createToolProcess(
                'pdftoppm',
                array_merge(
                    ['-png', '-gray', '-singlefile', '-f', (string)$pageNumber, '-l', (string)$pageNumber],
                    $this->buildOcrRenderSizeArguments($pageAreasInSquarePoints[$pageNumber] ?? null),
                    [$pdfPath, $pageImageRoot]
                ),
                $workingDirectory,
                $this->findOcrSecondsLeft($ocrDeadline)
            );
            try {
                $this->readProcessOutputUpTo($renderProcess, static::MAX_TOOL_OUTPUT_BYTES);
            } catch (ProcessExceptionInterface) {
                // no image: the page reads as empty below
            }
            clearstatcache(true, $pageImagePath);
            if (!is_file($pageImagePath)) {
                if ($pageCount === 0 && $pageNumber > 1) {
                    break; // past the last page of a PDF whose page count is unknown
                }
                $ocrPageTexts[] = '';
                continue;
            }
            $ocrOutput = null;
            if (filesize($pageImagePath) > static::MAX_OCR_PAGE_IMAGE_BYTES) {
                $ocrOutputBudget->markTruncated();
            } else {
                $ocrProcess = $this->createToolProcess(
                    'tesseract',
                    static::buildOcrArguments($pageImagePath, $settings->ocrLanguages),
                    $workingDirectory,
                    $this->findOcrSecondsLeft($ocrDeadline)
                );
                try {
                    $ocrOutput = $this->readProcessOutputUpTo($ocrProcess, static::MAX_TOOL_OUTPUT_BYTES);
                } catch (ProcessExceptionInterface) {
                    $ocrOutput = null;
                }
            }
            unlink($pageImagePath);
            $ocrOutputBudget->chargeWork();
            $ocrPageTexts[] = $ocrOutput !== null ? $ocrOutputBudget->takeText($this->normalizePdfPageText($ocrOutput)) : '';
        }
        return $ocrPageTexts;
    }

    /**
     * The `pdftoppm` size arguments of one page: {@see OCR_RESOLUTION_DPI}, lowered so that the page stays at most
     * {@see MAX_OCR_PAGE_PIXELS}; a page of unknown size (null) is scaled to {@see OCR_FALLBACK_LONGEST_SIDE_PIXELS}.
     *
     * @param float|null $pageAreaInSquarePoints width × height in PDF points (1/72 inch)
     * @return string[]
     */
    public static function buildOcrRenderSizeArguments(?float $pageAreaInSquarePoints): array
    {
        if ($pageAreaInSquarePoints === null || $pageAreaInSquarePoints <= 0) {
            return ['-scale-to', (string)static::OCR_FALLBACK_LONGEST_SIDE_PIXELS];
        }
        $maxResolutionDpi = (int)floor(72 * sqrt(static::MAX_OCR_PAGE_PIXELS / $pageAreaInSquarePoints));
        return ['-r', (string)max(1, min(static::OCR_RESOLUTION_DPI, $maxResolutionDpi))];
    }

    /**
     * The area of each page up to `$lastPageNumber` in square PDF points, by page number (`pdfinfo -f 1 -l N`, the
     * `Page N size: W x H pts` lines; rotation does not change the area); a page it does not name is missing.
     *
     * @return array<int, float> method-local lookup: page number => area
     */
    protected function readPdfPageAreas(string $pdfPath, string $workingDirectory, int $lastPageNumber): array
    {
        $pageAreasInSquarePoints = [];
        try {
            $infoProcess = $this->createToolProcess('pdfinfo', ['-f', '1', '-l', (string)max(1, $lastPageNumber), $pdfPath], $workingDirectory);
            $infoOutput = $this->readProcessOutputUpTo($infoProcess, static::MAX_TOOL_OUTPUT_BYTES);
        } catch (InternalErrorException|ProcessExceptionInterface) {
            return [];
        }
        if ($infoOutput !== null && preg_match_all('/^Page\s+(\d+)\s+size:\s+([\d.]+)\s+x\s+([\d.]+)\s+pts/m', $infoOutput, $pageSizeMatches, PREG_SET_ORDER) > 0) {
            foreach ($pageSizeMatches as $pageSizeMatch) {
                $pageAreasInSquarePoints[(int)$pageSizeMatch[1]] = (float)$pageSizeMatch[2] * (float)$pageSizeMatch[3];
            }
        }
        return $pageAreasInSquarePoints;
    }

    /** The whole seconds a tool may still run before the OCR deadline: at least 1, at most {@see PROCESS_TIMEOUT_SECONDS}. */
    protected function findOcrSecondsLeft(float $ocrDeadline): int
    {
        return max(1, min(static::PROCESS_TIMEOUT_SECONDS, (int)ceil($ocrDeadline - microtime(true))));
    }

    protected function normalizePdfPageText(string $pageText): string
    {
        $pageText = (string)preg_replace('/\.{4,}/', ' … ', $pageText);
        $pageText = (string)preg_replace("/[ \t]+\n/", "\n", $pageText);
        return (string)preg_replace("/\n{3,}/", "\n\n", $pageText);
    }

    /**
     * Plain text: its lines as flow paragraphs (read line by line, never split into a list), kept up to the page cap and
     * the document budget; the lines past them are paginated and counted.
     */
    protected function extractPlainText(string $bytes, DocumentText $documentText, int $maxExtractedPages, DocumentTextOutputBudget $documentTextOutputBudget): void
    {
        $text = str_replace(["\r\n", "\r"], "\n", $bytes);
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }
        $documentTextFlowPages = new DocumentTextFlowPages($maxExtractedPages, $documentTextOutputBudget);
        $lineOffset = 0;
        $textBytes = strlen($text);
        while ($lineOffset < $textBytes) {
            if (!$documentTextOutputBudget->chargeWork()) {
                $documentTextOutputBudget->markTruncated();
                break;
            }
            $lineEnd = strpos($text, "\n", $lineOffset);
            $lineEnd = $lineEnd === false ? $textBytes : $lineEnd;
            $lineText = substr($text, $lineOffset, $lineEnd - $lineOffset);
            // past the kept pages a line is only paginated: its length is enough
            if ($documentTextFlowPages->isFull()) {
                $documentTextFlowPages->addParagraph('', mb_strlen(rtrim($lineText)));
            } else {
                $documentTextFlowPages->addParagraph($lineText);
            }
            $lineOffset = $lineEnd + 1;
        }
        $documentTextFlowPages->finishPages();
        $this->setFlowPages($documentText, $documentTextFlowPages);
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
     * Streams one XML part node by node through a {@see SafeXml} reader and {@see SafeXml::readNextNode()} (no document
     * tree; a DOCTYPE or an entity is refused, in any encoding); `$visitNode` answers false to stop. An empty part is
     * walked as no node. A part that is not well-formed ends the walk where it breaks; libxml
     * reports nothing and collects nothing.
     *
     * @param callable(XMLReader): (bool|null) $visitNode
     * @throws UntrustedContentException the part is too large or declares a DOCTYPE or entities
     */
    protected function walkXmlPart(string $xmlBytes, callable $visitNode): void
    {
        if ($xmlBytes === '') {
            return;
        }
        $xmlReader = SafeXml::createReader($xmlBytes, static::MAX_XML_PART_BYTES);
        $previousErrorHandling = libxml_use_internal_errors(false);
        set_error_handler(static fn(): bool => true, E_WARNING | E_NOTICE | E_DEPRECATED);
        try {
            while (SafeXml::readNextNode($xmlReader)) {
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
     * e.g. in a text box, is a paragraph of its own), each text node read once and handed to the flow pages as its
     * paragraph closes; an open paragraph buffers only what the pages can still take (the rest is counted). Every
     * paragraph costs a unit of work, an empty one too.
     */
    protected function extractWordText(string $zipPath, DocumentText $documentText, int $maxExtractedPages, DocumentTextOutputBudget $documentTextOutputBudget): void
    {
        $documentText->documentKind = DocumentText::KIND_WORD;
        $xmlBytes = $this->readXmlPartBytes($zipPath, 'word/document.xml');
        if ($xmlBytes === null) {
            return;
        }
        $documentTextFlowPages = new DocumentTextFlowPages($maxExtractedPages, $documentTextOutputBudget);
        // method-local stack of the open paragraphs: [buffered text, buffered characters, counted characters]
        $openParagraphs = [];
        $textElementDepth = 0;
        $tabStopsDepth = 0;
        $appendText = static function (string $text) use (&$openParagraphs, $documentTextFlowPages): void {
            if ($openParagraphs === [] || $text === '') {
                return;
            }
            $paragraphKey = array_key_last($openParagraphs);
            $textCharacters = mb_strlen($text);
            $openParagraphs[$paragraphKey][2] += $textCharacters;
            $bufferRoom = $documentTextFlowPages->findCharactersWorthBuffering() - $openParagraphs[$paragraphKey][1];
            if ($bufferRoom <= 0) {
                return;
            }
            $bufferedText = $textCharacters <= $bufferRoom ? $text : mb_substr($text, 0, $bufferRoom);
            $openParagraphs[$paragraphKey][0] .= $bufferedText;
            $openParagraphs[$paragraphKey][1] += min($textCharacters, $bufferRoom);
        };
        $closeParagraph = static function () use (&$openParagraphs, $documentTextFlowPages, $documentTextOutputBudget): bool {
            [$paragraphText, , $countedCharacters] = array_pop($openParagraphs);
            $documentTextFlowPages->addParagraph($paragraphText, $countedCharacters);
            return $documentTextOutputBudget->chargeWork();
        };
        $this->walkXmlPart($xmlBytes, function (XMLReader $xmlReader) use (&$openParagraphs, &$textElementDepth, &$tabStopsDepth, $appendText, $closeParagraph): bool {
            if ($xmlReader->nodeType === XMLReader::ELEMENT) {
                $localName = $xmlReader->localName;
                if ($localName === 'p') {
                    $openParagraphs[] = ['', 0, 0];
                    if ($xmlReader->isEmptyElement) {
                        return $closeParagraph();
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
                if ($xmlReader->localName === 'p' && $openParagraphs !== []) {
                    return $closeParagraph();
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
        $documentTextFlowPages->finishPages();
        $this->setFlowPages($documentText, $documentTextFlowPages);
    }

    /**
     * The relationship ids the first `$maxIds` elements `$elementLocalName` of a part name (sheets of a workbook,
     * slides of a presentation), in order ('' = the element names none); all of them are counted into
     * {@see DocumentText::$totalPageCount}, the later ones are not kept.
     *
     * @return string[]
     */
    protected function readReferencedRelationshipIds(string $zipPath, string $entryName, string $elementLocalName, int $maxIds, DocumentText $documentText): array
    {
        $relationshipIds = [];
        $elementCount = 0;
        $xmlBytes = $this->readXmlPartBytes($zipPath, $entryName);
        if ($xmlBytes === null) {
            return [];
        }
        $this->walkXmlPart($xmlBytes, static function (XMLReader $xmlReader) use (&$relationshipIds, &$elementCount, $elementLocalName, $maxIds): bool {
            if ($xmlReader->nodeType === XMLReader::ELEMENT && $xmlReader->localName === $elementLocalName) {
                $elementCount++;
                if (count($relationshipIds) < $maxIds) {
                    $relationshipIds[] = (string)$xmlReader->getAttributeNs('id', static::OOXML_RELATIONSHIPS_NAMESPACE);
                }
            }
            return true;
        });
        $documentText->totalPageCount = $elementCount;
        return $relationshipIds;
    }

    /**
     * The entry names of the parts the relationship ids name, in their order (null = no part): only the targets of
     * these ids are kept from the relationships part (external targets skipped), so its size never grows a map.
     *
     * @param string[] $relationshipIds
     * @return array<int, string|null> method-local list: page index => entry name (null = no part)
     */
    protected function readReferencedPartPaths(string $zipPath, string $relationshipsEntryName, string $baseDirectory, array $relationshipIds): array
    {
        $wantedRelationshipIds = array_fill_keys(array_filter($relationshipIds, static fn(string $relationshipId): bool => $relationshipId !== ''), true);
        $targetsByRelationshipId = [];
        $xmlBytes = $wantedRelationshipIds !== [] ? $this->readXmlPartBytes($zipPath, $relationshipsEntryName) : null;
        if ($xmlBytes !== null) {
            $this->walkXmlPart($xmlBytes, static function (XMLReader $xmlReader) use (&$targetsByRelationshipId, $wantedRelationshipIds, $baseDirectory): bool {
                if ($xmlReader->nodeType !== XMLReader::ELEMENT || $xmlReader->localName !== 'Relationship' || $xmlReader->getAttribute('TargetMode') === 'External') {
                    return true;
                }
                $relationshipId = (string)$xmlReader->getAttribute('Id');
                if (isset($wantedRelationshipIds[$relationshipId]) && !isset($targetsByRelationshipId[$relationshipId])) {
                    $target = (string)$xmlReader->getAttribute('Target');
                    $targetsByRelationshipId[$relationshipId] = str_starts_with($target, '/') ? ltrim($target, '/') : $baseDirectory . '/' . $target;
                }
                return count($targetsByRelationshipId) < count($wantedRelationshipIds);
            });
        }
        return array_map(static fn(string $relationshipId): ?string => $targetsByRelationshipId[$relationshipId] ?? null, $relationshipIds);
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
            if ($partPath === null || isset($readPartPaths[$partPath]) || $remainingPartBytes <= 0 || $documentTextOutputBudget->isSpent()) {
                $pageTexts[] = '';
                continue;
            }
            $readPartPaths[$partPath] = true;
            try {
                $partBytes = $this->readXmlPartBytes($zipPath, $partPath, $remainingPartBytes);
            } catch (UntrustedContentException) {
                $remainingPartBytes = 0;
                $documentTextOutputBudget->markTruncated();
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
        $sharedStrings = $archiveInspection->hasEntry('xl/sharedStrings.xml') ? $this->readSharedStrings($zipPath, $documentTextOutputBudget) : [];
        $sheetRelationshipIds = $this->readReferencedRelationshipIds($zipPath, 'xl/workbook.xml', 'sheet', max(0, $maxExtractedPages), $documentText);
        $sheetPaths = $this->readReferencedPartPaths($zipPath, 'xl/_rels/workbook.xml.rels', 'xl', $sheetRelationshipIds);
        $documentText->pageNames = $this->readNamesOfElements($zipPath, 'xl/workbook.xml', 'sheet', max(0, $maxExtractedPages));
        $documentText->pageTexts = $this->readPagePartTexts(
            $zipPath,
            $sheetPaths,
            $maxExtractedPages,
            $documentTextOutputBudget,
            fn(string $sheetXmlBytes): string => $this->readSheetText($sheetXmlBytes, $sharedStrings, $documentTextOutputBudget)
        );
    }

    /**
     * The shared strings of a workbook: the text nodes of each `si` (each read once), each cut at
     * {@see MAX_PAGE_CHARACTERS}; at most {@see MAX_SHARED_STRINGS} strings and {@see MAX_SHARED_STRINGS_CHARACTERS}
     * characters (later strings read as empty, and nothing of them is buffered). Every string costs work.
     *
     * @return string[] method-local list: index => text
     */
    protected function readSharedStrings(string $zipPath, DocumentTextOutputBudget $documentTextOutputBudget): array
    {
        $xmlBytes = $this->readXmlPartBytes($zipPath, 'xl/sharedStrings.xml');
        if ($xmlBytes === null) {
            return [];
        }
        $sharedStrings = [];
        $sharedStringsOutputBudget = new DocumentTextOutputBudget(static::MAX_SHARED_STRINGS_CHARACTERS);
        $currentString = null;
        $textElementDepth = 0;
        $this->walkXmlPart($xmlBytes, function (XMLReader $xmlReader) use (&$sharedStrings, &$currentString, &$textElementDepth, $sharedStringsOutputBudget, $documentTextOutputBudget): bool {
            if ($xmlReader->nodeType === XMLReader::ELEMENT && $xmlReader->localName === 'si') {
                if (count($sharedStrings) >= static::MAX_SHARED_STRINGS || !$documentTextOutputBudget->chargeWork()) {
                    $documentTextOutputBudget->markTruncated();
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
                $keptString = $sharedStringsOutputBudget->takeText(mb_substr($currentString, 0, static::MAX_PAGE_CHARACTERS));
                if (mb_strlen($keptString) < mb_strlen($currentString)) {
                    $documentTextOutputBudget->markTruncated();
                }
                $sharedStrings[] = $keptString;
                $documentTextOutputBudget->chargeWork(intdiv(strlen($currentString), 100));
                $currentString = null;
            } elseif ($currentString !== null && $textElementDepth > 0 && $this->isTextNode($xmlReader)) {
                // never more bytes than the characters the string may still keep (4 bytes a character at most)
                $maxStringBytes = 4 * min(static::MAX_PAGE_CHARACTERS, $sharedStringsOutputBudget->remainingCharacters) + 4;
                if (strlen($currentString) < $maxStringBytes) {
                    $currentString .= substr($xmlReader->value, 0, $maxStringBytes - strlen($currentString));
                } else {
                    $documentTextOutputBudget->markTruncated();
                }
            }
            return true;
        });
        return $sharedStrings;
    }

    /**
     * The rows of one sheet, streamed: the row number, then the cells tab-separated in their columns; the page stops at
     * {@see MAX_PAGE_CHARACTERS} characters (also inside a row) and when the document budget is spent. Every cell and
     * row costs work, and a cell's characters count toward the page whether or not a later cell of the same column
     * replaces it; a cell is converted only up to what the page can still take.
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
        $closeCell = function () use (&$cellValuesByColumn, &$rowCharacters, &$cellColumnIndex, &$cellType, &$cellValue, &$sheetCharacters, $sharedStrings, $documentTextOutputBudget): bool {
            if ($cellColumnIndex === null || $cellValuesByColumn === null) {
                return true;
            }
            $pageRoom = static::MAX_PAGE_CHARACTERS - $sheetCharacters - $rowCharacters;
            $cellText = match ($cellType) {
                's' => $sharedStrings[(int)$cellValue] ?? '',
                'b' => $cellValue === '1' ? 'TRUE' : ($cellValue === '0' ? 'FALSE' : $cellValue),
                default => $cellValue,
            };
            $cellText = str_replace(["\t", "\r", "\n"], ' ', mb_substr($cellText, 0, max(0, $pageRoom) + 1));
            $cellCharacters = mb_strlen($cellText);
            $documentTextOutputBudget->chargeWork(intdiv($cellCharacters, 100));
            if ($cellText !== '') {
                $rowCharacters += $cellCharacters + 1;
                $cellValuesByColumn[$cellColumnIndex] = $cellText;
            }
            $cellColumnIndex = null;
            if ($sheetCharacters + $rowCharacters > static::MAX_PAGE_CHARACTERS || $documentTextOutputBudget->isSpent()) {
                $documentTextOutputBudget->markTruncated();
                return false;
            }
            return true;
        };
        $closeRow = function () use (&$rowLines, &$sheetCharacters, &$rowReference, &$cellValuesByColumn, &$rowCharacters, $documentTextOutputBudget): bool {
            if ($cellValuesByColumn === null) {
                return true;
            }
            $documentTextOutputBudget->chargeWork();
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
            if ($sheetCharacters > static::MAX_PAGE_CHARACTERS || $documentTextOutputBudget->isSpent()) {
                $documentTextOutputBudget->markTruncated();
                return false;
            }
            return true;
        };
        $this->walkXmlPart($sheetXmlBytes, function (XMLReader $xmlReader) use (&$rowReference, &$cellValuesByColumn, &$cellColumnIndex, &$cellType, &$cellValue, &$valueElementDepth, $closeCell, $closeRow, $maxCellBytes, $documentTextOutputBudget): bool {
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
                        if (!$documentTextOutputBudget->chargeWork()) {
                            return false;
                        }
                        $columnIndex = $this->readColumnIndexOfCellReference((string)$xmlReader->getAttribute('r'), $cellValuesByColumn === [] ? 0 : max(array_keys($cellValuesByColumn)) + 1);
                        $cellColumnIndex = $columnIndex < static::MAX_SHEET_COLUMNS ? $columnIndex : null;
                        if ($cellColumnIndex === null && !$xmlReader->isEmptyElement) {
                            $documentTextOutputBudget->markTruncated();
                        }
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
            if ($cellColumnIndex !== null && $valueElementDepth > 0 && $this->isTextNode($xmlReader)) {
                if (strlen($cellValue) < $maxCellBytes) {
                    $cellValue .= $xmlReader->value;
                } else {
                    $documentTextOutputBudget->markTruncated();
                }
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
        $slideRelationshipIds = $this->readReferencedRelationshipIds($zipPath, 'ppt/presentation.xml', 'sldId', max(0, $maxExtractedPages), $documentText);
        $slidePaths = $this->readReferencedPartPaths($zipPath, 'ppt/_rels/presentation.xml.rels', 'ppt', $slideRelationshipIds);
        $documentText->pageTexts = $this->readPagePartTexts(
            $zipPath,
            $slidePaths,
            $maxExtractedPages,
            $documentTextOutputBudget,
            fn(string $slideXmlBytes): string => $this->readSlideText($slideXmlBytes, $documentTextOutputBudget)
        );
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
                    $keptText = $documentTextOutputBudget->takeText(mb_substr($paragraphText, 0, static::MAX_PAGE_CHARACTERS - $slideCharacters + 1));
                    $paragraphTexts[] = $keptText;
                    $slideCharacters += mb_strlen($keptText) + 1;
                }
                $paragraphText = null;
                if (!$documentTextOutputBudget->chargeWork() || $slideCharacters > static::MAX_PAGE_CHARACTERS || $documentTextOutputBudget->isSpent()) {
                    $documentTextOutputBudget->markTruncated();
                    return false;
                }
            } elseif ($paragraphText !== null && $textElementDepth > 0 && $this->isTextNode($xmlReader)) {
                if (strlen($paragraphText) < $maxParagraphBytes) {
                    $paragraphText .= $xmlReader->value;
                } else {
                    $documentTextOutputBudget->markTruncated();
                }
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

    /** OpenDocument text: every paragraph as a flow paragraph, kept up to the page cap and the budget, the rest counted. */
    protected function readOpenDocumentFlowText(string $xmlBytes, DocumentText $documentText, int $maxExtractedPages, DocumentTextOutputBudget $documentTextOutputBudget): void
    {
        $documentTextFlowPages = new DocumentTextFlowPages($maxExtractedPages, $documentTextOutputBudget);
        $this->walkOpenDocumentParagraphs(
            $xmlBytes,
            $documentTextOutputBudget,
            static function (string $paragraphText, int $paragraphCharacters) use ($documentTextFlowPages): bool {
                // a paragraph cut at its buffer cap passes its full length: the flow pages mark the text not given
                $documentTextFlowPages->addParagraph($paragraphText, $paragraphCharacters);
                return true;
            }
        );
        $documentTextFlowPages->finishPages();
        $this->setFlowPages($documentText, $documentTextFlowPages);
    }

    /**
     * Streams the paragraphs (`text:p`, `text:h`) of an OpenDocument part to `$visitParagraph` (false = stop) with their
     * full length in characters: the text nodes of each paragraph once (buffered up to {@see MAX_PAGE_CHARACTERS}, the
     * rest only counted), `text:s` / `text:tab` / `text:line-break` as space, tab and line end; a paragraph inside a
     * paragraph joins the outer one. Every paragraph costs a unit of work (the walk stops when the work is spent).
     * `$visitElement` sees every other element start and end first (true for an end) and may answer false to stop.
     *
     * @param callable(string, int): bool $visitParagraph
     * @param (callable(XMLReader, bool): bool)|null $visitElement
     */
    protected function walkOpenDocumentParagraphs(string $xmlBytes, DocumentTextOutputBudget $documentTextOutputBudget, callable $visitParagraph, ?callable $visitElement = null): void
    {
        $paragraphText = '';
        $paragraphCharacters = 0;
        $paragraphDepth = 0;
        $maxParagraphBytes = 4 * static::MAX_PAGE_CHARACTERS;
        $closeParagraph = static function () use (&$paragraphText, &$paragraphCharacters, $visitParagraph, $documentTextOutputBudget): bool {
            $keptText = strlen($paragraphText) > static::MAX_PAGE_CHARACTERS ? mb_substr($paragraphText, 0, static::MAX_PAGE_CHARACTERS) : $paragraphText;
            $countedCharacters = $paragraphCharacters;
            $paragraphText = '';
            $paragraphCharacters = 0;
            if (!$documentTextOutputBudget->chargeWork()) {
                return false;
            }
            return $visitParagraph($keptText, $countedCharacters);
        };
        $this->walkXmlPart($xmlBytes, function (XMLReader $xmlReader) use (&$paragraphText, &$paragraphCharacters, &$paragraphDepth, $maxParagraphBytes, $closeParagraph, $visitElement): bool {
            $isElement = $xmlReader->nodeType === XMLReader::ELEMENT;
            $isEndElement = $xmlReader->nodeType === XMLReader::END_ELEMENT;
            $isParagraphElement = ($isElement || $isEndElement) && ($xmlReader->localName === 'p' || $xmlReader->localName === 'h');
            if ($isParagraphElement && $isElement) {
                if (!$xmlReader->isEmptyElement) {
                    $paragraphDepth++;
                    return true;
                }
                return $paragraphDepth > 0 ? true : $closeParagraph();
            }
            if ($isParagraphElement && $isEndElement && $paragraphDepth > 0) {
                $paragraphDepth--;
                return $paragraphDepth > 0 ? true : $closeParagraph();
            }
            if ($paragraphDepth > 0) {
                $nodeText = '';
                if ($isElement) {
                    $nodeText = match ($xmlReader->localName) {
                        's' => ' ',
                        'tab' => "\t",
                        'line-break' => "\n",
                        default => '',
                    };
                } elseif ($this->isTextNode($xmlReader)) {
                    $nodeText = $xmlReader->value;
                }
                if ($nodeText !== '') {
                    $paragraphCharacters += mb_strlen($nodeText);
                    if (strlen($paragraphText) < $maxParagraphBytes) {
                        $paragraphText .= substr($nodeText, 0, $maxParagraphBytes - strlen($paragraphText));
                    }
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
     * An attribute of an element in the element's own namespace (OpenDocument writes `table:name` on `table:table`);
     * an element without a namespace reads the plain attribute.
     */
    protected function readAttributeInElementNamespace(XMLReader $xmlReader, string $attributeLocalName): string
    {
        $namespaceUri = (string)$xmlReader->namespaceURI;
        return (string)($namespaceUri !== '' ? $xmlReader->getAttributeNs($attributeLocalName, $namespaceUri) : $xmlReader->getAttribute($attributeLocalName));
    }

    /**
     * OpenDocument spreadsheet: each top-level `table:table` a sheet (the first `$maxExtractedPages` read, the rest
     * counted), its rows tab-separated with the repeats capped; a cell's paragraphs are joined while they arrive, up to
     * what the page can still take; a row stops at {@see MAX_PAGE_CHARACTERS} while it is built, the sheet too.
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
        $cellText = null;
        $cellTextCharacters = 0;
        $closeSheet = static function () use (&$sheetRowLines, $documentText): void {
            $documentText->pageTexts[] = implode("\n", $sheetRowLines);
            $sheetRowLines = [];
        };
        $isRowFull = false;
        $closeCell = static function () use (&$rowCells, &$rowCharacters, &$isRowFull, &$cellRepeat, &$cellText, &$sheetCharacters, $documentTextOutputBudget): void {
            if ($rowCells === null || $cellText === null) {
                return;
            }
            $cellText = str_replace(["\t", "\r", "\n"], ' ', $cellText);
            $cellCharacters = mb_strlen($cellText) + 1;
            for ($repeatIndex = 0; $repeatIndex < $cellRepeat; $repeatIndex++) {
                if ($isRowFull || count($rowCells) >= static::MAX_SHEET_COLUMNS || ($sheetCharacters + $rowCharacters + $cellCharacters > static::MAX_PAGE_CHARACTERS && $rowCells !== [])) {
                    // a row is cut, never shifted: once a cell is left out, no later cell of the row is written
                    $isRowFull = true;
                    if ($cellText !== '') {
                        $documentTextOutputBudget->markTruncated();
                    }
                    break;
                }
                $rowCells[] = $cellText;
                $rowCharacters += $cellCharacters;
            }
            $cellText = null;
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
                if ($rowRepeat > static::MAX_ODF_REPEAT) {
                    $documentTextOutputBudget->markTruncated();
                }
                $rowBody = "\t" . implode("\t", $rowCells);
                for ($repeatIndex = 0; $repeatIndex < min($rowRepeat, static::MAX_ODF_REPEAT); $repeatIndex++) {
                    $rowNumber++;
                    $rowLine = $documentTextOutputBudget->takeText($rowNumber . $rowBody);
                    if ($rowLine !== '') {
                        $sheetRowLines[] = $rowLine;
                        $sheetCharacters += mb_strlen($rowLine) + 1;
                    }
                    if (!$documentTextOutputBudget->chargeWork() || $sheetCharacters > static::MAX_PAGE_CHARACTERS || $documentTextOutputBudget->isSpent()) {
                        $documentTextOutputBudget->markTruncated();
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
            $documentTextOutputBudget,
            static function (string $paragraphText, int $paragraphCharacters) use (&$cellText, &$cellTextCharacters, &$isSheetRead, &$isSheetFull, &$sheetCharacters, &$rowCharacters, $documentTextOutputBudget): bool {
                if (!$isSheetRead || $isSheetFull || $cellText === null) {
                    return true;
                }
                $joinedText = ($cellText !== '' ? ' ' : '') . $paragraphText;
                $joinedCharacters = mb_strlen($joinedText);
                $cellRoom = static::MAX_PAGE_CHARACTERS - $sheetCharacters - $rowCharacters - $cellTextCharacters;
                if ($paragraphCharacters > mb_strlen($paragraphText) || $joinedCharacters > $cellRoom) {
                    $documentTextOutputBudget->markTruncated();
                    $joinedText = $cellRoom > 0 ? mb_substr($joinedText, 0, $cellRoom) : '';
                    $joinedCharacters = mb_strlen($joinedText);
                }
                $cellText .= $joinedText;
                $cellTextCharacters += $joinedCharacters;
                return true;
            },
            function (XMLReader $xmlReader, bool $isEnd) use (&$sheetCount, &$tableDepth, &$isSheetRead, &$sheetRowLines, &$sheetCharacters, &$isSheetFull, &$rowNumber, &$rowRepeat, &$rowCells, &$isRowFull, &$cellRepeat, &$cellText, &$cellTextCharacters, $documentText, $maxExtractedPages, $closeSheet, $closeCell, $closeRow, $documentTextOutputBudget): bool {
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
                            $documentText->pageNames[] = $this->readAttributeInElementNamespace($xmlReader, 'name');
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
                        $rowRepeat = max(1, (int)$this->readAttributeInElementNamespace($xmlReader, 'number-rows-repeated'));
                        $rowCells = [];
                        $isRowFull = false;
                    }
                    if ($isEnd) {
                        $closeRow();
                    }
                } elseif ($localName === 'table-cell' || $localName === 'covered-table-cell') {
                    if ($isStart && $rowCells !== null) {
                        if (!$documentTextOutputBudget->chargeWork()) {
                            return false;
                        }
                        // every repetition keeps its column; the row stops at MAX_SHEET_COLUMNS (a filled cell past it marks the cut)
                        $cellRepeat = max(1, (int)$this->readAttributeInElementNamespace($xmlReader, 'number-columns-repeated'));
                        $cellText = '';
                        $cellTextCharacters = 0;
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
            $documentTextOutputBudget,
            static function (string $paragraphText, int $paragraphCharacters) use (&$slideParagraphs, &$slideCharacters, $documentTextOutputBudget): bool {
                if ($slideParagraphs === null || $paragraphText === '') {
                    return true;
                }
                if ($slideCharacters > static::MAX_PAGE_CHARACTERS || $paragraphCharacters > mb_strlen($paragraphText)) {
                    $documentTextOutputBudget->markTruncated();
                }
                if ($slideCharacters <= static::MAX_PAGE_CHARACTERS) {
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

    /** The pages built by {@see DocumentTextFlowPages} into the document; a cut it made marks the document truncated. */
    protected function setFlowPages(DocumentText $documentText, DocumentTextFlowPages $documentTextFlowPages): void
    {
        $documentText->pageTexts = $documentTextFlowPages->pageTexts;
        $documentText->totalPageCount = $documentTextFlowPages->countTotalPages();
        $documentText->isTruncated = $documentText->isTruncated || $documentTextFlowPages->isTruncated;
    }

    /**
     * Keeps at most {@see DocumentTextExtractionSettings::$maxExtractedPages} pages, each at most
     * {@see MAX_PAGE_CHARACTERS}; a page cut or left out (also one only counted in `totalPageCount`) marks the document
     * truncated.
     */
    protected function limitPages(DocumentText $documentText, DocumentTextExtractionSettings $settings): void
    {
        $documentText->totalPageCount = max($documentText->totalPageCount, count($documentText->pageTexts));
        $documentText->pageTexts = array_slice($documentText->pageTexts, 0, $settings->maxExtractedPages);
        if ($documentText->failureReason === null && $documentText->totalPageCount > count($documentText->pageTexts)) {
            // pages past the page cap (or past the OCR pages) are counted, their text is left out
            $documentText->isTruncated = true;
        }
        $documentText->pageNames = array_slice($documentText->pageNames, 0, $settings->maxExtractedPages);
        foreach ($documentText->pageTexts as $pageIndex => $pageText) {
            if (strlen($pageText) > static::MAX_PAGE_CHARACTERS && mb_strlen($pageText) > static::MAX_PAGE_CHARACTERS) {
                $documentText->pageTexts[$pageIndex] = mb_substr($pageText, 0, static::MAX_PAGE_CHARACTERS);
                $documentText->isTruncated = true;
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
