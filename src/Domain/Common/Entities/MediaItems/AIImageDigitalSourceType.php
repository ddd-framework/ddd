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
 * findAIImageKindOfImageBytes() reads JPEG and PNG (the formats {@see ImageMetadata} reads), WebP (its `XMP ` chunk)
 * and HEIC/AVIF (the uncompressed XMP item of the ISO base media file, found by its `x:xmpmeta` element); for other
 * formats pass the XMP packet a decoder read to findAIImageKindOfXmpPacket(). A C2PA manifest is not read. Pure: no repository, no service, no Imagick; holds constants only, never serialized or persisted.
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
        $xmpPacket = static::findXmpPacketOfImageBytes($imageBytes);
        return $xmpPacket === null ? null : static::findAIImageKindOfXmpPacket($xmpPacket);
    }

    /** @var int The largest XMP packet read from a WebP chunk or an ISO base media file (bytes) */
    public const int MAX_XMP_PACKET_LENGTH = 1048576;

    /**
     * The XMP packet of an image: JPEG and PNG through {@see ImageMetadata}, WebP from its first `XMP ` chunk, an ISO
     * base media file (HEIC, AVIF: `ftyp` at offset 4) from its first `<x:xmpmeta …>…</x:xmpmeta>` element; null for
     * any other format or an image without XMP.
     */
    public static function findXmpPacketOfImageBytes(string $imageBytes): ?string
    {
        if (ImageFileStructure::isJpeg($imageBytes) || ImageFileStructure::isPng($imageBytes)) {
            return ImageMetadata::fromImageBytes($imageBytes)->xmpPacket;
        }
        if (strlen($imageBytes) >= 12 && str_starts_with($imageBytes, 'RIFF') && substr($imageBytes, 8, 4) === 'WEBP') {
            return static::findXmpPacketOfWebpChunks($imageBytes);
        }
        if (strlen($imageBytes) >= 12 && substr($imageBytes, 4, 4) === 'ftyp') {
            return static::findXmpMetaElement($imageBytes);
        }
        return null;
    }

    /** The payload of the first `XMP ` chunk of a WebP RIFF container; null without one or for a cut chunk */
    protected static function findXmpPacketOfWebpChunks(string $webpBytes): ?string
    {
        $length = strlen($webpBytes);
        $offset = 12;
        while ($offset + 8 <= $length) {
            $chunkType = substr($webpBytes, $offset, 4);
            $chunkSize = unpack('V', substr($webpBytes, $offset + 4, 4))[1];
            if ($offset + 8 + $chunkSize > $length) {
                return null;
            }
            if ($chunkType === 'XMP ') {
                return $chunkSize > 0 && $chunkSize <= static::MAX_XMP_PACKET_LENGTH ? substr($webpBytes, $offset + 8, $chunkSize) : null;
            }
            $offset += 8 + $chunkSize + ($chunkSize % 2);
        }
        return null;
    }

    /** The first complete `x:xmpmeta` element of the bytes (an uncompressed XMP item); null without one */
    protected static function findXmpMetaElement(string $imageBytes): ?string
    {
        $start = strpos($imageBytes, '<x:xmpmeta');
        if ($start === false) {
            return null;
        }
        $end = strpos($imageBytes, '</x:xmpmeta>', $start);
        if ($end === false) {
            return null;
        }
        $packetLength = $end + strlen('</x:xmpmeta>') - $start;
        return $packetLength <= static::MAX_XMP_PACKET_LENGTH ? substr($imageBytes, $start, $packetLength) : null;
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
