<?php

declare(strict_types=1);

/**
 * Framework DEFAULT of the issues log and registry configuration: nothing set. A consuming application commits its
 * own `config/app/Common/Issues.php` (the whole file wins over this one). Read by
 * {@see DDD\Infrastructure\Logging\IssuesLogSettings::fromEnvironment()} and
 * {@see DDD\Infrastructure\Logging\IssuesRegistrySettings::fromEnvironment()} via `Config::get('Common.Issues')`.
 *
 * Keys are the settings' property names. An environment variable (ISSUES_*, ES_LOGS_*) overrides the committed value —
 * for what differs per host (URLs, users). Secrets are environment only and are NOT read from here: ISSUES_QUERY_TOKEN
 * (or ES_LOGS_PASSWORD), ISSUES_ALERT_WEBHOOK, ISSUES_SENTRY_DSN (or SENTRY_DSN).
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
