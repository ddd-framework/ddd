<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Services\DocumentTextExtraction;

use DDD\Infrastructure\Untrusted\DocumentText;
use DDD\Infrastructure\Untrusted\DocumentTextOutputBudget;
use ValueError;

/** The extraction whose plain-text reader fails the way a parser refuses foreign input on its own (a ValueError). */
class ThrowingReaderDocumentTextExtractionServiceDouble extends DocumentTextExtractionServiceDouble
{
    protected function extractPlainText(string $bytes, DocumentText $documentText, int $maxExtractedPages, DocumentTextOutputBudget $documentTextOutputBudget): void
    {
        throw new ValueError('Argument #1 ($source) cannot be empty');
    }
}
