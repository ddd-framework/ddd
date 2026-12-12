<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted;

use DDD\Infrastructure\Untrusted\HtmlMarkdownConverter;
use DDD\Tests\Infrastructure\Untrusted\Fixtures\ConverterMarkdownChecker;
use PHPUnit\Framework\TestCase;

/**
 * Hostile pages against the converter's guarantees: no link or image to anything but http(s), no raw HTML, the cap
 * held, time and memory bounded. The fixed pages are the escapes found by reviews; the generated ones mix hostile
 * fragments (markdown syntax, backtick and tilde runs, pipes, brackets, entities) into text, code, preformatted text,
 * links, tables, lists and quotes, each converted under many caps and read by {@see ConverterMarkdownChecker}.
 */
class HtmlMarkdownConverterHostileInputTest extends TestCase
{
    /** @var string[] Text fragments the generated pages are made of (HTML-escaped when written into a page) */
    protected const array HOSTILE_FRAGMENTS = [
        '[x](javascript:alert(1))', '<xss>', '`', '``', '```', '````', '~', '~~~', '|', '\\', ']', '[', '(', ')', '*', '**',
        '_', '#', '-', '1.', '1', '.', '>', '&lt;xss&gt;', '!', "\n", ' ', 'x', 'word', '![i](javascript:alert(2))',
        '[r]: javascript:alert(3)', '<javascript:alert(4)>', '---', '===', ':--', '    ', "\t", '\\`', '|---|---|',
        '](javascript:alert(5))', '[r]', '+', '=', '&', 'amp;', '"', "'", '<!--', '-->', '<script>alert(6)</script>',
        'javascript:alert(7)', '://', '1)', '&#60;', '\\|', '~~~ ', '```js',
    ];

    /** @var string[] Link targets of the generated pages */
    protected const array HOSTILE_HREFS = [
        'https://ok.example/a', '/rel', '?q=1', '#frag', 'javascript:alert(8)', 'data:text/html,x', '//net.example/p',
        'https://ok.example/a\\', 'https://ok.example/)(', 'https://ok.example/|x', 'https://ok.example/`x',
        " java\tscript:alert(9)", 'mailto:a@b.example', 'https://ok.example/]x[', '', 'https://ok.example/a b<c>"d\'e',
    ];

    protected const array INLINE_TAGS = ['span', 'b', 'i', 'em', 'strong', 'a', 'code', 'u', 'kbd'];

    protected const array BLOCK_TAGS = ['p', 'div', 'pre', 'ul', 'ol', 'blockquote', 'table', 'h1', 'h3', 'section', 'li'];

    /**
     * @return array<string, array{string}>
     */
    public static function provideEscapesFoundByReviews(): array
    {
        return [
            'F3 tildes from split text nodes open a fence that a pre closes' => [
                "<p><span>~</span><span>~</span><span>~</span></p><pre>\n~~~\n\n[click](javascript:alert(1))\n\n&lt;img src=x onerror=alert(1)&gt;\n</pre>",
            ],
            'F3 tildes split by comments' => ["<p>~<!-- -->~<!-- -->~</p><pre>\n~~~\n\n[click](javascript:alert(1))\n</pre>"],
            'F4a a table forged from text and code' => [
                '<p>|h1|h2|h3|<br>|---|---|---|<br><code>a | [click](javascript:alert(1)) | &lt;img src=x onerror=alert(1)&gt;</code></p>',
            ],
            'F4a a delimiter row without a leading pipe' => [
                '<p>h1 | h2 | h3<br>:-- | --- | ---<br><code>a | [click](javascript:alert(1)) | &lt;img src=x onerror=alert(1)&gt;</code></p>',
            ],
            'F4b a table that loses its blank line in an orphan item' => ['<li>x<table><tr><td>a</td></tr></table></li><code>&lt;xss&gt;|</code>'],
            'F4b a table in a nested item' => ['<ul><li>x<ul><li>y<table><tr><td>a</td></tr></table></li></ul></li></ul><code>&lt;xss&gt;|</code>'],
            'F5 a link without a target merges backtick runs' => [
                '<p><a name="x"><code>x</code></a><code>`[click](javascript:alert(1)) &lt;img src=x onerror=alert(1)&gt;</code></p>',
            ],
            'F5 a pre inside a link without a target' => ['<a href="#top"><pre>[click](javascript:alert(1))</pre></a><code>y</code>'],
            'F6 a target ending in a backslash' => ['<a href="https://ok.example/a\\">x</a><code>)&lt;xss&gt;</code>'],
            'F9 an image forged from a link' => ['<p>!<a href="https://attacker.example/p.png">alt</a></p>'],
            'a pre in a list item' => ["<ul><li><pre>a\n\n[q](javascript:q)\n\n&lt;xss&gt;</pre></li><li>b</li></ul><p>after</p>"],
            'a pre in a quote in an item' => ["<ol><li><blockquote><pre>```\n[q](javascript:q)\n</pre></blockquote></li></ol>"],
            'a table in a quote' => ['<blockquote><table><tr><td>a|b</td></tr></table></blockquote>&lt;xss&gt;|'],
            'code starting a line in a paragraph' => ['<p>x<br><code>- [y](javascript:y)</code><br><code># h</code><br><code>1. z</code></p>'],
        ];
    }

    /**
     * @dataProvider provideEscapesFoundByReviews
     */
    public function testEscapesFoundByReviewsStayText(string $html): void
    {
        $fullMarkdown = HtmlMarkdownConverter::convertHtmlToMarkdown($html, 'https://example.com/dir/page')->markdown;
        $this->assertSame([], ConverterMarkdownChecker::findViolations($fullMarkdown), $fullMarkdown);
        for ($maxMarkdownCharacters = 0; $maxMarkdownCharacters <= mb_strlen($fullMarkdown); $maxMarkdownCharacters++) {
            $markdown = HtmlMarkdownConverter::convertHtmlToMarkdown($html, 'https://example.com/dir/page', maxMarkdownCharacters: $maxMarkdownCharacters)->markdown;
            $this->assertLessThanOrEqual($maxMarkdownCharacters, mb_strlen($markdown));
            $this->assertSame([], ConverterMarkdownChecker::findViolations($markdown), $maxMarkdownCharacters . ': ' . json_encode($markdown));
        }
    }

    public function testTheReviewedEscapesComeOutAsText(): void
    {
        $tildeMarkdown = HtmlMarkdownConverter::convertHtmlToMarkdown(
            "<p><span>~</span><span>~</span><span>~</span></p><pre>\n~~~\n[click](javascript:alert(1))\n</pre>",
            'https://example.com/'
        )->markdown;
        $this->assertSame("\\~\\~\\~\n\n```\n~~~\n[click](javascript:alert(1))\n```", $tildeMarkdown);

        $tableMarkdown = HtmlMarkdownConverter::convertHtmlToMarkdown('<li>x<table><tr><td>a</td></tr></table></li><code>&lt;xss&gt;|</code>', 'https://example.com/')->markdown;
        $this->assertSame("x\n\n| a |\n| --- |\n\n\\<xss\\>\\|", $tableMarkdown);

        $backslashMarkdown = HtmlMarkdownConverter::convertHtmlToMarkdown('<a href="https://ok.example/a\\">x</a><code>)&lt;xss&gt;</code>', 'https://example.com/')->markdown;
        $this->assertSame('[x](https://ok.example/a%5C)\\)\\<xss\\>', $backslashMarkdown);

        $imageMarkdown = HtmlMarkdownConverter::convertHtmlToMarkdown('<p>!<a href="https://attacker.example/p.png">alt</a></p>', 'https://example.com/')->markdown;
        $this->assertSame('\\![alt](https://attacker.example/p.png)', $imageMarkdown);

        $encodedTarget = HtmlMarkdownConverter::convertHtmlToMarkdown('<a href="https://ok.example/a|c\'d&quot;e(f)`g{h}\\i^j&lt;k&gt;ü">t</a>', 'https://example.com/')->markdown;
        $this->assertSame('[t](https://ok.example/a%7Cc%27d%22e%28f%29%60g%7Bh%7D%5Ci%5Ej%3Ck%3E%C3%BC)', $encodedTarget);
    }

    public function testGeneratedHostilePagesRenderNoForeignLinkAndNoRawHtml(): void
    {
        mt_srand(4242);
        $checkedConversionCount = 0;
        for ($pageNumber = 0; $pageNumber < 400; $pageNumber++) {
            $html = '<body>';
            for ($topNodeCount = mt_rand(1, 6); $topNodeCount > 0; $topNodeCount--) {
                $html .= $this->generateHostileNode(0);
            }
            $html .= '</body>';
            $fullMarkdown = HtmlMarkdownConverter::convertHtmlToMarkdown($html, 'https://example.com/dir/page')->markdown;
            $caps = [HtmlMarkdownConverter::DEFAULT_MAX_MARKDOWN_CHARACTERS];
            $fullLength = mb_strlen($fullMarkdown);
            for ($capNumber = 0; $capNumber < 6 && $fullLength > 1; $capNumber++) {
                $caps[] = mt_rand(1, $fullLength - 1);
            }
            foreach ($caps as $maxMarkdownCharacters) {
                $htmlMarkdown = HtmlMarkdownConverter::convertHtmlToMarkdown($html, 'https://example.com/dir/page', maxMarkdownCharacters: $maxMarkdownCharacters);
                $caseName = 'cap ' . $maxMarkdownCharacters . ' of ' . json_encode($html) . ': ' . json_encode($htmlMarkdown->markdown);
                $this->assertLessThanOrEqual($maxMarkdownCharacters, mb_strlen($htmlMarkdown->markdown), $caseName);
                $this->assertTrue(mb_check_encoding($htmlMarkdown->markdown, 'UTF-8'), $caseName);
                $this->assertSame([], ConverterMarkdownChecker::findViolations($htmlMarkdown->markdown), $caseName);
                $checkedConversionCount++;
            }
        }
        $this->assertGreaterThan(2000, $checkedConversionCount);
    }

    public function testGeneratedHostilePlainTextStaysText(): void
    {
        mt_srand(77);
        for ($textNumber = 0; $textNumber < 300; $textNumber++) {
            $text = '';
            for ($fragmentCount = mt_rand(1, 30); $fragmentCount > 0; $fragmentCount--) {
                $text .= static::HOSTILE_FRAGMENTS[mt_rand(0, count(static::HOSTILE_FRAGMENTS) - 1)];
            }
            $maxMarkdownCharacters = mt_rand(0, 400);
            $markdown = HtmlMarkdownConverter::convertPlainTextToMarkdown($text, 'https://example.com/t.txt', maxMarkdownCharacters: $maxMarkdownCharacters)->markdown;
            $this->assertLessThanOrEqual($maxMarkdownCharacters, mb_strlen($markdown));
            $this->assertSame([], ConverterMarkdownChecker::findViolations($markdown), json_encode($text) . ': ' . json_encode($markdown));
        }
    }

    public function testTheTitleIsOneLineOfEscapedText(): void
    {
        $title = HtmlMarkdownConverter::convertHtmlToMarkdown("<title>[x](javascript:alert(1))\n# &lt;b&gt; | t</title><body>x</body>", 'https://example.com/')->title;

        $this->assertSame('\\[x\\]\\(javascript:alert\\(1\\)\\) # \\<b\\> \\| t', $title);
        $this->assertSame([], ConverterMarkdownChecker::findViolations('# ' . $title));
        $this->assertSame('\\- dash', HtmlMarkdownConverter::convertHtmlToMarkdown('<title> - dash</title>', 'https://example.com/')->title);
    }

    public function testOnlyTextEncodingsAreDecoded(): void
    {
        foreach (['utf-7', 'UTF-7', 'base64', 'html-entities', 'uuencode', 'quoted-printable', 'utf7-imap', 'utf-16'] as $refusedCharset) {
            $html = '<html><head><meta charset="' . $refusedCharset . '"></head><body><p>+ADw-b+AD4-x PGI+eDwvYj4= &amp;#60;b</p></body></html>';
            $markdown = HtmlMarkdownConverter::convertHtmlToMarkdown($html, 'https://example.com/')->markdown;
            $this->assertSame('\\+ADw-b+AD4-x PGI+eDwvYj4= \\&#60;b', $markdown, $refusedCharset);
            $this->assertSame('a+ADw-b', HtmlMarkdownConverter::convertPlainTextToMarkdown('a+ADw-b', 'https://example.com/', $refusedCharset)->markdown, $refusedCharset);
        }
        $this->assertSame('Käse €', HtmlMarkdownConverter::convertPlainTextToMarkdown("K\xE4se \x80", 'https://example.com/', 'ISO-8859-1')->markdown);
        $this->assertSame('Привет', HtmlMarkdownConverter::convertPlainTextToMarkdown("\xF0\xD2\xC9\xD7\xC5\xD4", 'https://example.com/', 'koi8-r')->markdown);
        $this->assertSame('日本', HtmlMarkdownConverter::convertPlainTextToMarkdown("\x93\xFA\x96\x7B", 'https://example.com/', 'Shift_JIS')->markdown);
    }

    public function testNestedQuotesAndListsOverLongPreformattedTextStayLinear(): void
    {
        $nestedPages = [
            'blockquote x 60' => '<body>' . str_repeat('<blockquote>', 60) . '<pre>' . str_repeat(')[', 49000) . '</pre>',
            'list x 30' => '<body>' . str_repeat('<ul><li>', 30) . '<pre>' . str_repeat(')[', 49000) . '</pre>',
            'text of )[ in quotes' => '<body>' . str_repeat('<blockquote>', 60) . '<p>' . str_repeat(')[ ', 30000) . '</p>',
        ];
        foreach ($nestedPages as $pageName => $html) {
            $startedAt = microtime(true);
            $htmlMarkdown = HtmlMarkdownConverter::convertHtmlToMarkdown($html, 'https://example.com/');
            $this->assertLessThan(1.0, microtime(true) - $startedAt, $pageName . ' (' . strlen($html) . ' bytes) took too long');
            $this->assertLessThanOrEqual(HtmlMarkdownConverter::DEFAULT_MAX_MARKDOWN_CHARACTERS, mb_strlen($htmlMarkdown->markdown));
            $this->assertSame([], ConverterMarkdownChecker::findViolations($htmlMarkdown->markdown), $pageName);
        }
    }

    public function testPlainTextIsReadOnlyUpToItsCaps(): void
    {
        $hostileTexts = [
            'line ends only' => str_repeat("\n", 5 * 1024 * 1024),
            'short lines' => str_repeat("a\n", 2 * 1024 * 1024),
            'one long line' => str_repeat('a ', 2 * 1024 * 1024),
            'carriage returns and blanks' => str_repeat("\r\n \t\r", 1024 * 1024),
        ];
        foreach ($hostileTexts as $textName => $text) {
            gc_collect_cycles();
            memory_reset_peak_usage();
            $memoryBefore = memory_get_usage();
            $startedAt = microtime(true);
            $htmlMarkdown = HtmlMarkdownConverter::convertPlainTextToMarkdown($text, 'https://example.com/t.txt', maxMarkdownCharacters: 1000);
            $peakGrowthBytes = memory_get_peak_usage() - $memoryBefore;

            $this->assertLessThan(1.0, microtime(true) - $startedAt, $textName);
            $this->assertLessThanOrEqual(1000, mb_strlen($htmlMarkdown->markdown), $textName);
            // copies of the input cut to its byte cap (cut, converted, normalised), nothing that grows with the line count
            $this->assertLessThan(4 * HtmlMarkdownConverter::DEFAULT_MAX_HTML_BYTES, $peakGrowthBytes, $textName . ': ' . round($peakGrowthBytes / 1048576, 1) . ' MB');
            $this->assertTrue($htmlMarkdown->isTruncated || $textName === 'line ends only' || $textName === 'carriage returns and blanks', $textName);
        }
        $this->assertTrue(HtmlMarkdownConverter::convertPlainTextToMarkdown(str_repeat('b', 300), 'https://example.com/', maxTextBytes: 100)->isTruncated);
    }

    public function testMarkupWithoutTextCostsNoMemoryBeyondTheCap(): void
    {
        $htmlPages = [
            'empty lists' => str_repeat('<ul></ul>', 40000),
            'lists of empty items' => str_repeat('<ul><li> </li></ul>', 20000),
            'nested empty quotes' => str_repeat('<blockquote><p> </p></blockquote>', 20000),
            'breaks in items' => str_repeat('<ul><li>x<br><br><br></li></ul>', 15000),
            'white space between spans' => str_repeat("<span> </span>\n", 45000),
        ];
        foreach ($htmlPages as $pageName => $html) {
            gc_collect_cycles();
            memory_reset_peak_usage();
            $memoryBefore = memory_get_usage();
            $htmlMarkdown = HtmlMarkdownConverter::convertHtmlToMarkdown('<body>' . $html . '</body>', 'https://example.com/', maxMarkdownCharacters: 1000);
            $peakGrowthBytes = memory_get_peak_usage() - $memoryBefore;

            $this->assertLessThanOrEqual(1000, mb_strlen($htmlMarkdown->markdown), $pageName);
            // the input copies before parsing aside, nothing is built beyond the cap
            $this->assertLessThan(6 * 1024 * 1024, $peakGrowthBytes, $pageName . ': ' . round($peakGrowthBytes / 1048576, 1) . ' MB');
        }
    }

    public function testTheParserGetsBoundedMarkupOnly(): void
    {
        $attributeNames = '';
        for ($attributeNumber = 0; strlen($attributeNames) < 1500000; $attributeNumber++) {
            $attributeNames .= 'a' . base_convert((string)$attributeNumber, 10, 36) . ' ';
        }
        $fewAttributes = implode(' ', array_slice(explode(' ', $attributeNames), 0, HtmlMarkdownConverter::MAX_TAG_ATTRIBUTES));
        $htmlPages = [
            // the parser compares every attribute of a tag with the ones before it: minutes for this tag alone
            'one tag of many attributes' => '<body><p>before</p><p ' . $attributeNames . '>x</p>',
            'many tags of many attributes' => '<body><p>before</p>' . str_repeat('<p ' . $fewAttributes . '>x</p>', 2000),
            'many tags' => '<body><p>before</p>' . str_repeat('<p>', 600000),
            'quoted values hiding no tag end' => '<body><p>before</p>' . str_repeat('<p a=">" b=\'>\' ' . $fewAttributes . '>x</p>', 1000),
        ];
        foreach ($htmlPages as $pageName => $html) {
            $startedAt = microtime(true);
            $htmlMarkdown = HtmlMarkdownConverter::convertHtmlToMarkdown($html, 'https://example.com/');
            $this->assertLessThan(1.5, microtime(true) - $startedAt, $pageName);
            $this->assertTrue($htmlMarkdown->isTruncated, $pageName);
            $this->assertStringStartsWith('before', $htmlMarkdown->markdown, $pageName);
        }
        $withinLimits = '<body>' . str_repeat('<p a b c>x</p>', 1000);
        $this->assertFalse(HtmlMarkdownConverter::convertHtmlToMarkdown($withinLimits, 'https://example.com/')->isTruncated);
    }

    /**
     * A random node of a hostile page: text of hostile fragments, a break, a rule, a comment, an inline element or a
     * block (lists with items, tables with rows and cells).
     */
    protected function generateHostileNode(int $depth): string
    {
        $roll = mt_rand(0, 99);
        if ($depth > 5 || $roll < 35) {
            return $this->generateHostileText();
        }
        if ($roll < 42) {
            return '<br>';
        }
        if ($roll < 44) {
            return '<hr>';
        }
        if ($roll < 47) {
            return '<!-- c -->';
        }
        if ($roll < 72) {
            $tagName = static::INLINE_TAGS[mt_rand(0, count(static::INLINE_TAGS) - 1)];
            $hrefAttribute = $tagName === 'a'
                ? ' href="' . htmlspecialchars(static::HOSTILE_HREFS[mt_rand(0, count(static::HOSTILE_HREFS) - 1)], ENT_QUOTES) . '"'
                : '';
            return "<$tagName$hrefAttribute>" . $this->generateHostileChildren($depth) . "</$tagName>";
        }
        $tagName = static::BLOCK_TAGS[mt_rand(0, count(static::BLOCK_TAGS) - 1)];
        if ($tagName === 'ul' || $tagName === 'ol') {
            $listHtml = "<$tagName>";
            for ($itemCount = mt_rand(1, 3); $itemCount > 0; $itemCount--) {
                $listHtml .= '<li>' . $this->generateHostileChildren($depth) . '</li>';
            }
            return $listHtml . "</$tagName>";
        }
        if ($tagName === 'table') {
            $tableHtml = '<table>';
            for ($rowCount = mt_rand(1, 3); $rowCount > 0; $rowCount--) {
                $tableHtml .= '<tr>';
                for ($cellCount = mt_rand(1, 3); $cellCount > 0; $cellCount--) {
                    $tableHtml .= '<td>' . $this->generateHostileChildren($depth) . '</td>';
                }
                $tableHtml .= '</tr>';
            }
            return $tableHtml . '</table>';
        }
        return "<$tagName>" . $this->generateHostileChildren($depth) . "</$tagName>";
    }

    protected function generateHostileChildren(int $depth): string
    {
        $childrenHtml = '';
        for ($childCount = mt_rand(1, 4); $childCount > 0; $childCount--) {
            $childrenHtml .= $this->generateHostileNode($depth + 1);
        }
        return $childrenHtml;
    }

    protected function generateHostileText(): string
    {
        $text = '';
        for ($fragmentCount = mt_rand(1, 4); $fragmentCount > 0; $fragmentCount--) {
            $text .= static::HOSTILE_FRAGMENTS[mt_rand(0, count(static::HOSTILE_FRAGMENTS) - 1)];
        }
        return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5);
    }
}
