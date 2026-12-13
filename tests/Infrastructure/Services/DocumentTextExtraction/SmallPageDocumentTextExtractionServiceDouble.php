<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Services\DocumentTextExtraction;

/** The extraction with a page of at most 100 characters: the character cap of a page, testable with small fixtures. */
class SmallPageDocumentTextExtractionServiceDouble extends DocumentTextExtractionServiceDouble
{
    public const int MAX_PAGE_CHARACTERS = 100;
}
