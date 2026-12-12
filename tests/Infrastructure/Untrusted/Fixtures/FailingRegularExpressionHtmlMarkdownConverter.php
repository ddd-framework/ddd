<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted\Fixtures;

use DDD\Infrastructure\Untrusted\HtmlMarkdownConverter;
use DDD\Infrastructure\Untrusted\UntrustedContentException;

/**
 * A converter whose regular expressions fail as PCRE does at its backtrack limit (`preg_replace()` answers null), for
 * tests: a failure must never let unescaped text through or empty a page silently.
 */
class FailingRegularExpressionHtmlMarkdownConverter extends HtmlMarkdownConverter
{
    protected static function replaceMatches(string $pattern, string $replacement, string $subject): string
    {
        throw new UntrustedContentException('A regular expression of the markdown conversion failed: Backtrack limit exhausted');
    }
}
