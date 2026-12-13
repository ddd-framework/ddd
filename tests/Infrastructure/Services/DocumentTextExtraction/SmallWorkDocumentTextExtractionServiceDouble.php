<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Services\DocumentTextExtraction;

/** The extraction with a work budget of 1 000 units, testable with small fixtures. */
class SmallWorkDocumentTextExtractionServiceDouble extends DocumentTextExtractionServiceDouble
{
    public const int MAX_DOCUMENT_WORK_UNITS = 1_000;
}
