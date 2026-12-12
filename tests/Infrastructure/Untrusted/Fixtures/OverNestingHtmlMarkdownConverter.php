<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted\Fixtures;

use DDD\Infrastructure\Untrusted\HtmlMarkdown;
use DDD\Infrastructure\Untrusted\HtmlMarkdownConverter;

/**
 * A converter whose rewrite hands the parser more open elements than it reads (it stops the whole page at 256), for
 * tests: a page the parser did not read to its end must be marked truncated.
 */
class OverNestingHtmlMarkdownConverter extends HtmlMarkdownConverter
{
    protected static function rewriteHtmlForParser(string $html, HtmlMarkdown $htmlMarkdown): string
    {
        return '<body><p>start</p>' . str_repeat('<div>', 300) . 'deep text';
    }
}
