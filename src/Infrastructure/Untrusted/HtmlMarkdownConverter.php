<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Untrusted;

use DDD\Infrastructure\Http\UrlReferenceResolver;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;

/**
 * A foreign HTML page as markdown for a model: the main content (`main`, `[role=main]` or `article` when it carries
 * text, else `body`), the title, headings, paragraphs, lists, tables, quotes, preformatted text and links with absolute
 * http(s) targets only. Scripts, styles, navigation, footers, forms, frames, pictures and hidden elements are dropped.
 *
 * The markdown is safe by construction, not by repair: the page's text (inline code included) is always escaped text
 * ({@see self::escapeMarkdownText()}), the only markup is the converter's own (emphasis, links with an encoded http(s)
 * target, headings, list and quote markers, tables, fences), and every block stands on its own lines with a blank line
 * before and after it. A `<pre>` is a backtick fence longer than any backtick run inside it, so nothing of the page can
 * open or close a construct.
 *
 * The HTML is parsed only through {@see SafeXml::loadHtml()} (no network, no DTD, no entity expansion); nothing of it
 * is executed or followed. Caps: the HTML bytes and tags before parsing, the nesting depth walked (deeper content
 * becomes plain text), the quote and list levels written, the markdown's length — enforced while the markdown is built
 * ({@see HtmlMarkdownOutputBudget}), not only at the end — and the rows and columns of a table. No regular expression
 * runs over the whole markdown: the work is linear in the input.
 */
class HtmlMarkdownConverter
{
    /** @var int HTML bytes parsed at most; longer HTML is cut first */
    public const int DEFAULT_MAX_HTML_BYTES = 2097152;

    /**
     * @var int Tags (every `<`) of the HTML parsed at most; the HTML is cut before the next one. The parser's memory
     *          grows with its nodes, outside PHP's memory limit: this, MAX_HTML_ATTRIBUTES and the byte cap bound it
     */
    public const int MAX_HTML_TAGS = 100000;

    /** @var int Attributes of all tags parsed at most; the HTML is cut before the tag that would pass it */
    public const int MAX_HTML_ATTRIBUTES = 200000;

    /**
     * @var int Attributes of one tag at most; the HTML is cut before a tag with more. The parser compares every
     *          attribute of a tag with the ones before it: a tag of many attributes costs quadratic time
     */
    public const int MAX_TAG_ATTRIBUTES = 256;

    /** @var int Characters of markdown at most; longer markdown is cut */
    public const int DEFAULT_MAX_MARKDOWN_CHARACTERS = 100000;

    /** @var int Element depth walked; the text of deeper elements is kept as plain text */
    public const int MAX_NESTING_DEPTH = 64;

    /** @var int Quote and list levels written; the content of deeper ones is written as plain blocks */
    public const int MAX_CONTAINER_DEPTH = 8;

    /** @var int Characters of the title at most (before escaping) */
    public const int MAX_TITLE_CHARACTERS = 300;

    /** @var int Characters a main region needs to stand for the page instead of the body */
    public const int MAIN_REGION_MIN_CHARACTERS = 200;

    /** @var int Leading bytes searched for a `<meta charset>` when the caller knows no charset */
    public const int CHARSET_PRESCAN_BYTES = 1024;

    /**
     * @var string A charset a `<meta>` declares (`charset="…"` or the `http-equiv` Content-Type form); group 2 = the
     *             name. The attribute run is bounded, so the pattern never scans the rest of a page
     */
    public const string META_CHARSET_PATTERN = '/(<meta\s[^>]{0,1024}?charset\s*=\s*["\']?\s*)([a-z0-9][a-z0-9._:+-]{0,39})/i';

    /**
     * @var string[] Text encodings read (lower-case label => mbstring name); any other declared charset (UTF-7,
     *               BASE64, HTML-ENTITIES, UUENCODE, Quoted-Printable, UTF-16 declared in an ASCII page, unknown names)
     *               reads as UTF-8. `iso-8859-1` and `latin1` read as Windows-1252, as browsers do
     */
    public const array TEXT_CHARSETS = [
        'utf-8' => 'UTF-8', 'utf8' => 'UTF-8', 'unicode-1-1-utf-8' => 'UTF-8', 'us-ascii' => 'UTF-8', 'ascii' => 'UTF-8',
        'iso-8859-1' => 'Windows-1252', 'iso8859-1' => 'Windows-1252', 'latin1' => 'Windows-1252', 'l1' => 'Windows-1252',
        'windows-1252' => 'Windows-1252', 'cp1252' => 'Windows-1252', 'x-cp1252' => 'Windows-1252',
        'iso-8859-2' => 'ISO-8859-2', 'iso-8859-3' => 'ISO-8859-3', 'iso-8859-4' => 'ISO-8859-4',
        'iso-8859-5' => 'ISO-8859-5', 'iso-8859-6' => 'ISO-8859-6', 'iso-8859-7' => 'ISO-8859-7',
        'iso-8859-8' => 'ISO-8859-8', 'iso-8859-9' => 'Windows-1254', 'iso-8859-10' => 'ISO-8859-10',
        'iso-8859-13' => 'ISO-8859-13', 'iso-8859-14' => 'ISO-8859-14', 'iso-8859-15' => 'ISO-8859-15',
        'iso-8859-16' => 'ISO-8859-16', 'latin2' => 'ISO-8859-2', 'latin9' => 'ISO-8859-15',
        'windows-1251' => 'Windows-1251', 'cp1251' => 'Windows-1251', 'windows-1254' => 'Windows-1254',
        'cp1254' => 'Windows-1254', 'koi8-r' => 'KOI8-R', 'koi8-u' => 'KOI8-U', 'ibm866' => 'CP866', 'cp866' => 'CP866',
        'shift_jis' => 'CP932', 'shift-jis' => 'CP932', 'sjis' => 'CP932', 'x-sjis' => 'CP932', 'ms_kanji' => 'CP932',
        'windows-31j' => 'CP932', 'cp932' => 'CP932', 'euc-jp' => 'eucJP-win', 'iso-2022-jp' => 'ISO-2022-JP',
        'euc-kr' => 'UHC', 'ks_c_5601-1987' => 'UHC', 'windows-949' => 'UHC', 'cp949' => 'UHC',
        'gb2312' => 'CP936', 'gbk' => 'CP936', 'x-gbk' => 'CP936', 'cp936' => 'CP936', 'gb18030' => 'GB18030',
        'big5' => 'CP950', 'big5-hkscs' => 'CP950', 'cp950' => 'CP950',
    ];

    /** @var int Characters of a link target at most; a longer one is left out (the text stays) */
    public const int MAX_LINK_URL_CHARACTERS = 2048;

    /** @var int Columns of a table kept at most; further cells are left out (and the result marked truncated) */
    public const int MAX_TABLE_COLUMNS = 64;

    /** @var int Rows of a table kept at most; further rows are left out (and the result marked truncated) */
    public const int MAX_TABLE_ROWS = 1000;

    /** @var int Candidates per main-region query (`main`, `[role=main]`, `article`) whose text is measured at most */
    public const int MAX_MAIN_REGION_CANDIDATES = 32;

    /** @var int Bytes of a long text collapsed at a time while it is read up to the markdown budget */
    protected const int WHITE_SPACE_COLLAPSE_CHUNK_BYTES = 65536;

    /** @var string A fence line of the converter's markdown (after quote markers, indentation, a list marker); group 2 = the fence */
    protected const string FENCE_LINE_PATTERN = '/^((?:\s|>|-\s|\d{1,9}\.\s)*)(`{3,})$/';

    /**
     * @var string The characters of a link target written as they are; every other byte is percent-encoded, so a target
     *             never holds a space, a backslash, a parenthesis, a pipe, a quote, a backtick, `<`, `>` or a control
     */
    protected const string LINK_TARGET_UNENCODED_CHARACTERS_PATTERN = '/[^A-Za-z0-9\-._~:\/?#\[\]@!$&*+,;=%]/';

    /** @var string[] Elements whose whole subtree is dropped */
    public const array SKIPPED_ELEMENTS = [
        'script', 'style', 'noscript', 'template', 'svg', 'math', 'canvas', 'iframe', 'frame', 'frameset', 'object',
        'embed', 'applet', 'nav', 'footer', 'aside', 'form', 'button', 'select', 'input', 'textarea', 'dialog', 'head',
        'img', 'picture', 'video', 'audio', 'source', 'track', 'map', 'link', 'meta', 'base',
    ];

    /**
     * @var string[] Elements that are part of a line of text; every other element is a block (its content stands on
     *               lines of its own). Inside a line (a link, a heading, a table cell) a block becomes text between spaces
     */
    public const array INLINE_ELEMENTS = [
        'a', 'abbr', 'acronym', 'b', 'bdi', 'bdo', 'big', 'br', 'cite', 'code', 'data', 'del', 'dfn', 'em', 'font', 'i',
        'ins', 'kbd', 'label', 'mark', 'meter', 'nobr', 'output', 'progress', 'q', 'rp', 'rt', 'ruby', 's', 'samp',
        'small', 'span', 'strike', 'strong', 'sub', 'sup', 'time', 'tt', 'u', 'var', 'wbr',
    ];

    /**
     * The main content of foreign HTML as markdown.
     *
     * @param string $html foreign HTML
     * @param string $baseUrl the URL the HTML was read from (relative links resolve against it; not http(s): no links)
     * @param string|null $charset the charset the server declared (`GuardedHttpFetchResult::$charset`); null = a
     *                             `<meta charset>` of the page, else UTF-8 (invalid bytes replaced)
     * @param int $maxHtmlBytes
     * @param int $maxMarkdownCharacters
     * @return HtmlMarkdown
     */
    public static function convertHtmlToMarkdown(
        string $html,
        string $baseUrl,
        ?string $charset = null,
        int $maxHtmlBytes = self::DEFAULT_MAX_HTML_BYTES,
        int $maxMarkdownCharacters = self::DEFAULT_MAX_MARKDOWN_CHARACTERS
    ): HtmlMarkdown {
        $htmlMarkdown = new HtmlMarkdown();
        $htmlMarkdown->baseUrl = $baseUrl;
        if (strlen($html) > $maxHtmlBytes) {
            $html = substr($html, 0, max(0, $maxHtmlBytes));
            $htmlMarkdown->isTruncated = true;
        }
        $tagLimitedLength = static::findLengthWithinMarkupLimits($html);
        if ($tagLimitedLength !== null) {
            $html = substr($html, 0, $tagLimitedLength);
            $htmlMarkdown->isTruncated = true;
        }
        $html = static::convertToUtf8($html, $charset ?? static::findDeclaredCharsetOfHtml($html));
        // the bytes are UTF-8 now: a charset the page declares must not make the parser decode them again
        $html = (string)preg_replace(static::META_CHARSET_PATTERN, '${1}utf-8', $html);
        // a DOCTYPE (with an internal subset) is never needed for the text, and the parser would leave its rest as text
        $html = (string)preg_replace('/^\s*<!DOCTYPE[^\[>]*(\[[^\]]*\])?\s*>/i', '', $html);
        try {
            $domDocument = SafeXml::loadHtml($html, max($maxHtmlBytes, strlen($html)));
        } catch (UntrustedContentException) {
            return $htmlMarkdown;
        }
        $htmlMarkdown->title = static::findTitle($domDocument);
        $linkBaseUrl = static::findLinkBaseUrl($domDocument, $baseUrl);
        $contentRoot = static::findContentRoot($domDocument);
        if ($contentRoot === null) {
            return $htmlMarkdown;
        }
        $htmlMarkdownOutputBudget = new HtmlMarkdownOutputBudget(max(0, $maxMarkdownCharacters));
        $markdownBlocks = static::convertBlockChildren($contentRoot, $linkBaseUrl, 0, 0, $htmlMarkdownOutputBudget);
        static::applyMarkdownCap($htmlMarkdown, static::joinBlocks($markdownBlocks, $htmlMarkdownOutputBudget), $maxMarkdownCharacters);
        if ($htmlMarkdownOutputBudget->isTruncated) {
            $htmlMarkdown->isTruncated = true;
        }
        return $htmlMarkdown;
    }

    /**
     * Foreign plain text (a `text/plain` document) as markdown: every line escaped text, line ends normalised, blank
     * runs collapsed, controls removed. Read line by line up to the markdown budget: the work and memory are bounded by
     * `$maxTextBytes` and `$maxMarkdownCharacters`, not by the text.
     *
     * @param string $text
     * @param string $baseUrl
     * @param string|null $charset the declared charset; null = UTF-8 (invalid bytes replaced)
     * @param int $maxMarkdownCharacters
     * @param int $maxTextBytes bytes of the text read at most; longer text is cut first (and marked truncated)
     * @return HtmlMarkdown
     */
    public static function convertPlainTextToMarkdown(
        string $text,
        string $baseUrl,
        ?string $charset = null,
        int $maxMarkdownCharacters = self::DEFAULT_MAX_MARKDOWN_CHARACTERS,
        int $maxTextBytes = self::DEFAULT_MAX_HTML_BYTES
    ): HtmlMarkdown {
        $htmlMarkdown = new HtmlMarkdown();
        $htmlMarkdown->baseUrl = $baseUrl;
        if (strlen($text) > $maxTextBytes) {
            $text = substr($text, 0, max(0, $maxTextBytes));
            $htmlMarkdown->isTruncated = true;
        }
        $plainText = str_replace(["\r\n", "\r"], "\n", static::convertToUtf8($text, $charset));
        $htmlMarkdownOutputBudget = new HtmlMarkdownOutputBudget(max(0, $maxMarkdownCharacters));
        $markdown = '';
        $isBlankLinePending = false;
        $plainTextLength = strlen($plainText);
        $offset = 0;
        while ($offset < $plainTextLength && !$htmlMarkdownOutputBudget->isExhausted()) {
            $lineEnd = strpos($plainText, "\n", $offset);
            $lineEnd = $lineEnd === false ? $plainTextLength : $lineEnd;
            // no more of a long line is read than the budget can still take
            $line = static::collapseWhiteSpaceUpTo(
                (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', substr($plainText, $offset, $lineEnd - $offset)),
                $htmlMarkdownOutputBudget->findPieceCharacterLimit()
            );
            // a run of line ends is skipped at once
            $lineEndRunLength = strspn($plainText, "\n", $lineEnd);
            $offset = $lineEnd + max(1, $lineEndRunLength);
            $line = trim($line);
            if ($line === '') {
                $isBlankLinePending = $markdown !== '';
                continue;
            }
            $markdownLine = ($markdown === '' ? '' : ($isBlankLinePending ? "\n\n" : "\n")) . static::escapeMarkdownText($line);
            $isBlankLinePending = $lineEndRunLength > 1;
            $htmlMarkdownOutputBudget->chargeMarkdown($markdownLine);
            $markdown .= $markdownLine;
        }
        static::applyMarkdownCap($htmlMarkdown, $markdown, $maxMarkdownCharacters);
        if ($htmlMarkdownOutputBudget->isTruncated) {
            $htmlMarkdown->isTruncated = true;
        }
        return $htmlMarkdown;
    }

    /**
     * An absolute http(s) URL for a link target; null for fragments, `javascript:`, `data:`, `mailto:`, anything not
     * http(s), targets with control characters or white space inside, and over-long targets.
     *
     * @param string $href
     * @param string $baseUrl
     * @return string|null
     */
    public static function resolveHttpUrl(string $href, string $baseUrl): ?string
    {
        // browsers strip leading and trailing C0 controls and spaces, and tabs and newlines anywhere
        $href = (string)preg_replace('/[\t\n\r]/', '', trim($href, "\x00..\x20"));
        if ($href === '' || str_starts_with($href, '#') || strlen($href) > static::MAX_LINK_URL_CHARACTERS
            || preg_match('/[\x00-\x20\x7F]/', $href) === 1
        ) {
            return null;
        }
        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $href) === 1) {
            if (preg_match('#^https?://[^/?\#]#i', $href) !== 1) {
                return null;
            }
        } elseif (!in_array(strtolower((string)parse_url($baseUrl, PHP_URL_SCHEME)), ['http', 'https'], true)
            || (string)parse_url($baseUrl, PHP_URL_HOST) === ''
        ) {
            return null;
        }
        // RFC 3986 5.2: query-only, network-path and dot-segment references resolve as a browser resolves them
        $absoluteUrl = UrlReferenceResolver::resolveReference($baseUrl, $href);
        return $absoluteUrl !== null && preg_match('#^https?://[^/?\#]#i', $absoluteUrl) === 1 ? $absoluteUrl : null;
    }

    /**
     * Literal text as one line of markdown that shows exactly this text: every ASCII punctuation character markdown
     * reads as syntax anywhere in a line (backslash, backtick, `*`, `_`, `[`, `]`, `(`, `)`, `<`, `>`, `!`, `|`, `~`,
     * `&`) is backslash-escaped everywhere, and at the start of the line what would open a block (a heading `#`, a
     * list, setext or thematic `-`, `+`, `=`, an ordered list `1.`). So text never becomes a link, an image, a code
     * span, an autolink, raw HTML, a table, a fence or a quote, however it is split or joined.
     *
     * @param string $text one line of text
     * @return string
     */
    public static function escapeMarkdownText(string $text): string
    {
        return static::escapeMarkdownLineStart(static::escapeInlineText($text));
    }

    /**
     * The charset a page declares in its first CHARSET_PRESCAN_BYTES (`<meta charset="…">` or the `http-equiv`
     * Content-Type form), lower case; null when none.
     *
     * @param string $html
     * @return string|null
     */
    public static function findDeclaredCharsetOfHtml(string $html): ?string
    {
        $prescannedHtml = substr($html, 0, static::CHARSET_PRESCAN_BYTES);
        if (preg_match(static::META_CHARSET_PATTERN, $prescannedHtml, $charsetMatches) !== 1) {
            return null;
        }
        return strtolower($charsetMatches[2]);
    }

    /**
     * Text inside a line: the punctuation markdown reads as syntax anywhere in a line, backslash-escaped.
     */
    protected static function escapeInlineText(string $text): string
    {
        return (string)preg_replace('/[\\\\`*_\[\]()<>!|~&]/', '\\\\$0', $text);
    }

    /**
     * A line whose start would open a block (a heading `#`, a list, setext or thematic `-` `+` `=`, an ordered list
     * `1.`) gets that character escaped; leading white space is kept.
     */
    protected static function escapeMarkdownLineStart(string $line): string
    {
        $indentLength = strspn($line, " \t");
        $firstCharacter = $line[$indentLength] ?? '';
        if ($firstCharacter !== '' && str_contains('#-+=', $firstCharacter)) {
            return substr($line, 0, $indentLength) . '\\' . substr($line, $indentLength);
        }
        if (preg_match('/\d{1,9}(?=[.)])/A', $line, $digitMatches, 0, $indentLength) === 1) {
            $markerEnd = $indentLength + strlen($digitMatches[0]);
            return substr($line, 0, $markerEnd) . '\\' . substr($line, $markerEnd);
        }
        return $line;
    }

    /**
     * The length of the HTML before the first tag that would pass a markup cap: more than MAX_HTML_TAGS `<`, more than
     * MAX_TAG_ATTRIBUTES attributes in one tag, more than MAX_HTML_ATTRIBUTES attributes in all; null when none does.
     * One linear pass that reads tags as the parser does (a quoted value runs to its quote); anything it reads as a tag
     * that the parser does not (inside a script or a comment) only counts against the caps.
     */
    protected static function findLengthWithinMarkupLimits(string $html): ?int
    {
        $htmlLength = strlen($html);
        $offset = 0;
        $tagCount = 0;
        $totalAttributeCount = 0;
        while (($tagStart = strpos($html, '<', $offset)) !== false) {
            if (++$tagCount > static::MAX_HTML_TAGS) {
                return $tagStart;
            }
            $position = $tagStart + 1;
            if ($position >= $htmlLength || !ctype_alpha($html[$position])) {
                $offset = $position;
                continue;
            }
            // the tag name, then its attributes up to the `>` outside a quoted value
            $position += strcspn($html, " \t\n\r\f/>", $position);
            $tagAttributeCount = 0;
            while (true) {
                $position += strspn($html, " \t\n\r\f/", $position);
                if ($position >= $htmlLength || $html[$position] === '>') {
                    break;
                }
                if (++$tagAttributeCount > static::MAX_TAG_ATTRIBUTES || ++$totalAttributeCount > static::MAX_HTML_ATTRIBUTES) {
                    return $tagStart;
                }
                $position += max(1, strcspn($html, " \t\n\r\f/>=", $position));
                $position += strspn($html, " \t\n\r\f", $position);
                if ($position >= $htmlLength || $html[$position] !== '=') {
                    continue;
                }
                $position += 1 + strspn($html, " \t\n\r\f", $position + 1);
                $quote = $html[$position] ?? '';
                if ($quote === '"' || $quote === "'") {
                    $closingQuotePosition = strpos($html, $quote, $position + 1);
                    $position = $closingQuotePosition === false ? $htmlLength : $closingQuotePosition + 1;
                } else {
                    $position += strcspn($html, " \t\n\r\f>", $position);
                }
            }
            $offset = $position;
        }
        return null;
    }

    /**
     * Foreign bytes as valid UTF-8: converted from a text encoding of TEXT_CHARSETS, else read as UTF-8; invalid
     * sequences replaced.
     *
     * @param string $text
     * @param string|null $charset
     * @return string
     */
    protected static function convertToUtf8(string $text, ?string $charset): string
    {
        $encoding = $charset === null ? null : (static::TEXT_CHARSETS[strtolower(trim($charset))] ?? null);
        if ($encoding !== null && $encoding !== 'UTF-8') {
            return mb_scrub(mb_convert_encoding($text, 'UTF-8', $encoding), 'UTF-8');
        }
        return mb_scrub($text, 'UTF-8');
    }

    /**
     * The page's `<title>` as one line of escaped markdown text (like the page's text in the markdown), at most
     * MAX_TITLE_CHARACTERS characters before escaping; null when there is none.
     */
    protected static function findTitle(DOMDocument $domDocument): ?string
    {
        $titleElement = $domDocument->getElementsByTagName('title')->item(0);
        if ($titleElement === null) {
            return null;
        }
        $title = static::collapseInline((string)preg_replace(
            '/[\x00-\x08\x0E-\x1F\x7F]/',
            '',
            mb_substr($titleElement->textContent, 0, 4 * static::MAX_TITLE_CHARACTERS)
        ));
        return $title !== '' ? static::escapeMarkdownText(mb_substr($title, 0, static::MAX_TITLE_CHARACTERS)) : null;
    }

    /**
     * The URL relative links resolve against: an absolute http(s) `<base href>` of the page, else the page's URL.
     */
    protected static function findLinkBaseUrl(DOMDocument $domDocument, string $baseUrl): string
    {
        $baseElement = $domDocument->getElementsByTagName('base')->item(0);
        if (!$baseElement instanceof DOMElement) {
            return $baseUrl;
        }
        return static::resolveHttpUrl($baseElement->getAttribute('href'), $baseUrl) ?? $baseUrl;
    }

    protected static function findContentRoot(DOMDocument $domDocument): ?DOMElement
    {
        $domXPath = new DOMXPath($domDocument);
        foreach (['//main', '//*[@role="main"]', '//article'] as $mainRegionQuery) {
            $mainRegionNodes = $domXPath->query($mainRegionQuery);
            $candidateCount = 0;
            foreach ($mainRegionNodes === false ? [] : $mainRegionNodes as $mainRegionNode) {
                // the text of nested candidates is measured again for each: a cap keeps it linear
                if (++$candidateCount > static::MAX_MAIN_REGION_CANDIDATES) {
                    break;
                }
                if ($mainRegionNode instanceof DOMElement && !static::isInsideHiddenOrSkippedElement($mainRegionNode)
                    && mb_strlen(trim($mainRegionNode->textContent)) >= static::MAIN_REGION_MIN_CHARACTERS
                ) {
                    return $mainRegionNode;
                }
            }
        }
        $bodyElement = $domDocument->getElementsByTagName('body')->item(0);
        if ($bodyElement instanceof DOMElement) {
            return $bodyElement;
        }
        return $domDocument->documentElement;
    }

    protected static function isInsideHiddenOrSkippedElement(DOMElement $domElement): bool
    {
        for ($ancestorNode = $domElement; $ancestorNode instanceof DOMElement; $ancestorNode = $ancestorNode->parentNode) {
            if (static::isSkippedOrHidden($ancestorNode)) {
                return true;
            }
        }
        return false;
    }

    protected static function isSkippedOrHidden(DOMElement $domElement): bool
    {
        return in_array(strtolower($domElement->tagName), static::SKIPPED_ELEMENTS, true) || static::isHidden($domElement);
    }

    /**
     * The blocks the children of an element make: text and inline elements gather into paragraphs, every other
     * element makes blocks of its own.
     *
     * @param DOMNode $parentNode
     * @param string $baseUrl
     * @param int $nestingDepth the element depth of $parentNode
     * @param int $containerDepth the quote and list levels around the blocks
     * @param HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget
     * @return string[] markdown blocks, none empty, none starting or ending with a blank line
     */
    protected static function convertBlockChildren(
        DOMNode $parentNode,
        string $baseUrl,
        int $nestingDepth,
        int $containerDepth,
        HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget
    ): array {
        $markdownBlocks = [];
        $paragraphMarkdown = '';
        foreach ($parentNode->childNodes as $childNode) {
            if ($htmlMarkdownOutputBudget->isExhausted()) {
                break;
            }
            if ($childNode instanceof DOMElement && $nestingDepth + 1 <= static::MAX_NESTING_DEPTH
                && !in_array(strtolower($childNode->tagName), static::INLINE_ELEMENTS, true)
            ) {
                if (static::isSkippedOrHidden($childNode)) {
                    continue;
                }
                $markdownBlocks = static::addParagraphBlock($markdownBlocks, $paragraphMarkdown, $htmlMarkdownOutputBudget);
                $paragraphMarkdown = '';
                array_push(
                    $markdownBlocks,
                    ...static::convertBlockElement($childNode, $baseUrl, $nestingDepth + 1, $containerDepth, $htmlMarkdownOutputBudget)
                );
                continue;
            }
            $paragraphMarkdown = static::appendInlineMarkdown(
                $paragraphMarkdown,
                static::convertInlineNode($childNode, $baseUrl, $nestingDepth + 1, true, false, $htmlMarkdownOutputBudget),
                $htmlMarkdownOutputBudget
            );
        }
        return static::addParagraphBlock($markdownBlocks, $paragraphMarkdown, $htmlMarkdownOutputBudget);
    }

    /**
     * The blocks of one block element (a heading, a rule, preformatted text, a table, a quote, a list, or a container
     * whose children make the blocks).
     *
     * @param DOMElement $blockElement
     * @param string $baseUrl
     * @param int $nestingDepth
     * @param int $containerDepth
     * @param HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget
     * @return string[]
     */
    protected static function convertBlockElement(
        DOMElement $blockElement,
        string $baseUrl,
        int $nestingDepth,
        int $containerDepth,
        HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget
    ): array {
        $tagName = strtolower($blockElement->tagName);
        switch ($tagName) {
            case 'h1':
            case 'h2':
            case 'h3':
            case 'h4':
            case 'h5':
            case 'h6':
                $headingText = static::escapeMarkdownLineStart(static::collapseInline(
                    static::convertInlineChildren($blockElement, $baseUrl, $nestingDepth, false, false, $htmlMarkdownOutputBudget)
                ));
                if ($headingText === '') {
                    return [];
                }
                $headingLevel = (int)substr($tagName, 1);
                $htmlMarkdownOutputBudget->chargeCharacters($headingLevel + 2);
                return [str_repeat('#', $headingLevel) . ' ' . $headingText];
            case 'hr':
                // markup without text is charged too: a page of empty rules ends at the cap like any other
                $htmlMarkdownOutputBudget->chargeCharacters(3);
                return ['***'];
            case 'pre':
                return static::convertPreformatted($blockElement, $htmlMarkdownOutputBudget);
            case 'table':
                return static::convertTable($blockElement, $baseUrl, $nestingDepth, $htmlMarkdownOutputBudget);
            case 'blockquote':
                if ($containerDepth >= static::MAX_CONTAINER_DEPTH) {
                    return static::convertBlockChildren($blockElement, $baseUrl, $nestingDepth, $containerDepth, $htmlMarkdownOutputBudget);
                }
                $quotedBlocks = static::convertBlockChildren($blockElement, $baseUrl, $nestingDepth, $containerDepth + 1, $htmlMarkdownOutputBudget);
                if ($quotedBlocks === []) {
                    return [];
                }
                return [static::prefixLines(static::joinBlocks($quotedBlocks, $htmlMarkdownOutputBudget), '> ', '> ', '>', $htmlMarkdownOutputBudget)];
            case 'ul':
            case 'ol':
                if ($containerDepth >= static::MAX_CONTAINER_DEPTH) {
                    return static::convertBlockChildren($blockElement, $baseUrl, $nestingDepth, $containerDepth, $htmlMarkdownOutputBudget);
                }
                return static::convertList($blockElement, $baseUrl, $nestingDepth, $containerDepth, $tagName === 'ol', $htmlMarkdownOutputBudget);
            default:
                return static::convertBlockChildren($blockElement, $baseUrl, $nestingDepth, $containerDepth, $htmlMarkdownOutputBudget);
        }
    }

    /**
     * The inline markdown of the children of an element: escaped text and the converter's own emphasis and links.
     *
     * @param DOMNode $parentNode
     * @param string $baseUrl
     * @param int $nestingDepth the element depth of $parentNode
     * @param bool $allowsLineBreaks a `<br>` breaks the line (a paragraph); else it is a space (a link, a heading, a cell)
     * @param bool $isInsideLink a link inside is written as its text
     * @param HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget
     * @return string
     */
    protected static function convertInlineChildren(
        DOMNode $parentNode,
        string $baseUrl,
        int $nestingDepth,
        bool $allowsLineBreaks,
        bool $isInsideLink,
        HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget
    ): string {
        $inlineMarkdown = '';
        foreach ($parentNode->childNodes as $childNode) {
            if ($htmlMarkdownOutputBudget->isExhausted()) {
                break;
            }
            $inlineMarkdown = static::appendInlineMarkdown(
                $inlineMarkdown,
                static::convertInlineNode($childNode, $baseUrl, $nestingDepth + 1, $allowsLineBreaks, $isInsideLink, $htmlMarkdownOutputBudget),
                $htmlMarkdownOutputBudget
            );
        }
        return $inlineMarkdown;
    }

    /**
     * One node inside a line: text is escaped, `<b>` / `<strong>` and `<i>` / `<em>` become emphasis, `<a>` a link
     * with an http(s) target, `<br>` a line break or a space; code is text like any other, and a block inside a line
     * becomes its text between spaces.
     *
     * @param DOMNode $domNode
     * @param string $baseUrl
     * @param int $nestingDepth the element depth of $domNode
     * @param bool $allowsLineBreaks
     * @param bool $isInsideLink
     * @param HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget
     * @return string
     */
    protected static function convertInlineNode(
        DOMNode $domNode,
        string $baseUrl,
        int $nestingDepth,
        bool $allowsLineBreaks,
        bool $isInsideLink,
        HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget
    ): string {
        if ($domNode instanceof DOMText) {
            // no more of a long text is read than the budget can still take
            $text = static::collapseWhiteSpaceUpTo($domNode->data, $htmlMarkdownOutputBudget->findPieceCharacterLimit());
            if (trim($text) === '') {
                // white space between tags: one space at most, charged when it is appended
                return $text === '' ? '' : ' ';
            }
            // the page's text stays text: no link, image, code span, raw HTML or block of markdown comes out of it
            $escapedText = static::escapeInlineText($text);
            $htmlMarkdownOutputBudget->chargeMarkdown($escapedText);
            return $escapedText;
        }
        if (!$domNode instanceof DOMElement || static::isSkippedOrHidden($domNode)) {
            return '';
        }
        if ($nestingDepth > static::MAX_NESTING_DEPTH) {
            $deepText = static::escapeInlineText(static::collapseInline(
                static::findVisibleText($domNode, $htmlMarkdownOutputBudget->findPieceCharacterLimit(), true)
            ));
            if ($deepText === '') {
                return '';
            }
            $htmlMarkdownOutputBudget->chargeCharacters(mb_strlen($deepText) + 2);
            return ' ' . $deepText . ' ';
        }
        $tagName = strtolower($domNode->tagName);
        switch ($tagName) {
            case 'br':
                $htmlMarkdownOutputBudget->chargeCharacters(1);
                return $allowsLineBreaks ? "\n" : ' ';
            case 'a':
                if (!$isInsideLink) {
                    return static::convertLink($domNode, $baseUrl, $nestingDepth, $htmlMarkdownOutputBudget);
                }
                return static::convertInlineChildren($domNode, $baseUrl, $nestingDepth, false, true, $htmlMarkdownOutputBudget);
            case 'strong':
            case 'b':
                return static::wrapInline(
                    static::convertInlineChildren($domNode, $baseUrl, $nestingDepth, false, $isInsideLink, $htmlMarkdownOutputBudget),
                    '**',
                    $htmlMarkdownOutputBudget
                );
            case 'em':
            case 'i':
                return static::wrapInline(
                    static::convertInlineChildren($domNode, $baseUrl, $nestingDepth, false, $isInsideLink, $htmlMarkdownOutputBudget),
                    '*',
                    $htmlMarkdownOutputBudget
                );
            default:
                $childrenMarkdown = static::convertInlineChildren($domNode, $baseUrl, $nestingDepth, $allowsLineBreaks, $isInsideLink, $htmlMarkdownOutputBudget);
                if (in_array($tagName, static::INLINE_ELEMENTS, true)) {
                    return $childrenMarkdown;
                }
                // a block inside a line (a `<div>` in a link, a `<pre>` in a `<span>`): its text between spaces
                if (trim($childrenMarkdown) === '') {
                    return '';
                }
                $htmlMarkdownOutputBudget->chargeCharacters(2);
                return ' ' . $childrenMarkdown . ' ';
        }
    }

    /**
     * Inline markdown with a piece appended: a piece of white space only becomes one space, and only after text (so
     * the white space between tags never piles up); every other piece was charged when it was made.
     */
    protected static function appendInlineMarkdown(string $inlineMarkdown, string $piece, HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget): string
    {
        if ($piece === '') {
            return $inlineMarkdown;
        }
        if (trim($piece, ' ') === '') {
            if ($inlineMarkdown === '' || str_ends_with($inlineMarkdown, ' ') || str_ends_with($inlineMarkdown, "\n")) {
                return $inlineMarkdown;
            }
            $htmlMarkdownOutputBudget->chargeCharacters(1);
            return $inlineMarkdown . ' ';
        }
        return $inlineMarkdown . $piece;
    }

    /**
     * The blocks with the paragraph of the gathered inline markdown appended (when it holds text): every line trimmed,
     * its start escaped where it would open a block, blank runs collapsed.
     *
     * @param string[] $markdownBlocks
     * @param string $paragraphMarkdown
     * @param HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget
     * @return string[]
     */
    protected static function addParagraphBlock(array $markdownBlocks, string $paragraphMarkdown, HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget): array
    {
        if (trim($paragraphMarkdown) === '') {
            return $markdownBlocks;
        }
        $paragraphLines = [];
        foreach (explode("\n", $paragraphMarkdown) as $paragraphLine) {
            $paragraphLine = trim((string)preg_replace('/ {2,}/', ' ', $paragraphLine));
            if ($paragraphLine === '') {
                if ($paragraphLines !== [] && end($paragraphLines) !== '') {
                    $paragraphLines[] = '';
                }
                continue;
            }
            $escapedLine = static::escapeMarkdownLineStart($paragraphLine);
            $htmlMarkdownOutputBudget->chargeCharacters(strlen($escapedLine) - strlen($paragraphLine));
            $paragraphLines[] = $escapedLine;
        }
        if (end($paragraphLines) === '') {
            array_pop($paragraphLines);
        }
        $markdownBlocks[] = implode("\n", $paragraphLines);
        return $markdownBlocks;
    }

    /**
     * Blocks as markdown: a blank line between any two, so no block runs into the next (a table never takes the next
     * line as a row, a fence always starts and ends on a line of its own).
     *
     * @param string[] $markdownBlocks
     * @param HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget
     * @return string
     */
    protected static function joinBlocks(array $markdownBlocks, HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget): string
    {
        if ($markdownBlocks === []) {
            return '';
        }
        $htmlMarkdownOutputBudget->chargeCharacters(2 * (count($markdownBlocks) - 1));
        return implode("\n\n", $markdownBlocks);
    }

    /**
     * Markdown inside a container: the first line after its marker, every further line after the container's
     * indentation or marker (an empty line gets $emptyLinePrefix), so every line, fenced code included, stays inside.
     *
     * @param string $markdown
     * @param string $firstLinePrefix
     * @param string $linePrefix
     * @param string $emptyLinePrefix
     * @param HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget
     * @return string
     */
    protected static function prefixLines(
        string $markdown,
        string $firstLinePrefix,
        string $linePrefix,
        string $emptyLinePrefix,
        HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget
    ): string {
        $markdownLines = explode("\n", $markdown);
        $prefixedLines = [];
        $prefixCharacterCount = 0;
        foreach ($markdownLines as $lineIndex => $markdownLine) {
            $prefix = $lineIndex === 0 ? $firstLinePrefix : ($markdownLine === '' ? $emptyLinePrefix : $linePrefix);
            $prefixCharacterCount += strlen($prefix);
            $prefixedLines[] = $prefix . $markdownLine;
        }
        $htmlMarkdownOutputBudget->chargeCharacters($prefixCharacterCount);
        return implode("\n", $prefixedLines);
    }

    /**
     * Preformatted text as a fenced block: a backtick fence longer than any backtick run inside (at least three), on
     * lines of its own; line ends normalised, controls removed. Nothing inside can close it.
     *
     * @param DOMElement $preElement
     * @param HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget
     * @return string[]
     */
    protected static function convertPreformatted(DOMElement $preElement, HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget): array
    {
        $preformattedText = static::findVisibleText($preElement, $htmlMarkdownOutputBudget->findPieceCharacterLimit(), false);
        $preformattedText = (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', str_replace(["\r\n", "\r"], "\n", $preformattedText));
        $preformattedText = rtrim(ltrim($preformattedText, "\n"));
        if (trim($preformattedText) === '') {
            return [];
        }
        preg_match_all('/`+/', $preformattedText, $backtickRunMatches);
        $longestBacktickRun = max([0, ...array_map('strlen', $backtickRunMatches[0])]);
        $fence = str_repeat('`', max(3, $longestBacktickRun + 1));
        $htmlMarkdownOutputBudget->chargeCharacters(mb_strlen($preformattedText) + 2 * strlen($fence) + 2);
        return [$fence . "\n" . $preformattedText . "\n" . $fence];
    }

    protected static function convertLink(
        DOMElement $linkElement,
        string $baseUrl,
        int $nestingDepth,
        HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget
    ): string {
        $linkText = static::collapseInline(static::convertInlineChildren($linkElement, $baseUrl, $nestingDepth, false, true, $htmlMarkdownOutputBudget));
        if ($linkText === '') {
            return '';
        }
        $absoluteUrl = static::resolveHttpUrl($linkElement->getAttribute('href'), $baseUrl);
        if ($absoluteUrl === null) {
            // the text alone, escaped like all text: nothing of it can join a neighbour into a construct
            return $linkText;
        }
        $linkTarget = static::encodeLinkTarget($absoluteUrl);
        // a link that no longer fits keeps its text: the markdown cap would otherwise cut it off with its text
        $linkFits = !$htmlMarkdownOutputBudget->isExhausted() && $htmlMarkdownOutputBudget->remainingCharacters >= strlen($linkTarget) + 4;
        // a short relative href becomes a long absolute target: the target is charged, not the href
        $htmlMarkdownOutputBudget->chargeCharacters(strlen($linkTarget) + 4);
        if (!$linkFits) {
            return $linkText;
        }
        // the link text is converted markdown whose text is escaped already: no `]` of the page closes the link early
        return '[' . $linkText . '](' . $linkTarget . ')';
    }

    /**
     * An absolute http(s) URL as a link target: every byte outside the unreserved and reserved URL characters is
     * percent-encoded (white space, controls, `\`, `(`, `)`, `<`, `>`, `|`, quotes, backticks, braces, non-ASCII), so
     * the target can neither end the link early, run into what follows, nor split a table row.
     *
     * @param string $absoluteUrl
     * @return string
     */
    protected static function encodeLinkTarget(string $absoluteUrl): string
    {
        return (string)preg_replace_callback(
            static::LINK_TARGET_UNENCODED_CHARACTERS_PATTERN,
            static fn(array $characterMatches): string => sprintf('%%%02X', ord($characterMatches[0])),
            $absoluteUrl
        );
    }

    /**
     * The items of a list: each item's blocks after its marker (`-` or `1.`), its further lines indented to the
     * item's content; items of one line each stand on consecutive lines, else a blank line separates them.
     *
     * @param DOMElement $listElement
     * @param string $baseUrl
     * @param int $nestingDepth
     * @param int $containerDepth
     * @param bool $isOrdered
     * @param HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget
     * @return string[]
     */
    protected static function convertList(
        DOMElement $listElement,
        string $baseUrl,
        int $nestingDepth,
        int $containerDepth,
        bool $isOrdered,
        HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget
    ): array {
        $itemMarkdowns = [];
        $isTight = true;
        foreach ($listElement->childNodes as $childNode) {
            if ($htmlMarkdownOutputBudget->isExhausted()) {
                break;
            }
            if (!$childNode instanceof DOMElement || static::isSkippedOrHidden($childNode)) {
                continue;
            }
            // an element other than `li` (a list nested without its item) is an item of its own
            $itemBlocks = strtolower($childNode->tagName) === 'li' || $nestingDepth + 1 > static::MAX_NESTING_DEPTH
                ? static::convertBlockChildren($childNode, $baseUrl, $nestingDepth + 1, $containerDepth + 1, $htmlMarkdownOutputBudget)
                : static::convertBlockElement($childNode, $baseUrl, $nestingDepth + 1, $containerDepth + 1, $htmlMarkdownOutputBudget);
            if ($itemBlocks === []) {
                continue;
            }
            $itemMarker = $isOrdered ? (count($itemMarkdowns) + 1) . '.' : '-';
            $itemMarkdown = static::joinBlocks($itemBlocks, $htmlMarkdownOutputBudget);
            if (str_contains($itemMarkdown, "\n")) {
                $isTight = false;
            }
            $itemMarkdowns[] = static::prefixLines($itemMarkdown, $itemMarker . ' ', str_repeat(' ', strlen($itemMarker) + 1), '', $htmlMarkdownOutputBudget);
        }
        if ($itemMarkdowns === []) {
            return [];
        }
        $itemSeparator = $isTight ? "\n" : "\n\n";
        $htmlMarkdownOutputBudget->chargeCharacters(strlen($itemSeparator) * (count($itemMarkdowns) - 1));
        return [implode($itemSeparator, $itemMarkdowns)];
    }

    /**
     * A table: its rows (not those of a nested table, whose text stays in its cell), every cell one line of inline
     * markdown whose `|` is escaped; at most MAX_TABLE_ROWS rows and MAX_TABLE_COLUMNS columns, padded to the widest row.
     *
     * @param DOMElement $tableElement
     * @param string $baseUrl
     * @param int $nestingDepth
     * @param HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget
     * @return string[]
     */
    protected static function convertTable(DOMElement $tableElement, string $baseUrl, int $nestingDepth, HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget): array
    {
        $tableRows = [];
        $domXPath = new DOMXPath($tableElement->ownerDocument);
        // the rows of this table, not of a table nested in one of its cells
        $rowNodes = $domXPath->query('./tr | ./thead/tr | ./tbody/tr | ./tfoot/tr', $tableElement);
        foreach ($rowNodes === false ? [] : $rowNodes as $rowNode) {
            if ($htmlMarkdownOutputBudget->isExhausted()) {
                break;
            }
            if (!$rowNode instanceof DOMElement || static::isHidden($rowNode)) {
                continue;
            }
            if (count($tableRows) >= static::MAX_TABLE_ROWS) {
                $htmlMarkdownOutputBudget->isTruncated = true;
                break;
            }
            $cellTexts = [];
            foreach ($rowNode->childNodes as $cellNode) {
                if (!$cellNode instanceof DOMElement || !in_array(strtolower($cellNode->tagName), ['td', 'th'], true)) {
                    continue;
                }
                if (count($cellTexts) >= static::MAX_TABLE_COLUMNS || $htmlMarkdownOutputBudget->isExhausted()) {
                    $htmlMarkdownOutputBudget->isTruncated = true;
                    break;
                }
                $cellTexts[] = static::isHidden($cellNode)
                    ? ''
                    : static::collapseInline(static::convertInlineChildren($cellNode, $baseUrl, $nestingDepth + 2, false, false, $htmlMarkdownOutputBudget));
            }
            if ($cellTexts !== [] && implode('', $cellTexts) !== '') {
                $tableRows[] = $cellTexts;
            }
        }
        if ($tableRows === []) {
            return [];
        }
        // at most MAX_TABLE_COLUMNS: the padding of a row is bounded before it is built, and charged line by line
        $columnCount = max(array_map('count', $tableRows));
        $tableLines = [];
        foreach ($tableRows as $rowIndex => $cellTexts) {
            $paddedCellCount = $columnCount - count($cellTexts);
            $htmlMarkdownOutputBudget->chargeCharacters(3 * $columnCount + 2 + 3 * $paddedCellCount + ($rowIndex === 0 ? 6 * $columnCount + 2 : 0));
            if ($rowIndex > 0 && $htmlMarkdownOutputBudget->isExhausted()) {
                break;
            }
            $tableLines[] = '| ' . implode(' | ', array_pad($cellTexts, $columnCount, '')) . ' |';
            if ($rowIndex === 0) {
                $tableLines[] = '|' . str_repeat(' --- |', $columnCount);
            }
        }
        return [implode("\n", $tableLines)];
    }

    /**
     * Hidden for a reader: the `hidden` attribute, `aria-hidden="true"`, an inline `display:none` or
     * `visibility:hidden`.
     */
    protected static function isHidden(DOMElement $domElement): bool
    {
        if ($domElement->hasAttribute('hidden') || strtolower(trim($domElement->getAttribute('aria-hidden'))) === 'true') {
            return true;
        }
        $style = strtolower((string)preg_replace('/\s+/', '', $domElement->getAttribute('style')));
        return str_contains($style, 'display:none') || str_contains($style, 'visibility:hidden');
    }

    /**
     * The text of an element without the text of skipped or hidden descendants (walked without recursion: a deeply
     * nested subtree costs no stack), at most $maxCharacters characters of it: the walk stops there.
     *
     * @param DOMElement $domElement
     * @param int $maxCharacters
     * @param bool $collapsesWhiteSpace white space runs become one space while reading (deep text), so white space
     *                                  cannot use up the characters read
     * @return string
     */
    protected static function findVisibleText(DOMElement $domElement, int $maxCharacters, bool $collapsesWhiteSpace): string
    {
        $visibleText = '';
        $visibleCharacterCount = 0;
        // walked by sibling and parent pointers: neither a deep nor a wide subtree costs stack or a list of its nodes
        $currentNode = $domElement->firstChild;
        while ($currentNode !== null && $visibleCharacterCount < $maxCharacters) {
            if ($currentNode instanceof DOMText) {
                $remainingCharacterCount = $maxCharacters - $visibleCharacterCount;
                $textPiece = $collapsesWhiteSpace
                    ? static::collapseWhiteSpaceUpTo($currentNode->data, $remainingCharacterCount)
                    : mb_substr($currentNode->data, 0, $remainingCharacterCount);
                $visibleText .= $textPiece;
                $visibleCharacterCount += mb_strlen($textPiece);
            } elseif ($currentNode instanceof DOMElement && $currentNode->firstChild !== null && !static::isSkippedOrHidden($currentNode)) {
                $currentNode = $currentNode->firstChild;
                continue;
            }
            while ($currentNode !== null && $currentNode !== $domElement && $currentNode->nextSibling === null) {
                $currentNode = $currentNode->parentNode;
            }
            $currentNode = $currentNode === null || $currentNode === $domElement ? null : $currentNode->nextSibling;
        }
        return $visibleText;
    }

    protected static function applyMarkdownCap(HtmlMarkdown $htmlMarkdown, string $markdown, int $maxMarkdownCharacters): void
    {
        if (mb_strlen($markdown) > $maxMarkdownCharacters) {
            $markdown = static::truncateMarkdownAtBalancedBoundary($markdown, max(0, $maxMarkdownCharacters));
            $htmlMarkdown->isTruncated = true;
        }
        $htmlMarkdown->markdown = $markdown;
    }

    /**
     * The converter's markdown cut to at most $maxCharacters without cutting a construct in half: the cut never lies
     * inside a link (text or target), an emphasis or an escape (a dangling backslash), and a cut fenced block is
     * closed. Relies on the converter's own output: every inline construct sits on one line, text is escaped, the only
     * unescaped `[`, `]`, `*` and backticks are its own markup, every emphasis has a space or a line edge before its
     * opener, and a link target holds no `)`.
     *
     * @param string $markdown
     * @param int $maxCharacters
     * @return string
     */
    protected static function truncateMarkdownAtBalancedBoundary(string $markdown, int $maxCharacters): string
    {
        if (mb_strlen($markdown) <= $maxCharacters) {
            return $markdown;
        }
        $cutMarkdown = mb_substr($markdown, 0, max(0, $maxCharacters));
        $closingFenceLine = static::findClosingLineOfOpenFence($cutMarkdown);
        if ($closingFenceLine === null) {
            // outside a fenced code block every construct sits on one line: only the last line can hold a cut one
            $lastLineStart = strrpos($cutMarkdown, "\n");
            $lastLineStart = $lastLineStart === false ? 0 : $lastLineStart + 1;
            $lastLine = substr($cutMarkdown, $lastLineStart);
            $lastLine = substr($lastLine, 0, static::findBalancedPrefixLengthOfLine($lastLine));
            // a quote, list or heading marker whose content was cut off goes with it, so do the start of a fence (a
            // whole fence line here closes its block: outside a block, the last fence closed one) and of a rule
            if (preg_match('/^(?:>|\s|-|\d{1,9}\.)*(?:`*|#{1,6}|\*{1,2})$/', $lastLine) === 1
                && preg_match(static::FENCE_LINE_PATTERN, $lastLine) !== 1
            ) {
                $lastLine = '';
            }
            $truncatedMarkdown = rtrim(substr($cutMarkdown, 0, $lastLineStart) . $lastLine);
            // so does an empty quote line left at the end
            while (($lastLineBreak = strrpos($truncatedMarkdown, "\n")) !== false && trim(substr($truncatedMarkdown, $lastLineBreak + 1), "> \t") === '') {
                $truncatedMarkdown = rtrim(substr($truncatedMarkdown, 0, $lastLineBreak));
            }
            return $truncatedMarkdown;
        }
        // inside a fenced code block the cut line is code; the closing fence must fit under the cap too
        $shorterMaxCharacters = $maxCharacters - mb_strlen($closingFenceLine) - 1;
        if ($shorterMaxCharacters <= 0) {
            return '';
        }
        $shorterCutMarkdown = mb_substr($markdown, 0, $shorterMaxCharacters);
        if (static::findClosingLineOfOpenFence($shorterCutMarkdown) !== $closingFenceLine) {
            // the shorter cut lies before this block
            return static::truncateMarkdownAtBalancedBoundary($markdown, $shorterMaxCharacters);
        }
        $codeLines = explode("\n", $shorterCutMarkdown);
        if (preg_match(static::FENCE_LINE_PATTERN, (string)end($codeLines)) === 1) {
            // a closing fence cut short, or the opener itself
            array_pop($codeLines);
            if (static::findClosingLineOfOpenFence(implode("\n", $codeLines)) === null) {
                // only the opener was left of the block: the block goes
                return rtrim(implode("\n", $codeLines));
            }
        }
        return rtrim(implode("\n", $codeLines)) . "\n" . $closingFenceLine;
    }

    /**
     * The line that closes the fenced code block the converter's markdown ends inside of (the fence with the
     * opener's quote markers and indentation, not its list marker); null when it ends outside any.
     *
     * @param string $markdown
     * @return string|null
     */
    protected static function findClosingLineOfOpenFence(string $markdown): ?string
    {
        $openFence = null;
        $openFencePrefix = '';
        foreach (explode("\n", $markdown) as $line) {
            if (preg_match(static::FENCE_LINE_PATTERN, $line, $fenceMatches) !== 1) {
                continue;
            }
            if ($openFence === null) {
                $openFence = $fenceMatches[2];
                $openFencePrefix = (string)preg_replace('/[^\s>]/', ' ', $fenceMatches[1]);
            } elseif (strlen($fenceMatches[2]) >= strlen($openFence)) {
                // content never holds a backtick run as long as its fence
                $openFence = null;
            }
        }
        return $openFence === null ? null : $openFencePrefix . $openFence;
    }

    /**
     * The length in bytes of the longest start of one line of the converter's markdown that holds only whole
     * constructs: no open link or emphasis, no dangling backslash.
     *
     * @param string $line
     * @return int
     */
    protected static function findBalancedPrefixLengthOfLine(string $line): int
    {
        $lineLength = strlen($line);
        $position = 0;
        $balancedPosition = 0;
        $openLinkCount = 0;
        $emphasisDepth = 0;
        while ($position < $lineLength) {
            $character = $line[$position];
            if ($character === '\\') {
                if ($position + 1 >= $lineLength) {
                    // a backslash whose character was cut off
                    break;
                }
                $position += 2;
            } elseif ($character === '[') {
                $openLinkCount++;
                $position++;
            } elseif ($character === ']' && $openLinkCount > 0) {
                $closingParenthesisPosition = ($line[$position + 1] ?? '') === '(' ? strpos($line, ')', $position + 2) : false;
                if ($closingParenthesisPosition === false) {
                    // a link whose target was cut off
                    break;
                }
                $openLinkCount--;
                $position = $closingParenthesisPosition + 1;
            } elseif ($character === '*') {
                $markerRunLength = strspn($line, '*', $position);
                $precedingCharacter = $position === 0 ? '' : $line[$position - 1];
                // the converter's emphasis: an opener follows a space, `[` or the line start, a closer follows its text
                $emphasisDepth += in_array($precedingCharacter, ['', ' ', '['], true) ? $markerRunLength : -$markerRunLength;
                if ($emphasisDepth < 0) {
                    break;
                }
                $position += $markerRunLength;
            } else {
                $position++;
            }
            if ($openLinkCount === 0 && $emphasisDepth === 0) {
                $balancedPosition = $position;
            }
        }
        return $balancedPosition;
    }

    /**
     * White space runs of foreign text as one space, read only until the result holds more than $maxCharacters
     * characters (it is cut there): a long text costs no more than the characters it may still bring in.
     *
     * @param string $text valid UTF-8
     * @param int $maxCharacters
     * @return string
     */
    protected static function collapseWhiteSpaceUpTo(string $text, int $maxCharacters): string
    {
        $textLength = strlen($text);
        if ($textLength <= static::WHITE_SPACE_COLLAPSE_CHUNK_BYTES) {
            return mb_substr((string)preg_replace('/\s+/u', ' ', $text), 0, $maxCharacters);
        }
        $collapsedText = '';
        $offset = 0;
        while ($offset < $textLength && mb_strlen($collapsedText) <= $maxCharacters) {
            $chunkEnd = min($textLength, $offset + static::WHITE_SPACE_COLLAPSE_CHUNK_BYTES);
            // never inside a UTF-8 sequence
            while ($chunkEnd < $textLength && (ord($text[$chunkEnd]) & 0xC0) === 0x80) {
                $chunkEnd++;
            }
            $collapsedText .= (string)preg_replace('/\s+/u', ' ', substr($text, $offset, $chunkEnd - $offset));
            $offset = $chunkEnd;
        }
        // a white space run across two chunks
        return mb_substr((string)preg_replace('/\s+/u', ' ', $collapsedText), 0, $maxCharacters);
    }

    /**
     * Inline markdown wrapped in the converter's emphasis, on one line, with a space before and after it (so its
     * markers never touch a neighbour's); without text nothing.
     */
    protected static function wrapInline(string $inlineMarkdown, string $marker, HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget): string
    {
        $collapsedMarkdown = static::collapseInline($inlineMarkdown);
        if ($collapsedMarkdown === '') {
            return '';
        }
        // text cut by the budget keeps its words without the emphasis the markdown cap would cut in half
        if ($htmlMarkdownOutputBudget->isExhausted()) {
            return ' ' . $collapsedMarkdown . ' ';
        }
        $htmlMarkdownOutputBudget->chargeCharacters(2 * strlen($marker) + 2);
        return ' ' . $marker . $collapsedMarkdown . $marker . ' ';
    }

    protected static function collapseInline(string $text): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', $text));
    }
}
