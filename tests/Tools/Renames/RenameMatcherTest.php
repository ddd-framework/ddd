<?php

declare(strict_types=1);

namespace DDD\Tests\Tools\Renames;

use DDD\Tools\Renames\RenameEntry;
use DDD\Tools\Renames\RenameHit;
use DDD\Tools\Renames\RenameMatcher;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/tools/Renames/autoload.php';

/**
 * The boundary rule of every kind: whole names only, never a substring; certain versus ambiguous hits.
 */
class RenameMatcherTest extends TestCase
{
    public function testSkillNameMatchesTheWholeNameOnly(): void
    {
        $entry = $this->createEntry(RenameEntry::KIND_SKILL_NAME, 'Agent.Web', 'Web.Search');
        $content = "load 'Agent.Web', \"Agent.Web\", `Agent.Web`, [Agent.Web], Agent.Web. End\n"
            . "Agent.Web.Search x.Agent.Web Agent.Web-x Agent.Webs Agent.Web/x Agent.Web.md\n";
        self::assertSame(
            "load 'Web.Search', \"Web.Search\", `Web.Search`, [Web.Search], Web.Search. End\n"
            . "Agent.Web.Search x.Agent.Web Agent.Web-x Agent.Webs Agent.Web/x Agent.Web.md\n",
            $this->applyCertainHits($content, [$entry], 'docs/skills.md')
        );
        $deepEntry = $this->createEntry(RenameEntry::KIND_SKILL_NAME, 'Agent.Web.Search', 'Web.Deep');
        self::assertSame('Web.Deep and Web.Search', $this->applyCertainHits('Agent.Web.Search and Agent.Web', [$entry, $deepEntry], 'a.md'), 'both listed: each whole name on its own');
    }

    public function testKebabSkillNamesAndSingleWordsOnlyInQuotes(): void
    {
        $kebabEntry = $this->createEntry(RenameEntry::KIND_SKILL_NAME, 'ddd-web', 'ddd-research');
        self::assertSame('ddd-research, ddd-web-specialist, x-ddd-web', $this->applyCertainHits('ddd-web, ddd-web-specialist, x-ddd-web', [$kebabEntry], 'a.md'));

        $wordEntry = $this->createEntry(RenameEntry::KIND_SKILL_NAME, 'Search', 'Research');
        $hits = RenameMatcher::findHitsInContent("skills: ['Search']\nSearch the web\n", 'a.yaml', [$wordEntry]);
        self::assertCount(2, $hits);
        self::assertTrue($hits[0]->isCertain, 'a single word in quotes');
        self::assertFalse($hits[1]->isCertain, 'a single word in prose is ambiguous');
        self::assertSame(2, $hits[1]->lineNumber);
    }

    public function testClassMatchesFullyQualifiedEscapedAndImportedShortNames(): void
    {
        $entry = $this->createEntry(RenameEntry::KIND_CLASS, 'Acme\\Tools\\WebTool', 'Acme\\Tools\\ResearchTool');
        $content = <<<'PHP'
<?php
namespace App;

use Acme\Tools\WebTool;
use Acme\Tools\WebToolCase;

class A extends WebTool
{
    public function make(): WebTool
    {
        $WebTool = new \Acme\Tools\WebTool();
        $json = "Acme\\Tools\\WebTool";
        $other = [Other\Acme\Tools\WebTool::class, Acme\Tools\WebTool\Sub::class, WebToolCase::class, $this->WebTool, self::WebTool];
        return new WebTool();
    }
}
PHP;
        $expected = <<<'PHP'
<?php
namespace App;

use Acme\Tools\ResearchTool;
use Acme\Tools\WebToolCase;

class A extends ResearchTool
{
    public function make(): ResearchTool
    {
        $WebTool = new \Acme\Tools\ResearchTool();
        $json = "Acme\\Tools\\ResearchTool";
        $other = [Other\Acme\Tools\WebTool::class, Acme\Tools\WebTool\Sub::class, WebToolCase::class, $this->WebTool, self::WebTool];
        return new ResearchTool();
    }
}
PHP;
        self::assertSame($expected, $this->applyCertainHits($content, [$entry], 'src/A.php'));

        $aliased = "<?php\nnamespace App;\nuse Acme\\Tools\\WebTool as Tool;\nnew Tool(); new WebTool();\n";
        self::assertSame("<?php\nnamespace App;\nuse Acme\\Tools\\ResearchTool as Tool;\nnew Tool(); new WebTool();\n", $this->applyCertainHits($aliased, [$entry], 'src/B.php'), 'an alias stays');

        $notImported = "<?php\nnamespace App;\nnew WebTool();\n";
        self::assertSame($notImported, $this->applyCertainHits($notImported, [$entry], 'src/C.php'), 'a short name without import is another class');

        $movedEntry = $this->createEntry(RenameEntry::KIND_CLASS, 'Acme\\Tools\\WebTool', 'Acme\\Research\\ResearchTool');
        $hits = RenameMatcher::findHitsInContent("<?php\nnamespace Acme\\Tools;\nnew WebTool();\n", 'src/D.php', [$movedEntry]);
        self::assertCount(1, $hits);
        self::assertFalse($hits[0]->isCertain, 'same namespace, moved class: needs an import');

        $clash = "<?php\nnamespace App;\nuse Acme\\Tools\\WebTool;\nuse Other\\ResearchTool;\nnew WebTool();\n";
        $clashHits = RenameMatcher::findHitsInContent($clash, 'src/E.php', [$entry]);
        self::assertFalse($clashHits[1]->isCertain, 'the new short name is taken by another import');
    }

    public function testNamespaceMatchesAsPrefixAtSeparatorsOnly(): void
    {
        $entry = $this->createEntry(RenameEntry::KIND_NAMESPACE, 'Acme\\Legacy', 'Acme\\Classic');
        $content = "use Acme\\Legacy\\Memory;\nnamespace Acme\\Legacy;\n'@Acme\\Legacy\\Memory' \"Acme\\\\Legacy\\\\Memory\" Acme\\LegacyTools\\X Other\\Acme\\Legacy\\Y \\Acme\\Legacy\\Z\n";
        $expected = "use Acme\\Classic\\Memory;\nnamespace Acme\\Classic;\n'@Acme\\Classic\\Memory' \"Acme\\\\Classic\\\\Memory\" Acme\\LegacyTools\\X Other\\Acme\\Legacy\\Y \\Acme\\Classic\\Z\n";
        self::assertSame($expected, $this->applyCertainHits($content, [$entry], 'src/A.php'));
    }

    public function testRenamedClassWinsOverItsRenamedNamespace(): void
    {
        $classEntry = $this->createEntry(RenameEntry::KIND_CLASS, 'Acme\\Legacy\\Memory', 'Acme\\Memory\\Store');
        $namespaceEntry = $this->createEntry(RenameEntry::KIND_NAMESPACE, 'Acme\\Legacy', 'Acme\\Classic');
        self::assertSame(
            'Acme\\Memory\\Store Acme\\Classic\\Other',
            $this->applyCertainHits('Acme\\Legacy\\Memory Acme\\Legacy\\Other', [$namespaceEntry, $classEntry], 'a.md')
        );
    }

    public function testConstantMatchesWhereTheFileProvesTheClass(): void
    {
        $entry = $this->createEntry(RenameEntry::KIND_CONSTANT, 'Acme\\AgentSkills::WEB', 'Acme\\AgentSkills::WEB_RESEARCH');
        $content = <<<'PHP'
<?php
namespace App;

use Acme\AgentSkills;
use Acme\AgentSkills as Skills;

class A
{
    public array $skills = [AgentSkills::WEB, Skills::WEB, \Acme\AgentSkills::WEB, AgentSkills::WEB_PAGES, Other::WEB, AgentSkills::WEB()];
}
PHP;
        $expected = str_replace(
            '[AgentSkills::WEB, Skills::WEB, \Acme\AgentSkills::WEB,',
            '[AgentSkills::WEB_RESEARCH, Skills::WEB_RESEARCH, \Acme\AgentSkills::WEB_RESEARCH,',
            $content
        );
        self::assertSame($expected, $this->applyCertainHits($content, [$entry], 'src/A.php'));

        $subclass = "<?php\nnamespace App;\nuse Acme\\AgentSkills;\nclass MySkills extends AgentSkills { public array \$x = [self::WEB, static::WEB, parent::WEB]; }\n";
        self::assertSame(
            "<?php\nnamespace App;\nuse Acme\\AgentSkills;\nclass MySkills extends AgentSkills { public array \$x = [self::WEB_RESEARCH, static::WEB_RESEARCH, parent::WEB_RESEARCH]; }\n",
            $this->applyCertainHits($subclass, [$entry], 'src/MySkills.php')
        );

        $ownConstant = "<?php\nnamespace App;\nclass Plain { public const WEB = 1; public int \$x = self::WEB; }\n";
        self::assertSame([], RenameMatcher::findHitsInContent($ownConstant, 'src/Plain.php', [$entry]), 'a constant of the class itself');

        $otherParent = "<?php\nnamespace App;\nclass Deep extends MySkills { public array \$x = [self::WEB]; }\n";
        $hits = RenameMatcher::findHitsInContent($otherParent, 'src/Deep.php', [$entry]);
        self::assertCount(1, $hits);
        self::assertFalse($hits[0]->isCertain, 'inherited through another parent: ambiguous');

        $notImported = "<?php\nnamespace App;\n\$x = AgentSkills::WEB;\n";
        self::assertFalse(RenameMatcher::findHitsInContent($notImported, 'src/F.php', [$entry])[0]->isCertain);

        $escaped = "{{ constant('Acme\\\\AgentSkills::WEB') }} AgentSkills::WEB";
        $escapedHits = RenameMatcher::findHitsInContent($escaped, 'templates/a.twig', [$entry]);
        self::assertCount(2, $escapedHits);
        self::assertTrue($escapedHits[0]->isCertain);
        self::assertFalse($escapedHits[1]->isCertain, 'a short reference outside PHP');
    }

    public function testConfigKeyIsRenamedWithItsSubKeys(): void
    {
        $entry = $this->createEntry(RenameEntry::KIND_CONFIG_KEY, 'Settings.webSearch', 'Settings.research');
        self::assertSame(
            "Config::get('Settings.research'); Config::get('Settings.research.enabled'); 'Settings.webSearchX' 'App.Settings.webSearch'",
            $this->applyCertainHits("Config::get('Settings.webSearch'); Config::get('Settings.webSearch.enabled'); 'Settings.webSearchX' 'App.Settings.webSearch'", [$entry], 'src/A.php')
        );
    }

    public function testConsoleCommandPackageIdAndEnvVarBoundaries(): void
    {
        $commandEntry = $this->createEntry(RenameEntry::KIND_CONSOLE_COMMAND, 'app:agents:web', 'app:agents:research');
        self::assertSame(
            'bin/console app:agents:research; app:agents:web:all; app:agents:web-x; x:app:agents:web',
            $this->applyCertainHits('bin/console app:agents:web; app:agents:web:all; app:agents:web-x; x:app:agents:web', [$commandEntry], 'a.sh')
        );
        $packageIdEntry = $this->createEntry(RenameEntry::KIND_PACKAGE_ID, 'acme.agent.web', 'acme.web.research');
        self::assertSame("'acme.web.research', 'acme.agent.web.extra'", $this->applyCertainHits("'acme.agent.web', 'acme.agent.web.extra'", [$packageIdEntry], 'a.php'));

        $envEntry = $this->createEntry(RenameEntry::KIND_ENV_VAR, 'SETTINGS_URL', 'SETTINGS_ENDPOINT');
        self::assertSame(
            "SETTINGS_ENDPOINT=x\n%env(SETTINGS_ENDPOINT)% \$SETTINGS_ENDPOINT SETTINGS_URL_BACKUP MY_SETTINGS_URL",
            $this->applyCertainHits("SETTINGS_URL=x\n%env(SETTINGS_URL)% \$SETTINGS_URL SETTINGS_URL_BACKUP MY_SETTINGS_URL", [$envEntry], '.env')
        );
        $plainEnvEntry = $this->createEntry(RenameEntry::KIND_ENV_VAR, 'TOKEN', 'API_TOKEN');
        $hits = RenameMatcher::findHitsInContent("TOKEN=1 \${TOKEN} a TOKEN here", '.env', [$plainEnvEntry]);
        self::assertSame([false, true, false], array_map(static fn(RenameHit $hit): bool => $hit->isCertain, $hits));
    }

    public function testAnEnvVarWithPlaceholdersRenamesEveryNameThatFillsThem(): void
    {
        $hostEntry = $this->createEntry(RenameEntry::KIND_ENV_VAR, 'DB_<SCOPE>_CONNECTION_HOST', 'PLATFORM_DB_<SCOPE>_HOST');
        $databaseEntry = $this->createEntry(RenameEntry::KIND_ENV_VAR, 'DB_<SCOPE>_CONNECTION_DB_NAME', 'PLATFORM_DB_<SCOPE>_DATABASE');
        $scopePasswordEntry = $this->createEntry(RenameEntry::KIND_ENV_VAR, 'ENCRYPTION_SCOPE_PASSWORD_<SCOPE>', 'APP_SECURITY_ENCRYPTION_SCOPE_<SCOPE>_PASSWORD');
        $content = "DB_DEFAULT_CONNECTION_HOST=a\nDB_LEGACY_DB_CONNECTION_HOST=b\n%env(DB_DEFAULT_CONNECTION_DB_NAME)%\n"
            . "DB_<SCOPE>_CONNECTION_HOST in the docs\nENCRYPTION_SCOPE_PASSWORD_MEDIA=c\n"
            . "DB_DEFAULT_CONNECTION_HOST_PORT X_DB_DEFAULT_CONNECTION_HOST DB__CONNECTION_HOST PLATFORM_DB_DEFAULT_HOST\n";

        self::assertSame(
            "PLATFORM_DB_DEFAULT_HOST=a\nPLATFORM_DB_LEGACY_DB_HOST=b\n%env(PLATFORM_DB_DEFAULT_DATABASE)%\n"
            . "PLATFORM_DB_<SCOPE>_HOST in the docs\nAPP_SECURITY_ENCRYPTION_SCOPE_MEDIA_PASSWORD=c\n"
            . "DB_DEFAULT_CONNECTION_HOST_PORT X_DB_DEFAULT_CONNECTION_HOST DB__CONNECTION_HOST PLATFORM_DB_DEFAULT_HOST\n",
            $this->applyCertainHits($content, [$hostEntry, $databaseEntry, $scopePasswordEntry], '.env')
        );
        self::assertSame('PLATFORM_DB_DEFAULT_HOST', $this->applyCertainHits('PLATFORM_DB_DEFAULT_HOST', [$hostEntry], '.env'), 'applying twice changes nothing');
    }

    public function testPathsNamedAfterAnOldDottedNameAreReported(): void
    {
        $skillEntry = $this->createEntry(RenameEntry::KIND_SKILL_NAME, 'Agent.Web', 'Web.Search');
        $configEntry = $this->createEntry(RenameEntry::KIND_CONFIG_KEY, 'AI.webSearch', 'AI.research');
        self::assertCount(1, RenameMatcher::findPathHits('skills/Agent/Web.md', [$skillEntry, $configEntry]));
        self::assertCount(1, RenameMatcher::findPathHits('docs/Agent.Web.md', [$skillEntry]));
        self::assertCount(1, RenameMatcher::findPathHits('config/app/AI/webSearch.php', [$configEntry]));
        self::assertSame([], RenameMatcher::findPathHits('skills/Agent/Web/Search.md', [$skillEntry]), 'a folder of sub-skills is no file of the skill');
        self::assertSame([], RenameMatcher::findPathHits('skills/Agent/WebSearch.md', [$skillEntry]));
        self::assertSame(RenameHit::TYPE_PATH, RenameMatcher::findPathHits('skills/Agent/Web.md', [$skillEntry])[0]->type);
    }

    public function testPathHitsCarryTheNewPath(): void
    {
        $skillEntry = $this->createEntry(RenameEntry::KIND_SKILL_NAME, 'Agent.Web', 'Web.Search');
        $configEntry = $this->createEntry(RenameEntry::KIND_CONFIG_KEY, 'AI.webSearch', 'AI.research');
        self::assertSame('skills/Web/Search.md', RenameMatcher::findPathHits('skills/Agent/Web.md', [$skillEntry])[0]->replacementText);
        self::assertSame('docs/Web.Search.md', RenameMatcher::findPathHits('docs/Agent.Web.md', [$skillEntry])[0]->replacementText);
        self::assertSame('Web.Search.md', RenameMatcher::findPathHits('Agent.Web.md', [$skillEntry])[0]->replacementText);
        self::assertSame('config/app/AI/research.php', RenameMatcher::findPathHits('config/app/AI/webSearch.php', [$configEntry])[0]->replacementText);
        self::assertSame('Web/Search', RenameMatcher::findPathHits('Agent/Web', [$skillEntry])[0]->replacementText, 'a path without extension');
    }

    public function testAFileAlreadyAtTheNewPlaceIsNoPathHitWhenTheOldPathIsASuffixOfTheNewOne(): void
    {
        $lengtheningEntry = $this->createEntry(RenameEntry::KIND_SKILL_NAME, 'Communication.Messages', 'Agent.Communication.Messages');
        self::assertSame([], RenameMatcher::findPathHits('Skills/Agent/Communication/Messages.md', [$lengtheningEntry]), 'already at the new place');
        self::assertSame([], RenameMatcher::findPathHits('Agent/Communication/Messages.md', [$lengtheningEntry]), 'already at the new place, at the root');
        self::assertSame([], RenameMatcher::findPathHits('Skills/Agent.Communication.Messages.md', [$lengtheningEntry]), 'a dotted file name at the new name');
        $oldPlaceHits = RenameMatcher::findPathHits('Skills/Communication/Messages.md', [$lengtheningEntry]);
        self::assertCount(1, $oldPlaceHits, 'a file still at the old place is reported');
        self::assertSame('Skills/Agent/Communication/Messages.md', $oldPlaceHits[0]->replacementText);
        self::assertSame('Skills/Agent.Communication.Messages.md', RenameMatcher::findPathHits('Skills/Communication.Messages.md', [$lengtheningEntry])[0]->replacementText);

        $shorteningEntry = $this->createEntry(RenameEntry::KIND_SKILL_NAME, 'Agent.Communication.Messages', 'Communication.Messages');
        $shorteningHits = RenameMatcher::findPathHits('Skills/Agent/Communication/Messages.md', [$shorteningEntry]);
        self::assertCount(1, $shorteningHits, 'the longer old path wins over the shorter new one');
        self::assertSame('Skills/Communication/Messages.md', $shorteningHits[0]->replacementText);
        self::assertSame([], RenameMatcher::findPathHits('Skills/Communication/Messages.md', [$shorteningEntry]), 'already at the new place');
    }

    protected function createEntry(string $kind, string $oldName, string $newName): RenameEntry
    {
        return new RenameEntry('acme/test', '2.0.0', $kind, $oldName, $newName);
    }

    /**
     * @param RenameEntry[] $renameEntries
     */
    protected function applyCertainHits(string $content, array $renameEntries, string $relativeFilePath): string
    {
        return RenameMatcher::replaceCertainHits($content, RenameMatcher::findHitsInContent($content, $relativeFilePath, $renameEntries));
    }
}
