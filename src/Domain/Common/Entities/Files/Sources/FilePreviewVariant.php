<?php

declare(strict_types=1);

namespace DDD\Domain\Common\Entities\Files\Sources;

/**
 * The sizes a picture of a file is shown in: a small one for lists, a medium one for grid cells and cards, a large one
 * for a viewer. A source with ready derivatives answers them by these names
 * ({@see \DDD\Domain\Common\Services\Files\ReadyImagePreviewFileSourceInterface}); otherwise the server renders the
 * picture at the variant's longest edge ({@see \DDD\Domain\Common\Services\Files\FileSourcesService::findOrRenderImagePreview()}).
 */
class FilePreviewVariant
{
    /** @var string A small picture for lists and small grid cells (longest edge 320 px) */
    public const string THUMBNAIL = 'THUMBNAIL';

    /** @var string A medium picture for grid cells and cards (longest edge 960 px) */
    public const string TILE = 'TILE';

    /** @var string A large picture for a viewer (longest edge 2048 px) */
    public const string PREVIEW = 'PREVIEW';

    /** @var string[] Every variant, from the smallest to the largest */
    public const array VARIANTS = [self::THUMBNAIL, self::TILE, self::PREVIEW];

    /** @var int The longest edge of a THUMBNAIL */
    public const int THUMBNAIL_EDGE_PIXELS = 320;

    /** @var int The longest edge of a TILE */
    public const int TILE_EDGE_PIXELS = 960;

    /** @var int The longest edge of a PREVIEW */
    public const int PREVIEW_EDGE_PIXELS = 2048;

    public static function isKnown(?string $previewVariant): bool
    {
        return $previewVariant !== null && in_array($previewVariant, static::VARIANTS, true);
    }

    /** The longest edge a variant is rendered at; an unknown variant counts as PREVIEW */
    public static function getDefaultEdgePixels(string $previewVariant): int
    {
        return match ($previewVariant) {
            static::THUMBNAIL => static::THUMBNAIL_EDGE_PIXELS,
            static::TILE => static::TILE_EDGE_PIXELS,
            default => static::PREVIEW_EDGE_PIXELS,
        };
    }
}
