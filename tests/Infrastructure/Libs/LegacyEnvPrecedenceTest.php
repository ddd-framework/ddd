<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Libs;

use DDD\Domain\Common\Entities\Workers\WorkersSettings;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Logging\IssuesLogSettings;
use DDD\Infrastructure\Logging\IssuesRegistrySettings;
use DDD\Infrastructure\ObjectStorage\ObjectStorageSettings;
use DDD\Infrastructure\Services\DDDService;
use ReflectionMethod;
use ReflectionProperty;

/**
 * The readers whose env variable won over the committed config before 3.60.0 keep that order within the 3.x line
 * (Config::getSettingPreferringLegacyEnv()): the env variable wins and is reported as deprecated, the committed value
 * applies when the env leaves the key out. A setting that was env-only before follows Config::getSetting(): config
 * first.
 */
class LegacyEnvPrecedenceTest extends ConfigStateTestCase
{
    protected const array LEGACY_ENV_NAMES = [
        'ISSUES_LOG_LEVEL', 'ISSUES_QUERY_BACKEND', 'ISSUES_QUERY_SELECTOR', 'ES_LOGS_INDEX', 'ES_LOGS_INDEX_DEV',
        'ISSUES_QUERY_SELECTOR_DEVELOPMENT', 'ISSUES_ES_KEYWORD_SUFFIX', 'ISSUES_QUERY_ENVIRONMENTS', 'ISSUES_SEED_HOURS',
        'WORKERS_FLUSH_SECONDS', 'OBJECT_STORAGE_EXPORTS_PREFIX', 'OBJECT_STORAGE_EXPORTS_DRIVER',
        DDDService::MEMORY_RELEASE_STEP_PERCENT_ENV_NAME, 'HTTP_CLIENT_HTTP_TIMEOUT',
    ];

    protected ?float $memoryReleaseStepBefore = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::LEGACY_ENV_NAMES as $legacyEnvName) {
            $this->setEnvironmentVariable($legacyEnvName, null);
            putenv($legacyEnvName);
            unset($_SERVER[$legacyEnvName]);
        }
        $this->memoryReleaseStepBefore = $this->getMemoryReleaseStepProperty()->getValue();
        $this->getMemoryReleaseStepProperty()->setValue(null, null);
    }

    protected function tearDown(): void
    {
        $this->getMemoryReleaseStepProperty()->setValue(null, $this->memoryReleaseStepBefore);
        parent::tearDown();
    }

    public function testTheIssuesLogEnvVariableWinsOverTheCommittedValueAndIsReported(): void
    {
        $this->writeConfigFile('application/Common/Issues.php', ['level' => 'error']);
        $this->addConfigRoot('application', false);
        self::assertSame('error', IssuesLogSettings::fromEnvironment()->level, 'without env the committed value applies');

        $this->setEnvironmentVariable('ISSUES_LOG_LEVEL', 'critical');
        $deprecations = $this->collectDeprecationsRaisedBy(function (): void {
            self::assertSame('critical', IssuesLogSettings::fromEnvironment()->level);
        });

        $this->assertDeprecationNames($deprecations, 'ISSUES_LOG_LEVEL', 'Common.Issues.level');
    }

    public function testTheIssuesRegistryEnvVariablesWinOverTheCommittedValuesAndAreReported(): void
    {
        $this->writeConfigFile('application/Common/Issues.php', [
            'queryBackend' => 'elasticsearch',
            'querySelector' => 'logstash-committed-*',
            'querySelectorDevelopment' => 'logstash-committed-dev-*',
            'elasticsearchKeywordSuffix' => '.keyword',
            'queryEnvironments' => ['prod' => 'logstash-committed-*'],
            'seedHours' => 6,
        ]);
        $this->addConfigRoot('application', false);
        $committedSettings = IssuesRegistrySettings::fromEnvironment();
        self::assertSame('logstash-committed-*', $committedSettings->querySelector);
        self::assertSame(6, $committedSettings->seedHours);

        // the host overrides the index per host through the ES_LOGS_* alias, the suffix with an empty value
        $this->setEnvironmentVariable('ES_LOGS_INDEX', 'logstash-host-*');
        $this->setEnvironmentVariable('ES_LOGS_INDEX_DEV', 'logstash-host-dev-*');
        $this->setEnvironmentVariable('ISSUES_ES_KEYWORD_SUFFIX', '');
        $this->setEnvironmentVariable('ISSUES_QUERY_ENVIRONMENTS', '{"prod": "logstash-a-*", "testing": "logstash-b-*"}');
        $this->setEnvironmentVariable('ISSUES_SEED_HOURS', '12');
        $deprecations = $this->collectDeprecationsRaisedBy(function (): void {
            $hostSettings = IssuesRegistrySettings::fromEnvironment();
            self::assertSame('logstash-host-*', $hostSettings->querySelector);
            self::assertSame('logstash-host-dev-*', $hostSettings->querySelectorDevelopment);
            self::assertSame('', $hostSettings->elasticsearchKeywordSuffix, 'an empty env suffix is a value');
            self::assertSame(['prod', 'testing'], $hostSettings->getQueryEnvironments()->getNames());
            self::assertSame(12, $hostSettings->seedHours);
        });

        $this->assertDeprecationNames($deprecations, 'ES_LOGS_INDEX', 'Common.Issues.querySelector');
        $this->assertDeprecationNames($deprecations, 'ES_LOGS_INDEX_DEV', 'Common.Issues.querySelectorDevelopment');
        $this->assertDeprecationNames($deprecations, 'ISSUES_ES_KEYWORD_SUFFIX', 'Common.Issues.elasticsearchKeywordSuffix');
        $this->assertDeprecationNames($deprecations, 'ISSUES_QUERY_ENVIRONMENTS', 'Common.Issues.queryEnvironments');
        $this->assertDeprecationNames($deprecations, 'ISSUES_SEED_HOURS', 'Common.Issues.seedHours');

        // the ISSUES_* variable wins over its ES_LOGS_* alias, as before
        $this->setEnvironmentVariable('ISSUES_QUERY_SELECTOR', 'logstash-issues-*');
        self::assertSame('logstash-issues-*', IssuesRegistrySettings::fromEnvironment()->querySelector);
    }

    public function testTheWorkersEnvVariableWinsOverTheCommittedValueAndIsReported(): void
    {
        $this->writeConfigFile('application/Common/Workers.php', ['flushSeconds' => 30]);
        $this->addConfigRoot('application', false);
        self::assertSame(30, WorkersSettings::fromEnvironment()->flushSeconds);

        $this->setEnvironmentVariable('WORKERS_FLUSH_SECONDS', '5');
        $deprecations = $this->collectDeprecationsRaisedBy(function (): void {
            self::assertSame(5, WorkersSettings::fromEnvironment()->flushSeconds);
        });

        $this->assertDeprecationNames($deprecations, 'WORKERS_FLUSH_SECONDS', 'Common.Workers.flushSeconds');
    }

    public function testTheObjectStoragePrefixPerWorkspaceWinsOverTheCommittedPrefixAndIsReported(): void
    {
        $this->writeConfigFile('application/Common/ObjectStorage.php', [
            'stores' => ['exports' => ['driver' => 'filesystem', 'path' => '/tmp/exports', 'prefix' => 'committed']],
        ]);
        $this->addConfigRoot('application', false);
        self::assertSame('committed/', ObjectStorageSettings::fromEnvironment('exports')->prefix);

        $this->setEnvironmentVariable('OBJECT_STORAGE_EXPORTS_PREFIX', 'workspace-a');
        $deprecations = $this->collectDeprecationsRaisedBy(function (): void {
            $objectStorageSettings = ObjectStorageSettings::fromEnvironment('exports');
            self::assertSame('workspace-a/', $objectStorageSettings->prefix);
            self::assertSame('filesystem', $objectStorageSettings->driver, 'a key the env leaves out stays committed');
        });

        $this->assertDeprecationNames($deprecations, 'OBJECT_STORAGE_EXPORTS_PREFIX', 'Common.ObjectStorage.stores.exports.prefix');
        self::assertCount(1, $deprecations, 'only the env variable that was read is reported');
    }

    public function testTheMemoryReleaseStepEnvVariableWinsOverTheCommittedValueAndIsReported(): void
    {
        $this->writeConfigFile('application/Base/Repo.php', ['database' => ['memoryReleaseStepPercentOfLimit' => 25]]);
        $this->addConfigRoot('application', false);
        self::assertSame(25.0, $this->readMemoryReleaseStepPercentOfLimit());

        $this->getMemoryReleaseStepProperty()->setValue(null, null);
        $this->setEnvironmentVariable(DDDService::MEMORY_RELEASE_STEP_PERCENT_ENV_NAME, '15');
        $deprecations = $this->collectDeprecationsRaisedBy(function (): void {
            self::assertSame(15.0, $this->readMemoryReleaseStepPercentOfLimit());
        });

        $this->assertDeprecationNames(
            $deprecations,
            DDDService::MEMORY_RELEASE_STEP_PERCENT_ENV_NAME,
            DDDService::MEMORY_RELEASE_STEP_PERCENT_CONFIG_KEY
        );
    }

    public function testASettingThatWasEnvOnlyBeforeStillFollowsTheConfigFirst(): void
    {
        $this->writeConfigFile('application/Common/HttpClient.php', ['timeoutSeconds' => 12]);
        $this->addConfigRoot('application', false);
        $this->setEnvironmentVariable('HTTP_CLIENT_HTTP_TIMEOUT', '99');

        $deprecations = $this->collectDeprecationsRaisedBy(function (): void {
            self::assertSame(12, Config::getSetting('Common.HttpClient.timeoutSeconds', 'HTTP_CLIENT_HTTP_TIMEOUT'));
        });

        self::assertSame([], $deprecations, 'the env variable is not read while the config sets the key');
    }

    /** @param string[] $deprecations */
    protected function assertDeprecationNames(array $deprecations, string $legacyEnvName, string $configPath): void
    {
        foreach ($deprecations as $deprecation) {
            if (str_contains($deprecation, ' ' . $legacyEnvName . '.') && str_contains($deprecation, '"' . $configPath . '"')) {
                self::assertStringContainsString('next major', $deprecation);
                return;
            }
        }
        self::fail("No deprecation names {$legacyEnvName} and {$configPath}: " . implode(' | ', $deprecations));
    }

    protected function readMemoryReleaseStepPercentOfLimit(): float
    {
        return (new ReflectionMethod(DDDService::class, 'getMemoryReleaseStepPercentOfLimit'))
            ->invoke(DDDService::instance());
    }

    protected function getMemoryReleaseStepProperty(): ReflectionProperty
    {
        return new ReflectionProperty(DDDService::class, 'memoryReleaseStepPercentOfLimit');
    }
}
