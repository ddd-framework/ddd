<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Libs;

use DDD\Infrastructure\Libs\Config;
use InvalidArgumentException;

/**
 * The stage layer: `<root>/@stages/<APP_STAGE>/<same path>.php` is merged key by key (recursively) over the file that
 * won at that path; stage files of roots at or above that file's root apply, lowest first.
 */
class ConfigStageLayerTest extends ConfigStateTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->setEnvironmentVariable(Config::STAGE_ENV_NAME, null);
        Config::resetStage();
    }

    public function testAStageFileIsMergedKeyByKeyAndRecursivelyOverTheBaseFile(): void
    {
        $this->writeConfigFile('application/Common/Thing.php', [
            'level' => 'info',
            'limits' => ['minute' => 10, 'hour' => 100, 'nested' => ['a' => 1, 'b' => 2]],
            'prefixes' => ['x-', 'y-'],
            'untouched' => true,
        ]);
        $this->writeConfigFile('application/@stages/prod/Common/Thing.php', [
            'level' => 'warning',
            'limits' => ['hour' => 50, 'nested' => ['b' => 3, 'c' => 4]],
            'prefixes' => ['z-'],
            'added' => 'only-in-prod',
        ]);
        $this->addConfigRoot('application', false);
        Config::setStage('prod');

        self::assertSame([
            'level' => 'warning',
            'limits' => ['minute' => 10, 'hour' => 50, 'nested' => ['a' => 1, 'b' => 3, 'c' => 4]],
            'prefixes' => ['z-'],
            'untouched' => true,
            'added' => 'only-in-prod',
        ], Config::get('Common.Thing'));
        self::assertSame(10, Config::get('Common.Thing.limits.minute'), 'a key the stage file leaves out keeps its base value');
    }

    public function testTheStageNameComesFromAppStage(): void
    {
        $this->writeConfigFile('application/Common/Thing.php', ['level' => 'info']);
        $this->writeConfigFile('application/@stages/staging/Common/Thing.php', ['level' => 'debug']);
        $this->addConfigRoot('application', false);
        $this->setEnvironmentVariable(Config::STAGE_ENV_NAME, 'staging');
        Config::resetStage();

        self::assertSame('staging', Config::getStage());
        self::assertSame('debug', Config::get('Common.Thing.level'));
    }

    public function testAMissingStageDirectoryLeavesTheBaseValues(): void
    {
        $this->writeConfigFile('application/Common/Thing.php', ['level' => 'info']);
        $this->addConfigRoot('application', false);
        Config::setStage('qa');

        self::assertSame('qa', Config::getStage());
        self::assertSame('info', Config::get('Common.Thing.level'));
        self::assertSame('info', Config::getSetting('Common.Thing.level'));
    }

    public function testWithoutAStageNoStageFileIsRead(): void
    {
        $this->writeConfigFile('application/Common/Thing.php', ['level' => 'info']);
        $this->writeConfigFile('application/@stages/prod/Common/Thing.php', ['level' => 'warning']);
        $this->addConfigRoot('application', false);

        self::assertNull(Config::getStage());
        self::assertSame('info', Config::get('Common.Thing.level'));
    }

    public function testAStageFileWithoutABaseFileIsMergedOverNothing(): void
    {
        $this->writeConfigFile('application/@stages/prod/Common/OnlyInProd.php', ['enabled' => true]);
        $this->addConfigRoot('application', false);
        Config::setStage('prod');

        self::assertTrue(Config::get('Common.OnlyInProd.enabled'));
    }

    /** @return array<string, array{string, bool}> */
    public static function stageNames(): array
    {
        return [
            'plain' => ['prod', true],
            'with digits, dash and underscore' => ['dev-workspace_2', true],
            'upper case' => ['Staging', true],
            'traversal' => ['../prod', false],
            'two dots' => ['..', false],
            'slash' => ['prod/x', false],
            'backslash' => ['prod\\x', false],
            'leading dot' => ['.prod', false],
            'leading dash' => ['-prod', false],
            'space' => ['pro d', false],
            'null byte' => ["prod\0", false],
            'empty' => ['', false],
            'too long' => [str_repeat('a', 65), false],
            'at the limit' => [str_repeat('a', 64), true],
        ];
    }

    /** @dataProvider stageNames */
    public function testOnlyASafePathSegmentIsAStageName(string $stageName, bool $isValid): void
    {
        self::assertSame($isValid, Config::isValidStageName($stageName));
    }

    public function testSettingAnInvalidStageThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Config::setStage('../../etc');
    }

    public function testAnInvalidAppStageSwitchesTheStageLayerOffInsteadOfFailing(): void
    {
        $this->writeConfigFile('application/Common/Thing.php', ['level' => 'info']);
        $this->writeConfigFile('application/@stages/prod/Common/Thing.php', ['level' => 'warning']);
        $this->addConfigRoot('application', false);
        $this->setEnvironmentVariable(Config::STAGE_ENV_NAME, '../prod');
        Config::resetStage();

        $errorLogBefore = ini_get('error_log');
        $errorLogFile = $this->temporaryDirectory . '/error.log';
        ini_set('error_log', $errorLogFile);
        try {
            self::assertNull(Config::getStage());
            self::assertNull(Config::getStage());
        } finally {
            ini_set('error_log', (string)$errorLogBefore);
        }

        self::assertSame('info', Config::get('Common.Thing.level'));
        $errorLog = (string)file_get_contents($errorLogFile);
        self::assertSame(1, substr_count($errorLog, 'no valid stage name'), 'reported once per process');
    }

    public function testAModuleStageFileAppliesOverTheModuleFileAndTheApplicationsStageFileOverBoth(): void
    {
        $this->writeConfigFile('module/AI/Agent.php', ['model' => 'small', 'timeoutSeconds' => 30, 'retries' => 1]);
        $this->writeConfigFile('module/@stages/prod/AI/Agent.php', ['model' => 'large', 'timeoutSeconds' => 60]);
        $this->writeConfigFile('application/@stages/prod/AI/Agent.php', ['timeoutSeconds' => 90]);
        $this->addConfigRoot('module', true);
        $this->addConfigRoot('application', false);
        Config::setStage('prod');

        self::assertSame(['model' => 'large', 'timeoutSeconds' => 90, 'retries' => 1], Config::get('AI.Agent'));
        // as settings: the application's stage value is explicit, the module's values are package defaults
        self::assertSame(90, Config::getSetting('AI.Agent.timeoutSeconds'));
        self::assertSame('large', Config::getSetting('AI.Agent.model'));
        self::assertSame('large', Config::getPackageValue('AI.Agent.model'));
        self::assertNull(Config::getApplicationValue('AI.Agent.model'));
    }

    public function testAnApplicationFileReplacesTheModuleFileAndItsStageFile(): void
    {
        $this->writeConfigFile('module/AI/Agent.php', ['model' => 'small', 'retries' => 1]);
        $this->writeConfigFile('module/@stages/prod/AI/Agent.php', ['model' => 'large']);
        $this->writeConfigFile('application/AI/Agent.php', ['model' => 'medium']);
        $this->writeConfigFile('application/@stages/prod/AI/Agent.php', ['retries' => 5]);
        $this->addConfigRoot('module', true);
        $this->addConfigRoot('application', false);
        Config::setStage('prod');

        // the application's file won, so only the application's stage file is merged over it
        self::assertSame(['model' => 'medium', 'retries' => 5], Config::get('AI.Agent'));
    }

    public function testAStageFileOfAFolderEntryIsMergedOverThatEntry(): void
    {
        $this->writeConfigFile('module/AI/Skills/Topic.php', ['title' => 'Topic', 'enabled' => true]);
        $this->writeConfigFile('module/@stages/dev/AI/Skills/Topic.php', ['enabled' => false]);
        $this->addConfigRoot('module', true);
        Config::setStage('dev');

        self::assertSame(['title' => 'Topic', 'enabled' => false], Config::get('AI.Skills.Topic'));
    }

    public function testTheStageRootsAreNotListedAsConfigRoots(): void
    {
        $this->writeConfigFile('application/@stages/prod/Common/Thing.php', ['level' => 'warning']);
        $applicationRoot = $this->addConfigRoot('application', false);
        Config::setStage('prod');

        self::assertSame([$applicationRoot], Config::getConfigRootDirectories());
    }

    public function testListsAreReplacedAndMapsMergedByMergeConfigValuesKeyByKey(): void
    {
        self::assertSame(['a' => ['x' => 1, 'y' => 3], 'l' => [9]], Config::mergeConfigValuesKeyByKey(
            ['a' => ['x' => 1, 'y' => 2], 'l' => [1, 2, 3]],
            ['a' => ['y' => 3], 'l' => [9]]
        ));
        self::assertSame(['l' => []], Config::mergeConfigValuesKeyByKey(['l' => [1, 2]], ['l' => []]));
        self::assertSame('text', Config::mergeConfigValuesKeyByKey(['a' => 1], 'text'));
    }
}
