<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Services\DocumentTextExtraction;

use Symfony\Component\Process\Process;

/** The extraction whose poppler and tesseract processes are replaced by a command of the test (one that times out or cannot start). */
class FailingToolDocumentTextExtractionServiceDouble extends DocumentTextExtractionServiceDouble
{
    /** @var string[] The command every tool process runs */
    public array $toolCommand = ['sleep', '5'];

    public float $toolTimeoutSeconds = 0.5;

    protected function createToolProcess(string $binary, array $arguments, string $workingDirectory, ?int $timeoutSeconds = null): Process
    {
        $process = new Process($this->toolCommand, $workingDirectory);
        $process->setTimeout($this->toolTimeoutSeconds);
        return $process;
    }
}
