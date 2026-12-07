<?php

declare(strict_types=1);

namespace DDD\Tools\Knowledge;

use JsonException;
use RuntimeException;
use Throwable;

/**
 * `vendor/bin/ddd-knowledge-check`: the knowledge gate of a package release.
 *
 * - `check` (default): `coverage` and `consistency`; exit 1 on a finding. Runs in the package's CI.
 * - `coverage`: every public symbol new since the last `v*` tag (or `--since <ref>`) — new classes, commands and npm
 *   exports, and new public members of classes the tag had — is named by a skill, a reference or a README, or left out with a reason in `knowledge-check.json` ({@see KnowledgeCoverage}).
 * - `consistency`: every symbol and relative link the knowledge names exists ({@see KnowledgeConsistency}).
 * - `report`: writes `knowledge-check.md` for the release: the version, the changelog entries, every new symbol with
 *   where the knowledge names it, and the knowledge pass to fill in (skills new or updated, trigger questions).
 * - `release`: what the maintainer runs before the tag: `check`, and `knowledge-check.md` names the package's version
 *   and has no open line (`MISSING`, `TODO`).
 *
 * Options: `--since <ref>`, `--dir <package root>` (default: the working directory). Plain PHP, no kernel.
 */
class KnowledgeCheckCommandLine
{
    public const string OUTPUT_PREFIX = '[ddd-knowledge-check] ';

    public const string REPORT_FILE_NAME = 'knowledge-check.md';

    public const int EXIT_SUCCESS = 0;

    public const int EXIT_FAILURE = 1;

    public const int EXIT_ERROR = 2;

    public const array MODES = ['check', 'coverage', 'consistency', 'report', 'release'];

    /** Markers of an open line of the report */
    public const array OPEN_REPORT_MARKERS = ['MISSING', 'TODO'];

    /** @param string[] $arguments */
    public static function runFromCommandLine(array $arguments, string $workingDirectory): int
    {
        try {
            return (new static())->run($arguments, $workingDirectory);
        } catch (Throwable $throwable) {
            fwrite(STDERR, self::OUTPUT_PREFIX . $throwable->getMessage() . "\n");
            return self::EXIT_ERROR;
        }
    }

    /** @param string[] $arguments */
    public function run(array $arguments, string $workingDirectory): int
    {
        $mode = 'check';
        $sinceRef = null;
        $packageRoot = $workingDirectory;
        for ($argumentIndex = 0; $argumentIndex < count($arguments); $argumentIndex++) {
            $argument = $arguments[$argumentIndex];
            if (in_array($argument, self::MODES, true)) {
                $mode = $argument;
            } elseif ($argument === '--since') {
                $sinceRef = (string)($arguments[++$argumentIndex] ?? '');
            } elseif ($argument === '--dir') {
                $packageRoot = (string)($arguments[++$argumentIndex] ?? '');
            } elseif ($argument === '--help' || $argument === '-h') {
                $this->writeLine('usage: ddd-knowledge-check [check|coverage|consistency|report|release] [--since <ref>] [--dir <package root>]');
                return self::EXIT_SUCCESS;
            } else {
                throw new RuntimeException("unknown argument {$argument}");
            }
        }
        $packageRoot = rtrim((string)realpath($packageRoot), '/');
        if ($packageRoot === '' || !is_dir($packageRoot)) {
            throw new RuntimeException('the package root does not exist');
        }
        $knowledgeSettings = KnowledgeSettings::fromPackageRoot($packageRoot);
        $knowledgeText = KnowledgeText::fromPackageRoot($packageRoot, $knowledgeSettings);
        $sinceRef ??= (new KnowledgeGit($packageRoot))->findLastReleaseTag();

        $isPassing = true;
        $knowledgeCoverage = null;
        if (in_array($mode, ['check', 'coverage', 'report', 'release'], true)) {
            if ($sinceRef === null) {
                $this->writeLine('coverage: no v* tag and no --since: nothing to compare with, skipped');
            } else {
                $knowledgeCoverage = KnowledgeCoverage::fromPackage($packageRoot, $sinceRef, $knowledgeSettings, $knowledgeText);
                $isPassing = $this->writeCoverage($knowledgeCoverage, $knowledgeSettings) && $isPassing;
            }
        }
        if (in_array($mode, ['check', 'consistency', 'release'], true)) {
            $knowledgeCodeIndex = $knowledgeCoverage?->knowledgeCodeIndex ?? KnowledgeCodeIndex::fromPackageRoot($packageRoot);
            $knowledgeConsistency = KnowledgeConsistency::fromPackage($packageRoot, $knowledgeSettings, $knowledgeText, $knowledgeCodeIndex);
            $isPassing = $this->writeConsistency($knowledgeConsistency, $knowledgeSettings) && $isPassing;
        }
        if ($mode === 'report') {
            $reportFile = $packageRoot . '/' . self::REPORT_FILE_NAME;
            file_put_contents($reportFile, $this->buildReport($packageRoot, $sinceRef, $knowledgeCoverage));
            $this->writeLine('wrote ' . self::REPORT_FILE_NAME . ': fill in the knowledge pass, then run "release"');
            return self::EXIT_SUCCESS;
        }
        if ($mode === 'release') {
            $isPassing = $this->checkReport($packageRoot) && $isPassing;
        }
        $this->writeLine($isPassing ? 'OK' : 'FAILED: no release tag until the knowledge is complete');
        return $isPassing ? self::EXIT_SUCCESS : self::EXIT_FAILURE;
    }

    protected function writeCoverage(KnowledgeCoverage $knowledgeCoverage, KnowledgeSettings $knowledgeSettings): bool
    {
        $this->writeLine(sprintf(
            'coverage since %s: %d new symbols (%d of them members of classes the tag had), %d named by the knowledge, %d left out with a reason, %d not named',
            $knowledgeCoverage->sinceRef,
            $knowledgeCoverage->newSymbols->count(),
            $knowledgeCoverage->newMemberSymbols->count(),
            $knowledgeCoverage->coveredSymbols->count(),
            $knowledgeCoverage->excludedSymbols->count(),
            $knowledgeCoverage->uncoveredSymbols->count()
        ));
        foreach ($knowledgeCoverage->uncoveredSymbols->getSymbols() as $symbol) {
            $this->writeLine("  not named: {$symbol} (" . $knowledgeCoverage->uncoveredSymbols->findOriginOfSymbol($symbol) . ')');
        }
        return $knowledgeCoverage->isComplete();
    }

    protected function writeConsistency(KnowledgeConsistency $knowledgeConsistency, KnowledgeSettings $knowledgeSettings): bool
    {
        $this->writeLine(sprintf(
            'consistency: %d symbols and %d links checked, %d findings',
            $knowledgeConsistency->checkedSymbolCount,
            $knowledgeConsistency->checkedLinkCount,
            count($knowledgeConsistency->findings)
        ));
        foreach ($knowledgeConsistency->findings as $finding) {
            $this->writeLine('  ' . $finding);
        }
        foreach ($knowledgeSettings->consistencyExceptions->findUnusedPatterns($knowledgeConsistency->usedExceptionPatterns) as $unusedPattern) {
            $this->writeLine("  note: the consistency exception {$unusedPattern} leaves nothing out any more (remove it)");
        }
        return $knowledgeConsistency->isConsistent();
    }

    protected function buildReport(string $packageRoot, ?string $sinceRef, ?KnowledgeCoverage $knowledgeCoverage): string
    {
        $packageVersion = static::findPackageVersion($packageRoot) ?? 'TODO';
        // before the bump the package still names the released version: the draft is for the next one, not yet known
        if (static::hasUnreleasedChangelogEntries($packageRoot) && static::hasChangelogSection($packageRoot, $packageVersion)) {
            $packageVersion = 'TODO';
        }
        $reportLines = [
            '# Knowledge check ' . $packageVersion,
            '',
            'Version: ' . $packageVersion,
            'Since: ' . ($sinceRef ?? 'none'),
            '',
            '## Changelog entries',
            '',
        ];
        foreach (static::findChangelogEntries($packageRoot, $packageVersion) as $changelogEntry) {
            $reportLines[] = $changelogEntry . ' — TODO: skill / reference';
        }
        $reportLines[] = '';
        $reportLines[] = '## New symbols';
        $reportLines[] = '';
        $newSymbols = $knowledgeCoverage?->newSymbols->getSymbols() ?? [];
        if ($newSymbols === []) {
            $reportLines[] = $knowledgeCoverage === null ? 'Not compared (no tag and no --since).' : 'None: no public symbol is new since ' . $sinceRef . '.';
        } else {
            $reportLines[] = '| Symbol | Declared in | Knowledge |';
            $reportLines[] = '|---|---|---|';
            foreach ($newSymbols as $symbol) {
                $knowledgeState = match (true) {
                    $knowledgeCoverage->coveredSymbols->hasSymbol($symbol) => (string)$knowledgeCoverage->coveredSymbols->findOriginOfSymbol($symbol),
                    $knowledgeCoverage->excludedSymbols->hasSymbol($symbol) => 'left out: ' . $knowledgeCoverage->excludedSymbols->findOriginOfSymbol($symbol),
                    default => 'MISSING',
                };
                $reportLines[] = "| `{$symbol}` | " . $knowledgeCoverage->newSymbols->findOriginOfSymbol($symbol) . " | {$knowledgeState} |";
            }
        }
        array_push(
            $reportLines,
            '',
            '## Knowledge pass (a fresh session, not the one that built the change)',
            '',
            '- Skills new or updated, their `description` triggers: TODO',
            '- References and READMEs updated: TODO',
            '- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): TODO',
            '- Trigger questions (1–2 per feature, a fresh session picks the right skill): TODO',
            ''
        );
        return implode("\n", $reportLines);
    }

    protected function checkReport(string $packageRoot): bool
    {
        $reportFile = $packageRoot . '/' . self::REPORT_FILE_NAME;
        if (!is_file($reportFile)) {
            $this->writeLine('release: ' . self::REPORT_FILE_NAME . ' is missing (run "report" and fill in the knowledge pass)');
            return false;
        }
        $reportText = (string)file_get_contents($reportFile);
        $packageVersion = static::findPackageVersion($packageRoot);
        $isComplete = true;
        if ($packageVersion === null || !str_contains($reportText, 'Version: ' . $packageVersion . "\n")) {
            $this->writeLine('release: ' . self::REPORT_FILE_NAME . ' does not name the version ' . ($packageVersion ?? '(none)'));
            $isComplete = false;
        }
        foreach (self::OPEN_REPORT_MARKERS as $openMarker) {
            // a whole word only: `CONTENT_OBJECT_MISSING` or `TODOS` in the text is no open line
            if (preg_match('/(?<![A-Za-z0-9_])' . preg_quote($openMarker, '/') . '(?![A-Za-z0-9_])/', $reportText) === 1) {
                $this->writeLine('release: ' . self::REPORT_FILE_NAME . " still has {$openMarker} lines");
                $isComplete = false;
            }
        }
        return $isComplete;
    }

    /** The version of the package: `composer.json`, else `package.json` (root, then `web/`) */
    public static function findPackageVersion(string $packageRoot): ?string
    {
        foreach (['composer.json', 'package.json', 'web/package.json'] as $manifestFile) {
            if (!is_file($packageRoot . '/' . $manifestFile)) {
                continue;
            }
            try {
                $manifestData = json_decode((string)file_get_contents($packageRoot . '/' . $manifestFile), true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }
            if (isset($manifestData['version']) && is_string($manifestData['version'])) {
                return $manifestData['version'];
            }
        }
        return null;
    }

    /**
     * @return string[] The top-level entries (`- …`, first line) of `## Unreleased` when it has any (the draft before
     * the bump), else of the changelog's section of the version (after the bump renamed it)
     */
    public static function findChangelogEntries(string $packageRoot, string $packageVersion): array
    {
        foreach (['Unreleased', $packageVersion] as $sectionName) {
            $sectionEntries = static::findChangelogSectionEntries($packageRoot, $sectionName);
            if ($sectionEntries !== []) {
                return $sectionEntries;
            }
        }
        return [];
    }

    /** Whether `## Unreleased` of the changelog has at least one entry */
    public static function hasUnreleasedChangelogEntries(string $packageRoot): bool
    {
        return static::findChangelogSectionEntries($packageRoot, 'Unreleased') !== [];
    }

    /** Whether the changelog has a section `## <name>` */
    public static function hasChangelogSection(string $packageRoot, string $sectionName): bool
    {
        return static::findChangelogSectionText($packageRoot, $sectionName) !== null;
    }

    /** @return string[] The top-level entries (`- …`, first line) of the changelog's section `## <name>` */
    public static function findChangelogSectionEntries(string $packageRoot, string $sectionName): array
    {
        $sectionText = static::findChangelogSectionText($packageRoot, $sectionName);
        if ($sectionText === null) {
            return [];
        }
        // an entry runs from its `- ` line through its indented continuation lines, joined into one line
        preg_match_all('/^- .+(?:\n[ \t]+\S.*)*/m', $sectionText, $entryMatches);
        return array_map(static fn(string $entryText): string => (string)preg_replace('/\s*\n\s*/', ' ', trim($entryText)), $entryMatches[0]);
    }

    /** The text of the changelog's section `## <name>` up to the next heading; null without that section */
    protected static function findChangelogSectionText(string $packageRoot, string $sectionName): ?string
    {
        $changelogFile = $packageRoot . '/CHANGELOG.md';
        if (!is_file($changelogFile)) {
            return null;
        }
        $sectionPattern = '/^' . preg_quote('## ' . $sectionName, '/') . '\s*$(.*?)(?=^## |\z)/ms';
        return preg_match($sectionPattern, (string)file_get_contents($changelogFile), $sectionMatch) === 1 ? $sectionMatch[1] : null;
    }

    protected function writeLine(string $line): void
    {
        fwrite(STDOUT, self::OUTPUT_PREFIX . $line . "\n");
    }
}
