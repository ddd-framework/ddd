<?php

declare(strict_types=1);

/**
 * Framework DEFAULT of the issues log and registry configuration: nothing set. A consuming application commits its
 * own `config/app/Common/Issues.php` (the whole file wins over this one). Read by
 * {@see DDD\Infrastructure\Logging\IssuesLogSettings::fromEnvironment()} and
 * {@see DDD\Infrastructure\Logging\IssuesRegistrySettings::fromEnvironment()} via `Config::get('Common.Issues')`.
 *
 * Keys are the settings' property names; a value per stage goes into a stage file. Never in here (environment only):
 * the backend's URL PLATFORM_LOGGING_QUERY_URL (platform), the secrets PLATFORM_LOGGING_QUERY_USER,
 * PLATFORM_LOGGING_QUERY_TOKEN, PLATFORM_LOGGING_ALERT_WEBHOOK_URL, PLATFORM_LOGGING_SENTRY_DSN, and the platform values
 * APP_RELEASE, PLATFORM_LOGGING_WORKSPACE.
 *
 * Example (commented):
 *
 *   return [
 *       // writing side (IssuesLogSettings)
 *       'target' => 'file',                       // file | stderr | none; unset = the application's own handlers
 *       'level' => 'warning',
 *       'captureEnabled' => true,
 *       'clientErrorLevel' => 'notice',           // uncaught 4xx; unset = not logged
 *       'headerPrefixes' => ['x-'],
 *       'maxEventBytes' => 8192,
 *       'sanitizeNumberMinDigits' => 0,          // 0 = keep digit runs (ids, ms timestamps); default 9
 *       // reading side (IssuesRegistrySettings)
 *       'queryBackend' => 'elasticsearch',        // none | loki | elasticsearch | opensearch | sentry
 *       'querySelector' => 'logstash-prod-*',
 *       'querySelectorDevelopment' => 'logstash-dev-*',
 *       'queryEnvironments' => ['prod' => 'logstash-prod-*', 'testing' => 'logstash-testing-*'],
 *       'queryTimeoutSeconds' => 10,
 *       'elasticsearchKeywordSuffix' => '.keyword',
 *       'elasticsearchLocationField' => 'lastLocationId',
 *       'elasticsearchWorkspaceField' => 'service.workspace',
 *       'alertLinkTemplate' => 'https://admin.example.com/issues/{group_hash}',
 *       'seedHours' => 24,
 *       'groupExplosionLimit' => 50,
 *       'jobStaleMinutes' => 10,
 *       'collectorSilentMinutes' => 60,
 *   ];
 */
return [];
