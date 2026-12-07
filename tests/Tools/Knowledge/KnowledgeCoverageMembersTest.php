<?php

declare(strict_types=1);

namespace DDD\Tests\Tools\Knowledge;

use DDD\Tools\Knowledge\KnowledgeCheckCommandLine;
use DDD\Tools\Knowledge\KnowledgePhpReader;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/tools/Knowledge/autoload.php';

/**
 * Coverage of public members new since the tag on classes the tag had, over a package built in a temporary git
 * repository; and the source reader behind it.
 */
class KnowledgeCoverageMembersTest extends TestCase
{
    protected ?string $packageDirectory = null;

    protected function tearDown(): void
    {
        if ($this->packageDirectory !== null) {
            exec('rm -rf ' . escapeshellarg($this->packageDirectory));
            $this->packageDirectory = null;
        }
    }

    public function testTheReaderFindsDeclaredMembersWithTheirVisibility(): void
    {
        $phpSource = <<<'PHP'
            <?php
            #[Attribute(flags: [1, 2])]
            abstract class Account extends \Base\BaseAccount implements Exporter
            {
                use NamesTrait, TimesTrait { NamesTrait::name insteadof TimesTrait; }
                public const string STATE_OPEN = 'open', STATE_CLOSED = 'closed';
                protected const int LIMIT = 3;
                const DEFAULT_NAME = 'a';
                public static ?int $count = 0, $other;
                protected array $hidden = [];
                public readonly string $label;
                public function __construct(public string $promoted, protected int $notPublic, readonly int $readOnly, int $plain = 0)
                {
                    $anonymous = new class { public function inner(): void {} };
                    $text = "{$plain}";
                }
                public function &byReference(): static { return $this; }
                abstract protected function hide(): void;
                function implicitlyPublic(): void { switch (1) { case 1: break; } }
                public function __toString(): string { return Account::class; }
            }
            interface Exporter { const FORMAT = 'csv'; function export(): string; }
            enum State: string implements Exporter { case Open = 'open'; public function export(): string { return match ($this) { self::Open => 'o' }; } }
            PHP;
        $knowledgePhpClasses = KnowledgePhpReader::readClassesOfSource($phpSource);
        self::assertSame(3, $knowledgePhpClasses->count(), 'the anonymous class is no declaration');
        $account = $knowledgePhpClasses->findClassByName('Account');
        self::assertSame(['BaseAccount', 'Exporter', 'NamesTrait', 'TimesTrait'], $account->parentNames);
        self::assertSame(
            ['STATE_OPEN', 'STATE_CLOSED', 'DEFAULT_NAME', '$count', '$other', '$label', '$promoted', '$readOnly', 'byReference()', 'implicitlyPublic()'],
            $account->getPublicMemberKeys()
        );
        self::assertTrue($account->declaresMember('hide()'), 'a protected member is declared, not public');
        self::assertTrue($account->declaresMember('BYREFERENCE()'), 'method names compare case-insensitively');
        self::assertSame(['FORMAT', 'export()'], $knowledgePhpClasses->findClassByName('Exporter')->getPublicMemberKeys());
        self::assertSame(['Open', 'export()'], $knowledgePhpClasses->findClassByName('State')->getPublicMemberKeys());
    }

    public function testCoverageFindsNewPublicMembersOfClassesTheTagHad(): void
    {
        $this->createPackage();
        [$exitCode, $output] = $this->runBin(['coverage']);
        self::assertSame(KnowledgeCheckCommandLine::EXIT_FAILURE, $exitCode);
        self::assertStringContainsString('coverage since v1.0.0: 9 new symbols (8 of them members of classes the tag had), 4 named by the knowledge, 0 left out with a reason, 5 not named', $output);
        foreach ([
            'Account::$closedAt (src/Entities/Account.php)',
            'Account::$label (src/Entities/Account.php)',
            'AccountState::Closed (src/Entities/AccountState.php)',
            'Exporter::exportAll() (src/Entities/Exporter.php)',
            'Invoice::$dueAt (src/Billing/Invoice.php)',
        ] as $expectedLine) {
            self::assertStringContainsString('not named: ' . $expectedLine, $output);
        }
        self::assertStringNotContainsString('Account::close', $output, 'named as `Account::close` (without parentheses)');
        self::assertStringNotContainsString('Account::MAX_NAME_LENGTH', $output, 'named by the skill');
        self::assertStringNotContainsString('Account::$owner', $output, 'named by the skill');
        self::assertStringNotContainsString('Account::hide', $output, 'protected');
        self::assertStringNotContainsString('$secret', $output, 'a protected promoted property');
        self::assertStringNotContainsString('Account::rename', $output, 'the tag had it');
        self::assertStringNotContainsString('Account::fromRow', $output, 'the parent declares it');
        self::assertStringNotContainsString('Account::export', $output, 'the interface declares it');
        self::assertStringNotContainsString('jsonSerialize', $output, 'the built-in interface declares it');
        self::assertStringNotContainsString('__toString', $output, 'a magic method');
        self::assertStringNotContainsString('Ledger', $output, 'a renamed class brings no members');
        self::assertStringNotContainsString('Invoice::$number', $output, 'a moved class keeps the members the tag had');
        self::assertStringNotContainsString('Report::render', $output, 'a new class counts as a class (named by the skill), not by its members');
    }

    public function testAClassLeftOutTakesItsMembersWith(): void
    {
        $this->createPackage();
        file_put_contents($this->packageDirectory . '/knowledge-check.json', json_encode([
            'coverageExceptions' => [
                ['pattern' => 'Account', 'reason' => 'documented by its endpoint'],
                ['pattern' => 'AccountState::*', 'reason' => 'the cases are wire values'],
            ],
        ]));
        [, $output] = $this->runBin(['coverage']);
        self::assertStringContainsString('4 named by the knowledge, 3 left out with a reason, 2 not named', $output);
        self::assertStringNotContainsString('Account::$closedAt', $output);
        self::assertStringNotContainsString('AccountState::Closed', $output);
    }

    protected function createPackage(): void
    {
        $this->packageDirectory = sys_get_temp_dir() . '/ddd-knowledge-members-test-' . bin2hex(random_bytes(6));
        $this->writeFile('composer.json', json_encode(['name' => 'acme/accounts', 'version' => '1.0.0']));
        $this->writeFile('src/Entities/BaseAccount.php', "<?php\nabstract class BaseAccount\n{\n    public static function fromRow(): static {}\n}\n");
        $this->writeFile('src/Entities/Exporter.php', "<?php\ninterface Exporter\n{\n    public function export(): string;\n}\n");
        $this->writeFile('src/Entities/AccountState.php', "<?php\nenum AccountState: string\n{\n    case Open = 'open';\n}\n");
        $this->writeFile('src/Entities/Account.php', $this->buildClassSource('Account extends BaseAccount', [
            'public function rename(): void {}',
        ]));
        $this->writeFile('src/Entities/Journal.php', $this->buildClassSource('Journal', [
            'public function addEntry(): void {}', 'public function removeEntry(): void {}', 'public int $balance = 0;',
        ]));
        $this->writeFile('src/Entities/Invoice.php', $this->buildClassSource('Invoice', [
            'public string $number = "";', 'public function pay(): void {}', 'public function cancel(): void {}', 'public int $total = 0;',
        ]));
        $this->runGit(['init', '-q']);
        $this->runGit(['add', '-A']);
        $this->runGit(['-c', 'user.name=Test', '-c', 'user.email=test@example.org', 'commit', '-q', '-m', 'first']);
        $this->runGit(['tag', 'v1.0.0']);

        $this->writeFile('src/Entities/Account.php', $this->buildClassSource('Account extends BaseAccount implements Exporter, JsonSerializable', [
            'public const int MAX_NAME_LENGTH = 255;',
            'public ?string $closedAt = null;',
            'public function __construct(public string $label, public string $owner, protected string $secret) {}',
            'public function rename(): void {}',
            'public function close(): void {}',
            'protected function hide(): void {}',
            'public static function fromRow(): static {}',
            'public function export(): string {}',
            'public function jsonSerialize(): mixed {}',
            'public function __toString(): string {}',
        ]));
        $this->writeFile('src/Entities/AccountState.php', "<?php\nenum AccountState: string\n{\n    case Open = 'open';\n    case Closed = 'closed';\n}\n");
        $this->writeFile('src/Entities/Exporter.php', "<?php\ninterface Exporter\n{\n    public function export(): string;\n    public function exportAll(): array;\n}\n");
        $this->writeFile('src/Entities/Report.php', $this->buildClassSource('Report', ['public function render(): string {}']));
        // a renamed class (file and class name): no counterpart at the tag
        $this->runGit(['mv', 'src/Entities/Journal.php', 'src/Entities/Ledger.php']);
        $this->writeFile('src/Entities/Ledger.php', $this->buildClassSource('Ledger', [
            'public function addEntry(): void {}', 'public function removeEntry(): void {}', 'public int $balance = 0;', 'public int $entryCount = 0;',
        ]));
        // a moved class (same name, new folder): only its new member counts
        mkdir($this->packageDirectory . '/src/Billing', 0775, true);
        $this->runGit(['mv', 'src/Entities/Invoice.php', 'src/Billing/Invoice.php']);
        $this->writeFile('src/Billing/Invoice.php', $this->buildClassSource('Invoice', [
            'public string $number = "";', 'public function pay(): void {}', 'public function cancel(): void {}', 'public int $total = 0;', 'public ?string $dueAt = null;',
        ]));
        $this->writeFile('.claude/skills/accounts/SKILL.md', implode("\n", [
            '# Accounts',
            '',
            '`Account::close` ends an account; names are at most `Account::MAX_NAME_LENGTH` long, `Account::$owner` holds it.',
            '`Report` and `Ledger` are documented elsewhere.',
            '',
        ]));
        $this->runGit(['add', '-A']);
        $this->runGit(['-c', 'user.name=Test', '-c', 'user.email=test@example.org', 'commit', '-q', '-m', 'second']);
    }

    /** @param string[] $memberLines */
    protected function buildClassSource(string $classHeader, array $memberLines): string
    {
        return "<?php\nclass {$classHeader}\n{\n    " . implode("\n    ", $memberLines) . "\n}\n";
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
