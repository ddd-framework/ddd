<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Libs;

use DDD\Infrastructure\Libs\Config;

/**
 * Config::getSetting(): the application's config (stage file, then base file) wins, else the package's config default;
 * never the environment. Per key, and cached per tier.
 */
class ConfigSettingResolutionTest extends ConfigStateTestCase
{
    protected const string FORMER_ENV_NAME = 'DDD_CONFIG_TEST_FORMER_TIMEOUT';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setEnvironmentVariable(self::FORMER_ENV_NAME, null);
        $this->writeConfigFile('framework/Common/HttpThing.php', ['timeoutSeconds' => 30, 'retries' => 2]);
        $this->addConfigRoot('framework', true);
    }

    public function testThePackageDefaultAppliesWhenTheApplicationLeavesTheKeyOut(): void
    {
        $this->addConfigRoot('application', false);

        self::assertSame(30, Config::getSetting('Common.HttpThing.timeoutSeconds'));
    }

    public function testASettingIsNeverReadFromTheEnvironment(): void
    {
        $this->addConfigRoot('application', false);
        $this->setEnvironmentVariable(self::FORMER_ENV_NAME, '45');
        $this->setEnvironmentVariable('COMMON_HTTP_THING_TIMEOUT_SECONDS', '46');

        $deprecations = $this->collectDeprecationsRaisedBy(function (): void {
            self::assertSame(30, Config::getSetting('Common.HttpThing.timeoutSeconds'));
        });

        self::assertSame([], $deprecations);
    }

    public function testTheApplicationsConfigWinsOverThePackageDefault(): void
    {
        $this->writeConfigFile('application/Common/HttpThing.php', ['timeoutSeconds' => 10]);
        $this->addConfigRoot('application', false);

        self::assertSame(10, Config::getSetting('Common.HttpThing.timeoutSeconds'));
    }

    public function testAnApplicationFileThatLeavesAKeyOutFallsBackPerKey(): void
    {
        $this->writeConfigFile('application/Common/HttpThing.php', ['timeoutSeconds' => 10]);
        $this->addConfigRoot('application', false);

        self::assertSame(2, Config::getSetting('Common.HttpThing.retries'));
        // Config::get() keeps the whole-file semantics: the application's file replaces the package's file
        self::assertNull(Config::get('Common.HttpThing.retries'));
    }

    public function testTheApplicationsStageFileCountsAsTheApplicationsConfig(): void
    {
        $this->writeConfigFile('application/@stages/prod/Common/HttpThing.php', ['timeoutSeconds' => 5]);
        $this->addConfigRoot('application', false);
        Config::setStage('prod');

        self::assertSame(5, Config::getSetting('Common.HttpThing.timeoutSeconds'));
        self::assertSame(5, Config::getApplicationValue('Common.HttpThing.timeoutSeconds'));
        self::assertSame(30, Config::getPackageValue('Common.HttpThing.timeoutSeconds'));
    }

    public function testANullInAStageFileTakesTheCommittedValueAway(): void
    {
        $this->writeConfigFile('application/Common/HttpThing.php', ['timeoutSeconds' => 10, 'profile' => ['id' => 7]]);
        $this->writeConfigFile('application/@stages/test/Common/HttpThing.php', ['timeoutSeconds' => null, 'profile' => null]);
        $this->addConfigRoot('application', false);
        Config::setStage('test');

        // the whole value is gone in the stage
        self::assertNull(Config::get('Common.HttpThing.profile'));
        self::assertNull(Config::getApplicationValue('Common.HttpThing.timeoutSeconds'));
        // a setting then answers the package default
        self::assertSame(30, Config::getSetting('Common.HttpThing.timeoutSeconds'));

        Config::setStage(null);
        self::assertSame(['id' => 7], Config::get('Common.HttpThing.profile'));
        self::assertSame(10, Config::getSetting('Common.HttpThing.timeoutSeconds'));
    }

    public function testTheConfigValuesAreCachedPerProcess(): void
    {
        $applicationFile = $this->writeConfigFile('application/Common/HttpThing.php', ['retries' => 3]);
        $this->addConfigRoot('application', false);

        self::assertSame(3, Config::getSetting('Common.HttpThing.retries'));
        // the file is read once per process (and tier)
        $this->writeConfigFile('application/Common/HttpThing.php', ['retries' => 9]);
        self::assertSame(3, Config::getSetting('Common.HttpThing.retries'));
        unlink($applicationFile);
    }

    public function testTheCacheOfSettingsIsKeyedByTheStage(): void
    {
        $this->writeConfigFile('application/Common/HttpThing.php', ['timeoutSeconds' => 10]);
        $this->writeConfigFile('application/@stages/prod/Common/HttpThing.php', ['timeoutSeconds' => 5]);
        $this->addConfigRoot('application', false);

        self::assertSame(10, Config::getSetting('Common.HttpThing.timeoutSeconds'));
        Config::setStage('prod');
        self::assertSame(5, Config::getSetting('Common.HttpThing.timeoutSeconds'));
        self::assertSame(5, Config::get('Common.HttpThing.timeoutSeconds'));
        Config::setStage(null);
        self::assertSame(10, Config::getSetting('Common.HttpThing.timeoutSeconds'));
        self::assertSame(10, Config::get('Common.HttpThing.timeoutSeconds'));
    }

    public function testANewConfigRootIsANewCacheKey(): void
    {
        self::assertSame(30, Config::getSetting('Common.HttpThing.timeoutSeconds'));
        $this->writeConfigFile('application/Common/HttpThing.php', ['timeoutSeconds' => 12]);
        $this->addConfigRoot('application', false);

        self::assertSame(12, Config::getSetting('Common.HttpThing.timeoutSeconds'));
    }

    public function testASettingWithoutAnyRootIsNull(): void
    {
        self::assertNull(Config::getSetting('Common.Nothing.here'));
    }
}
