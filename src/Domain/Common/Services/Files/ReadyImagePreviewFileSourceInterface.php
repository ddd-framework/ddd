<?php

declare(strict_types=1);

namespace DDD\Domain\Common\Services\Files;

use DDD\Domain\Common\Entities\Files\Sources\FileImagePreview;
use DDD\Domain\Common\Entities\Files\Sources\FilePreviewVariant;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\NotFoundException;

/**
 * An optional extension of {@see FileSource}: a source whose store keeps ready pictures of its files (derivatives
 * rendered once per version, e.g. by a drive service) answers them itself, so a picture is not decoded and encoded
 * again on every request. {@see FileSourcesService::findOrRenderImagePreview()} asks it first and renders the picture
 * from the original when it answers null. A source that does not implement it is unchanged.
 *
 * Rules of an answer:
 *
 * - The same read rights as {@see FileSource::readFileContent()}: a file the caller may not read is "not found".
 * - Only a picture of the file's released content (the version {@see FileSource::readFileContent()} would read); null
 *   while none is ready (still being rendered, failed, never made) — the server then renders one.
 * - Raster bytes the browser may show inline (JPEG, PNG, GIF, WebP), without metadata. Type, width and height are
 *   measured from the bytes by {@see FileSourcesService}; an answer that is no such picture, or is larger than
 *   {@see FileSourcesService::READY_PREVIEW_MAX_BYTES}, is dropped and the picture rendered instead.
 * - It may exist for files that are no picture (the first page of a PDF, a slide); the server renders pictures only.
 * - No URL of a store: bytes only. {@see FileImagePreview::$cacheMaxAgeSeconds} may say how long a browser may keep
 *   them (a picture that never changes for its version).
 */
interface ReadyImagePreviewFileSourceInterface
{
    /**
     * The ready picture of one file in a variant ({@see FilePreviewVariant}), or null when the store has none ready.
     *
     * @param string $id The id of the file in this source (the part after `<source>/`)
     * @param string $previewVariant One of {@see FilePreviewVariant::VARIANTS}
     * @param int $maxEdgePixels The longest edge the caller shows; a source may answer a nearby size of its own
     * @throws NotFoundException When there is no such file for the caller
     * @throws BadRequestException When the file must not be shown (not released, trashed)
     */
    public function findReadyImagePreview(string $id, string $previewVariant, int $maxEdgePixels): ?FileImagePreview;
}
