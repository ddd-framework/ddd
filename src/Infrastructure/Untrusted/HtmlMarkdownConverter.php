<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Untrusted;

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
 * the markdown's length.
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
        $markdown = static::normalizeMarkdown(static::convertChildren($contentRoot, $linkBaseUrl, 0, 0));
        static::applyMarkdownCap($htmlMarkdown, $markdown, $maxMarkdownCharacters);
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
        static::applyMarkdownCap($htmlMarkdown, static::normalizeMarkdown($plainText), $maxMarkdownCharacters);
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
            return preg_match('#^https?://[^/?\#]#i', $href) === 1 ? $href : null;
        }
        $baseParts = parse_url($baseUrl);
        if (!is_array($baseParts) || !isset($baseParts['scheme'], $baseParts['host'])) {
            return null;
        }
        $scheme = strtolower($baseParts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        if (str_starts_with($href, '//')) {
            return preg_match('#^//[^/?\#]#', $href) === 1 ? $scheme . ':' . $href : null;
        }
        $origin = $scheme . '://' . $baseParts['host'] . (isset($baseParts['port']) ? ':' . $baseParts['port'] : '');
        $basePath = $baseParts['path'] ?? '/';
        if (str_starts_with($href, '?')) {
            return $origin . $basePath . $href;
        }
        if (str_starts_with($href, '/')) {
            return $origin . static::removeDotSegments($href);
        }
        $baseDirectory = str_ends_with($basePath, '/') ? $basePath : (string)preg_replace('#/[^/]*$#', '/', $basePath);
        return $origin . static::removeDotSegments(($baseDirectory === '' ? '/' : $baseDirectory) . $href);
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
            foreach ($mainRegionNodes === false ? [] : $mainRegionNodes as $mainRegionNode) {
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

    protected static function convertChildren(DOMNode $parentNode, string $baseUrl, int $listDepth, int $nestingDepth): string
    {
        $markdown = '';
        foreach ($parentNode->childNodes as $childNode) {
            $markdown .= static::convertNode($childNode, $baseUrl, $listDepth, $nestingDepth + 1);
        }
        return $markdown;
    }

    protected static function convertNode(DOMNode $domNode, string $baseUrl, int $listDepth, int $nestingDepth): string
    {
        if ($domNode instanceof DOMText) {
            return (string)preg_replace('/\s+/u', ' ', $domNode->data);
        }
        if (!$domNode instanceof DOMElement) {
            return '';
        }
        $tagName = strtolower($domNode->tagName);
        if (in_array($tagName, static::SKIPPED_ELEMENTS, true) || static::isHidden($domNode)) {
            return '';
        }
        if ($nestingDepth > static::MAX_NESTING_DEPTH) {
            return ' ' . static::collapseInline(static::findVisibleText($domNode)) . ' ';
        }
        switch ($tagName) {
            case 'h1':
            case 'h2':
            case 'h3':
            case 'h4':
            case 'h5':
            case 'h6':
                $headingText = static::collapseInline(static::convertChildren($domNode, $baseUrl, $listDepth, $nestingDepth));
                return $headingText === '' ? '' : "\n\n" . str_repeat('#', (int)substr($tagName, 1)) . ' ' . $headingText . "\n\n";
            case 'br':
                return "\n";
            case 'hr':
                return "\n\n---\n\n";
            case 'strong':
            case 'b':
                return static::wrapInline(static::convertChildren($domNode, $baseUrl, $listDepth, $nestingDepth), '**');
            case 'em':
            case 'i':
                return static::wrapInline(static::convertChildren($domNode, $baseUrl, $listDepth, $nestingDepth), '*');
            case 'code':
                return static::wrapInline(static::findVisibleText($domNode), '`');
            case 'pre':
                return static::convertPreformatted($domNode);
            case 'blockquote':
                $quotedText = trim(static::normalizeMarkdown(static::convertChildren($domNode, $baseUrl, $listDepth, $nestingDepth)));
                return $quotedText === '' ? '' : "\n\n> " . str_replace("\n", "\n> ", $quotedText) . "\n\n";
            case 'a':
                return static::convertLink($domNode, $baseUrl, $listDepth, $nestingDepth);
            case 'ul':
            case 'ol':
                return static::convertList($domNode, $baseUrl, $listDepth, $nestingDepth, $tagName === 'ol');
            case 'li':
                return "\n" . str_repeat('  ', $listDepth) . '- ' . trim(static::convertChildren($domNode, $baseUrl, $listDepth + 1, $nestingDepth)) . "\n";
            case 'table':
                return static::convertTable($domNode, $baseUrl, $nestingDepth);
            default:
                $childrenMarkdown = static::convertChildren($domNode, $baseUrl, $listDepth, $nestingDepth);
                return in_array($tagName, static::BLOCK_ELEMENTS, true) ? "\n\n" . $childrenMarkdown . "\n\n" : $childrenMarkdown;
        }
    }

    protected static function convertPreformatted(DOMElement $preElement): string
    {
        $preformattedText = trim(static::findVisibleText($preElement), "\n");
        if (trim($preformattedText) === '') {
            return '';
        }
        // a fence longer than any backtick run inside, so the content cannot close it
        preg_match_all('/`+/', $preformattedText, $backtickRunMatches);
        $longestBacktickRun = max([0, ...array_map('strlen', $backtickRunMatches[0])]);
        $fence = str_repeat('`', max(3, $longestBacktickRun + 1));
        return "\n\n" . $fence . "\n" . $preformattedText . "\n" . $fence . "\n\n";
    }

    protected static function convertLink(DOMElement $linkElement, string $baseUrl, int $listDepth, int $nestingDepth): string
    {
        $linkText = static::collapseInline(static::convertChildren($linkElement, $baseUrl, $listDepth, $nestingDepth));
        if ($linkText === '') {
            return '';
        }
        $absoluteUrl = static::resolveHttpUrl($linkElement->getAttribute('href'), $baseUrl);
        if ($absoluteUrl === null) {
            return $linkText;
        }
        $escapedLinkText = str_replace(['\\', '[', ']'], ['\\\\', '\\[', '\\]'], $linkText);
        $escapedUrl = str_replace([' ', '(', ')', '<', '>', '"', '`'], ['%20', '%28', '%29', '%3C', '%3E', '%22', '%60'], $absoluteUrl);
        return '[' . $escapedLinkText . '](' . $escapedUrl . ')';
    }

    protected static function convertList(DOMElement $listElement, string $baseUrl, int $listDepth, int $nestingDepth, bool $isOrdered): string
    {
        $markdown = "\n";
        $itemNumber = 0;
        foreach ($listElement->childNodes as $childNode) {
            if (!$childNode instanceof DOMElement) {
                continue;
            }
            if (strtolower($childNode->tagName) !== 'li') {
                $markdown .= static::convertNode($childNode, $baseUrl, $listDepth, $nestingDepth + 1);
                continue;
            }
            if (static::isHidden($childNode)) {
                continue;
            }
            $itemText = trim(static::normalizeMarkdown(static::convertChildren($childNode, $baseUrl, $listDepth + 1, $nestingDepth + 1)));
            if ($itemText === '') {
                continue;
            }
            $itemNumber++;
            $marker = $isOrdered ? $itemNumber . '.' : '-';
            $markdown .= str_repeat('  ', $listDepth) . $marker . ' ' . str_replace("\n", "\n" . str_repeat('  ', $listDepth + 1), $itemText) . "\n";
        }
        return $listDepth === 0 ? "\n" . $markdown . "\n" : $markdown;
    }

    protected static function convertTable(DOMElement $tableElement, string $baseUrl, int $nestingDepth): string
    {
        $tableRows = [];
        $domXPath = new DOMXPath($tableElement->ownerDocument);
        // the rows of this table, not of a table nested in one of its cells
        $rowNodes = $domXPath->query('./tr | ./thead/tr | ./tbody/tr | ./tfoot/tr', $tableElement);
        foreach ($rowNodes === false ? [] : $rowNodes as $rowNode) {
            if (!$rowNode instanceof DOMElement || static::isHidden($rowNode)) {
                continue;
            }
            $cellTexts = [];
            foreach ($rowNode->childNodes as $cellNode) {
                if ($cellNode instanceof DOMElement && in_array(strtolower($cellNode->tagName), ['td', 'th'], true)) {
                    $cellMarkdown = static::isHidden($cellNode) ? '' : static::convertChildren($cellNode, $baseUrl, 0, $nestingDepth + 2);
                    $cellTexts[] = str_replace('|', '\\|', static::collapseInline($cellMarkdown));
                }
            }
            if ($cellTexts !== [] && implode('', $cellTexts) !== '') {
                $tableRows[] = $cellTexts;
            }
        }
        if ($tableRows === []) {
            return '';
        }
        $columnCount = max(array_map('count', $tableRows));
        $lines = [];
        foreach ($tableRows as $rowIndex => $cellTexts) {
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

    /**
     * Removes `.` and `..` segments of a path (RFC 3986 5.2.4), the query and fragment kept.
     */
    protected static function removeDotSegments(string $pathWithQuery): string
    {
        $queryStart = strcspn($pathWithQuery, '?#');
        $path = substr($pathWithQuery, 0, $queryStart);
        $outputSegments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if (count($outputSegments) > 1) {
                    array_pop($outputSegments);
                }
                continue;
            }
            $outputSegments[] = $segment;
        }
        $normalizedPath = implode('/', $outputSegments);
        if (preg_match('#/\.\.?$#', $path) === 1) {
            $normalizedPath .= '/';
        }
        if (!str_starts_with($normalizedPath, '/')) {
            $normalizedPath = '/' . $normalizedPath;
        }
        return $normalizedPath . substr($pathWithQuery, $queryStart);
    }

    protected static function applyMarkdownCap(HtmlMarkdown $htmlMarkdown, string $markdown, int $maxMarkdownCharacters): void
    {
        if (mb_strlen($markdown) > $maxMarkdownCharacters) {
            $markdown = rtrim(mb_substr($markdown, 0, max(0, $maxMarkdownCharacters)));
            $htmlMarkdown->isTruncated = true;
        }
        $htmlMarkdown->markdown = $markdown;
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
