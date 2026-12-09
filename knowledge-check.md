# Knowledge check 3.64.1

Version: 3.64.1
Since: v3.64.0

## Changelog entries

- **Fixed (`GuardedHttpFetchService`):** a fetch no longer fails when the one address it pinned is unreachable while the host has others. The checked addresses of a hop are tried IPv4 first (stable within a family; `GuardedHttpFetchService::orderConnectCandidateIps()`), at most `MAX_CONNECT_ATTEMPTS` (3); the next one only after a failed connect before any answer (refused, network or host unreachable, connect timeout). Once an address connects nothing is retried (a 500 or a TLS error stays final); every address tried passed the guard, each attempt is pinned to its own address, redirects are guarded again as before. `$timeoutSeconds` stays the budget of one hop, all attempts included: while further addresses remain, a connect gets a share of the remaining budget. The result is unchanged (`REASON_FETCH_FAILED`, `REASON_TIMEOUT` when the last attempt timed out); the cause (phase, address family, curl error code, every attempt) goes to the log, a warning when no address connected. Added: `DDD\Infrastructure\Untrusted\GuardedHttpConnectFailedException` (internal to the fetcher), the protected `fetchHopTryingConnectCandidates()`, `findGuardedConnectCandidateIps()`, `waitForResponseHeaders()`, `findWhetherResponseIsConnected()`, `logConnectFailures()`, `getFetchLogger()`, the protected `$hopConnectTimeoutSeconds` / `$hopMaxDurationSeconds` (the attempt's connect timeout and total time, read by `fetchHop()`, whose signature is unchanged) and `GuardedHttpFetchService::redactUrlForLog()` / `redactUrlsInLogText()`: the log shows a URL without user info, query and fragment (`?[REDACTED]`), also inside the transport messages. `fetchHop()` throws `GuardedHttpConnectFailedException` for a failed connect. No action needed; a subclass that overrides `fetchHop()` keeps working (an override that does not call the parent makes no connect fallback). `fetch()` now asks `findGuardedConnectCandidateIps()`, no longer `findGuardedPublicIp()`: a subclass that narrowed the guard in `findGuardedPublicIp()` moves that check to `findGuardedConnectCandidateIps()`. — `ddd-untrusted-input-specialist` › Helpers table (fetch a URL from outside) and › "Foreign URLs (`GuardedHttpFetchService`)"; README › untrusted input; `PublicUrlGuard` docblock

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `GuardedHttpConnectFailedException` | src/Infrastructure/Untrusted/GuardedHttpConnectFailedException.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchService::CONNECT_FAILURE_MESSAGE_PATTERN` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchService::CONNECT_TIMEOUT_MESSAGE_PATTERN` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchService::MAX_CONNECT_ATTEMPTS` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchService::MIN_CONNECT_ATTEMPT_SECONDS` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchService::orderConnectCandidateIps()` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchService::redactUrlForLog()` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `GuardedHttpFetchService::redactUrlsInLogText()` | src/Infrastructure/Services/GuardedHttpFetchService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build `e8aa20c`; read the changelog entry, the diff since `v3.64.0`,
  `ddd-untrusted-input-specialist`, `ddd-standards`, `ddd-service-specialist` and `ddd-composer-update-version`.
- SSRF: the candidates are only the addresses `PublicUrlGuard::resolvePublicIps()` accepted (one private address
  refuses the host, as before); `orderConnectCandidateIps()` only reorders and drops duplicates and non-addresses;
  every attempt sets `resolve` to its one address; each redirect target goes through
  `findGuardedConnectCandidateIps()` again (tests: private addresses never tried, redirect to the metadata address
  refused after a fallback).
- Retries: only a `GuardedHttpConnectFailedException`, raised in `waitForResponseHeaders()` before the headers,
  moves to the next address; a 500, a TLS error, an idle timeout after the connect stay final (tests). Every caller
  goes through `fetch()`, which only sends GET without a body, so no request body can be sent twice.
- Connect detection: with curl, `connect_time` is read live (`curl_getinfo`) and set when the TCP connect completes,
  before TLS; `request_size` covers a reused connection. A slow TLS handshake or a slow first byte therefore counts as
  connected and gets the whole budget, never a second request. Amp and the native client also set `connect_time` on
  connect. The message patterns match only connect-phase texts (curl's transfer timeout is "Operation timed out").
- Deadline: one budget per hop (`$timeoutSeconds`, as documented); every attempt's `max_duration` is the remaining
  budget, a further address is tried only while `MIN_CONNECT_ATTEMPT_SECONDS` remain.
- Defects found and fixed in this pass (commit `263d9a5`, with tests):
  1. The connect-failure log carried the full URL, and curl's messages repeat it (`… for "<url>"`), so a signed
     link's query token reached the log. URLs there now lose user info, query and fragment
     (`GuardedHttpFetchService::redactUrlForLog()`, `GuardedHttpFetchService::redactUrlsInLogText()`).
  2. `fetchHop()` had gained two optional parameters: PHP refuses a subclass that overrides it with the 3.64.0
     signature (fatal "must be compatible"), contrary to the changelog. The connect timeout and total time now travel
     in the protected `$hopConnectTimeoutSeconds` / `$hopMaxDurationSeconds`; the signature is the one of 3.64.0 (test
     with a legacy override). No local consumer overrides `fetchHop()`.
  3. Documented: `fetch()` no longer calls `findGuardedPublicIp()`; a subclass that narrowed the guard there moves it to
     `findGuardedConnectCandidateIps()` (changelog and skill). No local consumer overrides either.
- Public surface: `GuardedHttpConnectFailedException` sits in `DDD\Infrastructure\Untrusted` beside
  `GuardedHttpFetchResult` and the other untrusted-input exceptions; no `private` / `final`, `declare(strict_types=1)`,
  one class per file. Standards (`ddd-standards`): no own token or secret; the logger is the application logger.
- Skills new or updated, their `description` triggers: `ddd-untrusted-input-specialist` (new "Foreign URLs" section,
  this pass added the log redaction and the subclass notes); its description already routes foreign URLs.
- References and READMEs updated: README › untrusted input names the fallback; `PublicUrlGuard` docblock.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): the changelog claim
  about `fetchHop()` overrides corrected; no symbol was renamed or removed.
- Trigger questions (a fresh session picks the right skill):
  1. "A guarded fetch fails with REASON_FETCH_FAILED although the site works in the browser — does it try the host's
     other addresses?" → `ddd-untrusted-input-specialist`, "Foreign URLs": yes, IPv4 first, at most
     `GuardedHttpFetchService::MAX_CONNECT_ATTEMPTS`, only after a failed connect; the warning in the log names every
     attempt.
  2. "Can a signed download link's token end up in the logs when a guarded fetch cannot connect?" →
     `ddd-untrusted-input-specialist`, "Foreign URLs" › Cause: no, URLs in the log lose query, fragment and user info
     (`GuardedHttpFetchService::redactUrlForLog()`).

## Open points

- Not blocking: the hop budget is per hop, so a fetch with redirects may take up to `($maxRedirects + 1) ×
  $timeoutSeconds` (unchanged from 3.64.0, documented).
- Not blocking: `findWhetherResponseIsConnected()` relies on curl reporting `connect_time` or `request_size` above 0
  for a reused connection; were both 0 on a redirect hop that reuses an HTTP/2 connection, a server slower than the
  connect share could be asked again on the next address (a GET only).
