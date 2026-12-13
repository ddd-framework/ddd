<?php

declare(strict_types=1);

namespace DDD\Domain\Common\Entities\Files\Sources;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * A picture of a file for viewing: rendered by the server
 * ({@see \DDD\Domain\Common\Services\Files\FileSourcesService::renderImagePreview()}: decoded with the pinned raster
 * decoder, turned upright, without metadata, at most the asked edge, as JPEG or with transparency PNG;
 * {@see \DDD\Domain\Common\Services\Files\FileSourcesService::renderCompactImagePreviewOfContent()}: within a byte cap, a
 * large transparent picture as WebP), or ready in the source's store
 * ({@see \DDD\Domain\Common\Services\Files\ReadyImagePreviewFileSourceInterface}).
 */
class FileImagePreview extends ValueObject
{
    /** @var FileFacts The facts of the file the preview shows */
    public FileFacts $fileFacts;

    /** @var string The content type of the bytes, measured from them: image/jpeg, image/png, image/webp or image/gif */
    public string $contentType;

    /** @var int Width of the rendered picture in pixels */
    public int $width;

    /** @var int Height of the rendered picture in pixels */
    public int $height;

    /** @var bool True when the source's store had the picture ready; false when the server rendered it */
    public bool $isReadyInSource = false;

    /**
     * @var int|null How long a browser may keep the picture, in seconds (a ready picture that never changes for its
     * version); null = the reader's own default
     */
    public ?int $cacheMaxAgeSeconds = null;

    /** @var string The rendered bytes */
    protected string $content = '';

    public function setContent(string $content): void
    {
        $this->content = $content;
    }

    public function getContent(): string
    {
        return $this->content;
    }
}
