<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Common\Files;

use DDD\Domain\Common\Entities\Files\Sources\FileReference;
use DDD\Domain\Common\Entities\Files\Sources\FileReferences;
use DDD\Domain\Common\Entities\MediaItems\AIImageDigitalSourceType;
use DDD\Domain\Common\Entities\MediaItems\AIImageIptcTag;
use DDD\Domain\Common\Entities\MediaItems\AIImageKind;
use DDD\Domain\Common\Services\Files\FileSourcesService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Tests\Domain\Common\Files\Fixtures\FixtureFileSource;
use DDD\Tests\Domain\Common\Files\Fixtures\FixtureImages;
use Imagick;
use ImagickPixel;
use PHPUnit\Framework\TestCase;

class FileSourcesServiceTest extends TestCase
{
    protected FixtureFileSource $mediaSource;

    protected FixtureFileSource $supportSource;

    protected FileSourcesService $fileSourcesService;

    protected function setUp(): void
    {
        $this->mediaSource = new FixtureFileSource(
            'media',
            [
                '1' => FixtureImages::buildJpeg(400, 200),
                '2' => FixtureImages::buildJpeg(300, 100, Imagick::ORIENTATION_RIGHTTOP),
                '3' => FixtureImages::buildTransparentPng(64, 64),
                '4' => '%PDF-1.4 not a picture',
                '5' => "%!PS-Adobe-3.0\n%%BoundingBox: 0 0 10 10\nshowpage\n",
            ],
            ['1' => 'image/jpeg', '2' => 'image/jpeg', '3' => 'image/png', '4' => 'application/pdf', '5' => 'image/jpeg']
        );
        $this->supportSource = new FixtureFileSource('support', ['7' => 'hello']);
        $this->fileSourcesService = new FileSourcesService();
        $this->fileSourcesService->setFileSources([$this->mediaSource, $this->supportSource]);
    }

    public function testAReferenceResolvesOnlyForARegisteredSource(): void
    {
        $this->assertSame(['media', 'support'], $this->fileSourcesService->getSourceNames());
        $this->assertSame('media/1', $this->fileSourcesService->resolveFileReference('media/1')->toString());
        $this->assertNull($this->fileSourcesService->findFileReference('assets/1'));
        $this->assertNull($this->fileSourcesService->findFileReference('assets/logo.png'));
        try {
            $this->fileSourcesService->resolveFileReference('ticket/1');
            $this->fail('an unknown source resolved');
        } catch (BadRequestException $badRequestException) {
            $this->assertStringContainsString('Known sources: media, support', $badRequestException->getMessage());
        }
    }

    public function testFactsKeepTheAskedOrderLeaveOutUnreadableFilesAndAskEachSourceOnce(): void
    {
        $fileFactsSet = $this->fileSourcesService->findFilesFacts(FileReferences::fromFileReferences([
            new FileReference('support', '7'),
            new FileReference('media', '3'),
            new FileReference('media', '99'),
            new FileReference('unknown', '1'),
            new FileReference('media', '1'),
        ]));
        $references = [];
        foreach ($fileFactsSet->getElements() as $fileFacts) {
            $references[] = $fileFacts->fileReference->toString();
        }
        $this->assertSame(['support/7', 'media/3', 'media/1'], $references);
        $this->assertSame(1, $this->mediaSource->findFilesFactsCallCount);
        $this->assertNull($this->fileSourcesService->findFileFacts(new FileReference('media', '99')));
        $this->expectException(NotFoundException::class);
        $this->fileSourcesService->requireFileFacts(new FileReference('media', '99'));
    }

    public function testContentOverTheCapIsRefused(): void
    {
        $this->assertSame('hello', $this->fileSourcesService->readFileContent(new FileReference('support', '7'), 5)->getContent());
        $this->expectException(BadRequestException::class);
        $this->fileSourcesService->readFileContent(new FileReference('support', '7'), 4);
    }

    public function testAPreviewIsScaledUprightAndWithoutMetadata(): void
    {
        $fileImagePreview = $this->fileSourcesService->renderImagePreview(new FileReference('media', '1'), 100);
        $this->assertSame('image/jpeg', $fileImagePreview->contentType);
        $this->assertSame([100, 50], [$fileImagePreview->width, $fileImagePreview->height]);

        $this->assertContains('exif', FixtureImages::getProfileNames($this->mediaSource->readFileContent('2', 1000000)->getContent()));
        $turnedPreview = $this->fileSourcesService->renderImagePreview(new FileReference('media', '2'), 2048);
        // 300 x 100 stored, EXIF says "turn right": shown upright it is 100 x 300, and never enlarged
        $this->assertSame([100, 300], [$turnedPreview->width, $turnedPreview->height]);
        $this->assertNotContains('exif', FixtureImages::getProfileNames($turnedPreview->getContent()));
    }

    public function testATransparentPictureStaysPng(): void
    {
        $fileImagePreview = $this->fileSourcesService->renderImagePreview(new FileReference('media', '3'), 32);
        $this->assertSame('image/png', $fileImagePreview->contentType);
        $this->assertSame([32, 32], [$fileImagePreview->width, $fileImagePreview->height]);
    }

    public function testBytesThatAreNoRasterPictureAreNeverDecoded(): void
    {
        foreach (['4', '5'] as $id) {
            try {
                $this->fileSourcesService->renderImagePreview(new FileReference('media', $id), 100);
                $this->fail('media/' . $id . ' was rendered');
            } catch (BadRequestException $badRequestException) {
                $this->assertStringContainsString('is no picture', $badRequestException->getMessage());
            }
        }
    }

    public function testAPictureWithTooManyPixelsIsRefused(): void
    {
        $this->expectException(BadRequestException::class);
        $this->fileSourcesService->renderImagePreview(new FileReference('media', '1'), 100, null, 400 * 200 - 1);
    }

    public function testAPictureWhoseFactsNameTooManyPixelsIsRefusedBeforeItsBytesAreRead(): void
    {
        $this->mediaSource->declaredSizeById['1'] = '20000x10000';
        try {
            $this->fileSourcesService->readFileContent(new FileReference('media', '1'), 25000000, 50000000);
            $this->fail('a picture over the pixel cap must be refused');
        } catch (BadRequestException $badRequestException) {
            $this->assertStringContainsString('too many pixels', $badRequestException->getMessage());
        }
        $this->assertSame(0, $this->mediaSource->readFileContentCallCount, 'no byte is read');

        // facts without a size pass; the decoder measures after the read
        $this->assertSame('hello', $this->fileSourcesService->readFileContent(new FileReference('support', '7'), 1000, 1)->getContent());
        // the preview passes its cap to the read
        $this->expectException(BadRequestException::class);
        $this->fileSourcesService->renderImagePreview(new FileReference('media', '1'), 100);
    }

    public function testMetadataIsRemovedOnlyWhereThereIsSome(): void
    {
        $plainJpeg = FixtureImages::buildJpeg(40, 20);
        $this->assertSame($plainJpeg, $this->fileSourcesService->removeImageMetadata($plainJpeg));

        $jpegWithExif = FixtureImages::buildJpeg(40, 20, Imagick::ORIENTATION_RIGHTTOP);
        $cleanedJpeg = $this->fileSourcesService->removeImageMetadata($jpegWithExif);
        $this->assertNotSame($jpegWithExif, $cleanedJpeg);
        $this->assertNotContains('exif', FixtureImages::getProfileNames($cleanedJpeg));
        $imageSize = getimagesizefromstring($cleanedJpeg);
        $this->assertSame([20, 40, 'image/jpeg'], [$imageSize[0], $imageSize[1], $imageSize['mime']]);

        $this->expectException(BadRequestException::class);
        $this->fileSourcesService->removeImageMetadata('%PDF-1.4');
    }

    public function testTheAIMarkSurvivesTheRemovalOfMetadataInEveryFormat(): void
    {
        $xmpPacket = '<?xpacket begin="" id="W5M0MpCehiHzreSzNTczkc9d"?><x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
            . '<rdf:Description rdf:about="" xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/" xmlns:exif="http://ns.adobe.com/exif/1.0/" xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/"'
            . ' Iptc4xmpExt:DigitalSourceType="' . AIImageIptcTag::DIGITAL_SOURCE_TYPE_COMPOSITE_WITH_TRAINED_ALGORITHMIC_MEDIA . '"'
            . ' exif:GPSLatitude="51,30.0N" photoshop:City="Somewhere"/></rdf:RDF></x:xmpmeta><?xpacket end="w"?>';
        foreach (['jpeg', 'png', 'webp'] as $format) {
            $markedBytes = static::drawPictureWithXmp($format, $xmpPacket);
            $this->assertSame(AIImageKind::EDITED, AIImageDigitalSourceType::findAIImageKindOfXmpPacket((string)static::readXmpPacket($markedBytes)), $format . ' fixture');

            $cleanedBytes = $this->fileSourcesService->removeImageMetadata($markedBytes);
            $cleanedXmpPacket = (string)static::readXmpPacket($cleanedBytes);
            $this->assertSame(AIImageKind::EDITED, AIImageDigitalSourceType::findAIImageKindOfXmpPacket($cleanedXmpPacket), $format);
            $this->assertStringNotContainsString('GPSLatitude', $cleanedXmpPacket, $format);
            $this->assertStringNotContainsString('Somewhere', $cleanedBytes, $format);
            if ($format === 'jpeg' || $format === 'png') {
                $this->assertSame(AIImageKind::EDITED, AIImageDigitalSourceType::findAIImageKindOfImageBytes($cleanedBytes), $format . ' bytes');
                // a picture that carries only the mark is left as it is
                $this->assertSame($cleanedBytes, $this->fileSourcesService->removeImageMetadata($cleanedBytes), $format . ' again');
            }
        }

        // XMP without an AI digital source type goes completely
        $unmarkedBytes = static::drawPictureWithXmp('jpeg', str_replace('compositeWithTrainedAlgorithmicMedia', 'digitalCapture', $xmpPacket));
        $this->assertNull(static::readXmpPacket($this->fileSourcesService->removeImageMetadata($unmarkedBytes)));
    }

    protected static function drawPictureWithXmp(string $format, string $xmpPacket): string
    {
        $imagick = new Imagick();
        $imagick->newImage(48, 32, new ImagickPixel('#2277aa'));
        $imagick->setImageFormat($format);
        $imagick->setImageProfile('xmp', $xmpPacket);
        return $imagick->getImageBlob();
    }

    protected static function readXmpPacket(string $imageBytes): ?string
    {
        $imagick = new Imagick();
        $imagick->readImageBlob($imageBytes);
        $profiles = $imagick->getImageProfiles('xmp', true);
        $imagick->clear();
        return isset($profiles['xmp']) && $profiles['xmp'] !== '' ? $profiles['xmp'] : null;
    }
}
