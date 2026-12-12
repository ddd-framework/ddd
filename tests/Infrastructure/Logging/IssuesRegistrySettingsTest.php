<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Logging;

use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Logging\IssuesRegistrySettings;
use PHPUnit\Framework\TestCase;

/**
 * The registry settings come from `Common.Issues`; the backend's URL and the secrets from `PLATFORM_LOGGING_*`, one
 * name each. Former names (ISSUES_*, ES_LOGS_*, SENTRY_DSN) are not read.
 */
class IssuesRegistrySettingsTest extends TestCase
{
    public const array VARIABLES = [
        'APP_STAGE', 'PLATFORM_LOGGING_QUERY_URL', 'PLATFORM_LOGGING_QUERY_USER', 'PLATFORM_LOGGING_QUERY_TOKEN',
        'PLATFORM_LOGGING_ALERT_WEBHOOK_URL', 'PLATFORM_LOGGING_SENTRY_DSN', 'ISSUES_QUERY_BACKEND', 'ISSUES_QUERY_URL',
        'ISSUES_QUERY_SELECTOR', 'ES_LOGS_HOST', 'ES_LOGS_PASSWORD', 'ES_LOGS_INDEX', 'SENTRY_DSN',
    ];

    /** @var array<string, mixed> */
    protected array $previousEnvironment = [];

    protected function setUp(): void
    {
        foreach (self::VARIABLES as $variable) {
            $this->previousEnvironment[$variable] = $_ENV[$variable] ?? null;
            unset($_ENV[$variable]);
            putenv($variable);
        }
    }

    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
        foreach ($this->previousEnvironment as $variable => $value) {
            if ($value === null) {
                unset($_ENV[$variable]);
            } else {
                $_ENV[$variable] = $value;
            }
        }
    }

    public function testThePlatformValueAndTheSecretsComeFromTheirPlatformLoggingNames(): void
    {
        Config::overrideSettingForTest('Common.Issues', ['queryBackend' => 'elasticsearch', 'querySelector' => 'logstash-sf-*']);
        $_ENV['PLATFORM_LOGGING_QUERY_URL'] = 'https://logger.example:9200/';
        $_ENV['PLATFORM_LOGGING_QUERY_USER'] = 'reader';
        $_ENV['PLATFORM_LOGGING_QUERY_TOKEN'] = 'pw';
        $_ENV['PLATFORM_LOGGING_ALERT_WEBHOOK_URL'] = 'https://hooks.example/alerts';
        $_ENV['PLATFORM_LOGGING_SENTRY_DSN'] = 'https://key@sentry.example/1';

        $issuesRegistrySettings = IssuesRegistrySettings::fromEnvironment();

        self::assertSame(IssuesRegistrySettings::BACKEND_ELASTICSEARCH, $issuesRegistrySettings->queryBackend);
        self::assertSame('https://logger.example:9200', $issuesRegistrySettings->queryUrl);
        self::assertSame('reader', $issuesRegistrySettings->queryUser);
        self::assertSame('pw', $issuesRegistrySettings->queryToken);
        self::assertSame('https://hooks.example/alerts', $issuesRegistrySettings->alertWebhook);
        self::assertSame('https://key@sentry.example/1', $issuesRegistrySettings->sentryDsn);
        self::assertSame('logstash-sf-*', $issuesRegistrySettings->querySelector);
        self::assertSame('.keyword', $issuesRegistrySettings->elasticsearchKeywordSuffix);
    }

    public function testFormerNamesAreNotRead(): void
    {
        $_ENV['ISSUES_QUERY_BACKEND'] = 'loki';
        $_ENV['ISSUES_QUERY_URL'] = 'http://loki:3100';
        $_ENV['ISSUES_QUERY_SELECTOR'] = '{service="app"}';
        $_ENV['ES_LOGS_HOST'] = 'logger.example';
        $_ENV['ES_LOGS_PASSWORD'] = 'pw';
        $_ENV['ES_LOGS_INDEX'] = 'logstash-sf-*';
        $_ENV['SENTRY_DSN'] = 'https://key@sentry.example/1';

        $issuesRegistrySettings = IssuesRegistrySettings::fromEnvironment();
        self::assertFalse($issuesRegistrySettings->hasQueryBackend());
        self::assertSame('', $issuesRegistrySettings->queryUrl);
        self::assertSame('', $issuesRegistrySettings->querySelector);
        self::assertNull($issuesRegistrySettings->sentryDsn);

        $elasticsearchSettings = IssuesRegistrySettings::fromEnvironmentForElasticsearch();
        self::assertSame('', $elasticsearchSettings->queryUrl);
        self::assertNull($elasticsearchSettings->queryToken);
        self::assertSame('', $elasticsearchSettings->querySelector);
    }

    public function testEnvironments(): void
    {
        $_ENV['APP_STAGE'] = 'staging';
        Config::overrideSettingForTest('Common.Issues', [
            'queryBackend' => 'loki',
            'querySelector' => '{service="app"}',
            'alertLinkTemplate' => 'https://admin/issues?environment={environment}&group={group_hash}',
        ]);

        $singleEnvironmentSettings = IssuesRegistrySettings::fromEnvironment();
        self::assertSame(['staging'], $singleEnvironmentSettings->getQueryEnvironments()->getNames());
        self::assertSame('{service="app"}', $singleEnvironmentSettings->getQueryEnvironments()->first()->selector);
        self::assertFalse($singleEnvironmentSettings->hasSeveralEnvironments());
        self::assertSame('https://admin/issues?environment=staging&group=g%2F1', $singleEnvironmentSettings->getAlertLink('g/1', 'staging'));

        Config::overrideSettingForTest('Common.Issues.queryEnvironments', ['prod' => '{workspace="prod"}', 'dev2' => '{workspace="dev2"}']);
        $severalEnvironmentsSettings = IssuesRegistrySettings::fromEnvironment();
        self::assertSame(['prod', 'dev2'], $severalEnvironmentsSettings->getQueryEnvironments()->getNames());
        self::assertSame('{workspace="dev2"}', $severalEnvironmentsSettings->getQueryEnvironments()->getByName('dev2')->selector);
        self::assertSame('{workspace="dev2"}', $severalEnvironmentsSettings->withQuerySelector('{workspace="dev2"}')->querySelector);
        self::assertSame('loki', $severalEnvironmentsSettings->withQuerySelector('x')->queryBackend);

        Config::overrideSettingForTest('Common.Issues.queryEnvironments', ['prod']);
        $this->expectException(InternalErrorException::class);
        IssuesRegistrySettings::fromEnvironment();
    }

    public function testAnEmptyCommittedSuffixIsAValue(): void
    {
        Config::overrideSettingForTest('Common.Issues', [
            'queryBackend' => 'opensearch',
            'querySelector' => 'issues-*',
            'elasticsearchKeywordSuffix' => '',
        ]);
        $_ENV['PLATFORM_LOGGING_QUERY_URL'] = 'http://opensearch:9200/';

        $issuesRegistrySettings = IssuesRegistrySettings::fromEnvironment();

        self::assertSame(IssuesRegistrySettings::BACKEND_OPENSEARCH, $issuesRegistrySettings->queryBackend);
        self::assertTrue($issuesRegistrySettings->isElasticsearch());
        self::assertSame('http://opensearch:9200', $issuesRegistrySettings->queryUrl);
        self::assertSame('issues-*', $issuesRegistrySettings->querySelector);
        self::assertSame('', $issuesRegistrySettings->elasticsearchKeywordSuffix);
        self::assertSame(IssuesRegistrySettings::BACKEND_OPENSEARCH, IssuesRegistrySettings::fromEnvironmentForElasticsearch()->queryBackend);
    }
}
