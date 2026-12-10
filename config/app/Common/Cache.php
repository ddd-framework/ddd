<?php

declare(strict_types=1);

/**
 * Framework DEFAULT settings of the cache groups ({@see DDD\Infrastructure\Cache\Cache}). Read per key with
 * `Config::getSetting('Common.Cache.groups.<group>.<key>')`: an application sets a group's keys in its own
 * `config/app/Common/Cache.php` (or a stage file under `config/app/@stages/<APP_STAGE>/`, e.g. `phpfiles` on a laptop,
 * `apc` + `redis` on a server). `<group>` is the group name as code passes it (`apc`, `redis`, `redisSentinel`,
 * `phpfiles`, `DOCTRINE`, …). A group without any setting falls back to the `apc` group, as before.
 *
 * Keys per group (all optional): `cacheType` (apc | redis | redisSentinel | phpfiles | chain), `namespace`,
 * `defaultTTL` (seconds), `directory` (phpfiles; `%APP_ROOT_DIR%` and `%APP_PREFIX%` are replaced), `tiers` (chain: a
 * list of tier types, e.g. ['apc', 'redis']).
 *
 * NOT here (environment, `<GROUP>` is APC, REDIS, REDIS_SENTINEL, PHPFILES or the group name in upper case): where Redis
 * runs — PLATFORM_CACHE_<GROUP>_HOST, _PORT, _DATABASE, _HOSTS (the Sentinel hosts, comma-separated `host:port`; a
 * redisSentinel group without them runs as plain Redis on HOST and PORT) are platform values, _PASSWORD is a secret.
 * PLATFORM_CACHE_<GROUP>_NAMESPACE is a platform value that wins over the committed `namespace` (a deployment sharing a
 * Redis with another one keeps its own keys).
 *
 * Example (commented):
 *
 *   return ['groups' => [
 *       'apc' => ['cacheType' => 'chain', 'tiers' => ['apc', 'redis'], 'namespace' => 'app', 'defaultTTL' => 3600],
 *       'redis' => ['cacheType' => 'redis', 'namespace' => 'app'],
 *   ]];
 */
return [
    'groups' => [],
];
