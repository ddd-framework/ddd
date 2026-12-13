<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Services\DocumentTextExtraction;

use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Services\DocumentTextExtractionService;
use Symfony\Component\Process\Process;

/** The extraction with its settings and cache group given by the test; the reading is the real one. */
class DocumentTextExtractionServiceDouble extends DocumentTextExtractionService
{
    /** @var array<string, mixed> The settings by name (missing keys keep their defaults) */
    public array $settingsByName = [];

    public InMemoryDocumentTextCacheDouble $cacheGroup;

    public function __construct()
    {
        $this->cacheGroup = new InMemoryDocumentTextCacheDouble();
    }

    protected function readSetting(string $settingName): mixed
    {
        return $this->settingsByName[$settingName] ?? null;
    }

    protected function resolveCacheGroup(?string $cacheGroup): ?Cache
    {
        return $this->cacheGroup;
    }

    public function readProcessOutputUpToForTest(Process $process, int $maxBytes): ?string
    {
        return $this->readProcessOutputUpTo($process, $maxBytes);
    }
}
