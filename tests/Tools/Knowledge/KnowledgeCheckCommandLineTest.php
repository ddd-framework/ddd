<?php

declare(strict_types=1);

namespace DDD\Tests\Tools\Knowledge;

use DDD\Tools\Knowledge\KnowledgeCheckCommandLine;
use DDD\Tools\Knowledge\KnowledgeText;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/tools/Knowledge/autoload.php';

/**
 * `vendor/bin/ddd-knowledge-check` over a package built in a temporary git repository: a tagged release, then a new
 * class, a new console command and a skill that names some of it.
 */
class KnowledgeCheckCommandLineTest extends TestCase
{
    protected ?string $packageDirectory = null;

    protected function tearDown(): void
    {
        if ($this->packageDirectory !== null) {
            exec('rm -rf ' . escapeshellarg($this->packageDirectory));
            $this->packageDirectory = null;
        }
    }

    public function testCoverageNamesTheNewSymbolsTheKnowledgeDoesNotName(): void
    {
        $this->createPackage();
        [$exitCode, $output] = $this->runBin(['coverage']);
        self::assertSame(KnowledgeCheckCommandLine::EXIT_FAILURE, $exitCode);
        self::assertStringContainsString('coverage since v1.0.0: 3 new symbols (0 of them members of classes the tag had), 1 named by the knowledge, 0 left out with a reason, 2 not named', $output);
        self::assertStringContainsString('not named: ReportExportsService (src/Services/ReportExportsService.php)', $output);
        self::assertStringContainsString('not named: app:reports:export', $output);
        self::assertStringNotContainsString('not named: ReportExport ', $output, 'the skill names it');
        self::assertStringNotContainsString('OldService', $output, 'a class the tag had is not new');
    }

    public function testAnExceptionWithItsReasonLeavesASymbolOut(): void
    {
        $this->createPackage();
        file_put_contents($this->packageDirectory . '/knowledge-check.json', json_encode([
            'coverageExceptions' => [
                ['pattern' => '*ExportsService', 'reason' => 'documented by its command'],
                ['pattern' => 'app:reports:*', 'reason' => 'the README lists the commands'],
            ],
        ]));
        [$exitCode, $output] = $this->runBin(['coverage']);
        self::assertSame(KnowledgeCheckCommandLine::EXIT_SUCCESS, $exitCode, $output);
        self::assertStringContainsString('1 named by the knowledge, 2 left out with a reason, 0 not named', $output);
    }

    public function testAnExceptionWithoutAReasonIsRefused(): void
    {
        $this->createPackage();
        file_put_contents($this->packageDirectory . '/knowledge-check.json', json_encode([
            'coverageExceptions' => [['pattern' => '*Service']],
        ]));
        [$exitCode, $output] = $this->runBin(['coverage']);
        self::assertSame(KnowledgeCheckCommandLine::EXIT_ERROR, $exitCode);
        self::assertStringContainsString('needs a pattern and a reason', $output);
    }

    public function testConsistencyFindsSymbolsMembersCommandsAndLinksThatDoNotExist(): void
    {
        $this->createPackage();
        [$exitCode, $output] = $this->runBin(['consistency']);
        self::assertSame(KnowledgeCheckCommandLine::EXIT_FAILURE, $exitCode);
        self::assertStringContainsString('`RemovedExporter` is declared by no code', $output);
        self::assertStringContainsString('`ReportExport::buildCsv()`: ReportExport has no buildCsv()', $output);
        self::assertStringContainsString('`app:reports:import`: no console command app:reports:import', $output);
        self::assertStringContainsString('the link (references/missing.md) leads nowhere', $output);
        self::assertStringNotContainsString('ReportExport::toLines()', $output, 'an existing method');
        self::assertStringNotContainsString('ReportExport::$rows', $output, 'an existing property');
        self::assertStringNotContainsString('ReportExport::FORMAT_CSV', $output, 'an existing constant');
        self::assertStringNotContainsString('ReportExport::fromRows()', $output, 'a method of the parent class');
        self::assertStringNotContainsString('ExampleNote', $output, 'inside a fenced block');
        self::assertStringNotContainsString('references/rows.md', $output, 'an existing link');
    }

    public function testReportAndReleaseGateTheTag(): void
    {
        $this->createPackage();
        file_put_contents($this->packageDirectory . '/knowledge-check.json', json_encode([
            'coverageExceptions' => [['pattern' => '*', 'reason' => 'test']],
            'consistencyExceptions' => [['pattern' => '*', 'reason' => 'test']],
        ]));
        unlink($this->packageDirectory . '/.claude/skills/reports/SKILL.md');
        $this->writeFile('.claude/skills/reports/SKILL.md', "# Reports\n\n`ReportExport`\n");
        [$exitCode, $output] = $this->runBin(['release']);
        self::assertSame(KnowledgeCheckCommandLine::EXIT_FAILURE, $exitCode);
        self::assertStringContainsString('knowledge-check.md is missing', $output);

        [$exitCode] = $this->runBin(['report']);
        self::assertSame(KnowledgeCheckCommandLine::EXIT_SUCCESS, $exitCode);
        $reportText = (string)file_get_contents($this->packageDirectory . '/knowledge-check.md');
        self::assertStringContainsString("Version: 1.1.0\n", $reportText);
        self::assertStringContainsString('- **Report exports.** A CSV of the rows. — TODO: skill / reference', $reportText);
        self::assertStringContainsString('| `ReportExport` | src/Entities/ReportExport.php | .claude/skills/reports/SKILL.md |', $reportText);

        [$exitCode, $output] = $this->runBin(['release']);
        self::assertSame(KnowledgeCheckCommandLine::EXIT_FAILURE, $exitCode);
        self::assertStringContainsString('still has TODO lines', $output);

        file_put_contents($this->packageDirectory . '/knowledge-check.md', str_replace('TODO', 'done', $reportText) . "\nThe 404 `CONTENT_OBJECT_MISSING` and `TODO_LIST` are names, no open lines.\n");
        [$exitCode, $output] = $this->runBin(['release']);
        self::assertSame(KnowledgeCheckCommandLine::EXIT_SUCCESS, $exitCode, $output);
    }

    public function testAReportBeforeTheBumpDraftsTheUnreleasedEntriesForAVersionStillOpen(): void
    {
        $this->createPackage();
        $this->writeFile('composer.json', json_encode(['name' => 'acme/reports', 'version' => '1.0.0']));
        [$exitCode] = $this->runBin(['report']);
        self::assertSame(KnowledgeCheckCommandLine::EXIT_SUCCESS, $exitCode);
        $reportText = (string)file_get_contents($this->packageDirectory . '/knowledge-check.md');
        self::assertStringContainsString("Version: TODO\n", $reportText);
        self::assertStringContainsString('- **Report exports.** A CSV of the rows. — TODO: skill / reference', $reportText);
        self::assertStringNotContainsString('- First.', $reportText);
    }

    public function testAReportKeepsAWholeEntryOfSeveralLines(): void
    {
        $this->createPackage();
        $this->writeFile('CHANGELOG.md', "# Changelog\n\n## Unreleased\n\n- **Report exports.** A CSV of the rows,\n  written in pages.\n- Second.\n\n## 1.0.0\n\n- First.\n");
        $this->runBin(['report']);
        $reportText = (string)file_get_contents($this->packageDirectory . '/knowledge-check.md');
        self::assertStringContainsString('- **Report exports.** A CSV of the rows, written in pages. — TODO: skill / reference', $reportText);
        self::assertStringContainsString('- Second. — TODO: skill / reference', $reportText);
    }

    public function testInlineCodeSpansAndLinksLeaveFencedBlocksOut(): void
    {
        $text = "Use `Alpha` and [b](b.md).\n\n```php\n\$x = `Beta`; [c](c.md)\n```\n\n`Gamma`";
        self::assertSame(['Alpha', 'Gamma'], KnowledgeText::findInlineCodeSpans($text));
        self::assertSame(['b.md'], KnowledgeText::findRelativeLinkTargets($text));
    }

    protected function createPackage(): void
    {
        $this->packageDirectory = sys_get_temp_dir() . '/ddd-knowledge-check-test-' . bin2hex(random_bytes(6));
        $this->writeFile('composer.json', json_encode(['name' => 'acme/reports', 'version' => '1.0.0']));
        $this->writeFile('src/Services/OldService.php', "<?php\nclass OldService\n{\n}\n");
        $this->writeFile('src/Entities/BaseExport.php', "<?php\nclass BaseExport\n{\n    public static function fromRows(): static {}\n}\n");
        $this->runGit(['init', '-q']);
        $this->runGit(['add', '-A']);
        $this->runGit(['-c', 'user.name=Test', '-c', 'user.email=test@example.org', 'commit', '-q', '-m', 'first']);
        $this->runGit(['tag', 'v1.0.0']);

        $this->writeFile('composer.json', json_encode(['name' => 'acme/reports', 'version' => '1.1.0']));
        $this->writeFile('CHANGELOG.md', "# Changelog\n\n## Unreleased\n\n- **Report exports.** A CSV of the rows.\n\n## 1.0.0\n\n- First.\n");
        $this->writeFile('src/Entities/ReportExport.php', "<?php\nclass ReportExport extends BaseExport\n{\n    public const string FORMAT_CSV = 'csv';\n    public array \$rows = [];\n    public function toLines(): array {}\n}\n");
        $this->writeFile('src/Services/ReportExportsService.php', "<?php\nclass ReportExportsService\n{\n}\n");
        $this->writeFile('src/Commands/ReportsExportCommand.php', "<?php\n#[AsCommand(name: 'app:reports:export')]\nclass ReportsExportCommand\n{\n}\n");
        $this->writeFile('.claude/skills/reports/references/rows.md', "# Rows\n");
        $this->writeFile('.claude/skills/reports/SKILL.md', implode("\n", [
            '# Reports',
            '',
            '`ReportExport` holds `ReportExport::$rows`, `ReportExport::toLines()`, `ReportExport::FORMAT_CSV` and',
            '`ReportExport::fromRows()`; `ReportExport::buildCsv()` and `RemovedExporter` are gone, so is `app:reports:import`.',
            'See [rows](references/rows.md) and [missing](references/missing.md).',
            '',
            '```php',
            '$note = new `ExampleNote`();',
            '```',
            '',
        ]));
        $this->runGit(['add', '-A']);
        $this->runGit(['-c', 'user.name=Test', '-c', 'user.email=test@example.org', 'commit', '-q', '-m', 'second']);
    }

    protected function writeFile(string $relativePath, string $content): void
    {
        $absolutePath = $this->packageDirectory . '/' . $relativePath;
        if (!is_dir(dirname($absolutePath))) {
            mkdir(dirname($absolutePath), 0775, true);
        }
        file_put_contents($absolutePath, $content);
    }

    /** @param string[] $arguments */
    protected function runGit(array $arguments): void
    {
        $process = proc_open(array_merge(['git'], $arguments), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->packageDirectory);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
    }

    /**
     * @param string[] $arguments
     * @return array{0: int, 1: string} the exit code and the output (stdout and stderr)
     */
    protected function runBin(array $arguments): array
    {
        $binary = dirname(__DIR__, 3) . '/bin/ddd-knowledge-check';
        $process = proc_open(array_merge([PHP_BINARY, $binary], $arguments), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->packageDirectory);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), (string)$output];
    }
}
