<?php

declare(strict_types=1);

namespace DDD\Tests\Presentation\Api\Admin\Common;

use DDD\Domain\Common\Entities\Files\Sources\FileAudience;
use DDD\Domain\Common\Entities\Files\Sources\FilePreviewVariant;
use DDD\Domain\Common\Services\Files\FileSourcesService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Presentation\Api\Admin\Common\Files\Dtos\FileSourceFileContentGetRequestDto;
use DDD\Presentation\Api\Admin\Common\Files\Dtos\FileSourceFileGetRequestDto;
use DDD\Tests\Domain\Common\Files\Fixtures\FixtureFileSource;
use DDD\Tests\Domain\Common\Files\Fixtures\FixtureImages;
use DDD\Tests\Domain\Common\Files\Fixtures\FixtureReadyPreviewFileSource;
use DDD\Tests\Presentation\Api\Admin\Common\Fixtures\FixtureFileSourcesController;
use DDD\Tests\Presentation\Api\Admin\Common\Fixtures\FixtureForbiddingFileSourcesController;
use ReflectionClass;

class FileSourcesControllerTraitTest extends AdminControllerTraitTestCase
{
    protected function getFixtureControllerClass(): string
    {
        return FixtureFileSourcesController::class;
    }

    protected function getForbiddingFixtureControllerClass(): string
    {
        return FixtureForbiddingFileSourcesController::class;
    }

    protected function getAccessHookMethodName(): string
    {
        return 'throwForbiddenUnlessFileSourcesAccessAllowed';
    }

    public function testTheTraitMountsItsRoutesUnderTheControllerPrefix(): void
    {
        $this->assertSame([
            'GET /common/files/{source}/{id}/content',
            'GET /common/files/{source}/{id}/facts',
        ], $this->getMethodAndPathOfEveryRoute());
    }

    public function testAReferenceInThePathIsNeverAPath(): void
    {
        foreach ($this->loadRouteCollection() as $route) {
            $this->assertSame('[a-z][a-z0-9-]{0,31}', $route->getRequirement('source'), $route->getPath());
            $this->assertSame('[A-Za-z0-9_-]{1,128}', $route->getRequirement('id'), $route->getPath());
        }
    }

    public function testTheOpenApiDocumentDocumentsBothRoutes(): void
    {
        $document = $this->buildOpenApiDocument();
        $this->assertCount(2, $document->paths);
        $schemaNames = $this->getDocumentedSchemaNames($document);
        $this->assertContains('DDD.Presentation.Api.Admin.Common.Files.Dtos.FileSourceFileFactsGetResponseDto', $schemaNames);
        $this->assertContains('DDD.Domain.Common.Entities.Files.Sources.FileFacts', $schemaNames);
    }

    protected function buildFileSourcesService(string $audience = FileAudience::INTERNAL): FileSourcesService
    {
        $fileSourcesService = new FileSourcesService();
        $fileSourcesService->setFileSources([
            new FixtureFileSource(
                'media',
                ['1' => FixtureImages::buildJpeg(800, 400), '2' => '<html><script>alert(1)</script></html>'],
                ['1' => 'image/jpeg', '2' => 'text/html'],
                $audience
            ),
        ]);
        return $fileSourcesService;
    }

    protected function buildContentRequest(string $id, string $variant): FileSourceFileContentGetRequestDto
    {
        /** @var FileSourceFileContentGetRequestDto $requestDto */
        $requestDto = (new ReflectionClass(FileSourceFileContentGetRequestDto::class))->newInstanceWithoutConstructor();
        $requestDto->source = 'media';
        $requestDto->id = $id;
        $requestDto->variant = $variant;
        return $requestDto;
    }

    public function testFactsOfAReadableFileAndA404ForAnyOther(): void
    {
        $controller = (new ReflectionClass(FixtureFileSourcesController::class))->newInstanceWithoutConstructor();
        /** @var FileSourceFileGetRequestDto $requestDto */
        $requestDto = (new ReflectionClass(FileSourceFileGetRequestDto::class))->newInstanceWithoutConstructor();
        $requestDto->source = 'media';
        $requestDto->id = '1';
        $responseDto = $controller->getFileFacts($requestDto, $this->buildFileSourcesService());
        $this->assertSame('media/1', $responseDto->fileFacts->fileReference->toString());
        $requestDto->id = '99';
        $this->expectException(NotFoundException::class);
        $controller->getFileFacts($requestDto, $this->buildFileSourcesService());
    }

    public function testAPictureIsServedInlineAndForeignBytesAsAnAttachment(): void
    {
        $controller = (new ReflectionClass(FixtureFileSourcesController::class))->newInstanceWithoutConstructor();
        $fileSourcesService = $this->buildFileSourcesService();

        $thumbnailResponse = $controller->getFileContent($this->buildContentRequest('1', FileSourceFileContentGetRequestDto::VARIANT_THUMBNAIL), $fileSourcesService);
        $this->assertSame('image/jpeg', $thumbnailResponse->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline', (string)$thumbnailResponse->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $thumbnailResponse->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('sandbox', (string)$thumbnailResponse->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('private', (string)$thumbnailResponse->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('public', (string)$thumbnailResponse->headers->get('Cache-Control'));
        $thumbnailSize = getimagesizefromstring((string)$thumbnailResponse->getContent());
        $this->assertSame([320, 160], [$thumbnailSize[0], $thumbnailSize[1]]);

        $originalResponse = $controller->getFileContent($this->buildContentRequest('2', FileSourceFileContentGetRequestDto::VARIANT_ORIGINAL), $fileSourcesService);
        $this->assertStringStartsWith('attachment', (string)$originalResponse->headers->get('Content-Disposition'));
        $this->assertNotSame('text/html', $originalResponse->headers->get('Content-Type'));

        try {
            $controller->getFileContent($this->buildContentRequest('2', FileSourceFileContentGetRequestDto::VARIANT_PREVIEW), $fileSourcesService);
            $this->fail('a preview of a file that is no picture was answered');
        } catch (BadRequestException $badRequestException) {
            $this->assertStringContainsString('only variant=ORIGINAL', $badRequestException->getMessage());
        }
    }

    public function testATileIsRenderedAtItsEdge(): void
    {
        $controller = (new ReflectionClass(FixtureFileSourcesController::class))->newInstanceWithoutConstructor();
        $tileResponse = $controller->getFileContent($this->buildContentRequest('1', FileSourceFileContentGetRequestDto::VARIANT_TILE), $this->buildFileSourcesService());
        $this->assertSame('image/jpeg', $tileResponse->headers->get('Content-Type'));
        $tileSize = getimagesizefromstring((string)$tileResponse->getContent());
        $this->assertSame([800, 400], [$tileSize[0], $tileSize[1]], 'never enlarged above the original');
        $this->assertSame('300', $tileResponse->headers->getCacheControlDirective('max-age'));
        $this->assertTrue($tileResponse->headers->hasCacheControlDirective('private'));
    }

    protected function buildReadyPreviewFileSourcesService(string $audience = FileAudience::INTERNAL): FileSourcesService
    {
        $readyPreviewFileSource = new FixtureReadyPreviewFileSource(
            'media',
            ['1' => FixtureImages::buildJpeg(1600, 1200), '2' => '%PDF-1.4 a document'],
            ['1' => 'image/jpeg', '2' => 'application/pdf'],
            $audience
        );
        $readyPreviewFileSource->readyPictureBytesByIdAndVariant = [
            '1:' . FilePreviewVariant::TILE => FixtureImages::buildInFormat(960, 720, 'WEBP'),
            '2:' . FilePreviewVariant::THUMBNAIL => FixtureImages::buildInFormat(226, 320, 'WEBP'),
        ];
        $fileSourcesService = new FileSourcesService();
        $fileSourcesService->setFileSources([$readyPreviewFileSource]);
        return $fileSourcesService;
    }

    public function testAReadyPictureOfTheSourceIsServedPrivateWithItsCacheTimeCapped(): void
    {
        $controller = (new ReflectionClass(FixtureFileSourcesController::class))->newInstanceWithoutConstructor();
        $tileResponse = $controller->getFileContent($this->buildContentRequest('1', FileSourceFileContentGetRequestDto::VARIANT_TILE), $this->buildReadyPreviewFileSourcesService());
        $this->assertSame('image/webp', $tileResponse->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline', (string)$tileResponse->headers->get('Content-Disposition'));
        $this->assertStringContainsString('.webp', (string)$tileResponse->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $tileResponse->headers->get('X-Content-Type-Options'));
        $this->assertSame('86400', $tileResponse->headers->getCacheControlDirective('max-age'), 'the source\'s 30 days are capped at one day');
        $this->assertTrue($tileResponse->headers->hasCacheControlDirective('private'));
        $this->assertFalse($tileResponse->headers->hasCacheControlDirective('public'));
        $this->assertMatchesRegularExpression('/^"[0-9a-f]{32}"$/', (string)$tileResponse->headers->get('ETag'));

        $pdfThumbnailResponse = $controller->getFileContent($this->buildContentRequest('2', FileSourceFileContentGetRequestDto::VARIANT_THUMBNAIL), $this->buildReadyPreviewFileSourcesService());
        $this->assertSame('image/webp', $pdfThumbnailResponse->headers->get('Content-Type'), 'a document shows its ready picture');

        $personalResponse = $controller->getFileContent(
            $this->buildContentRequest('1', FileSourceFileContentGetRequestDto::VARIANT_TILE),
            $this->buildReadyPreviewFileSourcesService(FileAudience::PERSONAL)
        );
        $this->assertTrue($personalResponse->headers->hasCacheControlDirective('no-store'));
        $this->assertNull($personalResponse->headers->get('ETag'));
    }

    public function testAPersonalFileIsNotKeptByTheBrowser(): void
    {
        $controller = (new ReflectionClass(FixtureFileSourcesController::class))->newInstanceWithoutConstructor();
        $response = $controller->getFileContent(
            $this->buildContentRequest('1', FileSourceFileContentGetRequestDto::VARIANT_PREVIEW),
            $this->buildFileSourcesService(FileAudience::PERSONAL)
        );
        $this->assertStringContainsString('no-store', (string)$response->headers->get('Cache-Control'));
    }
}
