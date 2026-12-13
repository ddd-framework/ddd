<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Services\DocumentTextExtraction;

use Symfony\Component\Process\Process;

/**
 * The extraction whose poppler and tesseract processes are shell scripts of the test (run in the working directory),
 * with a document budget of 1 000 characters: OCR runs without poppler or tesseract installed.
 */
class ScriptedToolDocumentTextExtractionServiceDouble extends DocumentTextExtractionServiceDouble
{
    public const int MAX_DOCUMENT_CHARACTERS = 1_000;

    /** @var array<string, string> The shell script each tool runs, by binary name (a missing one prints nothing) */
    public array $scriptsByBinary = [];

    protected function createToolProcess(string $binary, array $arguments, string $workingDirectory, ?int $timeoutSeconds = null): Process
    {
        $process = new Process(['sh', '-c', $this->scriptsByBinary[$binary] ?? 'true'], $workingDirectory);
        $process->setTimeout($timeoutSeconds ?? static::PROCESS_TIMEOUT_SECONDS);
        return $process;
    }
}
