<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Untrusted;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The settings of {@see \DDD\Infrastructure\Services\DocumentTextExtractionService} (`Common.DocumentTextExtraction`,
 * `config/app/Common/DocumentTextExtraction.php`): the largest document, the pages whose text is kept, OCR, the plain
 * text extensions and where the extracted text is cached.
 *
 * @phpstan-consistent-constructor
 */
class DocumentTextExtractionSettings extends ValueObject
{
    /** @var int The pages OCR reads when `maxOcrPages` is not set */
    public const int DEFAULT_MAX_OCR_PAGES = 50;

    /** @var int The seconds all OCR of one document may take when `maxOcrSeconds` is not set */
    public const int DEFAULT_MAX_OCR_SECONDS = 300;

    /** @var string[] The extensions read as plain text when `textFileExtensions` is not set */
    public const array DEFAULT_TEXT_FILE_EXTENSIONS = ['txt', 'text', 'md', 'markdown', 'csv', 'tsv', 'json', 'xml', 'html', 'htm', 'log', 'yaml', 'yml', 'ini', 'rtf', 'tex', 'srt', 'vtt'];

    /** @var string[] The keys of a settings node, in the order of the config file */
    public const array SETTING_NAMES = ['maxDocumentBytes', 'maxExtractedPages', 'ocr', 'ocrLanguages', 'maxOcrPages', 'maxOcrSeconds', 'textFileExtensions', 'cacheGroup', 'cacheTtlSeconds'];

    /** @var int The largest document read, in bytes */
    public int $maxDocumentBytes = 26_214_400;

    /** @var int The most pages (sheets, slides) of one document whose text is extracted */
    public int $maxExtractedPages = 500;

    /** @var bool Whether a PDF without a text layer is read by OCR (tesseract) */
    public bool $ocrEnabled = true;

    /** @var int The most PDF pages the OCR fallback reads (never more than {@see $maxExtractedPages}) */
    public int $maxOcrPages = self::DEFAULT_MAX_OCR_PAGES;

    /** @var int The seconds all OCR of one document may take (rendering and every page); pages past it stay unread */
    public int $maxOcrSeconds = self::DEFAULT_MAX_OCR_SECONDS;

    /**
     * @var string[] File extensions (lower case, without the dot) whose bytes are read as plain text when they are valid
     *      UTF-8 without a NUL byte; a type `text/*` is read as text whatever the extension
     */
    public array $textFileExtensions = self::DEFAULT_TEXT_FILE_EXTENSIONS;

    /** @var string[] The tesseract languages OCR reads with (e.g. `['deu', 'eng']` → `-l deu+eng`); empty = English */
    public array $ocrLanguages = [];

    /** @var string|null The cache group of the extracted text; null = Core's default group */
    public ?string $cacheGroup = null;

    /** @var int The TTL of the extracted text in the cache, in seconds; 0 = not cached */
    public int $cacheTtlSeconds = 86_400;

    /**
     * The settings of a config node (the keys of {@see SETTING_NAMES}); a missing or invalid key keeps its default.
     *
     * @param mixed $configNode
     * @return static
     */
    public static function fromConfigNode(mixed $configNode): static
    {
        $settings = new static();
        $configNode = is_array($configNode) ? $configNode : [];
        $settings->maxDocumentBytes = static::readPositiveInt($configNode, 'maxDocumentBytes', $settings->maxDocumentBytes);
        $settings->maxExtractedPages = static::readPositiveInt($configNode, 'maxExtractedPages', $settings->maxExtractedPages);
        $settings->ocrEnabled = is_bool($configNode['ocr'] ?? null) ? $configNode['ocr'] : $settings->ocrEnabled;
        $settings->ocrLanguages = static::readOcrLanguages($configNode['ocrLanguages'] ?? null);
        $settings->maxOcrPages = min($settings->maxExtractedPages, static::readPositiveInt($configNode, 'maxOcrPages', static::DEFAULT_MAX_OCR_PAGES));
        $settings->maxOcrSeconds = static::readPositiveInt($configNode, 'maxOcrSeconds', static::DEFAULT_MAX_OCR_SECONDS);
        $settings->textFileExtensions = static::readTextFileExtensions($configNode['textFileExtensions'] ?? null);
        $settings->cacheGroup = is_string($configNode['cacheGroup'] ?? null) && trim($configNode['cacheGroup']) !== '' ? trim($configNode['cacheGroup']) : null;
        $settings->cacheTtlSeconds = is_int($configNode['cacheTtlSeconds'] ?? null) && $configNode['cacheTtlSeconds'] >= 0
            ? $configNode['cacheTtlSeconds']
            : $settings->cacheTtlSeconds;
        return $settings;
    }

    /**
     * The configured tesseract language codes (`deu`, `eng`, `chi_sim`); anything else is left out, so no value can
     * become another argument.
     *
     * @return string[]
     */
    protected static function readOcrLanguages(mixed $ocrLanguages): array
    {
        if (!is_array($ocrLanguages)) {
            return [];
        }
        $languageCodes = [];
        foreach ($ocrLanguages as $ocrLanguage) {
            if (is_string($ocrLanguage) && preg_match('/^[a-z]{3}(_[a-z]{3,4})?$/', $ocrLanguage) === 1) {
                $languageCodes[] = $ocrLanguage;
            }
        }
        return array_values(array_unique($languageCodes));
    }

    /**
     * The configured plain-text extensions: lower case, without a leading dot, letters and digits only (at most 16
     * characters); a list that keeps none is the default list.
     *
     * @return string[]
     */
    protected static function readTextFileExtensions(mixed $textFileExtensions): array
    {
        if (!is_array($textFileExtensions)) {
            return static::DEFAULT_TEXT_FILE_EXTENSIONS;
        }
        $extensions = [];
        foreach ($textFileExtensions as $textFileExtension) {
            $extension = is_string($textFileExtension) ? strtolower(ltrim(trim($textFileExtension), '.')) : '';
            if (preg_match('/^[a-z0-9]{1,16}$/', $extension) === 1) {
                $extensions[$extension] = $extension;
            }
        }
        return $extensions !== [] ? array_values($extensions) : static::DEFAULT_TEXT_FILE_EXTENSIONS;
    }

    /** @param array<string, mixed> $node */
    protected static function readPositiveInt(array $node, string $key, int $default): int
    {
        return is_int($node[$key] ?? null) && $node[$key] > 0 ? $node[$key] : $default;
    }
}
