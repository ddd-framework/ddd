# Knowledge check 4.2.0

Version: 4.2.0
Since: v4.1.1

## Changelog entries

- fix(untrusted, security): `GuardedHttpFetchService` never sends a request through a proxy of the environment (`HTTP_PROXY`, `HTTPS_PROXY`, `ALL_PROXY`): every request sets `no_proxy` to `*`. Before, a host with a proxy variable sent foreign URLs through the proxy, which connects by name and bypassed the pinned, checked address (a name answering a private address after the check reached it). Host steps: none; a subclass that overrides `fetchHop()` adds `'no_proxy' => GuardedHttpFetchService::NO_PROXY_FOR_ANY_HOST` to its request options. — `ddd-untrusted-input-specialist` › SKILL.md › Foreign URLs ("Never through a proxy", "Subclasses": an override adds `no_proxy`); README › Untrusted Input
- feat(untrusted): `GuardedHttpFetchService::fetch()` takes `totalTimeoutSeconds` (budget of the whole fetch across every redirect hop; default null = per hop only as before) and `followMetaRefresh` (opt-in: an HTML meta refresh up to 5 s delay followed like a redirect, guarded again, counted against `maxRedirects`; `metaRefreshCount`). `GuardedHttpFetchResult::$charset` keeps the Content-Type's charset (`UntrustedContentHeaders::findCharsetOfContentType()`). New `fetchMultiple(string[] $urls, …, int $maxConcurrency = 4)` fetches several URLs in parallel with the same guards and answers `GuardedHttpFetchResults` (one result per URL, in order). Existing calls are unchanged. — `ddd-untrusted-input-specialist` › SKILL.md › helpers table (fetch row) and Foreign URLs ("Total time", "Charset", "Meta refresh (opt-in)", "Several URLs"); README › Untrusted Input
- fix(untrusted): `totalTimeoutSeconds` cannot interrupt name resolution (PHP's resolver calls are synchronous and have no timeout), now documented precisely: a resolution starts only while budget is left, a refused name past the deadline is not resolved again for its reason (answers `REASON_TIMEOUT`), so a fetch or batch ends at most one resolution after its budget; a host bounds one resolution with `resolv.conf` `options timeout: attempts:`. Host steps: none. — `ddd-untrusted-input-specialist` › SKILL.md › Foreign URLs ("DNS is outside the hard bound": resolution only while budget is left, no second resolution for the reason, at most one resolution past the budget, `resolv.conf` `options timeout: attempts:`; "Several URLs": resolution runs one after another)
- fix(untrusted, security): every pinned request of `GuardedHttpFetchService` runs on an HTTP client of its own (each connect attempt, each redirect hop, each URL of `fetchMultiple()`). A shared client could serve a request pinned to address B on a kept-alive connection to address A of the same host name (curl matches connections by name; the native and amp clients share one DNS override map per client). Host steps: none; a subclass's `createHttpClient()` is now called once per attempt. — `ddd-untrusted-input-specialist` › SKILL.md › Foreign URLs ("Pinned connect, several addresses": `createHttpClient()` per attempt, per redirect hop and per URL of a batch, and why); README › Untrusted Input
- fix(untrusted): a relative redirect target (`Location`) and a meta refresh target resolve as RFC 3986 5.2 says (`DDD\Infrastructure\Http\UrlReferenceResolver::resolveReference()`, also used for the links of `HtmlMarkdownConverter`): at `/landing?page=1` a `Location: ?page=2` now fetches `/landing?page=2` (before: `/?page=2`), dot segments are removed, a refresh to a fragment of the page itself is not followed. Host steps: none. — `ddd-untrusted-input-specialist` › SKILL.md › Foreign URLs ("Guard per hop": `UrlReferenceResolver::resolveReference()` in `DDD\Infrastructure\Http`, the `?page=2` example, refresh to a fragment) and "HTML as markdown for a model" (Links: `UrlReferenceResolver::removeDotSegments()`); README › Untrusted Input; AGENTS.md › Key Files (untrusted-input helpers row)
- feat(untrusted): `HtmlMarkdownConverter::convertHtmlToMarkdown($html, $baseUrl, $charset)` → `HtmlMarkdown` (`title`, `markdown`, `baseUrl`, `isTruncated`): foreign HTML as markdown for a model, parsed only through `SafeXml` (main region, links absolute http(s) only, scripts / navigation / hidden elements dropped, HTML, markdown and depth caps, charset from the server or `<meta charset>`); `convertPlainTextToMarkdown()` for `text/plain`. Host steps: none; a package with its own HTML-to-markdown walk switches to it. — `ddd-untrusted-input-specialist` › SKILL.md › helpers table ("a fetched HTML page as text for a model") and "HTML as markdown for a model"; AGENTS.md › Untrusted Input; README › Untrusted Input
- fix(untrusted, security): `HtmlMarkdownConverter` enforces its markdown cap while it builds the markdown (`HtmlMarkdownOutputBudget`: text, link targets, indentation and table padding are charged, the walk stops once the cap is spent) and keeps at most `MAX_TABLE_COLUMNS` (64) columns and `MAX_TABLE_ROWS` (1000) rows of a table. Before, a table padded every row to its widest row and the whole markdown was built before the cut: 116 KB of HTML (one 4000-cell row, 4000 one-cell rows) exhausted 96 MB with a cap of 100 characters; short relative links under a long base URL amplified the same way. Host steps: none. — `ddd-untrusted-input-specialist` › SKILL.md › "HTML as markdown for a model" › Caps (`HtmlMarkdownOutputBudget` and its members, `HtmlMarkdownConverter::MAX_TABLE_COLUMNS`, `HtmlMarkdownConverter::MAX_TABLE_ROWS`, bounded before padding); README › Untrusted Input
- fix(untrusted, security): `HtmlMarkdownConverter` escapes the page's text (`HtmlMarkdownConverter::escapeMarkdownText()`, also every line of `convertPlainTextToMarkdown()`) and gives inline code a delimiter longer than any backtick run inside. Before, `<p>[click](javascript:alert(1))</p>` came out as a markdown link, a backtick in `<code>` closed the code span, and `&lt;img onerror&gt;` became raw HTML: the "http(s) links only" guarantee did not hold. Host steps: none; text with markdown characters now carries backslashes. — `ddd-untrusted-input-specialist` › SKILL.md › "HTML as markdown for a model" ("Text stays text": `HtmlMarkdownConverter::escapeMarkdownText()` and what it escapes; inline code delimiter; `convertPlainTextToMarkdown()` escapes every line); README › Untrusted Input
- fix(untrusted, security): the markdown cap of `HtmlMarkdownConverter` never cuts a construct in half (no open code span, link, emphasis or dangling backslash; a cut fenced block is closed), a list item that starts with a fenced block gets it below its marker, and markup without text (rules, breaks, emphasis markers, block breaks) is charged. Before, a cap inside `<code>[x](javascript:…)</code>` left a live `javascript:` link, so did a `<pre>` opening a list item, and a 1.2 MB `<code>` or 200 000 `<hr>` peaked at 50 to 60 MB with a cap of 100 (now under 5 MB). Host steps: none. — `ddd-untrusted-input-specialist` › SKILL.md › "HTML as markdown for a model" › Caps (pieces read only up to `HtmlMarkdownOutputBudget::findPieceCharacterLimit()`, markup without text charged, the cut never splits a construct, inline code shortened to fit whole, a cut fence closed, a `pre` opening a list item below the marker); README › Untrusted Input
- feat(database): `EntityManagerFactory::requireActiveScopeForProcess()` requires an active scope for every database access of the rest of the process, whatever `Base.Database.requireActiveScope` says (a multi-tenant process decides at boot, e.g. when its tenant file is present); one way, nothing switches it off. `isActiveScopeRequired()` answers the setting OR the process switch, `isActiveScopeRequiredForProcess()` the switch alone; a `NoActiveDatabaseScopeException` names what required the scope (the setting, the process switch, or both). Host steps: none. — `ddd-service-specialist` › SKILL.md › database scopes paragraph and `references/database-scopes.md` › "Requiring a scope" (incl. what the exception message names); `ddd-message-handler-specialist` › `references/monitoring-and-settings.md` (monitoring refused also after the process switch); AGENTS.md › Database Scopes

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
| `GuardedHttpFetchService::fetchMultiple()` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchService::MAX_CONCURRENCY` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchService::META_REFRESH_CONTENT_TYPES` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchService::META_REFRESH_MAX_DELAY_SECONDS` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchService::META_REFRESH_SCAN_BYTES` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchService::NO_PROXY_FOR_ANY_HOST` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchService::parseMetaRefreshTarget()` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchService::USER_DATA_IDLE_TIMEOUT_SECONDS` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `HtmlMarkdown` | src/Infrastructure/Untrusted/HtmlMarkdown.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `HtmlMarkdownConverter` | src/Infrastructure/Untrusted/HtmlMarkdownConverter.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `HtmlMarkdownOutputBudget` | src/Infrastructure/Untrusted/HtmlMarkdownOutputBudget.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `HtmlMarkdownOutputBudget::findPieceCharacterLimit()` | src/Infrastructure/Untrusted/HtmlMarkdownOutputBudget.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedContentHeaders::findCharsetOfContentType()` | src/Infrastructure/Untrusted/UntrustedContentHeaders.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UrlReferenceResolver` | src/Infrastructure/Http/UrlReferenceResolver.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the changes since v4.1.1; refreshed after `6576cd1`, `3e88ade`,
  `165bce6`, `7b614ed`, `05d5e9b`, `d451370`, `70e6ab1`, `81f2d4f`. Read `git diff v4.1.1..HEAD` (and `2414543..HEAD` in full) and
  every `## Unreleased` entry, loaded `ddd-composer-update-version`, `ddd-standards`, `ddd-untrusted-input-specialist`.
  Verified against code: `GuardedHttpFetchService::fetch()` / `fetchMultiple()` signatures and defaults (concurrency
  clamped 1 … 16, fibers, results re-ordered by index), `fetchFollowingHops()` (deadline check before each hop and
  before and after the guard's resolution, `min($timeoutSeconds, remaining)`, a new client per hop, meta refresh only
  after a successful answer, `clearAnswerOfLastHop()`, `redirectCount` = hop index), `fetchHopTryingConnectCandidates()`
  (first attempt on the hop's client, every further attempt on a new `createHttpClient()`),
  `findGuardedConnectCandidateIps()` (past the deadline a refused name answers `REASON_TIMEOUT` without a second
  resolution), `resolveRedirectTarget()` and `findMetaRefreshTarget()` through
  `UrlReferenceResolver::resolveReference()` (RFC 3986 5.2 merge, `removeDotSegments()`, fragment-only refresh not
  followed), `fetchHop()` (`no_proxy` `*`, `max_redirects` 0), `UntrustedContentHeaders::findCharsetOfContentType()`;
  `HtmlMarkdownConverter` (`escapeMarkdownText()`: backslash, backtick, `*`, brackets, angle brackets, an `&` that
  starts an entity, `_` at a word edge, line-start heading / list / setext markers; inline code and fences longer than
  any backtick run; `HtmlMarkdownOutputBudget` charged for text, link targets, list / quote indentation and table
  padding and markup without text, pieces read only up to `findPieceCharacterLimit()`, walk stops once exhausted;
  the cut backs off to the last balanced position of the last line (`truncateMarkdownAtBalancedBoundary()`), a cut fence is
  closed within the cap, inline code shortened to fit whole, `moveLeadingFenceOffMarkerLine()` for list items; tables cut at `MAX_TABLE_ROWS` / `MAX_TABLE_COLUMNS` before padding; caps,
  DOCTYPE drop, charset order, main-region choice, `SKIPPED_ELEMENTS`, depth fallback without recursion), `HtmlMarkdown`;
  `EntityManagerFactory::requireActiveScopeForProcess()` / `isActiveScopeRequired()` /
  `isActiveScopeRequiredForProcess()`, `resolveScope()` with the exception message from
  `describeActiveScopeRequirement()` (setting, process switch, or both), `WorkerMonitoringService::isRefusedForMultipleDatabaseScopes()`
  (reads `isActiveScopeRequired()`), the entry in `config/process-state-classification.php`.
- Skills new or updated, their `description` triggers: no new skill. `ddd-untrusted-input-specialist` description
  names `HtmlMarkdownConverter` (web page as markdown for a model), the fetcher's "no env proxy, batch" and the
  triggers "fetching a user URL or several at once", "turning a fetched page into text for a model"; the fixes since
  `2414543` add no new trigger. Every Core skill description checked: at most 1024 characters (largest 1024,
  `ddd-entity-specialist`; this skill 993), no unquoted `#`. `ddd-service-specialist` description already carries "a
  worker serves several tenant databases"; unchanged.
- References and READMEs updated in this pass: README › Untrusted Input (a client per pinned attempt, RFC 3986
  resolution by `UrlReferenceResolver`, page text escaped, table caps, markdown cap held while building); AGENTS.md ›
  Key Files (`src/Infrastructure/Http/UrlReferenceResolver.php` in the untrusted-input helpers row). The skill and
  `references/database-scopes.md` were updated by the fix commits themselves and match the code.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): the protected
  `fetchWithHttpClient()` was renamed `fetchFollowingHops()` and no longer takes a client; no skill, reference, README
  or AGENTS.md line names either (searched `fetchWithHttpClient`, "shared client", "one client"). The earlier pass's
  "one shared client" and its open item on the exception message no longer hold and are gone from this file. The
  skill no longer promises a hard total bound across DNS. No public symbol renamed or removed. Workspace examples are
  neutral; no internal name in the repository.
- Standards (`ddd-standards`): no own token or HMAC format, no secret per feature, no new setting and no new env
  variable (the new limits are class constants and parameters; the DNS bound is a host `resolv.conf` option, not a
  Core setting); foreign HTML is parsed through `SafeXml`, foreign URLs only through `GuardedHttpFetchService`; no new
  raw sink (allow-list unchanged, sink scan green). No finding.
- Refresh after `81f2d4f` (fresh session): read the commit's diff and its `## Unreleased` entry; the skill's Caps
  paragraph and README › Untrusted Input now say the cut never splits a construct, a cut fence is closed, a `pre`
  opening a list item goes below the marker and pieces are read up to `findPieceCharacterLimit()`. No symbol renamed or
  removed, no other doc contradicts it; no new setting, env variable or sink.
- Open, not a knowledge gap: the total budget cannot interrupt a running name resolution (PHP's resolver is
  synchronous); documented with the host-side bound.
- Verified by tests in this pass: `vendor/bin/phpunit` (1794 tests, 14 skipped, green), including `GuardedHttpFetchOptionsTest`,
  `GuardedHttpFetchConnectFallbackTest`, `GuardedHttpFetchNetworkTest`, `UrlReferenceResolverTest`,
  `HtmlMarkdownConverterTest`, `EntityManagerFactoryActiveScopeTest`. Not run: integration suites and the prod-mode
  compile gate (no persistence, schema, kernel or DI change; `UrlReferenceResolver` and `HtmlMarkdownOutputBudget` are
  static / plain classes, no service).
- Trigger questions (a fresh session given only the skill descriptions; the skill it picked):

(a fresh session given only the skill descriptions; the skill it picked):

| Question | Picked | Expected |
|---|---|---|
| Our server fetches a user-supplied URL, but the host has `HTTPS_PROXY` set. Does the guarded fetch go through the proxy? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| I need to fetch 10 user URLs in parallel with one overall time limit. What do I use? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| A redirect page uses `<meta http-equiv="refresh">`; how do I follow it safely when fetching a foreign URL? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| An agent tool fetches a web page and must give the model readable text, not raw HTML. How do I convert it? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| A worker decides at boot that it serves several tenant databases (a tenant file exists). How do I make every access without an active scope fail for the rest of the process? | ddd-service-specialist | ddd-service-specialist |
| A guarded fetch of a user URL with `totalTimeoutSeconds: 5` took 12 s on a slow DNS server. Is the budget a hard bound? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| A redirect answers `Location: ?page=2`; which URL does the guarded fetcher request next, and how do I resolve a relative link myself? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| A scraped page contains `[click](javascript:...)` as plain text; can it become a link in the markdown we give the model? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| Converting a page with a huge table to markdown runs out of memory although the markdown cap is small. What bounds it? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| The truncated markdown of a scraped page ends inside a code span or code block; can the rest be read as a live link? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| A worker throws `NoActiveDatabaseScopeException` although `Base.Database.requireActiveScope` is false. Why? | ddd-service-specialist | ddd-service-specialist |
