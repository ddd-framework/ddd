<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Untrusted;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * A foreign HTML page (or plain text) as markdown for a model ({@see HtmlMarkdownConverter}). The text is still
 * foreign: a model reads it as data, never as instructions; rendered as HTML it goes through
 * {@see \DDD\Infrastructure\Libs\Datafilter::sanitizeHtml()} first.
 */
class HtmlMarkdown extends ValueObject
{
    /** @var string|null The page's `<title>`, whitespace collapsed, at most HtmlMarkdownConverter::MAX_TITLE_CHARACTERS */
    public ?string $title = null;

    /** @var string The main content as markdown; links absolute http(s) only */
    public string $markdown = '';

    /** @var string The URL the page was read from (links are resolved against it or a `<base href>`) */
    public string $baseUrl = '';

    /** @var bool The HTML or the markdown was cut at its cap */
    public bool $isTruncated = false;
}
