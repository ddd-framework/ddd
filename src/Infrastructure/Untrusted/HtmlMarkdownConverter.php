<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Untrusted;

use DDD\Infrastructure\Http\UrlReferenceResolver;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;
use ValueError;

/**
 * A foreign HTML page as markdown for a model: the main content (`main`, `[role=main]` or `article` when it carries
 * text, else `body`), the title, headings, paragraphs, lists, tables, quotes, code and links with absolute http(s)
 * targets only. Scripts, styles, navigation, footers, forms, frames, pictures and hidden elements are dropped.
 *
 * The HTML is parsed only through {@see SafeXml::loadHtml()} (no network, no DTD, no entity expansion); nothing of it
 * is executed or followed. Caps: the HTML before parsing, the nesting depth walked (deeper content becomes plain text),
 * the markdown's length — enforced while the markdown is built ({@see HtmlMarkdownOutputBudget}), not only at the end,
 * so no page costs more memory than its cap — and the rows and columns of a table.
 */
class HtmlMarkdownConverter
{
    /** @var int HTML bytes parsed at most; longer HTML is cut first */
    public const int DEFAULT_MAX_HTML_BYTES = 5242880;

    /** @var int Characters of markdown at most; longer markdown is cut */
    public const int DEFAULT_MAX_MARKDOWN_CHARACTERS = 100000;

    /** @var int Element depth walked; the text of deeper elements is kept as plain text */
    public const int MAX_NESTING_DEPTH = 64;

    /** @var int Characters of the title at most */
    public const int MAX_TITLE_CHARACTERS = 300;

    /** @var int Characters a main region needs to stand for the page instead of the body */
    public const int MAIN_REGION_MIN_CHARACTERS = 200;

    /** @var int Leading bytes searched for a `<meta charset>` when the caller knows no charset */
    public const int CHARSET_PRESCAN_BYTES = 1024;

    /** @var string A charset a `<meta>` declares (`charset="…"` or the `http-equiv` Content-Type form); group 2 = the name */
    public const string META_CHARSET_PATTERN = '/(<meta\s[^>]*charset\s*=\s*["\']?\s*)([a-z0-9][a-z0-9._:+-]{0,39})/i';

    /** @var int Characters of a link target at most; a longer one is left out (the text stays) */
    public const int MAX_LINK_URL_CHARACTERS = 2048;

    /** @var int Columns of a table kept at most; further cells are left out (and the result marked truncated) */
    public const int MAX_TABLE_COLUMNS = 64;

    /** @var int Rows of a table kept at most; further rows are left out (and the result marked truncated) */
    public const int MAX_TABLE_ROWS = 1000;

    /** @var int Candidates per main-region query (`main`, `[role=main]`, `article`) whose text is measured at most */
    public const int MAX_MAIN_REGION_CANDIDATES = 32;

    /** @var string[] Elements whose whole subtree is dropped */
    public const array SKIPPED_ELEMENTS = [
        'script', 'style', 'noscript', 'template', 'svg', 'math', 'canvas', 'iframe', 'frame', 'frameset', 'object',
        'embed', 'applet', 'nav', 'footer', 'aside', 'form', 'button', 'select', 'input', 'textarea', 'dialog', 'head',
        'img', 'picture', 'video', 'audio', 'source', 'track', 'map', 'link', 'meta', 'base',
    ];

    /** @var string[] Elements that start a new block */
    public const array BLOCK_ELEMENTS = [
        'p', 'div', 'section', 'article', 'main', 'header', 'figure', 'figcaption', 'address', 'details', 'summary',
        'dl', 'dt', 'dd', 'center', 'body', 'html',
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
            $html = substr($html, 0, $maxHtmlBytes);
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
        $markdown = static::normalizeMarkdown(static::convertChildren($contentRoot, $linkBaseUrl, 0, 0, $htmlMarkdownOutputBudget));
        static::applyMarkdownCap($htmlMarkdown, $markdown, $maxMarkdownCharacters);
        if ($htmlMarkdownOutputBudget->isTruncated) {
            $htmlMarkdown->isTruncated = true;
        }
        return $htmlMarkdown;
    }

    /**
     * Foreign plain text (a `text/plain` document) as markdown: line ends normalised, blank runs collapsed.
     *
     * @param string $text
     * @param string $baseUrl
     * @param string|null $charset the declared charset; null = UTF-8 (invalid bytes replaced)
     * @param int $maxMarkdownCharacters
     * @return HtmlMarkdown
     */
    public static function convertPlainTextToMarkdown(
        string $text,
        string $baseUrl,
        ?string $charset = null,
        int $maxMarkdownCharacters = self::DEFAULT_MAX_MARKDOWN_CHARACTERS
    ): HtmlMarkdown {
        $htmlMarkdown = new HtmlMarkdown();
        $htmlMarkdown->baseUrl = $baseUrl;
        $plainText = (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', static::convertToUtf8($text, $charset));
        $plainTextLines = explode("\n", str_replace(["\r\n", "\r"], "\n", $plainText));
        // markdown syntax in the text (a `[x](javascript:…)`, raw HTML) stays text
        $escapedText = implode("\n", array_map(static fn(string $line): string => static::escapeMarkdownText($line), $plainTextLines));
        static::applyMarkdownCap($htmlMarkdown, static::normalizeMarkdown($escapedText), $maxMarkdownCharacters);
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
     * Literal text as markdown that shows exactly this text: backslash, backtick, `*`, `[`, `]`, `<`, `>` and an `&`
     * that starts an entity are escaped everywhere, `_` where it could start or end emphasis (not inside a word), and
     * at the start of the text what would open a block (a heading `#`, a list marker `-` `+` `1.` `1)`, a setext or
     * thematic line of `-` `=` `~`). So text can never become a link, an image, a code span, an autolink or raw HTML.
     *
     * @param string $text one line of text
     * @return string
     */
    public static function escapeMarkdownText(string $text): string
    {
        $escapedText = (string)preg_replace('/[\\\\`*\[\]<>]|&(?=#?[a-z0-9]+;)/iu', '\\\\$0', $text);
        $escapedText = (string)preg_replace('/(?<![\p{L}\p{N}])_|_(?![\p{L}\p{N}])/u', '\\\\_', $escapedText);
        return (string)preg_replace(
            '/^(\s*)(?=#{1,6}(?:\s|$)|[-+=](?:\s|$)|[-=~]{2}|\d{1,9}[.)](?:\s|$))((?:\d{1,9})?)/u',
            '$1$2\\\\',
            $escapedText
        );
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
     * Foreign bytes as valid UTF-8: converted from a known charset, else invalid sequences replaced.
     *
     * @param string $text
     * @param string|null $charset
     * @return string
     */
    protected static function convertToUtf8(string $text, ?string $charset): string
    {
        $charset = $charset === null ? null : strtolower($charset);
        if ($charset !== null && !in_array($charset, ['utf-8', 'utf8', 'us-ascii', 'ascii'], true)) {
            try {
                $convertedText = mb_convert_encoding($text, 'UTF-8', $charset === 'iso-8859-1' || $charset === 'latin1' ? 'Windows-1252' : $charset);
                return mb_scrub($convertedText, 'UTF-8');
            } catch (ValueError) {
                // an unknown charset name: read the bytes as UTF-8
            }
        }
        return mb_scrub($text, 'UTF-8');
    }

    protected static function findTitle(DOMDocument $domDocument): ?string
    {
        $titleElement = $domDocument->getElementsByTagName('title')->item(0);
        if ($titleElement === null) {
            return null;
        }
        $title = static::collapseInline($titleElement->textContent);
        return $title !== '' ? mb_substr($title, 0, static::MAX_TITLE_CHARACTERS) : null;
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
            if (in_array(strtolower($ancestorNode->tagName), static::SKIPPED_ELEMENTS, true) || static::isHidden($ancestorNode)) {
                return true;
            }
        }
        return false;
    }

    protected static function convertChildren(
        DOMNode $parentNode,
        string $baseUrl,
        int $listDepth,
        int $nestingDepth,
        HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget
    ): string {
        $markdown = '';
        foreach ($parentNode->childNodes as $childNode) {
            if ($htmlMarkdownOutputBudget->isExhausted()) {
                break;
            }
            $markdown .= static::convertNode($childNode, $baseUrl, $listDepth, $nestingDepth + 1, $htmlMarkdownOutputBudget);
        }
        return $markdown;
    }

    protected static function convertNode(
        DOMNode $domNode,
        string $baseUrl,
        int $listDepth,
        int $nestingDepth,
        HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget
    ): string {
        if ($domNode instanceof DOMText) {
            $text = (string)preg_replace('/\s+/u', ' ', $domNode->data);
            // white space between tags collapses away later: only text with content is charged
            if (trim($text) === '') {
                return $text;
            }
            // the page's text stays text: no link, image, code span, raw HTML or block of markdown comes out of it
            $escapedText = static::escapeMarkdownText($text);
            $htmlMarkdownOutputBudget->chargeMarkdown($escapedText);
            return $escapedText;
        }
        if (!$domNode instanceof DOMElement) {
            return '';
        }
        $tagName = strtolower($domNode->tagName);
        if (in_array($tagName, static::SKIPPED_ELEMENTS, true) || static::isHidden($domNode)) {
            return '';
        }
        if ($nestingDepth > static::MAX_NESTING_DEPTH) {
            $deepText = static::escapeMarkdownText(static::collapseInline(static::findVisibleText($domNode)));
            $htmlMarkdownOutputBudget->chargeMarkdown($deepText);
            return ' ' . $deepText . ' ';
        }
        switch ($tagName) {
            case 'h1':
            case 'h2':
            case 'h3':
            case 'h4':
            case 'h5':
            case 'h6':
                $headingText = static::collapseInline(static::convertChildren($domNode, $baseUrl, $listDepth, $nestingDepth, $htmlMarkdownOutputBudget));
                return $headingText === '' ? '' : "\n\n" . str_repeat('#', (int)substr($tagName, 1)) . ' ' . $headingText . "\n\n";
            case 'br':
                return "\n";
            case 'hr':
                return "\n\n---\n\n";
            case 'strong':
            case 'b':
                return static::wrapInline(static::convertChildren($domNode, $baseUrl, $listDepth, $nestingDepth, $htmlMarkdownOutputBudget), '**');
            case 'em':
            case 'i':
                return static::wrapInline(static::convertChildren($domNode, $baseUrl, $listDepth, $nestingDepth, $htmlMarkdownOutputBudget), '*');
            case 'code':
                $codeText = static::findVisibleText($domNode);
                $htmlMarkdownOutputBudget->chargeMarkdown($codeText);
                return static::wrapCodeSpan($codeText);
            case 'pre':
                return static::convertPreformatted($domNode, $htmlMarkdownOutputBudget);
            case 'blockquote':
                $quotedText = trim(static::normalizeMarkdown(static::convertChildren($domNode, $baseUrl, $listDepth, $nestingDepth, $htmlMarkdownOutputBudget)));
                // every quote level adds its marker to every line it holds
                $htmlMarkdownOutputBudget->chargeCharacters(2 * (substr_count($quotedText, "\n") + 1));
                return $quotedText === '' ? '' : "\n\n> " . str_replace("\n", "\n> ", $quotedText) . "\n\n";
            case 'a':
                return static::convertLink($domNode, $baseUrl, $listDepth, $nestingDepth, $htmlMarkdownOutputBudget);
            case 'ul':
            case 'ol':
                return static::convertList($domNode, $baseUrl, $listDepth, $nestingDepth, $tagName === 'ol', $htmlMarkdownOutputBudget);
            case 'li':
                $htmlMarkdownOutputBudget->chargeCharacters(2 * $listDepth);
                return "\n" . str_repeat('  ', $listDepth) . '- ' . trim(static::convertChildren($domNode, $baseUrl, $listDepth + 1, $nestingDepth, $htmlMarkdownOutputBudget)) . "\n";
            case 'table':
                return static::convertTable($domNode, $baseUrl, $nestingDepth, $htmlMarkdownOutputBudget);
            default:
                $childrenMarkdown = static::convertChildren($domNode, $baseUrl, $listDepth, $nestingDepth, $htmlMarkdownOutputBudget);
                return in_array($tagName, static::BLOCK_ELEMENTS, true) ? "\n\n" . $childrenMarkdown . "\n\n" : $childrenMarkdown;
        }
    }

    protected static function convertPreformatted(DOMElement $preElement, HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget): string
    {
        $preformattedText = trim(static::findVisibleText($preElement), "\n");
        if (trim($preformattedText) === '') {
            return '';
        }
        $htmlMarkdownOutputBudget->chargeMarkdown($preformattedText);
        // a fence longer than any backtick run inside, so the content cannot close it
        preg_match_all('/`+/', $preformattedText, $backtickRunMatches);
        $longestBacktickRun = max([0, ...array_map('strlen', $backtickRunMatches[0])]);
        $fence = str_repeat('`', max(3, $longestBacktickRun + 1));
        return "\n\n" . $fence . "\n" . $preformattedText . "\n" . $fence . "\n\n";
    }

    protected static function convertLink(
        DOMElement $linkElement,
        string $baseUrl,
        int $listDepth,
        int $nestingDepth,
        HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget
    ): string {
        $linkText = static::collapseInline(static::convertChildren($linkElement, $baseUrl, $listDepth, $nestingDepth, $htmlMarkdownOutputBudget));
        if ($linkText === '') {
            return '';
        }
        $absoluteUrl = static::resolveHttpUrl($linkElement->getAttribute('href'), $baseUrl);
        if ($absoluteUrl === null) {
            return $linkText;
        }
        $escapedUrl = str_replace([' ', '(', ')', '<', '>', '"', '`'], ['%20', '%28', '%29', '%3C', '%3E', '%22', '%60'], $absoluteUrl);
        // a short relative href becomes a long absolute target: the target is charged, not the href
        $htmlMarkdownOutputBudget->chargeCharacters(strlen($escapedUrl) + 4);
        // the link text is converted markdown whose text is escaped already: no `]` of the page closes the link early
        return '[' . $linkText . '](' . $escapedUrl . ')';
    }

    protected static function convertList(
        DOMElement $listElement,
        string $baseUrl,
        int $listDepth,
        int $nestingDepth,
        bool $isOrdered,
        HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget
    ): string {
        $markdown = "\n";
        $itemNumber = 0;
        foreach ($listElement->childNodes as $childNode) {
            if ($htmlMarkdownOutputBudget->isExhausted()) {
                break;
            }
            if (!$childNode instanceof DOMElement) {
                continue;
            }
            if (strtolower($childNode->tagName) !== 'li') {
                $markdown .= static::convertNode($childNode, $baseUrl, $listDepth, $nestingDepth + 1, $htmlMarkdownOutputBudget);
                continue;
            }
            if (static::isHidden($childNode)) {
                continue;
            }
            $itemText = trim(static::normalizeMarkdown(static::convertChildren($childNode, $baseUrl, $listDepth + 1, $nestingDepth + 1, $htmlMarkdownOutputBudget)));
            if ($itemText === '') {
                continue;
            }
            $itemNumber++;
            $marker = $isOrdered ? $itemNumber . '.' : '-';
            // the marker and the indent of every line of the item (a nested list is indented again at each level)
            $htmlMarkdownOutputBudget->chargeCharacters(2 * $listDepth + strlen($marker) + 1 + substr_count($itemText, "\n") * 2 * ($listDepth + 1));
            $markdown .= str_repeat('  ', $listDepth) . $marker . ' ' . str_replace("\n", "\n" . str_repeat('  ', $listDepth + 1), $itemText) . "\n";
        }
        return $listDepth === 0 ? "\n" . $markdown . "\n" : $markdown;
    }

    protected static function convertTable(DOMElement $tableElement, string $baseUrl, int $nestingDepth, HtmlMarkdownOutputBudget $htmlMarkdownOutputBudget): string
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
                $cellMarkdown = static::isHidden($cellNode) ? '' : static::convertChildren($cellNode, $baseUrl, 0, $nestingDepth + 2, $htmlMarkdownOutputBudget);
                $cellTexts[] = str_replace('|', '\\|', static::collapseInline($cellMarkdown));
            }
            if ($cellTexts !== [] && implode('', $cellTexts) !== '') {
                $tableRows[] = $cellTexts;
            }
        }
        if ($tableRows === []) {
            return '';
        }
        // at most MAX_TABLE_COLUMNS: the padding of a row is bounded before it is built, and charged line by line
        $columnCount = max(array_map('count', $tableRows));
        $lines = [];
        foreach ($tableRows as $rowIndex => $cellTexts) {
            $paddedCellCount = $columnCount - count($cellTexts);
            $htmlMarkdownOutputBudget->chargeCharacters(3 * $columnCount + 1 + 3 * $paddedCellCount + ($rowIndex === 0 ? 6 * $columnCount + 1 : 0));
            if ($rowIndex > 0 && $htmlMarkdownOutputBudget->isExhausted()) {
                break;
            }
            $lines[] = '| ' . implode(' | ', array_pad($cellTexts, $columnCount, '')) . ' |';
            if ($rowIndex === 0) {
                $lines[] = '|' . str_repeat(' --- |', $columnCount);
            }
        }
        return "\n\n" . implode("\n", $lines) . "\n\n";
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
     * nested subtree costs no stack).
     */
    protected static function findVisibleText(DOMElement $domElement): string
    {
        $visibleText = '';
        $pendingNodes = [$domElement];
        while ($pendingNodes !== []) {
            $pendingNode = array_pop($pendingNodes);
            if ($pendingNode instanceof DOMText) {
                $visibleText .= $pendingNode->data;
                continue;
            }
            if (!$pendingNode instanceof DOMElement
                || ($pendingNode !== $domElement && (in_array(strtolower($pendingNode->tagName), static::SKIPPED_ELEMENTS, true) || static::isHidden($pendingNode)))
            ) {
                continue;
            }
            for ($childNode = $pendingNode->lastChild; $childNode !== null; $childNode = $childNode->previousSibling) {
                $pendingNodes[] = $childNode;
            }
        }
        return $visibleText;
    }

    protected static function applyMarkdownCap(HtmlMarkdown $htmlMarkdown, string $markdown, int $maxMarkdownCharacters): void
    {
        if (mb_strlen($markdown) > $maxMarkdownCharacters) {
            $markdown = rtrim(mb_substr($markdown, 0, max(0, $maxMarkdownCharacters)));
            $htmlMarkdown->isTruncated = true;
        }
        $htmlMarkdown->markdown = $markdown;
    }

    /**
     * Inline code: a delimiter longer than any backtick run inside (CommonMark), padded with a space when the code
     * starts or ends with a backtick, so the code can never close its span.
     */
    protected static function wrapCodeSpan(string $code): string
    {
        $collapsedCode = static::collapseInline($code);
        if ($collapsedCode === '') {
            return '';
        }
        preg_match_all('/`+/', $collapsedCode, $backtickRunMatches);
        $delimiter = str_repeat('`', max([0, ...array_map('strlen', $backtickRunMatches[0])]) + 1);
        $padding = str_starts_with($collapsedCode, '`') || str_ends_with($collapsedCode, '`') ? ' ' : '';
        return $delimiter . $padding . $collapsedCode . $padding . $delimiter . ' ';
    }

    protected static function wrapInline(string $text, string $marker): string
    {
        $collapsedText = static::collapseInline($text);
        return $collapsedText === '' ? '' : $marker . $collapsedText . $marker . ' ';
    }

    protected static function collapseInline(string $text): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', $text));
    }

    protected static function normalizeMarkdown(string $markdown): string
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $markdown));
        $trimmedLines = [];
        foreach ($lines as $line) {
            $line = rtrim((string)preg_replace('/(?<=\S) {2,}/u', ' ', $line));
            // the indent of a nested list item stays; any other leading space is a leftover of the markup
            $trimmedLines[] = preg_match('/^ +(-|\d+\.) /', $line) === 1 ? $line : ltrim($line);
        }
        $markdown = (string)preg_replace("/\n{3,}/", "\n\n", implode("\n", $trimmedLines));
        // two links side by side (a menu without separators) stay two links for a reader
        return trim((string)preg_replace('/\)\[(?=[^\]]*\]\(https?:)/', ') [', $markdown));
    }
}
