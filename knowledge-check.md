# Knowledge check 3.50.1

Version: 3.50.1
Since: v3.50.0

## Changelog entries

- docs: S3 streamed reads (presigned GET with the store's HTTP client, no async-aws retries), the `Quota` attribute and the 429 as JSON, framework config defaults at the lowest priority, image metadata helpers and `InMemoryRedisSentinelCache` in the skills; `ddd-files-specialist` names `copyFiles`. — S3 streamed reads: `ddd-service-specialist` › "Object Storage" (Streamed reads on s3, Retries); `Quota` and the 429 as JSON: `ddd-endpoint-specialist` › "Rate limits: the `Quota` attribute and a 429 as JSON"; config defaults: `ddd-service-specialist` › "Config Access" (Config roots); image metadata helpers: `ddd-service-specialist` › "Image bytes: metadata and structure without Imagick"; `InMemoryRedisSentinelCache`: `ddd-service-specialist` › "Caching" (Tests without a Redis Sentinel); `copyFiles`: `ddd-files-specialist` › check order of the sinks, row 2

## New symbols

None (documentation-only release: no file added below `src/` or `tools/`, no new console command).

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not write these docs; read `git diff v3.50.0..HEAD` and verified each statement
  against `src/Infrastructure/ObjectStorage/S3CompatibleObjectStorage.php`, `src/Infrastructure/Quota/`,
  `src/Symfony/EventListeners/QuotaSubscriber.php`, `src/Symfony/EventListeners/TooManyRequestsJsonResponseListener.php`,
  `config/app/Common/`, `src/Domain/Common/Entities/MediaItems/`, `src/Testing/Cache/`, `src/Testing/MediaItems/`.
- Skills new or updated, their `description` triggers: no new skill. `ddd-endpoint-specialist` (description names
  "rate limits via the Quota attribute (429 as JSON)", 1014 chars); `ddd-service-specialist` (description names streamed
  reads and "S3 reads fail behind a proxy"; this pass added "Config and its defaults", "a Redis Sentinel test double",
  "image EXIF/XMP kept on re-encode" and trimmed redundant words to stay at 1013 chars); `ddd-files-specialist`
  (description unchanged, 987 chars).
- References and READMEs updated: none needed; the README already covers object storage and the 3.49.0 features via the
  changelog.
- Stale knowledge removed: the check-order table of `ddd-files-specialist` named `saveDriveFile` (the check sits in the agent tool) — now
  `copyFiles` of ddd-agents; the retries paragraph claimed async-aws retries for every method — now excludes the
  streamed reads.
- Findings and fixes of this pass:
  1. `ddd-service-specialist` › streamed reads said "both methods are `protected`" right after naming the public
     `readObjectChunks()` / `saveObjectToFile()` — the protected override points are `streamObjectBody()` and
     `readStreamedBodyChunks()`; named them.
  2. `ddd-service-specialist` › `InMemoryRedisSentinelCache`: named the recorded lists `$writtenKeys` / `$deletedKeys`
     and that locks are not doubled (they fail loudly), as the class does.
  3. Trigger gap: image metadata helpers, config defaults and the sentinel test double were not reachable from any
     description — added to the `ddd-service-specialist` description.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "Since the update, reading an object from our S3-compatible store behind a gateway fails, but `getObjectContent()`
     works — why?" → `ddd-service-specialist` (description: "streamed reads", "S3 reads fail behind a proxy"); answer in
     "Object Storage" › Streamed reads on s3 (presigned GET, no async-aws retries).
  2. "How do I rate-limit an endpoint per account, and why does the 429 come back as an HTML page?" →
     `ddd-endpoint-specialist` (description: "rate limits via the Quota attribute (429 as JSON)"); answer in "Rate limits:
     the `Quota` attribute and a 429 as JSON" (`config/app/Common/Quota.php`, `Common.TooManyRequestsJsonResponse`
     `pathPrefixes`).
  3. "My framework config default in `config/app/Common/Quota.php` is ignored / which config file wins?" →
     `ddd-service-specialist` (description: "Config and its defaults"); answer in "Config Access" › Config roots.
  4. "I re-encode an uploaded JPEG and lose its EXIF/XMP — how do I keep the metadata without Imagick?" →
     `ddd-service-specialist` (description: "image EXIF/XMP kept on re-encode"); answer in "Image bytes: metadata and
     structure without Imagick" (`ImageMetadata::fromImageBytes()`, `buildImageBytesWithMissingMetadataInserted()`).
  5. "My application test triggers a cache DEL on the Redis Sentinel group and fails without sentinels — how do I
     double it?" → `ddd-service-specialist` (description: "a Redis Sentinel test double"); answer in "Caching" › Tests
     without a Redis Sentinel (`InMemoryRedisSentinelCache::installForCacheGroup()`, `restore()`).
