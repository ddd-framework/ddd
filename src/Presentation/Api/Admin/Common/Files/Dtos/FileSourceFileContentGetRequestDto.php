<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\Common\Files\Dtos;

use DDD\Domain\Common\Entities\Files\Sources\FilePreviewVariant;
use DDD\Infrastructure\Validation\Constraints\Choice;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/**
 * Asks for the bytes of one file: a small, medium or large picture of it, or the file as it is stored.
 */
class FileSourceFileContentGetRequestDto extends FileSourceFileGetRequestDto
{
    /** @var string A small picture for lists and small grid cells (320 px) */
    public const string VARIANT_THUMBNAIL = FilePreviewVariant::THUMBNAIL;

    /** @var string A medium picture for grid cells and cards (960 px) */
    public const string VARIANT_TILE = FilePreviewVariant::TILE;

    /** @var string A large picture for a viewer (2048 px) */
    public const string VARIANT_PREVIEW = FilePreviewVariant::PREVIEW;

    /** @var string The stored bytes */
    public const string VARIANT_ORIGINAL = 'ORIGINAL';

    /** @var string[] */
    public const array VARIANTS = [self::VARIANT_THUMBNAIL, self::VARIANT_TILE, self::VARIANT_PREVIEW, self::VARIANT_ORIGINAL];

    /**
     * @var string THUMBNAIL (320 px), TILE (960 px) or PREVIEW (2048 px): a picture of the file, the source's ready one
     * or rendered upright and without metadata (pictures only) — or ORIGINAL (default), the stored bytes
     */
    #[Parameter(in: Parameter::QUERY, required: false)]
    #[Choice(choices: self::VARIANTS)]
    public string $variant = self::VARIANT_ORIGINAL;
}
