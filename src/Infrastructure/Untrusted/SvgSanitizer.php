<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Untrusted;

use DOMAttr;
use DOMDocument;
use DOMElement;
use DOMNode;
use enshrined\svgSanitize\Sanitizer;

/**
 * Makes an SVG from outside inert: what is left draws shapes, text, gradients, filters and embedded raster pictures,
 * and references nothing outside the document. Pure and static; no service, no binary.
 *
 * - `.svgz` (gzip) is inflated in steps with a cap on the inflated size (no decompression bomb);
 * - a plain `<!DOCTYPE svg PUBLIC …>` without internal subset (editor exports) is dropped, any other DOCTYPE or an
 *   `<!ENTITY` is refused; then the document is parsed only through {@see SafeXml} (no network, no entities);
 * - elements: an allow-list of SVG drawing elements in the SVG namespace; `<a>` is unwrapped (its children stay),
 *   everything else (`<script>`, `<foreignObject>`, `<feImage>`, XInclude, editor namespaces, …) is removed with its
 *   children; comments and processing instructions (`<?xml-stylesheet?>`) are removed;
 * - attributes: no `on*` handler, no `xml:base`, only the null, xlink and xml namespaces; `href` / `xlink:href` only
 *   as a local `#fragment`, on `<image>` also as `data:image/(png|jpeg|gif|webp);base64,…` whose bytes are that
 *   raster format; no other value with `javascript:`, `vbscript:` or `data:`; every `url(…)` only `#fragment`;
 * - attributes with a prefix bound to no namespace (`xlink:href` without `xmlns:xlink`) are removed;
 * - `<style>` and `style=""`: no `@import`, no `expression(`, no string-URL function (`image-set(`, `src(`, …),
 *   every `url(…)` local;
 * - when the optional package `enshrined/svg-sanitize` is installed, its allow-list runs as an extra pass over the
 *   already cleaned document (never over the raw bytes), and the result is parsed and checked again.
 *
 * Anything that cannot be parsed, has no `<svg>` root in the SVG namespace or still carries active content after the
 * passes is refused ({@see UntrustedContentException}).
 */
class SvgSanitizer
{
    /** @var string The SVG namespace: the root and every kept element live in it */
    public const string SVG_NAMESPACE = 'http://www.w3.org/2000/svg';

    /** @var string The xlink namespace (`xlink:href`) */
    public const string XLINK_NAMESPACE = 'http://www.w3.org/1999/xlink';

    /** @var string The xml namespace (`xml:space`, `xml:lang`) */
    public const string XML_NAMESPACE = 'http://www.w3.org/XML/1998/namespace';

    /** @var int Largest SVG (after inflating an `.svgz`) that is sanitised */
    public const int DEFAULT_MAX_SVG_BYTES = 5242880;

    /** @var int Bytes of compressed input inflated per step (bounds the overshoot past the cap) */
    public const int INFLATE_CHUNK_BYTES = 1024;

    /** @var string[] Elements kept (lower-cased local names in the SVG namespace) */
    public const array ALLOWED_ELEMENTS = [
        'svg', 'g', 'defs', 'symbol', 'use', 'title', 'desc', 'switch',
        'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
        'text', 'tspan', 'textpath',
        'lineargradient', 'radialgradient', 'stop', 'pattern', 'clippath', 'mask', 'marker',
        'image', 'style',
        'filter', 'feblend', 'fecolormatrix', 'fecomponenttransfer', 'fecomposite', 'feconvolvematrix',
        'fediffuselighting', 'fedisplacementmap', 'fedistantlight', 'fedropshadow', 'feflood', 'fefunca', 'fefuncb',
        'fefuncg', 'fefuncr', 'fegaussianblur', 'femerge', 'femergenode', 'femorphology', 'feoffset', 'fepointlight',
        'fespecularlighting', 'fespotlight', 'fetile', 'feturbulence',
    ];

    /** @var string[] Elements whose children are kept while the element itself goes (lower-cased local names) */
    public const array UNWRAPPED_ELEMENTS = ['a'];

    /** @var string[] Attributes of the xml namespace that are kept (`xml:base` would change where references point) */
    public const array ALLOWED_XML_ATTRIBUTES = ['space', 'lang'];

    /** @var string `data:` URLs of raster pictures allowed in `<image href>` (the bytes are checked as well) */
    public const string RASTER_DATA_URL_PATTERN = '#^data:image/(png|jpeg|jpg|gif|webp);base64,([A-Za-z0-9+/=\s]+)$#i';

    /**
     * @var string[] CSS functions that take a URL as a plain string (no `url(…)`), so the local-`url()` check cannot see
     *      it: `image-set("https://…" 1x)` makes a browser fetch (lower-cased, whitespace removed)
     */
    public const array STRING_URL_CSS_FUNCTIONS = ['image-set(', 'image(', 'src(', 'cross-fade('];

    /** @var string[] Markers no sanitised SVG may contain (lower-cased) */
    public const array ACTIVE_CONTENT_MARKERS = ['<!doctype', '<!entity', '<?xml-stylesheet', '<script', '<foreignobject', '<iframe', '<embed', '<object', 'javascript:', 'vbscript:', '@import', 'expression('];

    /**
     * The sanitised SVG as an XML document with an `<svg>` root.
     *
     * @param string $svgBytes the SVG or `.svgz` from outside
     * @param int $maxSvgBytes cap of the SVG (after inflating)
     * @return string
     * @throws UntrustedContentException too large, not parsable, no SVG root, a DOCTYPE with entities, active content left
     */
    public static function sanitize(string $svgBytes, int $maxSvgBytes = self::DEFAULT_MAX_SVG_BYTES): string
    {
        $svgText = static::inflateIfGzipped($svgBytes, $maxSvgBytes);
        if (strlen($svgText) > $maxSvgBytes) {
            throw new UntrustedContentException(sprintf('The SVG is larger than %d bytes.', $maxSvgBytes));
        }
        $svgText = static::removePlainDoctype($svgText);
        $domDocument = static::loadSvgDocument($svgText, $maxSvgBytes);
        static::cleanElement($domDocument->documentElement);
        $sanitizedSvg = static::serializeRoot($domDocument);
        if (static::isEnshrinedSanitizerAvailable()) {
            $sanitizedSvg = static::runEnshrinedSanitizer($sanitizedSvg, $maxSvgBytes);
        }
        if (!static::isFreeOfActiveContent($sanitizedSvg)) {
            throw new UntrustedContentException('The SVG still carries active content after sanitising.');
        }
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . $sanitizedSvg . "\n";
    }

    /**
     * @param string $svgBytes
     * @param int $maxSvgBytes
     * @return string|null the sanitised SVG, null when it cannot be made safe
     */
    public static function sanitizeOrNull(string $svgBytes, int $maxSvgBytes = self::DEFAULT_MAX_SVG_BYTES): ?string
    {
        try {
            return static::sanitize($svgBytes, $maxSvgBytes);
        } catch (UntrustedContentException) {
            return null;
        }
    }

    /**
     * @return bool Whether the optional extra pass of `enshrined/svg-sanitize` runs (Core works without it)
     */
    public static function isEnshrinedSanitizerAvailable(): bool
    {
        return class_exists(Sanitizer::class);
    }

    /**
     * Inflates gzip bytes (`.svgz`, magic `1f 8b`) in steps of {@see INFLATE_CHUNK_BYTES}, refusing once the
     * inflated size passes the cap; other bytes come back unchanged.
     *
     * @param string $bytes
     * @param int $maxInflatedBytes
     * @return string
     * @throws UntrustedContentException corrupt gzip or inflated beyond the cap
     */
    public static function inflateIfGzipped(string $bytes, int $maxInflatedBytes = self::DEFAULT_MAX_SVG_BYTES): string
    {
        if (!str_starts_with($bytes, "\x1f\x8b")) {
            return $bytes;
        }
        $inflateContext = inflate_init(ZLIB_ENCODING_GZIP);
        if ($inflateContext === false) {
            throw new UntrustedContentException('The gzip stream cannot be read.');
        }
        $inflatedBytes = '';
        $compressedLength = strlen($bytes);
        for ($offset = 0; $offset < $compressedLength; $offset += static::INFLATE_CHUNK_BYTES) {
            $isLastChunk = $offset + static::INFLATE_CHUNK_BYTES >= $compressedLength;
            $inflatedChunk = @inflate_add($inflateContext, substr($bytes, $offset, static::INFLATE_CHUNK_BYTES), $isLastChunk ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);
            if ($inflatedChunk === false) {
                throw new UntrustedContentException('The gzip stream is corrupt.');
            }
            $inflatedBytes .= $inflatedChunk;
            if (strlen($inflatedBytes) > $maxInflatedBytes) {
                throw new UntrustedContentException(sprintf('The SVG inflates to more than %d bytes.', $maxInflatedBytes));
            }
            if (inflate_get_status($inflateContext) === ZLIB_STREAM_END) {
                break;
            }
        }
        return $inflatedBytes;
    }

    /**
     * Final check of a serialised result.
     * @param string $svg
     * @return bool Whether no DOCTYPE, entity, script, foreign object, stylesheet PI, handler or script URL is left
     */
    public static function isFreeOfActiveContent(string $svg): bool
    {
        $lowerSvg = strtolower($svg);
        foreach (static::ACTIVE_CONTENT_MARKERS as $activeContentMarker) {
            if (str_contains($lowerSvg, $activeContentMarker)) {
                return false;
            }
        }
        return preg_match('/\son[a-z]+\s*=/i', $svg) !== 1;
    }

    /**
     * Drops one `<!DOCTYPE svg …>` without internal subset (what editors write); a DOCTYPE with `[` stays and is
     * refused by {@see SafeXml}.
     * @param string $svgText
     * @return string
     */
    protected static function removePlainDoctype(string $svgText): string
    {
        return (string)preg_replace('/<!DOCTYPE\s+svg\b[^\[>]*>/i', '', $svgText, 1);
    }

    /**
     * @param string $svgText
     * @param int $maxSvgBytes
     * @return DOMDocument with an `<svg>` root in the SVG namespace
     * @throws UntrustedContentException
     */
    protected static function loadSvgDocument(string $svgText, int $maxSvgBytes): DOMDocument
    {
        $domDocument = SafeXml::loadXml($svgText, $maxSvgBytes);
        $rootElement = $domDocument->documentElement;
        if (!$rootElement instanceof DOMElement || strtolower((string)$rootElement->localName) !== 'svg' || $rootElement->namespaceURI !== static::SVG_NAMESPACE) {
            throw new UntrustedContentException('The document has no <svg> root in the SVG namespace.');
        }
        return $domDocument;
    }

    /**
     * @param DOMDocument $domDocument
     * @return string
     * @throws UntrustedContentException
     */
    protected static function serializeRoot(DOMDocument $domDocument): string
    {
        $serializedSvg = $domDocument->saveXML($domDocument->documentElement);
        if (!is_string($serializedSvg) || trim($serializedSvg) === '') {
            throw new UntrustedContentException('Nothing is left of the SVG.');
        }
        return $serializedSvg;
    }

    /**
     * The optional allow-list pass of enshrined/svg-sanitize over the already cleaned SVG, then parsed again.
     * @param string $cleanedSvg
     * @param int $maxSvgBytes
     * @return string
     * @throws UntrustedContentException
     */
    protected static function runEnshrinedSanitizer(string $cleanedSvg, int $maxSvgBytes): string
    {
        $enshrinedSanitizer = new Sanitizer();
        $enshrinedSanitizer->removeRemoteReferences(true);
        $enshrinedSvg = $enshrinedSanitizer->sanitize($cleanedSvg);
        if (!is_string($enshrinedSvg) || trim($enshrinedSvg) === '') {
            throw new UntrustedContentException('Nothing is left of the SVG.');
        }
        $domDocument = static::loadSvgDocument($enshrinedSvg, $maxSvgBytes);
        static::cleanElement($domDocument->documentElement);
        return static::serializeRoot($domDocument);
    }

    /**
     * @param DOMElement $element
     * @return void
     */
    protected static function cleanElement(DOMElement $element): void
    {
        foreach (iterator_to_array($element->attributes) as $attribute) {
            /** @var DOMAttr $attribute */
            if (static::isForbiddenAttribute($element, $attribute)) {
                $element->removeAttributeNode($attribute);
            }
        }
        foreach (iterator_to_array($element->childNodes) as $childNode) {
            if ($childNode instanceof DOMElement) {
                static::cleanChildElement($element, $childNode);
                continue;
            }
            if ($childNode->nodeType === XML_TEXT_NODE || $childNode->nodeType === XML_CDATA_SECTION_NODE) {
                continue;
            }
            // comments, processing instructions (xml-stylesheet), entity references
            $element->removeChild($childNode);
        }
    }

    /**
     * @param DOMElement $parentElement
     * @param DOMElement $childElement
     * @return void
     */
    protected static function cleanChildElement(DOMElement $parentElement, DOMElement $childElement): void
    {
        $childName = strtolower((string)$childElement->localName);
        if ($childElement->namespaceURI !== static::SVG_NAMESPACE) {
            $parentElement->removeChild($childElement);
            return;
        }
        if (in_array($childName, static::UNWRAPPED_ELEMENTS, true)) {
            foreach (iterator_to_array($childElement->childNodes) as $grandChildNode) {
                /** @var DOMNode $grandChildNode */
                $parentElement->insertBefore($grandChildNode, $childElement);
                if ($grandChildNode instanceof DOMElement) {
                    static::cleanChildElement($parentElement, $grandChildNode);
                } elseif ($grandChildNode->nodeType !== XML_TEXT_NODE && $grandChildNode->nodeType !== XML_CDATA_SECTION_NODE) {
                    $parentElement->removeChild($grandChildNode);
                }
            }
            $parentElement->removeChild($childElement);
            return;
        }
        if (!in_array($childName, static::ALLOWED_ELEMENTS, true)
            || ($childName === 'style' && !static::isSafeStyleText((string)$childElement->textContent))
        ) {
            $parentElement->removeChild($childElement);
            return;
        }
        static::cleanElement($childElement);
    }

    /**
     * @param DOMElement $element
     * @param DOMAttr $attribute
     * @return bool
     */
    protected static function isForbiddenAttribute(DOMElement $element, DOMAttr $attribute): bool
    {
        $attributeName = strtolower((string)$attribute->localName);
        $attributeNamespace = $attribute->namespaceURI;
        if (str_starts_with($attributeName, 'on')) {
            return true;
        }
        if ($attributeNamespace === static::XML_NAMESPACE) {
            return !in_array($attributeName, static::ALLOWED_XML_ATTRIBUTES, true);
        }
        if ($attributeNamespace !== null && $attributeNamespace !== static::XLINK_NAMESPACE) {
            return true;
        }
        // a prefix bound to no namespace (`xlink:href` without `xmlns:xlink`): libxml keeps it as a plain attribute
        // named `xlink:href`, an HTML parser (SVG inline in a page) binds it to xlink and follows it
        if (str_contains($attributeName, ':')) {
            return true;
        }
        $attributeValue = (string)$attribute->value;
        if ($attributeName === 'href') {
            return !static::isAllowedReference($element, $attributeValue);
        }
        if ($attributeNamespace === static::XLINK_NAMESPACE) {
            // xlink:title, xlink:show, … carry no reference SVG renderers follow; keep them inert
            return preg_match('/^[a-z]+$/', $attributeName) !== 1 || static::containsScriptOrDataUrl($attributeValue);
        }
        if ($attributeName === 'style') {
            return !static::isSafeStyleText($attributeValue);
        }
        return static::containsScriptOrDataUrl($attributeValue)
            || static::containsStringUrlCssFunction(static::compactLower($attributeValue))
            || !static::usesOnlyLocalUrls(static::compactLower($attributeValue));
    }

    /**
     * @param DOMElement $element
     * @param string $reference
     * @return bool A local "#fragment", or on `<image>` a base64 `data:` URL of an allowed raster format
     */
    protected static function isAllowedReference(DOMElement $element, string $reference): bool
    {
        $trimmedReference = trim($reference);
        if (str_starts_with($trimmedReference, '#')) {
            return true;
        }
        if (strtolower((string)$element->localName) !== 'image' || preg_match(static::RASTER_DATA_URL_PATTERN, $trimmedReference, $dataUrlMatches) !== 1) {
            return false;
        }
        $pictureBytes = base64_decode((string)preg_replace('/\s+/', '', $dataUrlMatches[2]), true);
        if (!is_string($pictureBytes)) {
            return false;
        }
        $detectedFormat = RasterImageDecoder::detectFormat($pictureBytes);
        return in_array($detectedFormat, [RasterImageDecoder::FORMAT_PNG, RasterImageDecoder::FORMAT_JPEG, RasterImageDecoder::FORMAT_GIF, RasterImageDecoder::FORMAT_WEBP], true);
    }

    /**
     * @param string $value
     * @return bool
     */
    protected static function containsScriptOrDataUrl(string $value): bool
    {
        $compactValue = static::compactLower($value);
        return str_contains($compactValue, 'javascript:') || str_contains($compactValue, 'vbscript:') || str_contains($compactValue, 'data:');
    }

    /**
     * @param string $styleText
     * @return bool CSS without `@import`, script URLs, `expression(` and with only local `url(…)`
     */
    protected static function isSafeStyleText(string $styleText): bool
    {
        $compactStyle = static::compactLower($styleText);
        // CSS escapes (\40import, \75rl) would hide the markers below from this check
        if (str_contains($compactStyle, '\\')) {
            return false;
        }
        if (str_contains($compactStyle, '@import') || str_contains($compactStyle, 'expression(') || static::containsScriptOrDataUrl($compactStyle)
            || static::containsStringUrlCssFunction($compactStyle)
        ) {
            return false;
        }
        return static::usesOnlyLocalUrls($compactStyle);
    }

    /**
     * @param string $compactLowerValue
     * @return bool Whether a CSS function of {@see STRING_URL_CSS_FUNCTIONS} is used
     */
    protected static function containsStringUrlCssFunction(string $compactLowerValue): bool
    {
        foreach (static::STRING_URL_CSS_FUNCTIONS as $stringUrlCssFunction) {
            if (str_contains($compactLowerValue, $stringUrlCssFunction)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param string $compactLowerValue
     * @return bool Whether every url(…) points to a local "#fragment"
     */
    protected static function usesOnlyLocalUrls(string $compactLowerValue): bool
    {
        if (!str_contains($compactLowerValue, 'url(')) {
            return true;
        }
        preg_match_all('/url\(([\'"]?)([^\'")]*)\1\)/', $compactLowerValue, $urlMatches);
        if (count($urlMatches[2]) !== substr_count($compactLowerValue, 'url(')) {
            return false;
        }
        foreach ($urlMatches[2] as $urlTarget) {
            if (!str_starts_with($urlTarget, '#')) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param string $value
     * @return string lower case without whitespace and control characters
     */
    protected static function compactLower(string $value): string
    {
        return strtolower((string)preg_replace('/[\s\x00-\x1F]+/', '', $value));
    }
}
