<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Libs;

use DDD\Infrastructure\Libs\Config;

/**
 * Config::getSetting(): the application's config (stage file, then base file) wins, else the legacy env variable
 * (reported once per process as deprecated), else the package's config default. Per key, and cached per tier.
 */
class ConfigSettingResolutionTest extends ConfigStateTestCase
{
    protected const string LEGACY_ENV_NAME = 'DDD_CONFIG_TEST_LEGACY_TIMEOUT';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setEnvironmentVariable(self::LEGACY_ENV_NAME, null);
        $this->writeConfigFile('framework/Common/HttpThing.php', ['timeoutSeconds' => 30, 'retries' => 2]);
        $this->addConfigRoot('framework', true);
    }

    public function testThePackageDefaultAppliesWhenNeitherTheApplicationNorTheEnvSetsTheKey(): void
    {
        $this->addConfigRoot('application', false);

        self::assertSame(30, Config::getSetting('Common.HttpThing.timeoutSeconds', self::LEGACY_ENV_NAME));
    }

    public function testALegacyEnvValueWinsOverThePackageDefaultAndIsReported(): void
    {
        $this->addConfigRoot('application', false);
        $this->setEnvironmentVariable(self::LEGACY_ENV_NAME, '45');

        $deprecations = $this->collectDeprecationsRaisedBy(function (): void {
            self::assertSame(45, Config::getSetting('Common.HttpThing.timeoutSeconds', self::LEGACY_ENV_NAME));
        });

        self::assertCount(1, $deprecations);
        self::assertStringContainsString('Common.HttpThing.timeoutSeconds', $deprecations[0]);
        self::assertStringContainsString(self::LEGACY_ENV_NAME, $deprecations[0]);
        self::assertStringContainsString('next major', $deprecations[0]);
    }

    public function testTheApplicationsConfigWinsOverTheLegacyEnvValueWithoutAReport(): void
    {
        $this->writeConfigFile('application/Common/HttpThing.php', ['timeoutSeconds' => 10]);
        $this->addConfigRoot('application', false);
        $this->setEnvironmentVariable(self::LEGACY_ENV_NAME, '45');

        $deprecations = $this->collectDeprecationsRaisedBy(function (): void {
            self::assertSame(10, Config::getSetting('Common.HttpThing.timeoutSeconds', self::LEGACY_ENV_NAME));
        });

        self::assertSame([], $deprecations);
    }

    public function testAnApplicationFileThatLeavesAKeyOutFallsBackPerKey(): void
    {
        $this->writeConfigFile('application/Common/HttpThing.php', ['timeoutSeconds' => 10]);
        $this->addConfigRoot('application', false);

        self::assertSame(2, Config::getSetting('Common.HttpThing.retries', 'DDD_CONFIG_TEST_UNSET_RETRIES'));
        // Config::get() keeps the whole-file semantics: the application's file replaces the package's file
        self::assertNull(Config::get('Common.HttpThing.retries'));
    }

    public function testTheApplicationsStageFileCountsAsTheApplicationsConfig(): void
    {
        $this->writeConfigFile('application/@stages/prod/Common/HttpThing.php', ['timeoutSeconds' => 5]);
        $this->addConfigRoot('application', false);
        $this->setEnvironmentVariable(self::LEGACY_ENV_NAME, '45');
        Config::setStage('prod');

        self::assertSame(5, Config::getSetting('Common.HttpThing.timeoutSeconds', self::LEGACY_ENV_NAME));
        self::assertSame(5, Config::getApplicationValue('Common.HttpThing.timeoutSeconds'));
        self::assertSame(30, Config::getPackageValue('Common.HttpThing.timeoutSeconds'));
    }

    public function testAnEmptyLegacyEnvValueCountsAsNotSet(): void
    {
        $this->setEnvironmentVariable(self::LEGACY_ENV_NAME, '');

        self::assertSame(30, Config::getSetting('Common.HttpThing.timeoutSeconds', self::LEGACY_ENV_NAME));
    }

    public function testTheDeprecationIsReportedOncePerEnvVariableAndProcess(): void
    {
        $this->setEnvironmentVariable(self::LEGACY_ENV_NAME, '45');
        $this->setEnvironmentVariable('DDD_CONFIG_TEST_LEGACY_RETRIES', '7');

        $deprecations = $this->collectDeprecationsRaisedBy(function (): void {
            Config::getSetting('Common.HttpThing.timeoutSeconds', self::LEGACY_ENV_NAME);
            Config::getSetting('Common.HttpThing.timeoutSeconds', self::LEGACY_ENV_NAME);
            Config::getSetting('Common.HttpThing.retries', 'DDD_CONFIG_TEST_LEGACY_RETRIES');
            Config::getSetting('Common.HttpThing.retries', 'DDD_CONFIG_TEST_LEGACY_RETRIES');
        });

        self::assertCount(2, $deprecations);
    }

    public function testTheLegacyEnvValueIsReadLiveWhileTheConfigValuesAreCached(): void
    {
        $applicationFile = $this->writeConfigFile('application/Common/HttpThing.php', ['retries' => 3]);
        $this->addConfigRoot('application', false);

        self::assertSame(3, Config::getSetting('Common.HttpThing.retries'));
        // the file is read once per process (and tier)
        $this->writeConfigFile('application/Common/HttpThing.php', ['retries' => 9]);
        self::assertSame(3, Config::getSetting('Common.HttpThing.retries'));
        unlink($applicationFile);

        // the env variable is no cached value: a change applies at once
        $this->setEnvironmentVariable(self::LEGACY_ENV_NAME, '45');
        self::assertSame(45, Config::getSetting('Common.HttpThing.timeoutSeconds', self::LEGACY_ENV_NAME));
        $this->setEnvironmentVariable(self::LEGACY_ENV_NAME, '46');
        self::assertSame(46, Config::getSetting('Common.HttpThing.timeoutSeconds', self::LEGACY_ENV_NAME));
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

    public function testASettingWithoutAnyRootAndEnvIsNull(): void
    {
        self::assertNull(Config::getSetting('Common.Nothing.here', 'DDD_CONFIG_TEST_UNSET_NOTHING'));
    }
}
