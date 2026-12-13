<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Services\DocumentTextExtraction;

/** The extraction with a document budget and a shared-strings budget of 1 000 characters, testable with small fixtures. */
class SmallBudgetDocumentTextExtractionServiceDouble extends DocumentTextExtractionServiceDouble
{
    public const int MAX_DOCUMENT_CHARACTERS = 1_000;

    public const int MAX_SHARED_STRINGS_CHARACTERS = 1_000;
}
