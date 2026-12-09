<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted;

use DDD\Infrastructure\Untrusted\SafeXml;
use DDD\Infrastructure\Untrusted\SvgSanitizer;
use DDD\Infrastructure\Untrusted\UntrustedContentException;
use PHPUnit\Framework\TestCase;

class SvgSanitizerTest extends TestCase
{
    /** @var string A 1×1 PNG (base64) for data: images */
    public const string ONE_PIXEL_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    public function testAPlainLogoKeepsItsDrawing(): void
    {
        $logoSvg = '<?xml version="1.0"?>' . "\n"
            . '<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd">'
            . '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 100 50">'
            . '<defs><linearGradient id="g"><stop offset="0" stop-color="#f00"/></linearGradient></defs>'
            . '<style>.a{fill:url(#g)}</style>'
            . '<rect class="a" width="100" height="50" fill="url(#g)"/><use xlink:href="#g"/>'
            . '<a href="https://example.com"><text x="1" y="20">Logo</text></a>'
            . '<image href="data:image/png;base64,' . self::ONE_PIXEL_PNG_BASE64 . '" width="1" height="1"/>'
            . '</svg>';
        $sanitizedSvg = SvgSanitizer::sanitize($logoSvg);

        $this->assertStringContainsString('<rect class="a" width="100" height="50" fill="url(#g)"/>', $sanitizedSvg);
        $this->assertStringContainsString('xlink:href="#g"', $sanitizedSvg);
        $this->assertStringContainsString('.a{fill:url(#g)}', $sanitizedSvg);
        $this->assertStringContainsString('>Logo</text>', $sanitizedSvg);
        $this->assertStringNotContainsString('example.com', $sanitizedSvg);
        $this->assertStringContainsString('data:image/png;base64,', $sanitizedSvg);
        $this->assertStringNotContainsString('DOCTYPE', $sanitizedSvg);
        $this->assertTrue(SvgSanitizer::isFreeOfActiveContent($sanitizedSvg));
        SafeXml::loadXml($sanitizedSvg);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function provideRefusedSvgs(): array
    {
        return [
            'entity expansion' => ['<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;">]><svg xmlns="http://www.w3.org/2000/svg"><text>&b;</text></svg>'],
            'external entity file include' => ['<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY passwd SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg"><text>&passwd;</text></svg>'],
            'no svg root' => ['<html xmlns="http://www.w3.org/1999/xhtml"><body/></html>'],
            'svg root outside the SVG namespace' => ['<svg><rect/></svg>'],
            'not well-formed' => ['<svg xmlns="http://www.w3.org/2000/svg"><rect></svg>'],
            'entities in a utf-16 document' => ["\xFF\xFE" . mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE svg [<!ENTITY a "aaaa">]><svg xmlns="http://www.w3.org/2000/svg"><text>&a;</text></svg>', 'UTF-16LE', 'UTF-8')],
            'nesting deeper than the parser allows' => ['<svg xmlns="http://www.w3.org/2000/svg">' . str_repeat('<g>', 5000) . str_repeat('</g>', 5000) . '</svg>'],
        ];
    }

    /**
     * @dataProvider provideRefusedSvgs
     */
    public function testDocumentsThatCannotBeMadeSafeAreRefused(string $hostileSvg): void
    {
        $this->expectException(UntrustedContentException::class);
        SvgSanitizer::sanitize($hostileSvg);
    }

    /**
     * @return array<string, array{0: string, 1: string[]}>
     */
    public static function provideActiveContent(): array
    {
        $svgOpen = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" xmlns:xi="http://www.w3.org/2001/XInclude">';
        return [
            'script' => [$svgOpen . '<script>alert(1)</script><rect width="1" height="1"/></svg>', ['<script', 'alert']],
            'onload handler' => ['<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><rect width="1" height="1" onclick="alert(2)"/></svg>', ['onload', 'onclick', 'alert']],
            'remote image' => [$svgOpen . '<image href="http://127.0.0.1:9/logo.png"/><image xlink:href="https://evil.example/x.png"/></svg>', ['127.0.0.1', 'evil.example']],
            'remote use' => [$svgOpen . '<use href="http://127.0.0.1:9/sprite.svg#icon"/><use xlink:href="file:///etc/passwd#x"/></svg>', ['127.0.0.1', 'file:']],
            'file image' => [$svgOpen . '<image xlink:href="file:///etc/passwd"/><image href="input.svg"/></svg>', ['file:', 'input.svg']],
            'svg as data image' => [$svgOpen . '<image href="data:image/svg+xml;base64,PHN2Zy8+"/></svg>', ['data:']],
            'png declared but not png bytes' => [$svgOpen . '<image href="data:image/png;base64,PHN2Zy8+"/></svg>', ['data:']],
            'css import' => [$svgOpen . '<style>@import url(http://127.0.0.1:9/x.css); rect{fill:red}</style><rect width="1" height="1"/></svg>', ['@import', '127.0.0.1']],
            'css escaped import' => [$svgOpen . '<style>\\40 import "http://127.0.0.1:9/x.css";</style></svg>', ['import', '127.0.0.1']],
            'css url to remote' => [$svgOpen . '<style>rect{fill:url(http://127.0.0.1:9/p.svg#a)}</style><rect style="fill:url(http://127.0.0.1:9/q.svg#b)" filter="url(http://127.0.0.1:9/f.svg#c)" width="1" height="1"/></svg>', ['127.0.0.1']],
            'font face' => [$svgOpen . '<style>@font-face{font-family:x;src:url(http://127.0.0.1:9/f.woff)}</style></svg>', ['127.0.0.1', 'font-face']],
            'foreignObject' => [$svgOpen . '<foreignObject width="10" height="10"><iframe xmlns="http://www.w3.org/1999/xhtml" src="http://127.0.0.1:9/"/></foreignObject></svg>', ['foreignobject', 'iframe', '127.0.0.1']],
            'xinclude' => [$svgOpen . '<xi:include href="file:///etc/passwd" parse="text"/></svg>', ['<xi:include', 'passwd']],
            'stylesheet processing instruction' => ['<?xml-stylesheet type="text/css" href="http://127.0.0.1:9/x.css"?><svg xmlns="http://www.w3.org/2000/svg"><g><?xml-stylesheet href="http://127.0.0.1:9/y.css"?></g></svg>', ['stylesheet', '127.0.0.1']],
            'javascript link' => [$svgOpen . '<a href="javascript:alert(1)"><rect width="1" height="1"/></a><rect fill="javascript:alert(2)"/></svg>', ['javascript', 'alert']],
            'xml base' => ['<svg xmlns="http://www.w3.org/2000/svg" xml:base="http://127.0.0.1:9/"><use href="#a"/></svg>', ['127.0.0.1', 'xml:base']],
            'feImage' => [$svgOpen . '<filter id="f"><feImage href="http://127.0.0.1:9/x.png"/></filter></svg>', ['feimage', '127.0.0.1']],
            'xlink prefix bound to no namespace' => ['<svg xmlns="http://www.w3.org/2000/svg"><image xlink:href="http://127.0.0.1:9/x.png" width="1" height="1"/></svg>', ['xlink:href', '127.0.0.1']],
            'css image-set with a string url' => [$svgOpen . '<style>rect{fill:#000;background-image:image-set("http://127.0.0.1:9/a.png" 1x)}</style><rect style="background:-webkit-image-set(\'http://127.0.0.1:9/b.png\' 1x)" width="1" height="1"/></svg>', ['image-set', '127.0.0.1']],
            'css src function' => [$svgOpen . '<style>@font-face{font-family:x;src:src("http://127.0.0.1:9/f.woff")}</style></svg>', ['src(', '127.0.0.1']],
            'presentation attribute with image-set' => [$svgOpen . '<rect fill="image-set(&quot;http://127.0.0.1:9/c.png&quot; 1x)" width="1" height="1"/></svg>', ['image-set', '127.0.0.1']],
            'css url in odd forms' => [$svgOpen . '<style>a{fill:uRl(http://127.0.0.1:9/a)}</style><style>b{fill:/*x*/url( "http://127.0.0.1:9/b" )}</style><style><![CDATA[@import "http://127.0.0.1:9/c.css";]]></style><style>d{fill:url("#ok)") url(http://127.0.0.1:9/d)}</style></svg>', ['127.0.0.1', '@import']],
            'animate and set rewriting href' => [$svgOpen . '<a><animate attributeName="href" values="javascript:alert(1)"/><text>x</text></a><image><set attributeName="href" to="http://127.0.0.1:9/x.png"/></image></svg>', ['animate', '<set', 'javascript', '127.0.0.1']],
            'href with whitespace and character references' => [$svgOpen . '<use xlink:href=" &#x0A;http://127.0.0.1:9/x#a"/><use href="&#104;ttp://127.0.0.1:9/y#b"/></svg>', ['127.0.0.1']],
            'use and image with an svg data url' => [$svgOpen . '<use href="data:image/svg+xml,%3Csvg%3E%3C/svg%3E#a"/><image href="data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><image href="http://127.0.0.1:9/n"/></svg>') . '"/></svg>', ['data:']],
            'utf-16 document' => [mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?><svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><image href="http://127.0.0.1:9/x"/></svg>', 'UTF-16', 'UTF-8'), ['<script', '127.0.0.1']],
        ];
    }

    /**
     * @dataProvider provideActiveContent
     * @param string $hostileSvg
     * @param string[] $removedMarkers
     */
    public function testActiveContentAndExternalReferencesAreRemoved(string $hostileSvg, array $removedMarkers): void
    {
        $sanitizedSvg = SvgSanitizer::sanitize($hostileSvg);
        foreach ($removedMarkers as $removedMarker) {
            $this->assertStringNotContainsStringIgnoringCase($removedMarker, $sanitizedSvg);
        }
        $this->assertTrue(SvgSanitizer::isFreeOfActiveContent($sanitizedSvg));
    }

    public function testSvgzIsInflatedAndADecompressionBombIsRefused(): void
    {
        $plainSvg = '<svg xmlns="http://www.w3.org/2000/svg"><rect width="3" height="2"/></svg>';
        $this->assertStringContainsString('<rect width="3" height="2"/>', SvgSanitizer::sanitize((string)gzencode($plainSvg)));

        $bombSvgz = (string)gzencode('<svg xmlns="http://www.w3.org/2000/svg"><desc>' . str_repeat('A', 50 * 1024 * 1024) . '</desc></svg>', 9);
        $this->assertLessThan(200 * 1024, strlen($bombSvgz));
        try {
            SvgSanitizer::sanitize($bombSvgz, 1024 * 1024);
            $this->fail('The decompression bomb was inflated');
        } catch (UntrustedContentException $untrustedContentException) {
            $this->assertStringContainsString('inflates to more than', $untrustedContentException->getMessage());
        }
        $this->assertNull(SvgSanitizer::sanitizeOrNull("\x1f\x8b" . 'not gzip at all'));
    }

    public function testATooLargeSvgIsRefused(): void
    {
        $this->assertNull(SvgSanitizer::sanitizeOrNull('<svg xmlns="http://www.w3.org/2000/svg"><desc>' . str_repeat('A', 2048) . '</desc></svg>', 1024));
    }
}
