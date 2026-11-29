<?php

declare(strict_types=1);

namespace DDD\Tools\Knowledge;

use RuntimeException;

/**
 * Symbols a check leaves out, each by a shell glob with its reason.
 */
class KnowledgeExceptions
{
    /** @var string[] The reason of each pattern, by pattern */
    protected array $reasonsByPattern = [];

    public function addException(string $pattern, string $reason): void
    {
        $this->reasonsByPattern[$pattern] = $reason;
    }

    /**
     * @param array<int, mixed> $exceptionEntries the entries of the settings file (`pattern`, `reason`), wrapped at once
     * @throws RuntimeException When an entry has no pattern or no reason
     */
    public function addExceptionsFromSettings(array $exceptionEntries, string $settingName): void
    {
        foreach ($exceptionEntries as $exceptionEntry) {
            $pattern = trim((string)($exceptionEntry['pattern'] ?? ''));
            $reason = trim((string)($exceptionEntry['reason'] ?? ''));
            if ($pattern === '' || $reason === '') {
                throw new RuntimeException(KnowledgeSettings::FILE_NAME . ": every entry of {$settingName} needs a pattern and a reason");
            }
            $this->addException($pattern, $reason);
        }
    }

    /** The pattern that leaves the symbol out, or null */
    public function findPatternOfSymbol(string $symbol): ?string
    {
        foreach (array_keys($this->reasonsByPattern) as $pattern) {
            if (fnmatch((string)$pattern, $symbol, FNM_NOESCAPE)) {
                return (string)$pattern;
            }
        }
        return null;
    }

    /** @return string[] The patterns that left no symbol out (stale exceptions), given the patterns that did */
    public function findUnusedPatterns(KnowledgeSymbols $usedPatterns): array
    {
        $unusedPatterns = [];
        foreach (array_keys($this->reasonsByPattern) as $pattern) {
            if (!$usedPatterns->hasSymbol((string)$pattern) && !in_array($pattern, KnowledgeSettings::DEFAULT_COVERAGE_EXCEPTION_PATTERNS, true)) {
                $unusedPatterns[] = (string)$pattern;
            }
        }
        return $unusedPatterns;
    }
}
