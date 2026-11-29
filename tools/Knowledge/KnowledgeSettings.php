<?php

declare(strict_types=1);

namespace DDD\Tools\Knowledge;

use JsonException;
use RuntimeException;

/**
 * The package's settings of the knowledge check, read from `knowledge-check.json` in the package root (optional):
 *
 * ```json
 * {
 *   "knowledgePaths": ["docs"],
 *   "coverageExceptions": [{"pattern": "*RequestDto", "reason": "request DTOs are documented by their route"}],
 *   "consistencyExceptions": [{"pattern": "Notes*", "reason": "example classes of the templates"}]
 * }
 * ```
 *
 * `knowledgePaths` add files or folders to the default knowledge (`.claude/skills/`, `README.md`, `AGENTS.md`, the
 * READMEs of `web/`, `renderer/`, `runner/`). A pattern is a shell glob (`*`, `?`) over the symbol; every exception
 * carries its reason, an exception without one is refused.
 */
class KnowledgeSettings
{
    public const string FILE_NAME = 'knowledge-check.json';

    /** Files and folders below the package root that are knowledge by default */
    public const array DEFAULT_KNOWLEDGE_PATHS = [
        '.claude/skills', 'README.md', 'AGENTS.md', 'docs', 'web/README.md', 'renderer/README.md', 'runner/README.md',
    ];

    /** Symbols that never need a mention: generated Doctrine models and the DB repositories behind entities */
    public const array DEFAULT_COVERAGE_EXCEPTION_PATTERNS = ['DB*Model', 'DB*'];

    /** @var string[] Knowledge files and folders, relative to the package root */
    public array $knowledgePaths = self::DEFAULT_KNOWLEDGE_PATHS;

    public KnowledgeExceptions $coverageExceptions;

    public KnowledgeExceptions $consistencyExceptions;

    public function __construct()
    {
        $this->coverageExceptions = new KnowledgeExceptions();
        $this->consistencyExceptions = new KnowledgeExceptions();
        foreach (self::DEFAULT_COVERAGE_EXCEPTION_PATTERNS as $pattern) {
            $this->coverageExceptions->addException($pattern, 'generated model or DB repository');
        }
    }

    /**
     * The settings of the package below `$packageRoot`; the defaults when it has no settings file.
     *
     * @throws RuntimeException When the file is not valid JSON or an exception has no reason
     */
    public static function fromPackageRoot(string $packageRoot): static
    {
        $knowledgeSettings = new static();
        $settingsFile = rtrim($packageRoot, '/') . '/' . self::FILE_NAME;
        if (!is_file($settingsFile)) {
            return $knowledgeSettings;
        }
        try {
            $settingsData = json_decode((string)file_get_contents($settingsFile), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw new RuntimeException(self::FILE_NAME . ' is not valid JSON: ' . $jsonException->getMessage());
        }
        foreach ((array)($settingsData['knowledgePaths'] ?? []) as $knowledgePath) {
            $knowledgeSettings->knowledgePaths[] = (string)$knowledgePath;
        }
        $knowledgeSettings->coverageExceptions->addExceptionsFromSettings((array)($settingsData['coverageExceptions'] ?? []), 'coverageExceptions');
        $knowledgeSettings->consistencyExceptions->addExceptionsFromSettings((array)($settingsData['consistencyExceptions'] ?? []), 'consistencyExceptions');
        return $knowledgeSettings;
    }
}
