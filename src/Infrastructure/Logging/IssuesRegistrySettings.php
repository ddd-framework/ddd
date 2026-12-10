<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Logging;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Libs\Config;
use Throwable;

/**
 * Configuration of the issues registry, its job, the query backend and the alert. Committed in the application's
 * `config/app/Common/Issues.php` ({@see IssuesLogSettings::CONFIG_PATH}, keys = the property names, e.g. `queryBackend`,
 * `querySelector`, `queryEnvironments` as a map environment => selector). The environment carries the backend's URL
 * ({@see self::ENV_QUERY_URL}, platform) and the secrets {@see self::ENV_QUERY_USER}, {@see self::ENV_QUERY_TOKEN},
 * {@see self::ENV_ALERT_WEBHOOK}, {@see self::ENV_SENTRY_DSN}. Backend unset or `none` = no registry, no alert: the application only logs.
 */
class IssuesRegistrySettings extends ValueObject
{
    /** @var string Platform value: base URL of the log backend (scheme://host:port) */
    public const string ENV_QUERY_URL = 'PLATFORM_LOGGING_QUERY_URL';
    /** @var string Secret: user of the log backend (with the token: basic auth) */
    public const string ENV_QUERY_USER = 'PLATFORM_LOGGING_QUERY_USER';
    /** @var string Secret: password / API token of the log backend */
    public const string ENV_QUERY_TOKEN = 'PLATFORM_LOGGING_QUERY_TOKEN';
    /** @var string Secret: Slack-compatible incoming-webhook URL of the alerts */
    public const string ENV_ALERT_WEBHOOK = 'PLATFORM_LOGGING_ALERT_WEBHOOK_URL';
    /** @var string Secret: Sentry DSN of `app:issues:forward-sentry` */
    public const string ENV_SENTRY_DSN = 'PLATFORM_LOGGING_SENTRY_DSN';

    public const string BACKEND_NONE = 'none';
    public const string BACKEND_LOKI = 'loki';
    public const string BACKEND_ELASTICSEARCH = 'elasticsearch';
    public const string BACKEND_SENTRY = 'sentry';
    /** OpenSearch speaks the same _search API: the Elasticsearch backend */
    public const string BACKEND_OPENSEARCH = 'opensearch';
    public const array BACKENDS = [self::BACKEND_LOKI, self::BACKEND_ELASTICSEARCH, self::BACKEND_OPENSEARCH, self::BACKEND_SENTRY];

    /** Elasticsearch: dynamically mapped string fields (Logstash, Filebeat defaults) aggregate on their keyword sub-field */
    public const string DEFAULT_ES_KEYWORD_SUFFIX = '.keyword';
    public const string DEFAULT_ES_LOCATION_FIELD = 'lastLocationId';
    public const string DEFAULT_ES_WORKSPACE_FIELD = 'workspace';

    /** The link placeholder of the alert template */
    public const string LINK_GROUP_HASH_PLACEHOLDER = '{group_hash}';
    public const string LINK_ENVIRONMENT_PLACEHOLDER = '{environment}';

    /** Name of the single environment when neither `queryEnvironments` nor APP_STAGE / APP_ENV is set */
    public const string FALLBACK_ENVIRONMENT_NAME = 'unknown';

    public function __construct(
        /** @var string none | loki | elasticsearch | sentry */
        public readonly string $queryBackend = self::BACKEND_NONE,
        /** @var string Base URL of the backend (Loki: http://loki:3100) */
        public readonly string $queryUrl = '',
        public readonly ?string $queryUser = null,
        /** @var string|null Password / API token (with a user: basic auth, without: bearer) */
        public readonly ?string $queryToken = null,
        /** @var string Loki stream selector / ES index pattern / Sentry org+project */
        public readonly string $querySelector = '',
        /** @var string|null Loki tenant (X-Scope-OrgID) */
        public readonly ?string $queryTenant = null,
        public readonly int $queryTimeoutSeconds = 10,
        /** @var string|null Slack-compatible incoming-webhook URL; null = no alert */
        public readonly ?string $alertWebhook = null,
        /** @var string|null Link in the alert; {group_hash} is replaced */
        public readonly ?string $alertLinkTemplate = null,
        /** @var int Discovery window: the collector's maximum buffer age */
        public readonly int $discoveryWindowMinutes = 120,
        /** @var int Seed mode after the first run: groups are registered without alerts */
        public readonly int $seedHours = 24,
        /** @var int New groups per hour above which they stop alerting one by one (one explosion alert instead) */
        public readonly int $groupExplosionLimit = 50,
        /** @var int The job counts as stalled after this long without a successful run */
        public readonly int $jobStaleMinutes = 10,
        /** @var int The collector counts as silent after this long without any new event */
        public readonly int $collectorSilentMinutes = 60,
        /** @var string Elasticsearch: index pattern of the development logs (`--logstashEnv=DEVELOPMENT`) */
        public readonly string $querySelectorDevelopment = '',
        /** @var bool Verify the backend's TLS certificate */
        public readonly bool $queryTlsVerify = true,
        /** @var string Elasticsearch: suffix of the aggregatable sub-field of a string field ('' = mapped as keyword) */
        public readonly string $elasticsearchKeywordSuffix = self::DEFAULT_ES_KEYWORD_SUFFIX,
        /** @var string Elasticsearch: numeric field counted as "affected locations" */
        public readonly string $elasticsearchLocationField = self::DEFAULT_ES_LOCATION_FIELD,
        /** @var string Elasticsearch: string field of the dev workspace (`--workspace`) */
        public readonly string $elasticsearchWorkspaceField = self::DEFAULT_ES_WORKSPACE_FIELD,
        /** @var string|null Sentry DSN of `app:issues:forward-sentry` */
        public readonly ?string $sentryDsn = null,
        /** @var IssuesQueryEnvironments|null The watched environments; null = one, {@see self::$defaultEnvironment} */
        public readonly ?IssuesQueryEnvironments $queryEnvironments = null,
        /** @var string Name of the single environment (APP_STAGE, else APP_ENV — as `service.environment` of the lines) */
        public readonly string $defaultEnvironment = self::FALLBACK_ENVIRONMENT_NAME,
    ) {
        parent::__construct();
    }

    public static function fromEnvironment(): static
    {
        $queryBackend = strtolower(static::stringSetting('queryBackend') ?? self::BACKEND_NONE);
        return static::fromEnvironmentForBackend(in_array($queryBackend, self::BACKENDS, true) ? $queryBackend : self::BACKEND_NONE);
    }

    /**
     * The settings with the Elasticsearch backend, whatever `queryBackend` says (OpenSearch stays OpenSearch) — for
     * the `app:runtime-errors:*` commands, which read Elasticsearch also where the registry job is off.
     */
    public static function fromEnvironmentForElasticsearch(): static
    {
        $queryBackend = strtolower(static::stringSetting('queryBackend') ?? '');
        return static::fromEnvironmentForBackend(
            $queryBackend === self::BACKEND_OPENSEARCH ? self::BACKEND_OPENSEARCH : self::BACKEND_ELASTICSEARCH
        );
    }

    /**
     * Settings: the committed value ({@see IssuesLogSettings::CONFIG_PATH}), else the default. The platform value
     * (URL) and the secrets (user, token, webhook, DSN): the environment only, one name each.
     */
    protected static function fromEnvironmentForBackend(string $queryBackend): static
    {
        // an explicitly empty suffix is a value (the fields are mapped as keyword)
        $committedKeywordSuffix = static::readCommittedSettings()['elasticsearchKeywordSuffix'] ?? null;
        return new static(
            queryBackend: $queryBackend,
            queryUrl: rtrim(self::readEnv(self::ENV_QUERY_URL) ?? '', '/'),
            queryUser: self::readEnv(self::ENV_QUERY_USER),
            queryToken: self::readEnv(self::ENV_QUERY_TOKEN),
            querySelector: static::stringSetting('querySelector') ?? '',
            queryTenant: static::stringSetting('queryTenant'),
            queryTimeoutSeconds: (int)(static::stringSetting('queryTimeoutSeconds') ?? 10),
            alertWebhook: self::readEnv(self::ENV_ALERT_WEBHOOK),
            alertLinkTemplate: static::stringSetting('alertLinkTemplate'),
            discoveryWindowMinutes: (int)(static::stringSetting('discoveryWindowMinutes') ?? 120),
            seedHours: (int)(static::stringSetting('seedHours') ?? 24),
            groupExplosionLimit: (int)(static::stringSetting('groupExplosionLimit') ?? 50),
            jobStaleMinutes: (int)(static::stringSetting('jobStaleMinutes') ?? 10),
            collectorSilentMinutes: (int)(static::stringSetting('collectorSilentMinutes') ?? 60),
            querySelectorDevelopment: static::stringSetting('querySelectorDevelopment') ?? '',
            queryTlsVerify: !in_array(strtolower(static::stringSetting('queryTlsVerify') ?? 'true'), ['0', 'false', 'no', 'off'], true),
            elasticsearchKeywordSuffix: is_string($committedKeywordSuffix) ? $committedKeywordSuffix : self::DEFAULT_ES_KEYWORD_SUFFIX,
            elasticsearchLocationField: static::stringSetting('elasticsearchLocationField') ?? self::DEFAULT_ES_LOCATION_FIELD,
            elasticsearchWorkspaceField: static::stringSetting('elasticsearchWorkspaceField') ?? self::DEFAULT_ES_WORKSPACE_FIELD,
            sentryDsn: self::readEnv(self::ENV_SENTRY_DSN),
            queryEnvironments: static::readQueryEnvironments(),
            defaultEnvironment: self::readEnv('APP_STAGE') ?? self::readEnv('APP_ENV') ?? self::FALLBACK_ENVIRONMENT_NAME,
        );
    }

    /** The committed map `queryEnvironments` (environment => selector), else null */
    protected static function readQueryEnvironments(): ?IssuesQueryEnvironments
    {
        $queryEnvironments = static::readCommittedSettings()['queryEnvironments'] ?? null;
        return is_array($queryEnvironments) && $queryEnvironments !== []
            ? IssuesQueryEnvironments::fromSelectorsByEnvironmentName($queryEnvironments)
            : null;
    }

    /**
     * The committed configuration of the issues log and registry; empty when the application has none. The method a
     * test overrides.
     *
     * @return array<string, mixed>
     */
    protected static function readCommittedSettings(): array
    {
        try {
            $committedSettings = Config::get(IssuesLogSettings::CONFIG_PATH);
        } catch (Throwable) {
            return [];
        }
        return is_array($committedSettings) ? $committedSettings : [];
    }

    /** The committed value of a key as a string (a string, number or bool); null when not set, empty or a list */
    protected static function stringSetting(string $configKey): ?string
    {
        $value = static::readCommittedSettings()[$configKey] ?? null;
        if ($value === null || $value === '' || is_array($value)) {
            return null;
        }
        return is_bool($value) ? ($value ? 'true' : 'false') : (string)$value;
    }

    public function isElasticsearch(): bool
    {
        return in_array($this->queryBackend, [self::BACKEND_ELASTICSEARCH, self::BACKEND_OPENSEARCH], true);
    }

    public function hasQueryBackend(): bool
    {
        return $this->queryBackend !== self::BACKEND_NONE;
    }

    /** The alert link; `{group_hash}` and `{environment}` are replaced */
    public function getAlertLink(string $groupHash, ?string $environment = null): ?string
    {
        return $this->alertLinkTemplate !== null
            ? str_replace(
                [self::LINK_GROUP_HASH_PLACEHOLDER, self::LINK_ENVIRONMENT_PLACEHOLDER],
                [rawurlencode($groupHash), rawurlencode((string)$environment)],
                $this->alertLinkTemplate
            )
            : null;
    }

    /**
     * The environments the registry watches: `queryEnvironments`, else one — {@see self::$defaultEnvironment} with
     * `querySelector`.
     */
    public function getQueryEnvironments(): IssuesQueryEnvironments
    {
        if ($this->queryEnvironments !== null && $this->queryEnvironments->count() > 0) {
            return $this->queryEnvironments;
        }
        $issuesQueryEnvironments = new IssuesQueryEnvironments();
        $issuesQueryEnvironment = new IssuesQueryEnvironment($this->defaultEnvironment, $this->querySelector);
        $issuesQueryEnvironments->add($issuesQueryEnvironment);
        return $issuesQueryEnvironments;
    }

    /** Whether several environments are configured (`queryEnvironments`) */
    public function hasSeveralEnvironments(): bool
    {
        return $this->getQueryEnvironments()->count() > 1;
    }

    /** The same settings for one environment's selector (the backend of that environment) */
    public function withQuerySelector(string $querySelector): static
    {
        $constructorArguments = [];
        foreach ((new \ReflectionMethod(static::class, '__construct'))->getParameters() as $constructorParameter) {
            $constructorArguments[$constructorParameter->getName()] = $this->{$constructorParameter->getName()};
        }
        $constructorArguments['querySelector'] = $querySelector;
        return new static(...$constructorArguments);
    }

    /** The variable from .env (Config) or the process environment */
    protected static function readEnv(string $name): ?string
    {
        $value = Config::getEnv($name);
        if ($value === null || $value === '') {
            $value = $_SERVER[$name] ?? getenv($name);
        }
        if ($value === false || $value === null || $value === '') {
            return null;
        }
        return is_bool($value) ? ($value ? 'true' : 'false') : (string)$value;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)spl_object_id($this));
    }
}
