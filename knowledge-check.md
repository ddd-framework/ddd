# Knowledge check 3.61.0

Version: 3.61.0
Since: v3.60.0

## Changelog entries

- **Added:** `Cache::canHoldLocks()` and `Cache::canCount()` — whether the cache serves locks / atomic counters in this
  process; false for PhpFiles and for APCu switched off (`apc.enable_cli=0`, the CLI default). — `ddd-service-specialist`
  › Caching › "Atomic counters and locks" (ask first, the CLI default, which backend answers what); `AGENTS.md` ›
  Caching; covered by `tests/Infrastructure/Cache/CacheCapabilitiesTest.php`
- **Added:** `Cache::isGroupConfigured($cacheGroup)`. — `ddd-service-specialist` › Caching (bullet and example);
  `AGENTS.md` › Caching; covered by `CacheCapabilitiesTest::testIsGroupConfiguredAnswersFromTheGroupsSettings()`
- **Changed (behaviour):** APCu off → `Apc` lock and counter calls throw `CacheCapabilityUnavailableException` instead of
  null / 0; `deleteCounter()` a no-op. — `ddd-service-specialist` › Caching (what was answered before, what throws now);
  CHANGELOG Unreleased (what an application must do); the docblocks of `Cache` and `Apc`; covered by
  `CacheCapabilitiesTest` (seam `Apc::isApcuEnabled()`, and a PHP process with `-d apc.enable_cli=0`)
- **Changed:** a Chain skips an APCu tier that is off when it picks its counter or lock tier. — `ddd-service-specialist`
  › Caching (Chain bullet); `Chain` class docblock; covered by the `testAChain*` cases of `CacheCapabilitiesTest`
- **Changed:** `ApcRedisSyncingQuotaConsumer` counts on the cluster store when APCu is off. — class docblock; CHANGELOG
  Unreleased; covered by `CacheCapabilitiesTest::testTheSyncingQuotaCountsOnTheClusterStoreWhenApcuIsOff()`

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `CacheCapabilityUnavailableException` | src/Infrastructure/Cache/CacheCapabilityUnavailableException.php | .claude/skills/ddd-service-specialist/SKILL.md |
| `Cache::canCount()`, `canHoldLocks()`, `isGroupConfigured()` | src/Infrastructure/Cache/Cache.php | `ddd-service-specialist` › Caching; `AGENTS.md` › Caching; CHANGELOG Unreleased |
| `Apc::isApcuEnabled()` | src/Infrastructure/Cache/Apc.php | class docblock (the seam of the tests); `CacheCapabilitiesTest` |
| `CacheCapabilityUnavailableException::CAPABILITY_COUNTERS`, `CAPABILITY_LOCKS`, `forApcuDisabled()` | src/Infrastructure/Cache/CacheCapabilityUnavailableException.php | class docblock |

Removed symbols: none.

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git diff v3.60.0..HEAD` (`Cache`, `Apc`, `Chain`,
  `RedisAtomicCounterTrait`, `CacheCapabilityUnavailableException`, `ApcRedisSyncingQuotaConsumer`,
  `InMemoryRedisSentinelCache`, `CacheCapabilitiesTest`, the skill, `AGENTS.md`, the changelog) and every call of
  `acquireLock()`, `refreshLock()`, `releaseLock()`, `increment()`, `decrement()`, `getCounter()` in the `src/` of the
  DDD modules, deciding for each whether it catches the new exception or loses a degrade path.
- Skills new or updated, their `description` triggers: `ddd-service-specialist` updated in the body (ask first,
  the CLI default, a fallback that catches only `BadMethodCallException`, a caller that runs without the lock, the
  two stores of an `apc,redis` Chain); its description already names "Cache locks" and is at the 1024-character limit,
  so it stays unchanged.
- References and READMEs updated: CHANGELOG Unreleased gained the two caller patterns to look for (null read as "held,
  skip"; a fallback catching only `BadMethodCallException`) and the two stores of an `apc,redis` Chain counter;
  `AGENTS.md` › Caching names the exception as a `RuntimeException`, not a `BadMethodCallException`. No README section
  covers cache locks.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): the 3.14.0 note in
  `ddd-composer-update-version` › `references/ddd-3.0-migration.md` now points to the 3.61.0 behaviour (throw, Chain
  skip, ask `canHoldLocks()` / `canCount()`). No symbol renamed or removed. Packages that ship their own probe (a test
  lock or test increment: ddd-agents connections, voice lease, activity lines; ddd-clouddrive-server ingest dispatch;
  ddd-site-insights budgets) keep working and can drop it in their next release; the activity-lines narration of
  ddd-agents needs a patch (its `acquireLock()` sits in the try of the whole narration, so a refused cache now skips the
  narration instead of narrating without the lock).
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "Our Messenger worker never takes the import lock, `acquireLock()` always answers null" → `ddd-service-specialist`
     › Caching; answer: APCu is off on the CLI (`apc.enable_cli=0`); since 3.61.0 it throws
     `CacheCapabilityUnavailableException`; check `canHoldLocks()` and use a Redis group or set `apc.enable_cli=1`.
  2. "How does a package tell whether a Redis cache group exists?" → `ddd-service-specialist` › Caching; answer:
     `Cache::isGroupConfigured(Cache::CACHE_GROUP_REDIS)`.
  3. "After the update our cron fails with 'locks are unavailable in this process'" → CHANGELOG 3.61.0 /
     `ddd-service-specialist` › Caching; answer: it ran on the `apc` group with APCu off and did nothing on every run
     before; configure the `redis` group (or `apc.enable_cli=1`), or ask `canHoldLocks()` and run without the lock.

## Open points

- Decision: throw rather than keep null / 0. A null from `acquireLock()` with APCu off meant "held" forever (the
  protected work never ran, waits ran into their timeout) and `getCounter()` 0 made a rate window look empty;
  `increment()` already threw a `RuntimeException`, which the new exception extends. No Core caller takes locks; Core's
  one counter caller (`ApcRedisSyncingQuotaConsumer`) checks `canCount()` first. Callers in packages and applications
  that run on the CLI with the `apc` group see the exception instead of a silent null: the changelog names the step.
- Package impact (knowledge pass): no module call site crashes where it worked before. Every probe catches
  `Throwable`. ddd-agents' activity-lines narration skips the narration instead of narrating without the lock (patch:
  ask `canHoldLocks()` before `acquireLock()`). The ddd-clouddrive client's feed and outbox commands and the
  ddd-agent-sandbox locks fail loudly on a cache with APCu off and no `redis` group, where before they did nothing or
  waited until their timeout. The throw stays the default; no opt-in.
