<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Untrusted;

use DOMDocument;
use SimpleXMLElement;
use XMLReader;

/**
 * Parses XML and HTML from outside: no network, no DTD load, no entity substitution, no `PARSEHUGE`, a size cap, and
 * a document with a DOCTYPE is refused (no internal entities, no billion laughs). libxml errors never reach the output
 * and are never collected: a parse runs with libxml's internal error list switched off and its reports suppressed
 * (a list of every error of a broken document grew without bound: 2 MB of `&` exhausted 128 MB), and the caller's
 * error handling is restored afterwards.
 */
class SafeXml
{
    /** @var int Largest document parsed (bytes) */
    public const int DEFAULT_MAX_BYTES = 10485760;

    /** @var int libxml flags of every parse: no network; nothing that loads a DTD or substitutes entities is set */
    public const int LIBXML_FLAGS = LIBXML_NONET | LIBXML_NOCDATA;

    /** @var int libxml flags that suppress the parser's error and warning reports */
    public const int LIBXML_SILENT_FLAGS = LIBXML_NOERROR | LIBXML_NOWARNING;

    /**
     * @var int libxml's `HTML_PARSE_IGNORE_ENC`: the HTML parser ignores every charset the document declares (a
     *          `<meta charset>`, also one written with entities) and reads the bytes as the UTF-8 the caller gives
     */
    public const int HTML_PARSE_IGNORE_ENCODING = 2097152;

    /**
     * @param string $xml
     * @param int $maxBytes
     * @return DOMDocument
     * @throws UntrustedContentException too large, a DOCTYPE, or not well-formed
     */
    public static function loadXml(string $xml, int $maxBytes = self::DEFAULT_MAX_BYTES): DOMDocument
    {
        static::assertParsable($xml, $maxBytes);
        $domDocument = new DOMDocument();
        $loaded = static::runWithoutCollectingErrors(
            static fn(): bool => $domDocument->loadXML($xml, static::LIBXML_FLAGS | static::LIBXML_SILENT_FLAGS)
        );
        if (!$loaded || $domDocument->doctype !== null) {
            throw new UntrustedContentException('The XML document is not well-formed or declares a DOCTYPE.');
        }
        return $domDocument;
    }

    /**
     * @param string $xml
     * @param int $maxBytes
     * @return SimpleXMLElement
     * @throws UntrustedContentException
     */
    public static function loadSimpleXml(string $xml, int $maxBytes = self::DEFAULT_MAX_BYTES): SimpleXMLElement
    {
        $simpleXmlElement = simplexml_import_dom(static::loadXml($xml, $maxBytes));
        if (!$simpleXmlElement instanceof SimpleXMLElement) {
            throw new UntrustedContentException('The XML document has no root element.');
        }
        return $simpleXmlElement;
    }

    /**
     * Parses HTML (tolerant, as a browser would) without network and without implied DOCTYPE handling. Scripts in it
     * stay inert text nodes: nothing here runs them. The caller passes UTF-8: a charset the document declares is
     * ignored (a `<meta charset>` cannot make the parser decode the bytes as UTF-7), so foreign bytes in another
     * encoding are converted first ({@see HtmlMarkdownConverter::convertToUtf8()}); invalid UTF-8 sequences are
     * replaced by U+FFFD before the parse (`mb_scrub()`), so the parser never falls back to Latin-1.
     * @param string $html
     * @param int $maxBytes
     * @return DOMDocument
     * @throws UntrustedContentException too large
     */
    public static function loadHtml(string $html, int $maxBytes = self::DEFAULT_MAX_BYTES): DOMDocument
    {
        if (strlen($html) > $maxBytes) {
            throw new UntrustedContentException(sprintf('The HTML document is larger than %d bytes.', $maxBytes));
        }
        // mb_scrub() writes the substitute character, `?` by default: U+FFFD while it runs, the caller's setting after
        $previousSubstituteCharacter = mb_substitute_character();
        mb_substitute_character(0xFFFD);
        try {
            $html = mb_scrub($html, 'UTF-8');
        } finally {
            mb_substitute_character($previousSubstituteCharacter);
        }
        $domDocument = new DOMDocument();
        static::runWithoutCollectingErrors(
            static fn(): bool => $domDocument->loadHTML(
                '<?xml encoding="UTF-8">' . $html,
                static::LIBXML_FLAGS | static::LIBXML_SILENT_FLAGS | static::HTML_PARSE_IGNORE_ENCODING
            )
        );
        return $domDocument;
    }

    /**
     * A pull reader over a document from outside, with the same flags.
     * @param string $xml
     * @param int $maxBytes
     * @return XMLReader
     * @throws UntrustedContentException
     */
    public static function createReader(string $xml, int $maxBytes = self::DEFAULT_MAX_BYTES): XMLReader
    {
        // read it with {@see readNextNode()}: the byte check of assertParsable() sees no DOCTYPE written in UTF-16
        static::assertParsable($xml, $maxBytes);
        $xmlReader = XMLReader::XML($xml, null, static::LIBXML_FLAGS);
        if (!$xmlReader instanceof XMLReader) {
            throw new UntrustedContentException('The XML document cannot be read.');
        }
        $xmlReader->setParserProperty(XMLReader::LOADDTD, false);
        $xmlReader->setParserProperty(XMLReader::SUBST_ENTITIES, false);
        return $xmlReader;
    }

    /**
     * Moves a reader of {@see createReader()} to its next node; a DOCTYPE node is refused whatever the document's
     * encoding (the byte check before the parse sees only ASCII-compatible text: a DOCTYPE written in UTF-16 or EBCDIC
     * passes it). Every caller of a reader over foreign bytes reads through this method instead of `read()`.
     *
     * @return bool false at the end of the document or where it stops being well-formed
     * @throws UntrustedContentException the document declares a DOCTYPE
     */
    public static function readNextNode(XMLReader $xmlReader): bool
    {
        if (!$xmlReader->read()) {
            return false;
        }
        if ($xmlReader->nodeType === XMLReader::DOC_TYPE) {
            throw new UntrustedContentException('An XML document from outside must not declare a DOCTYPE or entities.');
        }
        return true;
    }

    /**
     * Runs a parse with libxml's internal error list switched off (nothing is collected, whatever the document holds)
     * and a PHP error handler that drops what libxml would still report; both are restored afterwards. Errors a
     * caller collected before are discarded (switching the list off empties it, as `libxml_clear_errors()` did).
     *
     * @param callable(): bool $parse
     * @return bool what the parse answered
     */
    protected static function runWithoutCollectingErrors(callable $parse): bool
    {
        $previousErrorHandling = libxml_use_internal_errors(false);
        set_error_handler(static fn(): bool => true, E_WARNING | E_NOTICE | E_DEPRECATED);
        try {
            return (bool)$parse();
        } finally {
            restore_error_handler();
            libxml_use_internal_errors($previousErrorHandling);
        }
    }

    /**
     * @param string $xml
     * @param int $maxBytes
     * @return void
     * @throws UntrustedContentException
     */
    protected static function assertParsable(string $xml, int $maxBytes): void
    {
        if ($xml === '') {
            throw new UntrustedContentException('The XML document is empty.');
        }
        if (strlen($xml) > $maxBytes) {
            throw new UntrustedContentException(sprintf('The XML document is larger than %d bytes.', $maxBytes));
        }
        if (preg_match('/<!DOCTYPE/i', $xml) === 1 || preg_match('/<!ENTITY/i', $xml) === 1) {
            throw new UntrustedContentException('An XML document from outside must not declare a DOCTYPE or entities.');
        }
    }
}
