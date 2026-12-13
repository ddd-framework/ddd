<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Common\Files\Fixtures;

use DDD\Domain\Common\Entities\Files\Sources\FileImagePreview;
use DDD\Domain\Common\Services\Files\ReadyImagePreviewFileSourceInterface;
use DDD\Infrastructure\Exceptions\NotFoundException;

/**
 * A fixture source whose store keeps ready pictures: `$readyPictureBytesByIdAndVariant['<id>:<VARIANT>']`; any other
 * id and variant has none ready.
 */
class FixtureReadyPreviewFileSource extends FixtureFileSource implements ReadyImagePreviewFileSourceInterface
{
    /** @var array<string, string> Ready bytes by `<id>:<VARIANT>` */
    public array $readyPictureBytesByIdAndVariant = [];

    /** @var string The content type the source claims for its ready pictures (Core measures its own) */
    public string $claimedReadyContentType = 'image/jpeg';

    /** @var int|null How long a browser may keep a ready picture */
    public ?int $readyCacheMaxAgeSeconds = 2592000;

    /** @var int How often a ready picture was asked */
    public int $findReadyImagePreviewCallCount = 0;

    /** @var int|null The edge of the last ask */
    public ?int $lastAskedMaxEdgePixels = null;

    public function findReadyImagePreview(string $id, string $previewVariant, int $maxEdgePixels): ?FileImagePreview
    {
        $this->findReadyImagePreviewCallCount++;
        $this->lastAskedMaxEdgePixels = $maxEdgePixels;
        if (!isset($this->contentById[$id])) {
            throw new NotFoundException('not found');
        }
        $readyBytes = $this->readyPictureBytesByIdAndVariant[$id . ':' . $previewVariant] ?? null;
        if ($readyBytes === null) {
            return null;
        }
        $fileImagePreview = new FileImagePreview();
        $fileImagePreview->contentType = $this->claimedReadyContentType;
        $fileImagePreview->width = 1;
        $fileImagePreview->height = 1;
        $fileImagePreview->cacheMaxAgeSeconds = $this->readyCacheMaxAgeSeconds;
        $fileImagePreview->setContent($readyBytes);
        return $fileImagePreview;
    }
}
