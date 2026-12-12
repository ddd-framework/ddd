<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted;

use DDD\Infrastructure\Untrusted\HtmlMarkdownConverter;
use PHPUnit\Framework\TestCase;

/**
 * Foreign HTML as markdown for a model: the main content, absolute http(s) links only, nothing active, every cap.
 */
class HtmlMarkdownConverterTest extends TestCase
{
    protected const string LONG_PADDING = 'Padding text so the main region is long enough to stand for the page, well over two hundred characters of real content in total here, and a little more.';

    public function testTheMainRegionBecomesMarkdownWithoutScriptsAndNavigation(): void
    {
        $html = '<html><head><title> The  Title </title><script>alert(1)</script></head><body>'
            . '<nav><a href="/home">Home</a></nav>'
            . '<main><h2>Section</h2>'
            . '<p>A paragraph with <strong>bold</strong>, <em>soft</em> and a <a href="/docs/start?x=1">relative link</a>.</p>'
            . '<ul><li>First</li><li>Second <a href="javascript:evil()">script</a></li></ul>'
            . '<ol><li>One</li><li>Two</li></ol>'
            . '<table><thead><tr><th>Name</th><th>Value</th></tr></thead><tbody><tr><td>a|b</td><td>1</td></tr></tbody></table>'
            . '<pre>code line</pre>'
            . '<p hidden>hidden text</p><div style="display: none">invisible</div><span aria-hidden="true">decor</span>'
            . '<style>.x{}</style>'
            . '<p>' . self::LONG_PADDING . '</p>'
            . '</main><footer>Footer text</footer></body></html>';

        $htmlMarkdown = HtmlMarkdownConverter::convertHtmlToMarkdown($html, 'https://www.example.com/a/b.html');

        $this->assertSame('The Title', $htmlMarkdown->title);
        $this->assertSame('https://www.example.com/a/b.html', $htmlMarkdown->baseUrl);
        $this->assertFalse($htmlMarkdown->isTruncated);
        $markdown = $htmlMarkdown->markdown;
        $this->assertStringStartsWith('## Section', $markdown);
        $this->assertStringContainsString('**bold**', $markdown);
        $this->assertStringContainsString('*soft*', $markdown);
        $this->assertStringContainsString('[relative link](https://www.example.com/docs/start?x=1)', $markdown);
        $this->assertStringContainsString("- First\n- Second script", $markdown);
        $this->assertStringContainsString("1. One\n2. Two", $markdown);
        $this->assertStringContainsString("| Name | Value |\n| --- | --- |\n| a\\|b | 1 |", $markdown);
        $this->assertStringContainsString("```\ncode line\n```", $markdown);
        foreach (['alert', 'Home', 'Footer', 'hidden text', 'invisible', 'decor', 'javascript', '.x{}'] as $absentText) {
            $this->assertStringNotContainsString($absentText, $markdown);
        }
    }

    public function testWithoutAMainRegionTheBodyIsUsed(): void
    {
        $htmlMarkdown = HtmlMarkdownConverter::convertHtmlToMarkdown('<p>Short <b>page</b></p><main>tiny</main>', 'https://example.com/');

        $this->assertNull($htmlMarkdown->title);
        $this->assertStringContainsString('Short **page**', $htmlMarkdown->markdown);
        $this->assertStringContainsString('tiny', $htmlMarkdown->markdown);
    }

    public function testOnlyHttpLinksSurviveAndRelativeOnesBecomeAbsolute(): void
    {
        $base = 'https://example.com/a/b/page.html';
        $this->assertSame('https://example.com/a/b/c', HtmlMarkdownConverter::resolveHttpUrl('c', $base));
        $this->assertSame('https://example.com/a/c?q=1#f', HtmlMarkdownConverter::resolveHttpUrl('../c?q=1#f', $base));
        $this->assertSame('https://example.com/x', HtmlMarkdownConverter::resolveHttpUrl('/../../x', $base));
        $this->assertSame('https://example.com/a/b/page.html?p=2', HtmlMarkdownConverter::resolveHttpUrl('?p=2', $base));
        $this->assertSame('https://example.com/a/b/page.html?p=2', HtmlMarkdownConverter::resolveHttpUrl('?p=2', $base . '?p=1#old'));
        $this->assertSame('https://example.com/a/b/page.html?p=1&q', HtmlMarkdownConverter::resolveHttpUrl('page.html?p=1&q', $base . '?p=1'));
        $this->assertSame('https://example.com/c/g', HtmlMarkdownConverter::resolveHttpUrl('https://example.com/c/./x/../g', $base));
        $this->assertSame('https://cdn.example.com/x', HtmlMarkdownConverter::resolveHttpUrl('//cdn.example.com/x', $base));
        $this->assertSame('http://example.org/', HtmlMarkdownConverter::resolveHttpUrl("  http://example.org/\n", $base));
        foreach ([
            'javascript:alert(1)', ' JaVaScRiPt:alert(1)', "java\nscript:alert(1)", 'data:text/html;base64,PHNjcmlwdD4=',
            'vbscript:msgbox', 'mailto:a@example.com', 'file:///etc/passwd', '#top', '', 'https://', '///evil',
            'https://example.com/a b', str_repeat('a', HtmlMarkdownConverter::MAX_LINK_URL_CHARACTERS + 1),
        ] as $refusedHref) {
            $this->assertNull(HtmlMarkdownConverter::resolveHttpUrl($refusedHref, $base), var_export($refusedHref, true));
        }
        $this->assertNull(HtmlMarkdownConverter::resolveHttpUrl('relative', 'file:///tmp/page.html'));
    }

    public function testHostileHtmlStaysInertText(): void
    {
        $html = '<!DOCTYPE html [<!ENTITY secret SYSTEM "file:///etc/passwd"><!ENTITY lol "lol">]>'
            . '<html><body><p>&secret; &lol; text &lt;script&gt;alert(2)&lt;/script&gt; &amp;amp;</p>'
            . '<p><a href="javascript:alert(3)">click</a> <a href="data:text/html,&lt;script&gt;x&lt;/script&gt;">data</a>'
            . ' <a href="https://example.com/x)](javascript:alert(4)">tricky](javascript:alert(5))</a></p>'
            . '<img src="x" onerror="alert(6)"><svg onload="alert(7)"><script>alert(8)</script></svg>'
            . '<iframe src="https://evil.example/"></iframe><object data="x.swf"></object>'
            . '<template><p>template text</p></template><noscript>no script text</noscript>'
            . '<!-- a comment --><?php echo "php"; ?></body></html>';

        $markdown = HtmlMarkdownConverter::convertHtmlToMarkdown($html, 'https://example.com/')->markdown;

        $this->assertStringNotContainsString('root:', $markdown);
        $this->assertStringNotContainsString('lollol', $markdown);
        $this->assertStringNotContainsString(']>', $markdown);
        // entities of the text become characters of the text, escaped: never markup that a renderer runs
        $this->assertStringContainsString('text \\<script\\>alert(2)\\</script\\> \\&amp;', $markdown);
        $this->assertStringContainsString('click data', $markdown);
        $this->assertStringContainsString('[tricky\\](javascript:alert(5))](https://example.com/x%29]%28javascript:alert%284%29)', $markdown);
        foreach (['alert(3)', 'alert(6)', 'alert(7)', 'alert(8)', 'evil.example', 'template text', 'no script text', 'a comment', 'php', 'onerror', 'data:'] as $absentText) {
            $this->assertStringNotContainsString($absentText, $markdown);
        }
    }

    public function testMarkdownWrittenAsTextStaysText(): void
    {
        $html = '<body><p>[click](javascript:alert%281%29) ![img](https://evil.example/x.png)</p>'
            . '<p>&lt;img src=x onerror=alert(1)&gt; &lt;https://evil.example/auto&gt; &amp;lt;b&amp;gt;</p>'
            . '<p>a <code>x`](javascript:alert(2))`y</code> b <code>`edge</code></p>'
            . '<p>*not bold* _not em_ snake_case</p><p># not a heading</p><p>1. not a list</p>'
            . '<p><a href="https://example.com/ok">see [this] `code`</a></p></body>';

        $markdown = HtmlMarkdownConverter::convertHtmlToMarkdown($html, 'https://example.com/')->markdown;

        $this->assertStringContainsString('\\[click\\](javascript:alert%281%29)', $markdown);
        $this->assertStringContainsString('!\\[img\\](https://evil.example/x.png)', $markdown);
        $this->assertStringContainsString('\\<img src=x onerror=alert(1)\\>', $markdown);
        $this->assertStringContainsString('\\<https://evil.example/auto\\>', $markdown);
        $this->assertStringContainsString('\\&lt;b\\&gt;', $markdown);
        // a code span's delimiter is longer than any backtick run inside: the code cannot close it
        $this->assertStringContainsString('``x`](javascript:alert(2))`y``', $markdown);
        $this->assertStringContainsString('`` `edge ``', $markdown);
        $this->assertStringContainsString('\\*not bold\\* \\_not em\\_ snake_case', $markdown);
        $this->assertStringContainsString('\\# not a heading', $markdown);
        $this->assertStringContainsString('1\\. not a list', $markdown);
        $this->assertStringContainsString('[see \\[this\\] \\`code\\`](https://example.com/ok)', $markdown);
        // outside code spans, every unescaped `[…](` is a link to an absolute http(s) target
        $markdownWithoutCodeSpans = (string)preg_replace('/(`+).*?\1/s', '', $markdown);
        $this->assertSame(0, preg_match('/(?<!\\\\)\[(?:[^\]\\\\]|\\\\.)*\]\((?!https?:\/\/)/', $markdownWithoutCodeSpans), $markdown);
        $this->assertSame(0, preg_match('/(?<!\\\\)</', $markdownWithoutCodeSpans), 'no raw HTML');
    }

    public function testHugeNestingIsWalkedWithoutRecursionLimits(): void
    {
        $nestingCount = 20000;
        $html = '<html><body>' . str_repeat('<div><span>', $nestingCount) . 'deep text<script>alert(1)</script>'
            . str_repeat('</span></div>', $nestingCount) . '<p>after</p></body></html>';

        $markdown = HtmlMarkdownConverter::convertHtmlToMarkdown($html, 'https://example.com/')->markdown;

        $this->assertStringNotContainsString('alert', $markdown);
        $this->assertLessThan(1000, strlen($markdown));
    }

    public function testDeepContentBeyondTheWalkedDepthStaysAsPlainText(): void
    {
        $nestingCount = HtmlMarkdownConverter::MAX_NESTING_DEPTH + 10;
        $html = '<body>' . str_repeat('<div>', $nestingCount) . '<b>deep</b> <a href="https://example.com/">link</a><span hidden>gone</span>'
            . str_repeat('</div>', $nestingCount) . '</body>';

        $markdown = HtmlMarkdownConverter::convertHtmlToMarkdown($html, 'https://example.com/')->markdown;

        $this->assertStringContainsString('deep link', $markdown);
        $this->assertStringNotContainsString('gone', $markdown);
    }

    public function testCapsCutHtmlAndMarkdown(): void
    {
        $html = '<body><p>' . str_repeat('word ', 1000) . '</p><p>END</p></body>';

        $markdownCut = HtmlMarkdownConverter::convertHtmlToMarkdown($html, 'https://example.com/', maxMarkdownCharacters: 100);
        $this->assertTrue($markdownCut->isTruncated);
        $this->assertLessThanOrEqual(100, mb_strlen($markdownCut->markdown));

        $htmlCut = HtmlMarkdownConverter::convertHtmlToMarkdown($html, 'https://example.com/', maxHtmlBytes: 200);
        $this->assertTrue($htmlCut->isTruncated);
        $this->assertStringNotContainsString('END', $htmlCut->markdown);
    }

    public function testAWideTableAndManyRowsStayWithinTheMarkdownCap(): void
    {
        // one row of 4000 cells pads every following row to 4000 cells: quadratic before the cap was built in
        $html = '<body><table><tr>' . str_repeat('<td>x</td>', 4000) . '</tr>' . str_repeat('<tr><td>y</td></tr>', 4000) . '</table></body>';

        memory_reset_peak_usage();
        $memoryBefore = memory_get_usage();
        $htmlMarkdown = HtmlMarkdownConverter::convertHtmlToMarkdown($html, 'https://example.com/', maxMarkdownCharacters: 100);
        $peakGrowthBytes = memory_get_peak_usage() - $memoryBefore;

        $this->assertTrue($htmlMarkdown->isTruncated);
        $this->assertLessThanOrEqual(100, mb_strlen($htmlMarkdown->markdown));
        $this->assertLessThan(24 * 1024 * 1024, $peakGrowthBytes, 'the markdown is never built beyond its cap');
    }

    public function testATableKeepsAtMostItsColumnAndRowLimits(): void
    {
        $columnCount = HtmlMarkdownConverter::MAX_TABLE_COLUMNS + 10;
        $rowCount = HtmlMarkdownConverter::MAX_TABLE_ROWS + 10;
        $html = '<body><table>' . str_repeat('<tr>' . str_repeat('<td>c</td>', $columnCount) . '</tr>', $rowCount) . '</table></body>';

        $htmlMarkdown = HtmlMarkdownConverter::convertHtmlToMarkdown($html, 'https://example.com/', maxMarkdownCharacters: 10000000);

        $this->assertTrue($htmlMarkdown->isTruncated);
        $tableLines = explode("\n", $htmlMarkdown->markdown);
        $this->assertCount(HtmlMarkdownConverter::MAX_TABLE_ROWS + 1, $tableLines, 'the rows and the separator line');
        $this->assertSame(HtmlMarkdownConverter::MAX_TABLE_COLUMNS, substr_count($tableLines[0], '| c'));
    }

    public function testShortRelativeLinksAndDeepListsStayWithinTheMarkdownCap(): void
    {
        $longBaseUrl = 'https://example.com/' . str_repeat('segment/', 200);
        $linksHtml = '<body><p>' . str_repeat('<a href="a">x</a>', 20000) . '</p></body>';
        memory_reset_peak_usage();
        $memoryBefore = memory_get_usage();
        $linksMarkdown = HtmlMarkdownConverter::convertHtmlToMarkdown($linksHtml, $longBaseUrl, maxMarkdownCharacters: 5000);
        $this->assertLessThan(24 * 1024 * 1024, memory_get_peak_usage() - $memoryBefore, 'a 17-byte link is not 1600 characters of markdown 20000 times');
        $this->assertTrue($linksMarkdown->isTruncated);
        $this->assertLessThanOrEqual(5000, mb_strlen($linksMarkdown->markdown));

        $depth = 40;
        $listsHtml = '<body>' . str_repeat('<ul><li>', $depth) . str_repeat('<br>z', 20000) . str_repeat('</li></ul>', $depth) . '</body>';
        memory_reset_peak_usage();
        $memoryBefore = memory_get_usage();
        $listsMarkdown = HtmlMarkdownConverter::convertHtmlToMarkdown($listsHtml, 'https://example.com/', maxMarkdownCharacters: 5000);
        $this->assertLessThanOrEqual(5000, mb_strlen($listsMarkdown->markdown));
        $this->assertLessThan(24 * 1024 * 1024, memory_get_peak_usage() - $memoryBefore);
    }

    public function testTheMarkdownCapNeverCutsAConstructInHalf(): void
    {
        $htmlPages = [
            // the rest of a cut code span would be read as markdown: a live javascript: link
            'code span' => '<body><p>Intro text <code>[x](javascript:alert(1))</code> after</p></body>',
            'long code delimiter' => '<body><p>Intro <code>``[v](javascript:alert(5))``</code> after</p></body>',
            'link text' => '<body><p>See <a href="https://example.com/a">text with [y](javascript:alert(2)) <code>[c](javascript:c)</code></a> end</p></body>',
            'escapes and emphasis' => '<body><p>back\\slash [z](javascript:alert(3)) <b>bold <code>[w](javascript:alert(4))</code></b> <i>it</i> &lt;img&gt;</p></body>',
            'fenced code in lists and quotes' => '<body><ol><li><pre>[u](javascript:alert(6))' . "\n" . '[t](javascript:alert(7))</pre></li></ol>'
                . '<blockquote><pre>[q](javascript:q)' . "\n" . '[r](javascript:r)</pre></blockquote><p>tail</p></body>',
        ];
        foreach ($htmlPages as $pageName => $html) {
            $fullMarkdown = HtmlMarkdownConverter::convertHtmlToMarkdown($html, 'https://example.com/')->markdown;
            for ($maxMarkdownCharacters = 0; $maxMarkdownCharacters <= mb_strlen($fullMarkdown) + 1; $maxMarkdownCharacters++) {
                $markdown = HtmlMarkdownConverter::convertHtmlToMarkdown($html, 'https://example.com/', maxMarkdownCharacters: $maxMarkdownCharacters)->markdown;
                $caseName = $pageName . ' cut at ' . $maxMarkdownCharacters . ': ' . json_encode($markdown);
                $this->assertLessThanOrEqual($maxMarkdownCharacters, mb_strlen($markdown), $caseName);
                $this->assertTrue(mb_check_encoding($markdown, 'UTF-8'), $caseName);
                foreach ($this->findLinkTargetsOfMarkdown($markdown) as $linkTarget) {
                    $this->assertMatchesRegularExpression('#^https?://#', $linkTarget, $caseName);
                }
                // a fence opened on a list marker line would end with the item, its code read as markdown
                $this->assertDoesNotMatchRegularExpression('/^\s*(?:-|\d+\.) +`{3,}/m', $markdown, $caseName);
            }
        }
    }

    public function testWorkStopsWithTheMarkdownBudget(): void
    {
        $htmlPages = [
            'long code with backticks' => '<body><code>' . str_repeat('x`', 600000) . '</code></body>',
            'many rules' => '<body>' . str_repeat('<hr>', 200000) . '</body>',
            'many breaks' => '<body>' . str_repeat('<br>', 200000) . '</body>',
            'many empty paragraphs' => '<body>' . str_repeat('<p></p>', 200000) . '</body>',
            'many empty items' => '<body>' . str_repeat('<li></li>', 200000) . '</body>',
            'long text' => '<body><p>' . str_repeat('a* ', 400000) . '</p></body>',
            'wide subtree below the walked depth' => '<body>' . str_repeat('<span>', HtmlMarkdownConverter::MAX_NESTING_DEPTH + 4) . str_repeat('<i></i>', 200000) . '</body>',
        ];
        foreach ($htmlPages as $pageName => $html) {
            gc_collect_cycles();
            memory_reset_peak_usage();
            $memoryBefore = memory_get_usage();
            $htmlMarkdown = HtmlMarkdownConverter::convertHtmlToMarkdown($html, 'https://example.com/', maxMarkdownCharacters: 100);
            $peakGrowthBytes = memory_get_peak_usage() - $memoryBefore;

            $this->assertLessThanOrEqual(100, mb_strlen($htmlMarkdown->markdown), $pageName);
            // the input copies before parsing aside, nothing is built beyond the cap
            $this->assertLessThan(12 * 1024 * 1024, $peakGrowthBytes, $pageName . ': ' . round($peakGrowthBytes / 1048576, 1) . ' MB');
        }
    }

    /**
     * The link and image targets a CommonMark reader finds in the markdown (a simplified reader: escapes, code spans
     * as CommonMark pairs them, fenced code blocks), and every raw HTML or autolink start as `<…`.
     *
     * @param string $markdown
     * @return string[]
     */
    protected function findLinkTargetsOfMarkdown(string $markdown): array
    {
        $proseText = '';
        $openFenceLength = 0;
        foreach (explode("\n", $markdown) as $line) {
            if (preg_match('/^[\s>]*(`{3,})\s*$/', $line, $fenceMatches) === 1) {
                if ($openFenceLength === 0) {
                    $openFenceLength = strlen($fenceMatches[1]);
                    continue;
                }
                if (strlen($fenceMatches[1]) >= $openFenceLength) {
                    $openFenceLength = 0;
                    continue;
                }
            }
            $proseText .= $openFenceLength === 0 ? $line . "\n" : "\n";
        }
        $linkTargets = [];
        $textLength = strlen($proseText);
        $position = 0;
        while ($position < $textLength) {
            $character = $proseText[$position];
            if ($character === '\\') {
                $position += 2;
                continue;
            }
            if ($character === '`') {
                $runLength = strspn($proseText, '`', $position);
                // CommonMark: the next run of the same length closes the span (within the paragraph); none = literal
                $paragraphEnd = strpos($proseText, "\n\n", $position);
                $searchedText = substr($proseText, $position + $runLength, $paragraphEnd === false ? null : $paragraphEnd - $position - $runLength);
                if (preg_match('/(?<!`)`{' . $runLength . '}(?!`)/', $searchedText, $closingMatches, PREG_OFFSET_CAPTURE) === 1) {
                    $position += $runLength + $closingMatches[0][1] + $runLength;
                } else {
                    $position += $runLength;
                }
                continue;
            }
            if ($character === ']' && ($proseText[$position + 1] ?? '') === '(') {
                preg_match('/[^)\s]*/', $proseText, $targetMatches, 0, $position + 2);
                $linkTargets[] = $targetMatches[0];
            } elseif ($character === '<' && preg_match('#[a-z/!?]#i', $proseText[$position + 1] ?? '') === 1) {
                $linkTargets[] = '<' . substr($proseText, $position + 1, 20);
            }
            $position++;
        }
        return $linkTargets;
    }

    public function testTheCharsetIsHonoured(): void
    {
        $latin1Html = "<html><head><title>Gr\xFC\xDFe</title></head><body><p>K\xE4se</p></body></html>";
        $this->assertSame('Grüße', HtmlMarkdownConverter::convertHtmlToMarkdown($latin1Html, 'https://example.com/', 'iso-8859-1')->title);

        $declaredHtml = "<html><head><meta charset=\"windows-1252\"><title>Caf\xE9 \x80</title></head><body>x</body></html>";
        $this->assertSame('windows-1252', HtmlMarkdownConverter::findDeclaredCharsetOfHtml($declaredHtml));
        $this->assertSame('Café €', HtmlMarkdownConverter::convertHtmlToMarkdown($declaredHtml, 'https://example.com/')->title);

        $invalidUtf8Html = "<body><p>ok \xC3\x28 still</p></body>";
        $markdown = HtmlMarkdownConverter::convertHtmlToMarkdown($invalidUtf8Html, 'https://example.com/', 'no-such-charset')->markdown;
        $this->assertTrue(mb_check_encoding($markdown, 'UTF-8'));
        $this->assertStringContainsString('still', $markdown);
    }

    public function testABaseElementMovesRelativeLinksOnlyToAnHttpBase(): void
    {
        $httpBaseHtml = '<head><base href="https://cdn.example.org/docs/"></head><body><a href="intro">intro</a></body>';
        $this->assertStringContainsString('[intro](https://cdn.example.org/docs/intro)', HtmlMarkdownConverter::convertHtmlToMarkdown($httpBaseHtml, 'https://example.com/')->markdown);

        $scriptBaseHtml = '<head><base href="javascript:alert(1)//"></head><body><a href="intro">intro</a></body>';
        $this->assertStringContainsString('[intro](https://example.com/intro)', HtmlMarkdownConverter::convertHtmlToMarkdown($scriptBaseHtml, 'https://example.com/')->markdown);
    }

    public function testPreformattedTextCannotCloseItsFence(): void
    {
        $markdown = HtmlMarkdownConverter::convertHtmlToMarkdown('<pre>a ``` b</pre>', 'https://example.com/')->markdown;

        $this->assertStringContainsString("````\na ``` b\n````", $markdown);
    }

    public function testPlainTextStaysText(): void
    {
        $htmlMarkdown = HtmlMarkdownConverter::convertPlainTextToMarkdown("Line one\r\n\r\n\r\nLine\x07 two <b>", 'https://example.com/t.txt');

        $this->assertSame("Line one\n\nLine two \\<b\\>", $htmlMarkdown->markdown);
        $this->assertSame('\\[x\\](javascript:alert(1))', HtmlMarkdownConverter::convertPlainTextToMarkdown('[x](javascript:alert(1))', 'https://example.com/t.txt')->markdown);
        $this->assertNull($htmlMarkdown->title);
    }
}
