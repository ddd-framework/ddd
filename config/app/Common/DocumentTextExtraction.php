<?php

declare(strict_types=1);

/**
 * Framework DEFAULT settings of {@see DDD\Infrastructure\Services\DocumentTextExtractionService} (the text of a PDF,
 * Word, Excel, PowerPoint, OpenDocument or plain-text file from outside, page by page). Read per key with
 * `Config::getSetting('Common.DocumentTextExtraction.<key>')`: an application sets a key in its own
 * `config/app/Common/DocumentTextExtraction.php` (or a stage file); a key it leaves out keeps this default.
 * PDF text needs poppler-utils (`pdftotext`, `pdfinfo`, `pdftoppm`) and OCR tesseract on the host; without them a PDF
 * comes back with a failure reason, every other kind is read in PHP.
 */
return [
    // the largest document read, in bytes (a larger one comes back with a failure reason, unread)
    'maxDocumentBytes' => 26_214_400,
    // the most pages (sheets, slides) whose text is kept
    'maxExtractedPages' => 500,
    // a PDF without a text layer is read by tesseract
    'ocr' => true,
    // tesseract languages, e.g. ['deu', 'eng'] (-l deu+eng); empty = tesseract's default (English)
    'ocrLanguages' => [],
    // the PDF pages OCR reads at most (never more than maxExtractedPages)
    'maxOcrPages' => 50,
    // the seconds all OCR of one document may take (rendering and every page); the pages past it stay unread
    'maxOcrSeconds' => 300,
    // extensions read as plain text when the bytes are valid UTF-8 (a type text/* is read as text whatever the extension)
    'textFileExtensions' => ['txt', 'text', 'md', 'markdown', 'csv', 'tsv', 'json', 'xml', 'html', 'htm', 'log', 'yaml', 'yml', 'ini', 'rtf', 'tex', 'srt', 'vtt'],
    // the cache group of the extracted text (null = Core's default group); kept by the sha256 of the bytes
    'cacheGroup' => null,
    // seconds the extracted text is kept; 0 = not cached
    'cacheTtlSeconds' => 86_400,
];
