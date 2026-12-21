# Knowledge check 4.8.0

Version: 4.8.0
Since: v4.7.5

## Changelog entries

- fix(serializer): a property typed `mixed` refused every value on hydration ("needs to be of type mixed, but object provided"), so a request DTO could not take a free-form JSON value. It now takes any value: a scalar as it is, a list as a list, a JSON object as an associative array (at every depth; an object of another class stays that object). With `sanitizeInput` (a request body) every string in it is sanitized like other body strings; `#[KeepRawInput]` keeps it exact. Applications: a DTO that hydrated such a value by hand can declare it `mixed`. — `ddd-serializer-specialist` › hydration (what a `mixed` property takes, `ReflectionClass::MIXED`, `SerializerTrait::hydrateMixedPropertyValue()`, sanitizing, keys kept as sent, foreign input) and Troubleshooting (the old error text); `ddd-endpoint-specialist` › schema mapping table (`mixed`: no `type`, on input any JSON value)
- feat(exceptions): an answer of a DDD exception with a status of 500 or above (`InternalErrorException`, `BadGatewayException`, `ServiceUnavailableException`, a host's own subclass) carries `incidentId`: the `event.id` of the issues-log line of the error, written by the capture subscriber (or earlier by the code with `logThrowable()`). Quote it to find the line by its `event.id` in the log backend. No id when the error was not logged (capture off, an own logging that bypasses `logThrowable()`); 4xx answers are unchanged. `IssuesLogService::findEventIdOfLoggedThrowable()`, `Exception::$incidentId`, `ExceptionListener::MINIMUM_STATUS_WITH_INCIDENT_ID`. A host that answers a failing upstream throws `BadGatewayException` (502) and gets the id with it. — `ddd-endpoint-specialist` › Error Handling › "Incident id of a 5xx answer" (DDD exceptions only, when no id, null left out, OpenAPI lists the field, 502 via `BadGatewayException`); `ddd-issues-log-specialist` › "Incident id" (recorded by `logThrowable()`, no id for `markLogged()` or capture off, how to find the line per backend); AGENTS.md › architecture tree (Exceptions)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `Exception::$incidentId` | src/Infrastructure/Exceptions/Exception.php | .claude/skills/ddd-endpoint-specialist/SKILL.md |
| `ExceptionListener::MINIMUM_STATUS_WITH_INCIDENT_ID` | src/Symfony/EventListeners/ExceptionListener.php | .claude/skills/ddd-endpoint-specialist/SKILL.md |
| `IssuesLogService::findEventIdOfLoggedThrowable()` | src/Infrastructure/Services/IssuesLogService.php | .claude/skills/ddd-endpoint-specialist/SKILL.md |
| `ReflectionClass::MIXED` | src/Infrastructure/Reflection/ReflectionClass.php | .claude/skills/ddd-serializer-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change. `git log v4.7.5..HEAD`: `5000a41c` fix(serializer),
  `0005d0be` feat(exceptions). Loaded `ddd-composer-update-version` (Step 5a); read `## Unreleased`, the net diff
  `v4.7.5..HEAD` (`SerializerTrait`, `ReflectionClass`, `Exception`, `ExceptionListener`, `IssuesLogService`, tests,
  three skills, AGENTS.md), `IssuesCaptureSubscriber` (priority 100 before `ExceptionListener`), the OpenAPI error
  responses (`Path` reflects the exception class) and the issues query backends (text filters).
- Verified against code: the `mixed` branch runs before the type-match check and takes any value; `stdClass` becomes
  an array recursively, other objects stay; with `sanitizeInput` string values run through
  `Datafilter::sanitizeInput()`, array keys do not. `logThrowable()` stores the `event.id` of its context in the
  WeakMap after the line is written; `markLogged()` stores `true`, so `findEventIdOfLoggedThrowable()` answers null.
  `ExceptionListener` fills `incidentId` only for a DDD `Exception` with code >= 500; a null property is left out of
  the body (tests: 4xx and unlogged 5xx bodies unchanged).
- Gaps fixed (knowledge): (1) `ddd-endpoint-specialist` said "an answer of 500 or above" carries the id; it is the
  answer of a DDD exception only (a non-DDD throwable keeps Symfony's response); stated, with the cases without an id
  (capture off, own logging, `markLogged()` only), that a null id is left out, and that the generated OpenAPI lists
  `incidentId` as an optional field of every documented error response, 4xx included. (2) `ddd-issues-log-specialist`
  did not say how to find the line from an id: on Loki `app:issues:search --text=<incidentId>` matches the whole line;
  on Elasticsearch / OpenSearch the text filter reads only message fields, so the backend is queried by `event.id`
  directly. (3) `ddd-serializer-specialist`: array keys of a `mixed` value are not sanitized, the value is still
  foreign input, and a Troubleshooting row for the old error text.
- Skills new or updated, their `description` triggers: no new skill. `ddd-serializer-specialist`,
  `ddd-endpoint-specialist`, `ddd-issues-log-specialist` body text only; their descriptions are at 1,018–1,021
  characters (limit 1,024), no trigger added; the trigger questions below route correctly without one.
- References and READMEs updated: none needed; README names no exception body shape and no `mixed` rule.
- Stale knowledge removed: searched skills, references, README and AGENTS.md for `mixed`, "needs to be of type",
  `stdClass`, "free-form", `{"error"`, 5xx / 502 / `BadGateway`, `event.id` / `eventId`. No text said `mixed` is
  refused (`ddd-entity-specialist` › "`mixed` documents as unconstrained" still holds); the 503 and 429 body texts
  in `ddd-endpoint-specialist` stay true (429 is not a DDD exception; a logged 503 adds `incidentId`, which the
  incident-id paragraph above it covers). No symbol renamed or removed; no package links to a changed section.
- Standards (`ddd-standards`): no setting, env variable, secret, token or HMAC format added. `incidentId` is the
  existing `event.id` UUID, no new identifier scheme. Untrusted input: a `mixed` value keeps the body sanitizing (or
  `#[KeepRawInput]`), so no new raw path.
- Server messages: no new exception text; see Gate.

## Trigger questions

A session given only the skill descriptions; the skill it picked:

| Question | Picked | Expected |
|---|---|---|
| My request DTO has `public mixed $payload`; posting a JSON object fails with "needs to be of type mixed, but object provided". What does a mixed property accept? | ddd-serializer-specialist | ddd-serializer-specialist |
| I want a request DTO field that takes an arbitrary JSON value (string, number, list or object). How do I declare it and what PHP value do I get? | ddd-endpoint-specialist | ddd-endpoint-specialist or ddd-serializer-specialist (the endpoint table points to the serializer) |
| Our API answered a user with a 500 and a field `incidentId`. How do I find the matching log line? | ddd-issues-log-specialist | ddd-issues-log-specialist |
| A controller calls an upstream API that fails; what do I throw so the client gets a 502 with an incident id? | ddd-endpoint-specialist | ddd-endpoint-specialist |

## Gate

Run on a scratch clone of the working tree with `composer.json` at 4.8.0 (the repository keeps 4.7.5; the release
commit bumps it):

- `bin/ddd-knowledge-check release`: coverage since v4.7.5: 4 new symbols (4 members of classes the tag had), 4 named
  by the knowledge, 0 left out, 0 not named; consistency: 1634 symbols and 45 links checked, 0 findings; OK.
- `bin/ddd-server-messages build --check`: 42 server messages, 0 problems.
- `vendor/bin/phpunit`: 2040 tests, 22957 assertions, 24 skipped, no failures.
