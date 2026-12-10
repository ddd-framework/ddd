<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Libs;

use DDD\Infrastructure\Libs\Config;
use InvalidArgumentException;

/**
 * Config::overrideSettingForTest() sets an application value by dot path above the stage and base files;
 * Config::resetSettingOverridesForTest() removes every such value.
 */
class ConfigSettingOverrideForTestTest extends ConfigStateTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->writeConfigFile('framework/Common/HttpThing.php', ['timeoutSeconds' => 30, 'retries' => 2]);
        $this->addConfigRoot('framework', true);
        $this->writeConfigFile('application/Common/HttpThing.php', ['timeoutSeconds' => 10, 'headers' => ['Accept' => 'json']]);
        $this->writeConfigFile('application/@stages/prod/Common/HttpThing.php', ['timeoutSeconds' => 5]);
        $this->addConfigRoot('application', false);
        Config::setStage('prod');
    }

    public function testAnOverrideWinsOverTheStageAndTheBaseFile(): void
    {
        Config::overrideSettingForTest('Common.HttpThing.timeoutSeconds', 99);

        self::assertSame(99, Config::getSetting('Common.HttpThing.timeoutSeconds'));
        self::assertSame(99, Config::getApplicationValue('Common.HttpThing.timeoutSeconds'));
        self::assertSame(99, Config::get('Common.HttpThing.timeoutSeconds'));
        self::assertSame(30, Config::getPackageValue('Common.HttpThing.timeoutSeconds'));
    }

    public function testAnOverrideIsPartOfTheValueOfAnAncestorAndGivesTheValueOfADescendant(): void
    {
        Config::overrideSettingForTest('Common.HttpThing.headers.Accept', 'xml');
        Config::overrideSettingForTest('Common.HttpThing.limits', ['perMinute' => 60]);

        self::assertSame(['timeoutSeconds' => 5, 'headers' => ['Accept' => 'xml'], 'limits' => ['perMinute' => 60]], Config::get('Common.HttpThing'));
        self::assertSame(60, Config::getSetting('Common.HttpThing.limits.perMinute'));
        self::assertNull(Config::getSetting('Common.HttpThing.limits.perHour'));
    }

    public function testANullOverrideTakesTheApplicationValueAwayAndTheSettingAnswersThePackageDefault(): void
    {
        Config::overrideSettingForTest('Common.HttpThing.timeoutSeconds', null);

        self::assertNull(Config::getApplicationValue('Common.HttpThing.timeoutSeconds'));
        self::assertSame(30, Config::getSetting('Common.HttpThing.timeoutSeconds'));
    }

    public function testTheLatestOverrideWins(): void
    {
        Config::overrideSettingForTest('Common.HttpThing.headers.Accept', 'xml');
        Config::overrideSettingForTest('Common.HttpThing.headers', ['Accept' => 'csv']);
        self::assertSame('csv', Config::getSetting('Common.HttpThing.headers.Accept'));

        Config::overrideSettingForTest('Common.HttpThing.headers.Accept', 'xml');
        self::assertSame('xml', Config::getSetting('Common.HttpThing.headers.Accept'));
    }

    public function testTheResetRemovesEveryOverride(): void
    {
        Config::overrideSettingForTest('Common.HttpThing.timeoutSeconds', 99);
        Config::overrideSettingForTest('Common.HttpThing.retries', 7);

        Config::resetSettingOverridesForTest();

        self::assertSame(5, Config::getSetting('Common.HttpThing.timeoutSeconds'));
        self::assertSame(2, Config::getSetting('Common.HttpThing.retries'));
    }

    public function testAnEmptyPathIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Config::overrideSettingForTest('', 1);
    }
}
