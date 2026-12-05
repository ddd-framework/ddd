<?php

declare(strict_types=1);

namespace DDD\Domain\Common\Entities\MediaItems;

use UnexpectedValueException;

/**
 * Reads the AI mark an image carries: the IPTC digital source type in its XMP packet (`Iptc4xmpExt:DigitalSourceType`,
 * as an attribute, an element or an `rdf:resource`) with one of the two AI values of {@see AIImageIptcTag}. The
 * counterpart of {@see AIImageIptcTag::getXmpPacketForAIImageKind()}, which gives the packet that writes the mark;
 * {@see \DDD\Domain\Common\Services\Files\FileSourcesService::removeImageMetadata()} keeps the mark this way (the
 * labelling of AI-generated media, e.g. under the EU AI Act).
 *
 * findAIImageKindOfImageBytes() reads JPEG and PNG (the formats {@see ImageMetadata} reads); for other formats pass
 * the XMP packet a decoder read to findAIImageKindOfXmpPacket(). A C2PA manifest is not read. Pure: no repository, no service, no Imagick; holds constants only, never serialized or persisted.
 */
class AIImageDigitalSourceType
{
    /**
     * @var string The digital source type in an XMP packet: `…:DigitalSourceType="<uri>"`,
     *     `<…:DigitalSourceType><uri></…>` or `<…:DigitalSourceType rdf:resource="<uri>"/>`; group 1 = the last
     *     segment of the IPTC newscode URI
     */
    public const string XMP_DIGITAL_SOURCE_TYPE_PATTERN
        = '#:DigitalSourceType\s*(?:=\s*["\']\s*|>\s*|[^>]*?\brdf:resource\s*=\s*["\']\s*)https?://cv\.iptc\.org/newscodes/digitalsourcetype/([A-Za-z]+)#';

    /**
     * The AI image kind the bytes are marked with: GENERATED (`trainedAlgorithmicMedia`), EDITED
     * (`compositeWithTrainedAlgorithmicMedia`) or null (no XMP, no digital source type, another value, another format).
     *
     * @param string $imageBytes
     * @return string|null One of {@see AIImageKind::AI_KINDS}
     * @throws UnexpectedValueException The XMP of a PNG cannot be read (a broken compressed chunk)
     */
    public static function findAIImageKindOfImageBytes(string $imageBytes): ?string
    {
        $xmpPacket = ImageMetadata::fromImageBytes($imageBytes)->xmpPacket;
        return $xmpPacket === null ? null : static::findAIImageKindOfXmpPacket($xmpPacket);
    }

    /**
     * @param string $xmpPacket
     * @return string|null The AI image kind of the first AI digital source type of the packet
     * @throws UnexpectedValueException The packet cannot be searched (a regular expression error)
     */
    public static function findAIImageKindOfXmpPacket(string $xmpPacket): ?string
    {
        if (preg_match_all(static::XMP_DIGITAL_SOURCE_TYPE_PATTERN, $xmpPacket, $matches) === false) {
            throw new UnexpectedValueException('The XMP packet could not be searched for its digital source type: ' . preg_last_error_msg());
        }
        $aiImageKindsByDigitalSourceType = array_flip(AIImageIptcTag::DIGITAL_SOURCE_TYPES_BY_AI_IMAGE_KIND);
        foreach ($matches[1] as $newscode) {
            $aiImageKind = $aiImageKindsByDigitalSourceType['http://cv.iptc.org/newscodes/digitalsourcetype/' . $newscode] ?? null;
            if ($aiImageKind !== null) {
                return $aiImageKind;
            }
        }
        return null;
    }
}
