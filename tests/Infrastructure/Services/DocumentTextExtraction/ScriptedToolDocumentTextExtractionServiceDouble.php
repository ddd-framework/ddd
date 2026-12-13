<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Services\DocumentTextExtraction;

use Symfony\Component\Process\Process;

/**
 * The extraction whose poppler and tesseract processes are shell scripts of the test (run in the working directory,
 * the tool's arguments as `$1`, `$2`, …), with a document budget of 1 000 characters and a page image cap of 1 000
 * bytes: OCR runs without poppler or tesseract installed.
 */
class ScriptedToolDocumentTextExtractionServiceDouble extends DocumentTextExtractionServiceDouble
{
    public const int MAX_DOCUMENT_CHARACTERS = 1_000;

    public const int MAX_OCR_PAGE_IMAGE_BYTES = 1_000;

    /** @var string A `pdftoppm` script that writes a small page image where the service asked (its last argument + `.png`) */
    public const string RENDER_PAGE_SCRIPT = 'for argument; do imageRoot=$argument; done; printf page > "$imageRoot.png"';

    /** @var array<string, string> The shell script each tool runs, by binary name (a missing one prints nothing) */
    public array $scriptsByBinary = [];

    protected function createToolProcess(string $binary, array $arguments, string $workingDirectory, ?int $timeoutSeconds = null): Process
    {
        $process = new Process(array_merge(['sh', '-c', $this->scriptsByBinary[$binary] ?? 'true', $binary], $arguments), $workingDirectory);
        $process->setTimeout($timeoutSeconds ?? static::PROCESS_TIMEOUT_SECONDS);
        return $process;
    }
}
