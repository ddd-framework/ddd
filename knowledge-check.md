# Knowledge check 4.15.0

Version: 4.15.0
Since: v4.14.0

## Changelog entries

- **A throwable of private content stays private after the scope.** `IssuesLogService::runInPrivateContentScope()` runs work inside the scope and marks a throwable that leaves it (`markPrivateContentThrowable()`, `isPrivateContentThrowable()`): its later logging (the capture of an uncaught error) is reduced like inside the scope. `describeThrowableForRecord()` gives the text a record may keep; the worker monitoring's `errorMessage` uses it. No host step. — `ddd-issues-log-specialist` › "Private content" (paragraph "A throwable that leaves the work": `runInPrivateContentScope()`, marking, the plain pair does not mark, `describeThrowableForRecord()` for records); `ddd-message-handler-specialist` › `references/monitoring-and-settings.md` › "What is stored" (`errorMessage` / `lastErrorMessage` of a private-content throwable); `ddd-service-specialist` › "Structured Error Logging" (pointer)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `IssuesLogService::describeThrowableForRecord()` | src/Infrastructure/Services/IssuesLogService.php | .claude/skills/ddd-issues-log-specialist/SKILL.md |
| `IssuesLogService::isPrivateContentThrowable()` | src/Infrastructure/Services/IssuesLogService.php | .claude/skills/ddd-issues-log-specialist/SKILL.md |
| `IssuesLogService::markPrivateContentThrowable()` | src/Infrastructure/Services/IssuesLogService.php | .claude/skills/ddd-issues-log-specialist/SKILL.md |
| `IssuesLogService::runInPrivateContentScope()` | src/Infrastructure/Services/IssuesLogService.php | .claude/skills/ddd-issues-log-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-issues-log-specialist` (the new paragraph was moved behind the scope description it had split, and now says that `enterPrivateContentScope()` / `finally` does not mark a leaving throwable and that a throwable logged inside a scope is marked too); description unchanged, it already names "private content scope" and "Use when … keeping private content out of the logs"; `ddd-service-specialist` (pointer names `runInPrivateContentScope()`), description unchanged
- References and READMEs updated: `ddd-message-handler-specialist` › `references/monitoring-and-settings.md` (the error text of a message run and of a statistics bucket is class and place for a private-content throwable); README and AGENTS.md need no change (neither describes the issues log redaction or the message-run error text)
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no symbol renamed or removed. The monitoring reference and the admin screen guide named `errorMessage` / `lastErrorMessage` as fields without saying where the text comes from; the monitoring reference now says it, the screen guide's field list stays correct. The "Private content" section implied the enter/restore pair covers every logging of the work; it now says a throwable logged after the scope needs `runInPrivateContentScope()` or a manual mark
- Trigger questions (1–2 per feature, a fresh session picks the right skill): "A message handler summarises an encrypted conversation and throws; the worker capture logs it after our scope is closed and the conversation text shows up in the issues log and in the workers screen — how do we keep it out?" → `ddd-issues-log-specialist` (description: "private content scope", "keeping private content out of the logs") › "Private content" (`runInPrivateContentScope()`, `describeThrowableForRecord()`). "Why does a failed message run show only `RuntimeException at …:42` as its error?" → `ddd-message-handler-specialist` (description: "which message fails or is slow") › `references/monitoring-and-settings.md`
