<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Untrusted;

use DDD\Domain\Base\Entities\ValueObject;
use JsonException;

/**
 * The answer of an ImageMagick probe child of {@see \DDD\Infrastructure\Services\UntrustedInputRuntimeCheckService}:
 * one record on the child's stdout, {@see self::RECORD_PREFIX} + the base64 of a JSON object + a line feed, nothing
 * else. Besides the outcome the child names its runtime (ImageMagick version, imagick extension version), which the
 * parent compares with its own before it trusts the outcome, and the hash of its format list (informative only).
 */
class ImageMagickProbeAnswer extends ValueObject
{
    /** @var string The start of the one record a probe child writes */
    public const string RECORD_PREFIX = 'DDD_IMAGEMAGICK_PROBE ';

    /** The interpreter coder decoded its probe */
    public const string ANSWER_DECODED = 'DECODED';

    /** The read threw; {@see self::$message} holds the message */
    public const string ANSWER_THREW = 'THREW';

    /** PNG decoded and JPEG written */
    public const string ANSWER_RASTER_WORKS = 'RASTER_WORKS';

    /** The raster probe failed; {@see self::$message} holds why */
    public const string ANSWER_RASTER_FAILED = 'RASTER_FAILED';

    /** The lower-case output format worked */
    public const string ANSWER_LOWER_CASE_WORKS = 'LOWER_CASE_WORKS';

    /** The lower-case output format was refused, the upper-case one worked; {@see self::$message} holds the refusal */
    public const string ANSWER_LOWER_CASE_REFUSED = 'LOWER_CASE_REFUSED';

    /** Text was drawn on the blank probe image */
    public const string ANSWER_TEXT_RENDERED = 'TEXT_RENDERED';

    /** No text was drawn; {@see self::$message} holds why */
    public const string ANSWER_TEXT_FAILED = 'TEXT_FAILED';

    /** The child's PHP has no imagick extension */
    public const string ANSWER_IMAGICK_MISSING = 'IMAGICK_MISSING';

    /** @var string[] Every answer a record may carry */
    public const array ANSWERS = [
        self::ANSWER_DECODED,
        self::ANSWER_THREW,
        self::ANSWER_RASTER_WORKS,
        self::ANSWER_RASTER_FAILED,
        self::ANSWER_IMAGICK_MISSING,
        self::ANSWER_LOWER_CASE_WORKS,
        self::ANSWER_LOWER_CASE_REFUSED,
        self::ANSWER_TEXT_RENDERED,
        self::ANSWER_TEXT_FAILED,
    ];

    /** @var string One of ANSWERS */
    public string $answer;

    /** @var string The exception message (THREW, RASTER_FAILED, LOWER_CASE_REFUSED, TEXT_FAILED) */
    public string $message = '';

    /** @var string `Imagick::getVersion()['versionString']` of the child */
    public string $imageMagickVersion = '';

    /** @var string `phpversion('imagick')` of the child */
    public string $imagickExtensionVersion = '';

    /**
     * @var string sha256 of the child's `Imagick::queryFormats()`, comma-joined: informative only, never compared
     *     (the list names the coder modules a process has loaded so far, not its runtime)
     */
    public string $formatsHash = '';

    /** @var bool Whether the probed coder is in the child's `Imagick::queryFormats()` */
    public bool $isFormatListed = false;

    /**
     * @var float|null The child's ImageMagick time resource in seconds after
     *     {@see RasterImageDecoder::applyResourceLimits()}: unlimited (2^63 - 1), lifted
     *     ({@see RasterImageDecoder::TIME_LIMIT_LIFTED_SECONDS}) or lower — a `policy.xml` ceiling Imagick cannot
     *     raise; null when the record carries none (optional field)
     */
    public ?float $timeLimitSeconds = null;

    /** @var int|null The number of fonts the child's `Imagick::queryFonts()` lists (text probe); null when the record carries none (optional field) */
    public ?int $fontCount = null;

    /**
     * Reads the child's whole stdout: exactly one complete record, nothing before or after it.
     * @param string $childOutput
     * @return static|null null for anything else: no record, two records, a record without line feed, invalid
     *     base64 or JSON, an unknown answer, a field missing or of another type
     */
    public static function fromChildOutput(string $childOutput): ?static
    {
        if (!str_starts_with($childOutput, static::RECORD_PREFIX) || !str_ends_with($childOutput, "\n") || substr_count($childOutput, "\n") !== 1) {
            return null;
        }
        $encodedRecord = substr($childOutput, strlen(static::RECORD_PREFIX), -1);
        if (preg_match('/^[A-Za-z0-9+\/]+={0,2}$/', $encodedRecord) !== 1) {
            return null;
        }
        $recordJson = base64_decode($encodedRecord, true);
        if ($recordJson === false) {
            return null;
        }
        try {
            $recordFields = json_decode($recordJson, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (!is_array($recordFields) || !in_array($recordFields['answer'] ?? null, static::ANSWERS, true)) {
            return null;
        }
        foreach (['message', 'imageMagickVersion', 'imagickExtensionVersion', 'formatsHash'] as $stringFieldName) {
            if (!is_string($recordFields[$stringFieldName] ?? null)) {
                return null;
            }
        }
        if (!is_bool($recordFields['isFormatListed'] ?? null)) {
            return null;
        }
        $timeLimitSeconds = $recordFields['timeLimitSeconds'] ?? null;
        if ($timeLimitSeconds !== null && !is_int($timeLimitSeconds) && !is_float($timeLimitSeconds)) {
            return null;
        }
        $fontCount = $recordFields['fontCount'] ?? null;
        if ($fontCount !== null && !is_int($fontCount)) {
            return null;
        }
        $imageMagickProbeAnswer = new static();
        $imageMagickProbeAnswer->answer = $recordFields['answer'];
        $imageMagickProbeAnswer->message = $recordFields['message'];
        $imageMagickProbeAnswer->imageMagickVersion = $recordFields['imageMagickVersion'];
        $imageMagickProbeAnswer->imagickExtensionVersion = $recordFields['imagickExtensionVersion'];
        $imageMagickProbeAnswer->formatsHash = $recordFields['formatsHash'];
        $imageMagickProbeAnswer->isFormatListed = $recordFields['isFormatListed'];
        $imageMagickProbeAnswer->timeLimitSeconds = $timeLimitSeconds !== null ? (float)$timeLimitSeconds : null;
        $imageMagickProbeAnswer->fontCount = $fontCount;
        return $imageMagickProbeAnswer;
    }

    /**
     * @return bool true when the child named a time resource below {@see RasterImageDecoder::TIME_LIMIT_LIFTED_SECONDS}:
     *     a ceiling the decoder could not lift (`policy.xml`)
     */
    public function hasTimeLimitCeiling(): bool
    {
        return $this->timeLimitSeconds !== null && $this->timeLimitSeconds < RasterImageDecoder::TIME_LIMIT_LIFTED_SECONDS;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)spl_object_id($this));
    }
}
