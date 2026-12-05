<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Common\MediaItems;

use DDD\Domain\Common\Entities\MediaItems\AIImageDigitalSourceType;
use DDD\Domain\Common\Entities\MediaItems\AIImageIptcTag;
use DDD\Domain\Common\Entities\MediaItems\AIImageKind;
use DDD\Testing\MediaItems\ImageMarkFixtureBuilder;
use Imagick;
use ImagickPixel;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * The reader of the AI mark (IPTC digital source type in XMP) that removing metadata keeps:
 * the three XMP spellings, the two AI values, JPEG and PNG, nothing for other values, formats and pictures without XMP.
 */
class AIImageDigitalSourceTypeTest extends TestCase
{
    public function testTheThreeSpellingsOfTheDigitalSourceTypeAreRead(): void
    {
        $generated = AIImageIptcTag::DIGITAL_SOURCE_TYPE_TRAINED_ALGORITHMIC_MEDIA;
        $edited = AIImageIptcTag::DIGITAL_SOURCE_TYPE_COMPOSITE_WITH_TRAINED_ALGORITHMIC_MEDIA;

        $this->assertSame(AIImageKind::GENERATED, AIImageDigitalSourceType::findAIImageKindOfXmpPacket(ImageMarkFixtureBuilder::buildXmpPacket()));
        $this->assertSame(AIImageKind::EDITED, AIImageDigitalSourceType::findAIImageKindOfXmpPacket(AIImageIptcTag::getXmpPacketForAIImageKind(AIImageKind::EDITED)));
        $this->assertSame(AIImageKind::GENERATED, AIImageDigitalSourceType::findAIImageKindOfXmpPacket(
            '<rdf:Description xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/"><Iptc4xmpExt:DigitalSourceType>' . $generated . '</Iptc4xmpExt:DigitalSourceType></rdf:Description>'
        ));
        $this->assertSame(AIImageKind::EDITED, AIImageDigitalSourceType::findAIImageKindOfXmpPacket(
            '<rdf:Description><Iptc4xmpExt:DigitalSourceType rdf:resource="' . $edited . '"/></rdf:Description>'
        ));
    }

    public function testAnotherDigitalSourceTypeOrNoneIsNoAIMark(): void
    {
        $this->assertNull(AIImageDigitalSourceType::findAIImageKindOfXmpPacket(
            '<rdf:Description Iptc4xmpExt:DigitalSourceType="http://cv.iptc.org/newscodes/digitalsourcetype/digitalCapture"/>'
        ));
        $this->assertNull(AIImageDigitalSourceType::findAIImageKindOfXmpPacket('<rdf:Description photoshop:Credit="trainedAlgorithmicMedia"/>'));
    }

    public function testTheMarkIsReadFromJpegAndPngBytes(): void
    {
        $xmpPacket = ImageMarkFixtureBuilder::buildXmpPacket();
        $jpegBytes = ImageMarkFixtureBuilder::insertIntoJpegAfterApp0OrSoi(
            static::drawPicture('jpeg'),
            ImageMarkFixtureBuilder::buildJpegSegment(ImageMarkFixtureBuilder::MARKER_APP1, ImageMarkFixtureBuilder::buildXmpApp1Payload($xmpPacket))
        );
        $pngBytes = ImageMarkFixtureBuilder::insertIntoPngAfterIhdr(static::drawPicture('png'), ImageMarkFixtureBuilder::buildPngXmpChunk($xmpPacket, 'iTXt', true));

        $this->assertSame(AIImageKind::GENERATED, AIImageDigitalSourceType::findAIImageKindOfImageBytes($jpegBytes));
        $this->assertSame(AIImageKind::GENERATED, AIImageDigitalSourceType::findAIImageKindOfImageBytes($pngBytes));
        $this->assertNull(AIImageDigitalSourceType::findAIImageKindOfImageBytes(static::drawPicture('jpeg')));
        $this->assertNull(AIImageDigitalSourceType::findAIImageKindOfImageBytes(static::drawPicture('webp')));
    }

    public function testAnUnreadableXmpChunkFailsTheRead(): void
    {
        $pngBytes = ImageMarkFixtureBuilder::insertIntoPngAfterIhdr(static::drawPicture('png'), ImageMarkFixtureBuilder::buildPngXmpITxtChunkWithCorruptZlibStream());
        $this->expectException(UnexpectedValueException::class);
        AIImageDigitalSourceType::findAIImageKindOfImageBytes($pngBytes);
    }

    protected static function drawPicture(string $format): string
    {
        $imagick = new Imagick();
        $imagick->newImage(64, 48, new ImagickPixel('#1188cc'));
        $imagick->setImageFormat($format);
        return $imagick->getImageBlob();
    }
}
