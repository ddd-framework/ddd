# Knowledge check 4.2.0

Version: 4.2.0
Since: v4.1.1

## Changelog entries

- fix(untrusted, security): `GuardedHttpFetchService` never sends a request through a proxy of the environment (`HTTP_PROXY`, `HTTPS_PROXY`, `ALL_PROXY`): every request sets `no_proxy` to `*`. Before, a host with a proxy variable sent foreign URLs through the proxy, which connects by name and bypassed the pinned, checked address (a name answering a private address after the check reached it). Host steps: none; a subclass that overrides `fetchHop()` adds `'no_proxy' => GuardedHttpFetchService::NO_PROXY_FOR_ANY_HOST` to its request options. — `ddd-untrusted-input-specialist` › SKILL.md › Foreign URLs ("Never through a proxy", "Subclasses": an override adds `no_proxy`); README › Untrusted input
- feat(untrusted): `GuardedHttpFetchService::fetch()` takes `totalTimeoutSeconds` (budget of the whole fetch across every redirect hop; default null = per hop only as before) and `followMetaRefresh` (opt-in: an HTML meta refresh up to 5 s delay followed like a redirect, guarded again, counted against `maxRedirects`; `metaRefreshCount`). `GuardedHttpFetchResult::$charset` keeps the Content-Type's charset (`UntrustedContentHeaders::findCharsetOfContentType()`). New `fetchMultiple(string[] $urls, …, int $maxConcurrency = 4)` fetches several URLs in parallel with the same guards and answers `GuardedHttpFetchResults` (one result per URL, in order). Existing calls are unchanged. — `ddd-untrusted-input-specialist` › SKILL.md › helpers table (fetch row) and Foreign URLs ("Total time", "Charset", "Meta refresh (opt-in)", "Several URLs"); README › Untrusted input
- feat(untrusted): `HtmlMarkdownConverter::convertHtmlToMarkdown($html, $baseUrl, $charset)` → `HtmlMarkdown` (`title`, `markdown`, `baseUrl`, `isTruncated`): foreign HTML as markdown for a model, parsed only through `SafeXml` (main region, links absolute http(s) only, scripts / navigation / hidden elements dropped, HTML, markdown and depth caps, charset from the server or `<meta charset>`); `convertPlainTextToMarkdown()` for `text/plain`. Host steps: none; a package with its own HTML-to-markdown walk switches to it. — `ddd-untrusted-input-specialist` › SKILL.md › helpers table ("a fetched HTML page as text for a model") and "HTML as markdown for a model"; AGENTS.md › Untrusted Input; README › Untrusted input
- feat(database): `EntityManagerFactory::requireActiveScopeForProcess()` requires an active scope for every database access of the rest of the process, whatever `Base.Database.requireActiveScope` says (a multi-tenant process decides at boot, e.g. when its tenant file is present); one way, nothing switches it off. `isActiveScopeRequired()` answers the setting OR the process switch, `isActiveScopeRequiredForProcess()` the switch alone. Host steps: none. — `ddd-service-specialist` › SKILL.md › database scopes paragraph and `references/database-scopes.md` › "Requiring a scope"; `ddd-message-handler-specialist` › `references/monitoring-and-settings.md` (monitoring refused also after the process switch); AGENTS.md › Database Scopes

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `EntityManagerFactory::isActiveScopeRequiredForProcess()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-service-specialist/references/database-scopes.md |
| `EntityManagerFactory::requireActiveScopeForProcess()` | src/Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php | .claude/skills/ddd-service-specialist/SKILL.md |
| `GuardedHttpFetchResult::$charset` | src/Infrastructure/Untrusted/GuardedHttpFetchResult.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchResult::$metaRefreshCount` | src/Infrastructure/Untrusted/GuardedHttpFetchResult.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchResult::clearAnswerOfLastHop()` | src/Infrastructure/Untrusted/GuardedHttpFetchResult.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchResults` | src/Infrastructure/Untrusted/GuardedHttpFetchResults.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchService::BATCH_STREAM_SLICE_SECONDS` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchService::DEFAULT_MAX_CONCURRENCY` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchService::MAX_CONCURRENCY` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchService::META_REFRESH_CONTENT_TYPES` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchService::META_REFRESH_MAX_DELAY_SECONDS` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchService::META_REFRESH_SCAN_BYTES` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchService::NO_PROXY_FOR_ANY_HOST` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchService::USER_DATA_IDLE_TIMEOUT_SECONDS` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchService::fetchMultiple()` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchService::parseMetaRefreshTarget()` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `HtmlMarkdown` | src/Infrastructure/Untrusted/HtmlMarkdown.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `HtmlMarkdownConverter` | src/Infrastructure/Untrusted/HtmlMarkdownConverter.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedContentHeaders::findCharsetOfContentType()` | src/Infrastructure/Untrusted/UntrustedContentHeaders.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build `2ed6810`, `308e49f`, `7ba9c51`, `8539717`, `aafa22d`; read
  `git diff v4.1.1..HEAD` and the `## Unreleased` entries, loaded `ddd-composer-update-version`, `ddd-standards`,
  `ddd-untrusted-input-specialist`. Verified against code: `GuardedHttpFetchService::fetch()` / `fetchMultiple()`
  signatures and defaults (concurrency clamped 1 … 16, one shared client, fibers, results re-ordered by index),
  `fetchWithHttpClient()` (deadline check before each hop, `min($timeoutSeconds, remaining)`, meta refresh only after a
  successful answer, `clearAnswerOfLastHop()`, `redirectCount` = hop index), `findMetaRefreshTarget()` (types, 64 KB
  through `SafeXml::loadHtml()`, not inside `<noscript>`, http(s) only, not the page itself), `parseMetaRefreshTarget()`
  (delay ≤ 5), `fetchHop()` (`no_proxy` `*`, `max_redirects` 0), `UntrustedContentHeaders::findCharsetOfContentType()`;
  `HtmlMarkdownConverter` (caps, DOCTYPE drop, charset order, main-region choice, `SKIPPED_ELEMENTS`, `isHidden()`,
  link resolution and escaping, fence length, table rows of this table only, depth fallback without recursion),
  `HtmlMarkdown`; `EntityManagerFactory::requireActiveScopeForProcess()` / `isActiveScopeRequired()` /
  `isActiveScopeRequiredForProcess()`, `resolveScope()`, `WorkerMonitoringService::isRefusedForMultipleDatabaseScopes()`
  (reads `isActiveScopeRequired()`, so the process switch counts), the entry in
  `config/process-state-classification.php`.
- Skills new or updated, their `description` triggers: no new skill. `ddd-untrusted-input-specialist` description now
  names `HtmlMarkdownConverter` (web page as markdown for a model), the fetcher's "no env proxy, batch" and the
  triggers "fetching a user URL or several at once", "turning a fetched page into text for a model" (993 characters,
  no `#`; parentheses dropped elsewhere to stay under 1024). `ddd-service-specialist` description already carries
  "a worker serves several tenant databases"; unchanged.
- References and READMEs updated in this pass: `ddd-untrusted-input-specialist` › SKILL.md › "HTML as markdown for a
  model" (main region: first of `main` / `[role=main]` / `article` not hidden and not inside a skipped element; charset
  bullet names `HtmlMarkdownConverter::findDeclaredCharsetOfHtml()` and `iso-8859-1` read as Windows-1252);
  `ddd-message-handler-specialist` › `references/monitoring-and-settings.md` (monitoring refused also after
  `EntityManagerFactory::requireActiveScopeForProcess()`). AGENTS.md › Untrusted Input already names
  `HtmlMarkdownConverter`; AGENTS.md › Database Scopes and README › Untrusted input already carry the other entries.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no symbol renamed or
  removed. The old `fetch()` signature (six parameters) and the result fields without `charset` were replaced in the
  skill by the commits; no other skill, reference, README or AGENTS.md line quotes them (searched for `fetch($url`,
  `GuardedHttpFetch`, `requireActiveScope`, `strip_tags`, "html … markdown"). The monitoring reference named only the
  setting as the trigger of the refusal (fixed above). Workspace examples are neutral (`dev3`); no internal workspace
  name left in the repository. Open, code only, not a knowledge gap: the `NoActiveDatabaseScopeException` message names
  only the setting `Base.Database.requireActiveScope`, also when the process switch required the scope.
- Standards (`ddd-standards`): no own token or HMAC format, no secret per feature, no new setting and no new env
  variable (the new limits are class constants and parameters); foreign HTML is parsed through `SafeXml`, foreign
  URLs only through `GuardedHttpFetchService`; no new raw sink (allow-list unchanged, sink scan green). No finding.
- Verified by tests in this pass: `vendor/bin/phpunit` (1780 tests, 14 skipped, green), including `GuardedHttpFetchOptionsTest`, `GuardedHttpFetchNetworkTest`, `HtmlMarkdownConverterTest`, `EntityManagerFactoryActiveScopeTest`. Not run: integration suites and the prod-mode compile gate (no
  persistence, schema, kernel or DI change; `requireActiveScopeForProcess()` is a static flag covered by
  `EntityManagerFactoryActiveScopeTest`).
- Trigger questions (a fresh session given only the skill descriptions; the skill it picked):

| Question | Picked | Expected |
|---|---|---|
| Our server fetches a user-supplied URL, but the host has `HTTPS_PROXY` set. Does the guarded fetch go through the proxy? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| I need to fetch 10 user URLs in parallel with one overall time limit. What do I use? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| A redirect page uses `<meta http-equiv="refresh">`; how do I follow it safely when fetching a foreign URL? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| An agent tool fetches a web page and must give the model readable text, not raw HTML. How do I convert it? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| A worker decides at boot that it serves several tenant databases (a tenant file exists). How do I make every access without an active scope fail for the rest of the process? | ddd-service-specialist | ddd-service-specialist |
