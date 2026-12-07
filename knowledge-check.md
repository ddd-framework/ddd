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

PENDING — to be done by a session that did not build the change, before the tag.

- Skills new or updated, their `description` triggers: PENDING (`ddd-service-specialist` updated in the body; its
  description already names "Cache locks" and is at the 1024-character limit, so it was not changed)
- References and READMEs updated: PENDING
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): PENDING (to check: the
  3.14.0 note in `ddd-composer-update-version` › `references/ddd-3.0-migration.md` still describes APCu locks without
  the capability check; packages that ship their own APCu probe can drop it)
- Trigger questions (1–2 per feature, a fresh session picks the right skill): PENDING; proposed:
  1. "Our Messenger worker never takes the import lock, `acquireLock()` always answers null" → `ddd-service-specialist`
     › Caching; answer: APCu is off on the CLI (`apc.enable_cli=0`); since 3.61.0 it throws
     `CacheCapabilityUnavailableException`; check `canHoldLocks()` and use a Redis group or set `apc.enable_cli=1`.
  2. "How does a package tell whether a Redis cache group exists?" → `ddd-service-specialist` › Caching; answer:
     `Cache::isGroupConfigured(Cache::CACHE_GROUP_REDIS)`.

## Open points

- Decision: throw rather than keep null / 0. A null from `acquireLock()` with APCu off meant "held" forever (the
  protected work never ran, waits ran into their timeout) and `getCounter()` 0 made a rate window look empty;
  `increment()` already threw a `RuntimeException`, which the new exception extends. No Core caller takes locks; Core's
  one counter caller (`ApcRedisSyncingQuotaConsumer`) checks `canCount()` first. Callers in packages and applications
  that run on the CLI with the `apc` group see the exception instead of a silent null: the changelog names the step.
