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
        $this->assertNull(AIImageDigitalSourceType::findAIImageKindOfImageBytes(static::drawPicture('webp')), 'a WebP without XMP');
    }

    public function testTheMarkIsReadFromWebpAndHeicBytes(): void
    {
        $xmpPacket = ImageMarkFixtureBuilder::buildXmpPacket();
        $webpBytes = static::drawPicture('webp');
        $paddedPacket = $xmpPacket . (strlen($xmpPacket) % 2 === 1 ? "\0" : '');
        $webpWithXmp = substr($webpBytes, 0, 4) . pack('V', strlen($webpBytes) - 8 + 8 + strlen($paddedPacket)) . substr($webpBytes, 8)
            . 'XMP ' . pack('V', strlen($xmpPacket)) . $paddedPacket;
        $heicBytes = pack('N', 24) . 'ftypheic' . pack('N', 0) . 'mif1heic' . pack('N', 16 + strlen($xmpPacket)) . 'mdat' . str_repeat("\0", 8) . $xmpPacket;

        $this->assertSame(AIImageKind::GENERATED, AIImageDigitalSourceType::findAIImageKindOfImageBytes($webpWithXmp));
        $this->assertSame(AIImageKind::GENERATED, AIImageDigitalSourceType::findAIImageKindOfImageBytes($heicBytes));
        $this->assertNull(AIImageDigitalSourceType::findAIImageKindOfImageBytes(pack('N', 24) . 'ftypheic' . pack('N', 0) . 'mif1heic'));
        $this->assertNull(AIImageDigitalSourceType::findAIImageKindOfImageBytes(substr($webpWithXmp, 0, -10)), 'a cut chunk is no mark');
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
