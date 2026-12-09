<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Services\Fixtures;

use Psr\Log\AbstractLogger;
use Stringable;

/** Keeps every log message with its level and context */
class ContextRecordingLogger extends AbstractLogger
{
    /** @var string[] "<level> <message>" in the order they were logged */
    public array $loggedLines = [];

    /** @var array<int, array<string, mixed>> the context of each logged line, same order (test inspection only) */
    public array $loggedContexts = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->loggedLines[] = $level . ' ' . $message;
        $this->loggedContexts[] = $context;
    }
}
