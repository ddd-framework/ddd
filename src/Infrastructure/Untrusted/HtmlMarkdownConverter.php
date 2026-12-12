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
 * ({@see self::escapeMarkdownText()}: markdown punctuation backslash-escaped, `<`, `>` and `&` written as entities, the
 * triggers of GFM autolinks broken), the only markup is the converter's own (emphasis, links with an encoded http(s)
 * target, headings, list and quote markers, tables, fences), and every block stands on its own lines with a blank line
 * before and after it. A `<pre>` is a backtick fence longer than any backtick run inside it, so nothing of the page can
 * open or close a construct.
 *
 * The HTML is tokenized once by the converter itself ({@see self::rewriteHtmlForParser()}) and handed to
 * {@see SafeXml::loadHtml()} (no network, no DTD, no entity expansion) as plain tags and text only: comments, doctypes,
 * processing instructions, `<meta>` and the raw text of scripts and styles never reach the parser, so the caps on tags
 * and attributes count exactly what the parser gets; nothing of the page is executed or followed. Caps: the HTML bytes,
 * tags and attributes before parsing, the length of tag and attribute names (the parser reads a long name as many
 * attributes), the nesting handed to the parser (deeper start tags are left out, their text stays: the parser would
 * stop the whole page at 256 open elements), the nesting depth walked (deeper content becomes plain text), the quote and list
 * levels written, the markdown's length — enforced while the markdown is built ({@see HtmlMarkdownOutputBudget}), not
 * only at the end — and the rows and columns of a table. No regular expression runs over the whole HTML or the whole
 * markdown, none backtracks: the work is linear in the input. A regular expression that fails anyway (a PCRE limit) never
 * lets text through unescaped: the result is then empty and marked truncated.
 */
class HtmlMarkdownConverter
{
    /** @var int HTML bytes parsed at most; longer HTML is cut first */
    public const int DEFAULT_MAX_HTML_BYTES = 2097152;

    /**
     * @var int Markup (every `<`: tags, comments, declarations, a `<` of text) of the HTML read at most; the HTML is cut
     *          before the next one. The parser's memory grows with its nodes, outside PHP's memory limit: this,
     *          MAX_HTML_ATTRIBUTES and the byte cap bound it
     */
    public const int MAX_HTML_TAGS = 100000;

    /** @var int Attributes of all tags parsed at most; the HTML is cut before the tag that would pass it */
    public const int MAX_HTML_ATTRIBUTES = 200000;

    /**
     * @var int Attributes of one tag at most; the HTML is cut before a tag with more. The parser compares every
     *          attribute of a tag with the ones before it: a tag of many attributes costs quadratic time
     */
    public const int MAX_TAG_ATTRIBUTES = 256;

    /**
     * @var int Bytes of a tag or attribute name at most; a longer tag is dropped, a longer attribute left out. The
     *          parser reads at most 100 characters of a name and parses the rest as further attributes: a long name
     *          would reach it as thousands of attributes the caps never counted
     */
    public const int MAX_MARKUP_NAME_BYTES = 64;

    /**
     * @var int Elements open at once in the HTML the parser gets; deeper start tags are left out (their text stays in
     *          the deepest written element). The parser stops reading the whole page at 256 open elements
     */
    public const int MAX_PARSER_NESTING_DEPTH = 200;

    /** @var string[] Elements the parser never keeps open (no content, no end tag) */
    public const array VOID_ELEMENTS = [
        'area', 'base', 'basefont', 'br', 'col', 'frame', 'hr', 'img', 'input', 'isindex', 'link', 'meta', 'param',
    ];

    /**
     * @var array<string, string[][]> Start tags that close an open element of the same kind (an unclosed list item,
     *          cell, row, term, option, paragraph), as browsers and the parser do: tag => [elements closed, elements
     *          that stop the search]; the search looks at the IMPLIED_END_SEARCH_DEPTH innermost elements
     */
    protected const array IMPLIED_END_TAGS = [
        'li' => [['li'], ['ul', 'ol', 'menu']],
        'dt' => [['dt', 'dd'], ['dl']],
        'dd' => [['dt', 'dd'], ['dl']],
        'td' => [['td', 'th'], ['tr', 'table']],
        'th' => [['td', 'th'], ['tr', 'table']],
        'tr' => [['tr'], ['table', 'thead', 'tbody', 'tfoot']],
        'thead' => [['thead', 'tbody', 'tfoot'], ['table']],
        'tbody' => [['thead', 'tbody', 'tfoot'], ['table']],
        'tfoot' => [['thead', 'tbody', 'tfoot'], ['table']],
        'option' => [['option'], ['select', 'datalist']],
        'p' => [['p'], ['div', 'td', 'th', 'li', 'blockquote', 'table', 'section', 'article', 'main', 'body']],
    ];

    /** @var int Innermost open elements searched for an implied end (bounds the work per tag) */
    protected const int IMPLIED_END_SEARCH_DEPTH = 16;

    /**
     * @var string[] Elements the parser keeps once (a second start tag adds nothing): not counted as nesting, written
     *               only while no element is open (below an open `body` the parser ignores every end tag, so it would
     *               keep elements open that the balancer closed)
     */
    protected const array DOCUMENT_ELEMENTS = ['html', 'head', 'body'];

    /**
     * @var string[] Elements written before the first `<body>` without implying it; the first start tag of any other
     *               element gets a `<body>` written before it when the page has none (the parser would keep an element
     *               it does not know, `<main>`, inside `<head>`)
     */
    protected const array HEAD_ELEMENTS = ['html', 'head', 'title', 'base', 'link', 'basefont'];

    /**
     * @var string[] Elements without content in HTML5 that the parser does not know as void: written as a start and an
     *               end tag, never kept open, their end tags dropped (the parser would keep `<embed>` open and take
     *               the text after it as its content)
     */
    protected const array EMPTY_WRITTEN_ELEMENTS = ['embed', 'source', 'track', 'wbr', 'keygen'];

    /**
     * @var array<string, int> End priorities of the parser (and of browsers): an end tag is ignored when an element
     *                         open above its own has a higher priority (a stray `</a>` never closes a `div` or a cell);
     *                         an element not listed has DEFAULT_END_TAG_PRIORITY
     */
    protected const array END_TAG_PRIORITIES = [
        'div' => 150, 'td' => 160, 'th' => 160, 'tr' => 170, 'thead' => 180, 'tbody' => 180, 'tfoot' => 180, 'table' => 190,
    ];

    /** @var int End priority of an element not in END_TAG_PRIORITIES */
    protected const int DEFAULT_END_TAG_PRIORITY = 100;

    /**
     * @var string Name of the element appended to the parser's HTML to see whether the parser read the page to its
     *             end (a name with `_`, which no tag of the page can carry: the rewrite drops such names)
     */
    protected const string END_OF_PAGE_MARKER_ELEMENT = 'ddd_end_of_page';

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
     * @var string[] Elements whose content is raw text (it ends only at the element's end tag) and whose tag and content
     *               never reach the parser: their content is never shown
     */
    public const array DROPPED_RAW_TEXT_ELEMENTS = ['script', 'style', 'textarea', 'iframe', 'noembed', 'noframes'];

    /**
     * @var string[] Elements whose tag never reaches the parser (their content does): a `<meta>` could make it switch
     *               the charset, and the converter reads nothing of it; a `<frameset>` makes the parser keep elements
     *               open that the balancer closed
     */
    public const array DROPPED_ELEMENTS = ['meta', 'frameset'];

    /**
     * @var string The entity the converter writes after an `@` in text: a zero-width space, so no GFM renderer makes an
     *             e-mail (`mailto:`) or `xmpp:` link of an address in the page's text
     */
    public const string AUTOLINK_BREAKING_AT_SIGN = '@&#8203;';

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

    /** @var string Characters a valid tag name of the parser's HTML is made of (after a leading letter) */
    protected const string TAG_NAME_CHARACTERS = 'abcdefghijklmnopqrstuvwxyz0123456789-';

    /** @var string Characters a valid attribute name of the parser's HTML is made of */
    protected const string ATTRIBUTE_NAME_CHARACTERS = 'abcdefghijklmnopqrstuvwxyz0123456789-_:.';

    /** @var string White space between the parts of a tag */
    protected const string TAG_WHITE_SPACE = " \t\n\r\f";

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
        try {
            static::convertHtmlIntoMarkdown($htmlMarkdown, $html, $baseUrl, $charset, $maxHtmlBytes, $maxMarkdownCharacters);
        } catch (UntrustedContentException) {
            // a regular expression failed or the parser refused: nothing unchecked is given out
            $htmlMarkdown->title = null;
            $htmlMarkdown->markdown = '';
            $htmlMarkdown->isTruncated = true;
        }
        return $htmlMarkdown;
    }

    /**
     * Fills $htmlMarkdown with the markdown of foreign HTML ({@see self::convertHtmlToMarkdown()}).
     *
     * @throws UntrustedContentException a regular expression failed, or the parser refused the HTML
     */
    protected static function convertHtmlIntoMarkdown(
        HtmlMarkdown $htmlMarkdown,
        string $html,
        string $baseUrl,
        ?string $charset,
        int $maxHtmlBytes,
        int $maxMarkdownCharacters
    ): void {
        if (strlen($html) > $maxHtmlBytes) {
            $html = substr($html, 0, max(0, $maxHtmlBytes));
            $htmlMarkdown->isTruncated = true;
        }
        $html = static::convertToUtf8($html, $charset ?? static::findDeclaredCharsetOfHtml($html));
        // the parser gets tags and text only, within the markup caps; no `<meta>` that could switch its charset
        $parserHtml = static::rewriteHtmlForParser($html, $htmlMarkdown)
            . '<' . static::END_OF_PAGE_MARKER_ELEMENT . '></' . static::END_OF_PAGE_MARKER_ELEMENT . '>';
        $domDocument = SafeXml::loadHtml($parserHtml, max($maxHtmlBytes, strlen($parserHtml)));
        // a parser that stopped early (nesting it ends the page at) has no marker: the page is not complete
        if (!static::removeEndOfPageMarker($domDocument)) {
            $htmlMarkdown->isTruncated = true;
        }
        $htmlMarkdown->title = static::findTitle($domDocument);
        $linkBaseUrl = static::findLinkBaseUrl($domDocument, $baseUrl);
        $contentRoot = static::findContentRoot($domDocument);
        if ($contentRoot === null) {
            return;
        }
        $htmlMarkdownOutputBudget = new HtmlMarkdownOutputBudget(max(0, $maxMarkdownCharacters));
        $markdownBlocks = static::convertBlockChildren($contentRoot, $linkBaseUrl, 0, 0, $htmlMarkdownOutputBudget);
        static::applyMarkdownCap($htmlMarkdown, static::joinBlocks($markdownBlocks, $htmlMarkdownOutputBudget), $maxMarkdownCharacters);
        if ($htmlMarkdownOutputBudget->isTruncated) {
            $htmlMarkdown->isTruncated = true;
        }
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
        try {
            static::convertPlainTextIntoMarkdown($htmlMarkdown, $text, $charset, $maxMarkdownCharacters, $maxTextBytes);
        } catch (UntrustedContentException) {
            $htmlMarkdown->markdown = '';
            $htmlMarkdown->isTruncated = true;
        }
        return $htmlMarkdown;
    }

    /**
     * Fills $htmlMarkdown with the markdown of foreign plain text ({@see self::convertPlainTextToMarkdown()}).
     *
     * @throws UntrustedContentException a regular expression failed
     */
    protected static function convertPlainTextIntoMarkdown(
        HtmlMarkdown $htmlMarkdown,
        string $text,
        ?string $charset,
        int $maxMarkdownCharacters,
        int $maxTextBytes
    ): void {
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
                static::replaceMatches('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', substr($plainText, $offset, $lineEnd - $offset)),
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
        $href = str_replace(["\t", "\n", "\r"], '', trim($href, "\x00..\x20"));
        // a failed match (false) refuses the target like a match
        if ($href === '' || str_starts_with($href, '#') || strlen($href) > static::MAX_LINK_URL_CHARACTERS
            || preg_match('/[\x00-\x20\x7F]/', $href) !== 0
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
     * reads as syntax anywhere in a line (backslash, backtick, `*`, `_`, `[`, `]`, `(`, `)`, `!`, `|`, `~`) is
     * backslash-escaped everywhere; `<`, `>` and `&` are written as the entities `&lt;`, `&gt;`, `&amp;` (no GFM
     * autolink can swallow an entity's escape, as it swallows a backslash before `<`); the triggers of GFM autolinks are
     * broken ({@see self::breakAutolinkTriggers()}); and at the start of the line what would open a block (a heading
     * `#`, a list, setext or thematic `-`, `+`, `=`, an ordered list `1.`, a table delimiter row `:--`) is escaped. So
     * text never becomes a link, an image, a code span, an autolink, raw HTML, a table, a fence or a quote, however it
     * is split or joined.
     *
     * @param string $text one line of text
     * @return string
     * @throws UntrustedContentException a regular expression failed
     */
    public static function escapeMarkdownText(string $text): string
    {
        return static::escapeMarkdownLineStart(static::breakAutolinkTriggers(static::escapeInlineText($text)));
    }

    /**
     * The charset a page declares in its first CHARSET_PRESCAN_BYTES (`<meta charset="…">` or the `http-equiv`
     * Content-Type form: `charset`, optional white space, `=`, an optional quote, a name), lower case; null when none.
     * One forward scan: no regular expression.
     *
     * @param string $html
     * @return string|null
     */
    public static function findDeclaredCharsetOfHtml(string $html): ?string
    {
        $prescannedHtml = substr($html, 0, static::CHARSET_PRESCAN_BYTES);
        $prescannedLength = strlen($prescannedHtml);
        $offset = 0;
        while (($metaStart = stripos($prescannedHtml, '<meta', $offset)) !== false) {
            $attributesStart = $metaStart + 5;
            $offset = $attributesStart;
            if ($attributesStart >= $prescannedLength || strspn($prescannedHtml, static::TAG_WHITE_SPACE, $attributesStart, 1) !== 1) {
                continue;
            }
            $metaEnd = strpos($prescannedHtml, '>', $attributesStart);
            $metaEnd = $metaEnd === false ? $prescannedLength : $metaEnd;
            $metaAttributes = substr($prescannedHtml, $attributesStart, $metaEnd - $attributesStart);
            $charsetOffset = 0;
            while (($charsetStart = stripos($metaAttributes, 'charset', $charsetOffset)) !== false) {
                $charsetOffset = $charsetStart + 7;
                $position = $charsetOffset + strspn($metaAttributes, static::TAG_WHITE_SPACE, $charsetOffset);
                if (($metaAttributes[$position] ?? '') !== '=') {
                    continue;
                }
                $position += 1 + strspn($metaAttributes, static::TAG_WHITE_SPACE, $position + 1);
                if (($metaAttributes[$position] ?? '') === '"' || ($metaAttributes[$position] ?? '') === "'") {
                    $position += 1 + strspn($metaAttributes, static::TAG_WHITE_SPACE, $position + 1);
                }
                $nameLength = min(40, strspn(strtolower($metaAttributes), 'abcdefghijklmnopqrstuvwxyz0123456789._:+-', $position));
                if ($nameLength > 0 && ctype_alnum($metaAttributes[$position])) {
                    return strtolower(substr($metaAttributes, $position, $nameLength));
                }
            }
            $offset = $metaEnd;
        }
        return null;
    }

    /**
     * Text inside a line: the punctuation markdown reads as syntax anywhere in a line backslash-escaped, `<`, `>` and
     * `&` as entities.
     *
     * @throws UntrustedContentException a regular expression failed
     */
    protected static function escapeInlineText(string $text): string
    {
        return str_replace(
            ['&', '<', '>'],
            ['&amp;', '&lt;', '&gt;'],
            static::replaceMatches('/[\\\\`*_\[\]()!|~$]/', '\\\\$0', $text)
        );
    }

    /**
     * Escaped text with the triggers of GFM autolinks broken by entities, so no GFM renderer (cmark-gfm, pandoc's gfm)
     * makes a link of it: `www.` becomes `www&#46;`; the `:` of `://` becomes `&#58;` unless the run of scheme
     * characters before it is exactly `http` or `https` (`ftp://`, `1ftp://`, `xhttp://` are broken; an http(s) link of
     * the text is harmless: its target is http(s), and no `<` can follow it unescaped); an `@`
     * followed by anything but white space gets a zero-width space after it (AUTOLINK_BREAKING_AT_SIGN: no `mailto:` or
     * `xmpp:` link; cmark-gfm finds addresses after entities are decoded, so only another character breaks them).
     * Runs over a line as it is put together (a heading, a table cell, a paragraph line), so text split over several
     * nodes is caught; the converter's own link targets in it are left as they are.
     *
     * @param string $line escaped markdown of one line
     * @return string
     * @throws UntrustedContentException a regular expression failed
     */
    protected static function breakAutolinkTriggers(string $line): string
    {
        if (stripos($line, 'www.') === false && !str_contains($line, '://') && !str_contains($line, '@')) {
            return $line;
        }
        // the converter's link targets (`](…)`, the `]` not escaped) stay as they are
        $brokenLine = '';
        $offset = 0;
        $lineLength = strlen($line);
        while ($offset < $lineLength) {
            $targetStart = strpos($line, '](', $offset);
            while ($targetStart !== false && static::isEscapedAt($line, $targetStart)) {
                $targetStart = strpos($line, '](', $targetStart + 1);
            }
            $textEnd = $targetStart === false ? $lineLength : $targetStart + 2;
            $brokenLine .= static::breakAutolinkTriggersOfText(substr($line, $offset, $textEnd - $offset));
            if ($targetStart === false) {
                break;
            }
            $targetEnd = strpos($line, ')', $textEnd);
            $targetEnd = $targetEnd === false ? $lineLength : $targetEnd + 1;
            $brokenLine .= substr($line, $textEnd, $targetEnd - $textEnd);
            $offset = $targetEnd;
        }
        return $brokenLine;
    }

    /**
     * Whether the character at $position of escaped markdown is escaped: an odd run of backslashes before it.
     */
    protected static function isEscapedAt(string $markdown, int $position): bool
    {
        $backslashCount = 0;
        while ($position - $backslashCount > 0 && $markdown[$position - $backslashCount - 1] === '\\') {
            $backslashCount++;
        }
        return $backslashCount % 2 === 1;
    }

    /**
     * {@see self::breakAutolinkTriggers()} for escaped text without a link target.
     *
     * @throws UntrustedContentException a regular expression failed
     */
    protected static function breakAutolinkTriggersOfText(string $text): string
    {
        $text = str_ireplace('www.', 'www&#46;', $text);
        if (str_contains($text, '://')) {
            // the whole run of scheme characters before `://` (the lookbehind starts a match only at its first
            // character: linear, whatever the text); only a run that is exactly `http` or `https` keeps its `:`
            $text = preg_replace_callback(
                '~(?<![a-z0-9+.\-])([a-z0-9+.\-]*)://~i',
                static fn(array $schemeMatches): string => $schemeMatches[1]
                    . (in_array(strtolower($schemeMatches[1]), ['http', 'https'], true) ? '://' : '&#58;//'),
                $text
            ) ?? throw new UntrustedContentException('A regular expression of the markdown conversion failed: ' . preg_last_error_msg());
        }
        return static::replaceMatches('/@(?![\s]|$)/', static::AUTOLINK_BREAKING_AT_SIGN, $text);
    }

    /**
     * A line whose start would open a block (a heading `#`, a list, setext or thematic `-` `+` `=`, an ordered list
     * `1.`, the `:-` of a table delimiter row such as `:--`) gets that character escaped; leading white space is kept.
     */
    protected static function escapeMarkdownLineStart(string $line): string
    {
        $indentLength = strspn($line, " \t");
        $firstCharacter = $line[$indentLength] ?? '';
        if ($firstCharacter !== '' && str_contains('#-+=', $firstCharacter)) {
            return substr($line, 0, $indentLength) . '\\' . substr($line, $indentLength);
        }
        // `:-` starts a delimiter row (`:--`): under a line of text it makes a one-column table, also once the markdown
        // cap cuts a longer line (`:--==` to `:--`)
        if ($firstCharacter === ':' && ($line[$indentLength + 1] ?? '') === '-') {
            return substr($line, 0, $indentLength) . '\\' . substr($line, $indentLength);
        }
        if (preg_match('/\d{1,9}(?=[.)])/A', $line, $digitMatches, 0, $indentLength) === 1) {
            $markerEnd = $indentLength + strlen($digitMatches[0]);
            return substr($line, 0, $markerEnd) . '\\' . substr($line, $markerEnd);
        }
        return $line;
    }

    /**
     * The HTML the parser gets: the page tokenized once, the way an HTML5 tokenizer reads it, and written again as
     * plain tags and text only. So what the caps count is exactly what the parser sees, whatever its own lexing:
     *
     * - a start tag `<name …>` is written `<name a="v" …>`: lower-case names of tag and attributes (a name of other
     *   characters drops the tag or the attribute), the first of duplicate attributes, values with `"`, `<`, `>` as
     *   entities; an end tag as `</name>`; a tag cut off by the end of the input is dropped;
     * - comments (`<!--` up to `-->`, `--!>`), declarations (`<!DOCTYPE …>` with an internal subset, `<![CDATA[…>`,
     *   `<!…>`), processing instructions (`<?…>`) and bogus end tags (`</ …>`) are dropped, a `<` of text is `&lt;`;
     * - DROPPED_RAW_TEXT_ELEMENTS are dropped with their content up to their end tag, DROPPED_ELEMENTS (`<meta>`) are
     *   dropped; the content of `<title>` is text up to `</title`, of `<xmp>` text in a `<pre>`, `<plaintext>` makes
     *   the rest text;
     * - a tag name or attribute name longer than MAX_MARKUP_NAME_BYTES drops the tag or the attribute (the parser would
     *   read the rest of a long name as further attributes);
     * - the nesting is balanced: an end tag closes the open elements above its element (each written as an end tag)
     *   unless one of them has a higher END_TAG_PRIORITIES (then the end tag is dropped, as the parser and browsers
     *   ignore it), an end tag of no open element is written as it was (the parser ignores it or writes an empty
     *   element), a start tag of IMPLIED_END_TAGS closes an unclosed sibling, EMPTY_WRITTEN_ELEMENTS are written
     *   closed; past MAX_PARSER_NESTING_DEPTH open elements a start tag is left out with its end tag, its text stays
     *   (a block tag leaves a line end, so the text around it stays apart) — the parser keeps at most what is written
     *   open, and stops the whole page at 256;
     * - DOCUMENT_ELEMENTS are written only while no element is open and their end tags never, `<frameset>` never; a
     *   `<body>` is written before the first start tag outside HEAD_ELEMENTS when the page has none before it;
     * - the HTML is cut before markup past MAX_HTML_TAGS, a tag with more than MAX_TAG_ATTRIBUTES attributes or past
     *   MAX_HTML_ATTRIBUTES attributes in all ($htmlMarkdown is then marked truncated).
     *
     * One forward pass over the bytes (every search starts where the last ended): linear in the input.
     *
     * @param string $html valid UTF-8
     * @param HtmlMarkdown $htmlMarkdown
     * @return string
     */
    protected static function rewriteHtmlForParser(string $html, HtmlMarkdown $htmlMarkdown): string
    {
        $html = str_replace("\0", '', $html);
        $htmlLength = strlen($html);
        $parserHtml = '';
        $offset = 0;
        $markupCount = 0;
        $totalAttributeCount = 0;
        /** @var string[] $openElementNames the elements open in the written HTML, innermost last */
        $openElementNames = [];
        /** @var array<string, int> $openElementCounts open elements by name */
        $openElementCounts = [];
        /** @var array<string, int> $leftOutElementCounts start tags left out past the nesting cap whose end tag is due */
        $leftOutElementCounts = [];
        $isBodyWritten = false;
        while ($offset < $htmlLength) {
            $markupStart = strpos($html, '<', $offset);
            if ($markupStart === false) {
                $parserHtml .= substr($html, $offset);
                break;
            }
            $parserHtml .= substr($html, $offset, $markupStart - $offset);
            if (++$markupCount > static::MAX_HTML_TAGS) {
                $htmlMarkdown->isTruncated = true;
                break;
            }
            $nextCharacter = $html[$markupStart + 1] ?? '';
            if ($nextCharacter === '!') {
                $offset = static::findEndOfDeclaration($html, $markupStart);
                continue;
            }
            if ($nextCharacter === '?') {
                $offset = static::findEndOfBogusComment($html, $markupStart + 2);
                continue;
            }
            $isEndTag = $nextCharacter === '/';
            $nameStart = $markupStart + ($isEndTag ? 2 : 1);
            if (!ctype_alpha($html[$nameStart] ?? '')) {
                if ($isEndTag) {
                    // `</>` is nothing, `</ …>` a bogus comment
                    $offset = ($html[$nameStart] ?? '') === '>' ? $nameStart + 1 : static::findEndOfBogusComment($html, $nameStart);
                } else {
                    $parserHtml .= '&lt;';
                    $offset = $markupStart + 1;
                }
                continue;
            }
            // the tag: its name, then attributes up to the `>` outside a quoted value
            $position = $nameStart + strcspn($html, static::TAG_WHITE_SPACE . '/>', $nameStart);
            $tagName = strtolower(substr($html, $nameStart, $position - $nameStart));
            $attributesHtml = '';
            $writtenAttributeNames = [];
            $tagAttributeCount = 0;
            $isTagComplete = false;
            while ($position < $htmlLength) {
                $position += strspn($html, static::TAG_WHITE_SPACE . '/', $position);
                if ($position >= $htmlLength) {
                    break;
                }
                if ($html[$position] === '>') {
                    $position++;
                    $isTagComplete = true;
                    break;
                }
                if (++$tagAttributeCount > static::MAX_TAG_ATTRIBUTES || ++$totalAttributeCount > static::MAX_HTML_ATTRIBUTES) {
                    $htmlMarkdown->isTruncated = true;
                    return $parserHtml;
                }
                // an attribute name may start with `=`, as in an HTML5 tokenizer
                $attributeNameLength = 1 + strcspn($html, static::TAG_WHITE_SPACE . '/>=', $position + 1);
                $attributeName = strtolower(substr($html, $position, $attributeNameLength));
                $position += $attributeNameLength;
                $position += strspn($html, static::TAG_WHITE_SPACE, $position);
                $attributeValue = null;
                if (($html[$position] ?? '') === '=') {
                    $position += 1 + strspn($html, static::TAG_WHITE_SPACE, $position + 1);
                    $quote = $html[$position] ?? '';
                    if ($quote === '"' || $quote === "'") {
                        $closingQuotePosition = strpos($html, $quote, $position + 1);
                        if ($closingQuotePosition === false) {
                            $position = $htmlLength;
                            break;
                        }
                        $attributeValue = substr($html, $position + 1, $closingQuotePosition - $position - 1);
                        $position = $closingQuotePosition + 1;
                    } else {
                        $valueLength = strcspn($html, static::TAG_WHITE_SPACE . '>', $position);
                        $attributeValue = substr($html, $position, $valueLength);
                        $position += $valueLength;
                    }
                }
                if (!$isEndTag && !isset($writtenAttributeNames[$attributeName]) && ctype_alpha($attributeName[0])
                    && strlen($attributeName) <= static::MAX_MARKUP_NAME_BYTES
                    && strspn($attributeName, static::ATTRIBUTE_NAME_CHARACTERS) === strlen($attributeName)
                ) {
                    $writtenAttributeNames[$attributeName] = true;
                    $attributesHtml .= ' ' . $attributeName . ($attributeValue === null
                        ? ''
                        : '="' . str_replace(['"', '<', '>'], ['&quot;', '&lt;', '&gt;'], $attributeValue) . '"');
                }
            }
            if (!$isTagComplete) {
                // a tag cut off by the end of the input is no tag
                break;
            }
            $offset = $position;
            if (strlen($tagName) > static::MAX_MARKUP_NAME_BYTES || strspn($tagName, static::TAG_NAME_CHARACTERS) !== strlen($tagName)
                || in_array($tagName, static::DROPPED_ELEMENTS, true)
            ) {
                continue;
            }
            if ($isEndTag) {
                if (($leftOutElementCounts[$tagName] ?? 0) > 0) {
                    $leftOutElementCounts[$tagName]--;
                    if (!in_array($tagName, static::INLINE_ELEMENTS, true)) {
                        $parserHtml .= "\n";
                    }
                    continue;
                }
                // `</body>` and `</html>` end nothing: a browser keeps the content after them in the body, the parser
                // would put it beside the body
                if (in_array($tagName, static::EMPTY_WRITTEN_ELEMENTS, true) || in_array($tagName, static::DOCUMENT_ELEMENTS, true)) {
                    continue;
                }
                if (($openElementCounts[$tagName] ?? 0) > 0) {
                    // an element of higher end priority above its own ignores the end tag (the walk is bounded by
                    // MAX_PARSER_NESTING_DEPTH)
                    $endTagPriority = static::END_TAG_PRIORITIES[$tagName] ?? static::DEFAULT_END_TAG_PRIORITY;
                    for ($openIndex = count($openElementNames) - 1; $openElementNames[$openIndex] !== $tagName; $openIndex--) {
                        if ((static::END_TAG_PRIORITIES[$openElementNames[$openIndex]] ?? static::DEFAULT_END_TAG_PRIORITY) > $endTagPriority) {
                            continue 2;
                        }
                    }
                    // close the elements above it too (each pop is paid for by its push: linear)
                    do {
                        $closedElementName = array_pop($openElementNames);
                        $openElementCounts[$closedElementName]--;
                        $parserHtml .= '</' . $closedElementName . '>';
                    } while ($closedElementName !== $tagName);
                    continue;
                }
                $parserHtml .= '</' . $tagName . '>';
                continue;
            }
            if (in_array($tagName, static::DROPPED_RAW_TEXT_ELEMENTS, true)) {
                $offset = static::findEndOfRawText($html, $offset, $tagName, true);
                continue;
            }
            if ($tagName === 'title' || $tagName === 'xmp') {
                $rawTextEnd = static::findEndOfRawText($html, $offset, $tagName, false);
                $rawText = substr($html, $offset, $rawTextEnd - $offset);
                // the text of a title keeps its entities, as a browser decodes them there; the text of `<xmp>` is literal
                $parserHtml .= $tagName === 'title'
                    ? '<title>' . str_replace(['<', '>'], ['&lt;', '&gt;'], $rawText) . '</title>'
                    : '<pre>' . str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $rawText) . '</pre>';
                $offset = static::findEndOfRawText($html, $offset, $tagName, true);
                continue;
            }
            if ($tagName === 'plaintext') {
                $parserHtml .= '<pre>' . str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], substr($html, $offset)) . '</pre>';
                break;
            }
            if (in_array($tagName, static::DOCUMENT_ELEMENTS, true)) {
                if ($openElementNames === []) {
                    $parserHtml .= '<' . $tagName . $attributesHtml . '>';
                }
                if ($tagName === 'body') {
                    $isBodyWritten = true;
                }
                continue;
            }
            if (!$isBodyWritten && !in_array($tagName, static::HEAD_ELEMENTS, true)) {
                $isBodyWritten = true;
                if ($openElementNames === []) {
                    $parserHtml .= '<body>';
                }
            }
            if (isset(static::IMPLIED_END_TAGS[$tagName])) {
                [$closedElementNames, $boundaryElementNames] = static::IMPLIED_END_TAGS[$tagName];
                $searchEnd = max(0, count($openElementNames) - static::IMPLIED_END_SEARCH_DEPTH);
                for ($openIndex = count($openElementNames) - 1; $openIndex >= $searchEnd; $openIndex--) {
                    if (in_array($openElementNames[$openIndex], $closedElementNames, true)) {
                        while (count($openElementNames) > $openIndex) {
                            $closedElementName = array_pop($openElementNames);
                            $openElementCounts[$closedElementName]--;
                            $parserHtml .= '</' . $closedElementName . '>';
                        }
                        break;
                    }
                    if (in_array($openElementNames[$openIndex], $boundaryElementNames, true)) {
                        break;
                    }
                }
            }
            if (in_array($tagName, static::EMPTY_WRITTEN_ELEMENTS, true)) {
                $parserHtml .= '<' . $tagName . $attributesHtml . '></' . $tagName . '>';
                continue;
            }
            $isVoidElement = in_array($tagName, static::VOID_ELEMENTS, true);
            if (!$isVoidElement && count($openElementNames) >= static::MAX_PARSER_NESTING_DEPTH) {
                $leftOutElementCounts[$tagName] = ($leftOutElementCounts[$tagName] ?? 0) + 1;
                if (!in_array($tagName, static::INLINE_ELEMENTS, true)) {
                    $parserHtml .= "\n";
                }
                continue;
            }
            $parserHtml .= '<' . $tagName . $attributesHtml . '>';
            if (!$isVoidElement) {
                $openElementNames[] = $tagName;
                $openElementCounts[$tagName] = ($openElementCounts[$tagName] ?? 0) + 1;
            }
        }
        return $parserHtml;
    }

    /**
     * Removes the END_OF_PAGE_MARKER_ELEMENT from the parsed page; true when the parser kept it (it read the page to
     * its end).
     */
    protected static function removeEndOfPageMarker(DOMDocument $domDocument): bool
    {
        $markerElements = iterator_to_array($domDocument->getElementsByTagName(static::END_OF_PAGE_MARKER_ELEMENT), false);
        foreach ($markerElements as $markerElement) {
            $markerElement->parentNode?->removeChild($markerElement);
        }
        return count($markerElements) === 1;
    }

    /**
     * The offset after the raw text of an element that starts at $offset: at its end tag (`</name` followed by white
     * space, `/` or `>`, any case), after that tag's `>` when $includesEndTag; the end of the HTML when there is none.
     */
    protected static function findEndOfRawText(string $html, int $offset, string $tagName, bool $includesEndTag): int
    {
        $htmlLength = strlen($html);
        $endTagLength = strlen($tagName) + 2;
        $searchOffset = $offset;
        while (($endTagStart = stripos($html, '</' . $tagName, $searchOffset)) !== false) {
            $followingCharacter = $html[$endTagStart + $endTagLength] ?? '>';
            if (str_contains(static::TAG_WHITE_SPACE . '/>', $followingCharacter)) {
                if (!$includesEndTag) {
                    return $endTagStart;
                }
                $endTagEnd = strpos($html, '>', $endTagStart + $endTagLength);
                return $endTagEnd === false ? $htmlLength : $endTagEnd + 1;
            }
            $searchOffset = $endTagStart + 1;
        }
        return $htmlLength;
    }

    /**
     * The offset after markup starting `<!` at $markupStart: a comment (`<!--` up to `-->` or `--!>`; `<!-->` and
     * `<!--->` are empty), a DOCTYPE (with an internal subset `[…]`), anything else up to the next `>`.
     */
    protected static function findEndOfDeclaration(string $html, int $markupStart): int
    {
        $htmlLength = strlen($html);
        if (substr_compare($html, '<!--', $markupStart, 4) === 0) {
            $position = $markupStart + 4;
            if (($html[$position] ?? '') === '>') {
                return $position + 1;
            }
            if (substr_compare($html, '->', $position, 2) === 0) {
                return $position + 2;
            }
            while (($dashesStart = strpos($html, '--', $position)) !== false) {
                if (($html[$dashesStart + 2] ?? '') === '>') {
                    return $dashesStart + 3;
                }
                if (substr_compare($html, '!>', $dashesStart + 2, 2) === 0) {
                    return $dashesStart + 4;
                }
                $position = $dashesStart + 1;
            }
            return $htmlLength;
        }
        if (substr_compare($html, 'doctype', $markupStart + 2, 7, true) === 0) {
            $position = $markupStart + 9;
            $position += strcspn($html, '[>', $position);
            if (($html[$position] ?? '') === '[') {
                $subsetEnd = strpos($html, ']', $position);
                if ($subsetEnd === false) {
                    return $htmlLength;
                }
                $position = $subsetEnd;
            }
            return static::findEndOfBogusComment($html, $position);
        }
        return static::findEndOfBogusComment($html, $markupStart + 2);
    }

    /**
     * The offset after the next `>` from $position; the end of the HTML when there is none.
     */
    protected static function findEndOfBogusComment(string $html, int $position): int
    {
        $markupEnd = strpos($html, '>', min($position, strlen($html)));
        return $markupEnd === false ? strlen($html) : $markupEnd + 1;
    }

    /**
     * A replacement by a regular expression that fails loudly: a PCRE error (a backtrack or JIT limit) must never let
     * unescaped text through or empty a page silently.
     *
     * @param string $pattern
     * @param string $replacement
     * @param string $subject
     * @return string
     * @throws UntrustedContentException the expression failed
     */
    protected static function replaceMatches(string $pattern, string $replacement, string $subject): string
    {
        $replacedSubject = preg_replace($pattern, $replacement, $subject);
        if ($replacedSubject === null) {
            throw new UntrustedContentException('A regular expression of the markdown conversion failed: ' . preg_last_error_msg());
        }
        return $replacedSubject;
    }

    /**
     * Foreign bytes as valid UTF-8: converted from a text encoding of TEXT_CHARSETS, else read as UTF-8; invalid
     * sequences replaced. Use it before {@see SafeXml::loadHtml()} with the server's charset, else the page's
     * ({@see self::findDeclaredCharsetOfHtml()}).
     *
     * @param string $text
     * @param string|null $charset the declared charset; null or a name outside TEXT_CHARSETS = UTF-8
     * @return string
     */
    public static function convertToUtf8(string $text, ?string $charset): string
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
        $title = static::collapseInline(static::replaceMatches(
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
                $headingText = static::finishLineOfText(static::collapseInline(
                    static::convertInlineChildren($blockElement, $baseUrl, $nestingDepth, false, false, $htmlMarkdownOutputBudget)
                ), true, $htmlMarkdownOutputBudget);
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
            $paragraphLine = trim(static::replaceMatches('/ {2,}/', ' ', $paragraphLine));
            if ($paragraphLine === '') {
                if ($paragraphLines !== [] && end($paragraphLines) !== '') {
                    $paragraphLines[] = '';
                }
                continue;
            }
            $paragraphLines[] = static::finishLineOfText($paragraphLine, true, $htmlMarkdownOutputBudget);
        }
        if (end($paragraphLines) === '') {
            array_pop($paragraphLines);
        }
        $markdownBlocks[] = implode("\n", $paragraphLines);
        return $markdownBlocks;
    }

    /**
     * A line of inline markdown put together (a paragraph line, a heading, a table cell): the triggers of GFM autolinks
     * broken across the nodes it was made of, at a line start also what would open a block; the characters added are
     * charged.
     *
     * @throws UntrustedContentException a regular expression failed
     */
    protected static function finishLineOfText(string $inlineMarkdown, bool $isLineStart, HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget): string
    {
        $finishedLine = static::breakAutolinkTriggers($inlineMarkdown);
        if ($isLineStart) {
            $finishedLine = static::escapeMarkdownLineStart($finishedLine);
        }
        $htmlMarkdownOutputBudget->chargeCharacters(strlen($finishedLine) - strlen($inlineMarkdown));
        return $finishedLine;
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
        $preformattedText = static::replaceMatches('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', str_replace(["\r\n", "\r"], "\n", $preformattedText));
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
     * the target can neither end the link early, run into what follows, nor split a table row; `&` is written `&amp;`
     * (a renderer decodes entities in a target: the page's `&#64;` stays those characters, never an `@` that changes the
     * host).
     *
     * @param string $absoluteUrl
     * @return string
     * @throws UntrustedContentException a regular expression failed
     */
    protected static function encodeLinkTarget(string $absoluteUrl): string
    {
        $encodedTarget = preg_replace_callback(
            static::LINK_TARGET_UNENCODED_CHARACTERS_PATTERN,
            static fn(array $characterMatches): string => sprintf('%%%02X', ord($characterMatches[0])),
            $absoluteUrl
        );
        if ($encodedTarget === null) {
            throw new UntrustedContentException('A regular expression of the markdown conversion failed: ' . preg_last_error_msg());
        }
        // a renderer decodes entities in a target: `&` is written `&amp;`, so `&#64;` of the page never becomes `@`
        return str_replace('&', '&amp;', $encodedTarget);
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
                    : static::finishLineOfText(
                        static::collapseInline(static::convertInlineChildren($cellNode, $baseUrl, $nestingDepth + 2, false, false, $htmlMarkdownOutputBudget)),
                        false,
                        $htmlMarkdownOutputBudget
                    );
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
        $style = strtolower(static::replaceMatches('/\s+/', '', $domElement->getAttribute('style')));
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
            $lastLine = rtrim(substr($lastLine, 0, static::findBalancedPrefixLengthOfLine($lastLine)));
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
                $openFencePrefix = static::replaceMatches('/[^\s>]/', ' ', $fenceMatches[1]);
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
            } elseif ($character === '&') {
                // an entity of the converter (`&lt;`, `&#8203;`) is kept whole or not at all
                $entityLength = strpos(substr($line, $position, 9), ';');
                if ($entityLength === false) {
                    break;
                }
                $position += $entityLength + 1;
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
            return mb_substr(static::replaceMatches('/\s+/u', ' ', $text), 0, $maxCharacters);
        }
        $collapsedText = '';
        $offset = 0;
        while ($offset < $textLength && mb_strlen($collapsedText) <= $maxCharacters) {
            $chunkEnd = min($textLength, $offset + static::WHITE_SPACE_COLLAPSE_CHUNK_BYTES);
            // never inside a UTF-8 sequence
            while ($chunkEnd < $textLength && (ord($text[$chunkEnd]) & 0xC0) === 0x80) {
                $chunkEnd++;
            }
            $collapsedText .= static::replaceMatches('/\s+/u', ' ', substr($text, $offset, $chunkEnd - $offset));
            $offset = $chunkEnd;
        }
        // a white space run across two chunks
        return mb_substr(static::replaceMatches('/\s+/u', ' ', $collapsedText), 0, $maxCharacters);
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
        return trim(static::replaceMatches('/\s+/u', ' ', $text));
    }
}
