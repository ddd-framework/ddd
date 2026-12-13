<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Common\Files;

use DDD\Domain\Common\Entities\Files\Sources\FileContent;
use DDD\Domain\Common\Entities\Files\Sources\FilePreviewVariant;
use DDD\Domain\Common\Entities\Files\Sources\FileReference;
use DDD\Domain\Common\Services\Files\FileSourcesService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Tests\Domain\Common\Files\Fixtures\FixtureFileSource;
use DDD\Tests\Domain\Common\Files\Fixtures\FixtureImages;
use DDD\Tests\Domain\Common\Files\Fixtures\FixtureReadyPreviewFileSource;
use DDD\Tests\Domain\Common\Files\Fixtures\FixtureWithoutWebpFileSourcesService;
use PHPUnit\Framework\TestCase;

/**
 * Pictures of files for a browser: a source's ready picture first, else a compact picture rendered within a byte cap.
 */
class FileSourcesServiceImagePreviewTest extends TestCase
{
    protected FixtureReadyPreviewFileSource $driveSource;

    protected FixtureFileSource $mediaSource;

    protected FileSourcesService $fileSourcesService;

    protected function setUp(): void
    {
        $this->driveSource = new FixtureReadyPreviewFileSource(
            'drive',
            [
                '1' => FixtureImages::buildJpeg(1600, 1200),
                '2' => '%PDF-1.4 a document',
                '3' => FixtureImages::buildJpeg(800, 600),
                '4' => '%PDF-1.4 a document without a picture',
            ],
            ['1' => 'image/jpeg', '2' => 'application/pdf', '3' => 'image/jpeg', '4' => 'application/pdf']
        );
        $this->driveSource->readyPictureBytesByIdAndVariant = [
            '1:' . FilePreviewVariant::TILE => FixtureImages::buildInFormat(960, 720, 'WEBP'),
            '2:' . FilePreviewVariant::THUMBNAIL => FixtureImages::buildInFormat(226, 320, 'WEBP'),
            '3:' . FilePreviewVariant::TILE => '<html><script>alert(1)</script></html>',
        ];
        $this->mediaSource = new FixtureFileSource('media', ['1' => FixtureImages::buildJpeg(400, 200)], ['1' => 'image/jpeg']);
        $this->fileSourcesService = new FileSourcesService();
        $this->fileSourcesService->setFileSources([$this->driveSource, $this->mediaSource]);
    }

    public function testTheReadyPictureOfTheSourceIsServedWithoutReadingTheFile(): void
    {
        $fileFacts = $this->fileSourcesService->requireFileFacts(new FileReference('drive', '1'));
        $fileImagePreview = $this->fileSourcesService->findOrRenderImagePreview($fileFacts, FilePreviewVariant::TILE);
        $this->assertTrue($fileImagePreview->isReadyInSource);
        $this->assertSame('image/webp', $fileImagePreview->contentType, 'the type is measured from the bytes, not the source\'s claim');
        $this->assertSame([960, 720], [$fileImagePreview->width, $fileImagePreview->height]);
        $this->assertSame(2592000, $fileImagePreview->cacheMaxAgeSeconds);
        $this->assertSame('drive/1', $fileImagePreview->fileFacts->fileReference->toString());
        $this->assertSame(FilePreviewVariant::TILE_EDGE_PIXELS, $this->driveSource->lastAskedMaxEdgePixels);
        $this->assertSame(0, $this->driveSource->readFileContentCallCount);
    }

    public function testWithoutAReadyPictureTheServerRendersFromTheFile(): void
    {
        $fileFacts = $this->fileSourcesService->requireFileFacts(new FileReference('drive', '1'));
        $fileImagePreview = $this->fileSourcesService->findOrRenderImagePreview($fileFacts, FilePreviewVariant::THUMBNAIL);
        $this->assertFalse($fileImagePreview->isReadyInSource);
        $this->assertNull($fileImagePreview->cacheMaxAgeSeconds);
        $this->assertSame('image/jpeg', $fileImagePreview->contentType);
        $this->assertSame([320, 240], [$fileImagePreview->width, $fileImagePreview->height]);
        $this->assertSame(1, $this->driveSource->findReadyImagePreviewCallCount);
        $this->assertSame(1, $this->driveSource->readFileContentCallCount);
    }

    public function testAReadyAnswerThatIsNoPictureIsDroppedAndThePictureRendered(): void
    {
        $fileFacts = $this->fileSourcesService->requireFileFacts(new FileReference('drive', '3'));
        $this->assertNull($this->fileSourcesService->findReadyImagePreview($fileFacts, FilePreviewVariant::TILE));
        $fileImagePreview = $this->fileSourcesService->findOrRenderImagePreview($fileFacts, FilePreviewVariant::TILE);
        $this->assertFalse($fileImagePreview->isReadyInSource);
        $this->assertSame('image/jpeg', $fileImagePreview->contentType);
        $this->assertSame([800, 600], [$fileImagePreview->width, $fileImagePreview->height], 'never enlarged');
    }

    public function testADocumentShowsItsReadyPictureAndIsRefusedWithoutOne(): void
    {
        $pdfFacts = $this->fileSourcesService->requireFileFacts(new FileReference('drive', '2'));
        $fileImagePreview = $this->fileSourcesService->findOrRenderImagePreview($pdfFacts, FilePreviewVariant::THUMBNAIL);
        $this->assertTrue($fileImagePreview->isReadyInSource);
        $this->assertSame('image/webp', $fileImagePreview->contentType);

        $pdfWithoutPictureFacts = $this->fileSourcesService->requireFileFacts(new FileReference('drive', '4'));
        $this->expectException(BadRequestException::class);
        $this->fileSourcesService->findOrRenderImagePreview($pdfWithoutPictureFacts, FilePreviewVariant::THUMBNAIL);
    }

    public function testASourceWithoutReadyPicturesIsRenderedAsBefore(): void
    {
        $fileFacts = $this->fileSourcesService->requireFileFacts(new FileReference('media', '1'));
        $this->assertNull($this->fileSourcesService->findReadyImagePreview($fileFacts, FilePreviewVariant::PREVIEW));
        $fileImagePreview = $this->fileSourcesService->findOrRenderImagePreview($fileFacts, FilePreviewVariant::PREVIEW);
        $this->assertFalse($fileImagePreview->isReadyInSource);
        $this->assertSame([400, 200], [$fileImagePreview->width, $fileImagePreview->height]);
    }

    public function testAnUnknownVariantAsksTheSourceNothing(): void
    {
        $fileFacts = $this->fileSourcesService->requireFileFacts(new FileReference('drive', '1'));
        $this->assertNull($this->fileSourcesService->findReadyImagePreview($fileFacts, 'ORIGINAL'));
        $this->assertSame(0, $this->driveSource->findReadyImagePreviewCallCount);
    }

    public function testALargeTransparentPngBecomesWebpWithinTheCap(): void
    {
        $fileContent = $this->buildFileContent(FixtureImages::buildNoisyPicture(1464, 2048, true), 'image/png');
        $maxPreviewBytes = $this->fileSourcesService->findCompactImagePreviewMaxBytes(2048);
        $this->assertSame(1048576, $maxPreviewBytes);

        $classicPreview = $this->fileSourcesService->renderImagePreviewOfContent($fileContent, 2048);
        $this->assertSame('image/png', $classicPreview->contentType, 'the classic render keeps PNG for readers that need it');
        $this->assertGreaterThan($maxPreviewBytes, strlen($classicPreview->getContent()), 'the input is a heavy PNG');

        $compactPreview = $this->fileSourcesService->renderCompactImagePreviewOfContent($fileContent, 2048);
        $this->assertSame('image/webp', $compactPreview->contentType);
        $this->assertLessThanOrEqual($maxPreviewBytes, strlen($compactPreview->getContent()));
        $this->assertSame('image/webp', getimagesizefromstring($compactPreview->getContent())['mime']);
        $this->assertLessThanOrEqual(2048, max($compactPreview->width, $compactPreview->height));
    }

    public function testALargeOpaquePictureBecomesJpegWithinTheCap(): void
    {
        $fileContent = $this->buildFileContent(FixtureImages::buildNoisyPicture(2400, 1800, false), 'image/jpeg');
        $compactPreview = $this->fileSourcesService->renderCompactImagePreviewOfContent($fileContent, FilePreviewVariant::TILE_EDGE_PIXELS);
        $this->assertSame('image/jpeg', $compactPreview->contentType);
        $this->assertLessThanOrEqual($this->fileSourcesService->findCompactImagePreviewMaxBytes(FilePreviewVariant::TILE_EDGE_PIXELS), strlen($compactPreview->getContent()));
        $this->assertLessThanOrEqual(FilePreviewVariant::TILE_EDGE_PIXELS, max($compactPreview->width, $compactPreview->height));
    }

    public function testASmallTransparentPictureStaysPng(): void
    {
        $fileContent = $this->buildFileContent(FixtureImages::buildTransparentPng(64, 64), 'image/png');
        $compactPreview = $this->fileSourcesService->renderCompactImagePreviewOfContent($fileContent, 320);
        $this->assertSame('image/png', $compactPreview->contentType);
        $this->assertSame([64, 64], [$compactPreview->width, $compactPreview->height]);
    }

    public function testATightCapMakesThePictureSmallerUntilItFits(): void
    {
        $fileContent = $this->buildFileContent(FixtureImages::buildNoisyPicture(1200, 1200, false), 'image/jpeg');
        $compactPreview = $this->fileSourcesService->renderCompactImagePreviewOfContent($fileContent, 1200, null, 60000);
        $this->assertLessThanOrEqual(60000, strlen($compactPreview->getContent()));
        $this->assertLessThan(1200, $compactPreview->width, 'the quality steps alone did not fit: the picture was made smaller');
        $measuredSize = getimagesizefromstring($compactPreview->getContent());
        $this->assertSame([$compactPreview->width, $compactPreview->height], [$measuredSize[0], $measuredSize[1]]);
    }

    public function testWithoutAWebpCoderATransparentPictureBecomesJpegOnWhite(): void
    {
        $fileSourcesService = new FixtureWithoutWebpFileSourcesService();
        $fileSourcesService->setFileSources([$this->mediaSource]);
        $fileContent = $this->buildFileContent(FixtureImages::buildNoisyPicture(1000, 1000, true), 'image/png');
        $compactPreview = $fileSourcesService->renderCompactImagePreviewOfContent($fileContent, 1000);
        $this->assertSame('image/jpeg', $compactPreview->contentType);
        $this->assertLessThanOrEqual($fileSourcesService->findCompactImagePreviewMaxBytes(1000), strlen($compactPreview->getContent()));
    }

    protected function buildFileContent(string $bytes, string $contentType): FileContent
    {
        $source = new FixtureFileSource('media', ['9' => $bytes], ['9' => $contentType]);
        return $source->readFileContent('9', PHP_INT_MAX);
    }
}
