# Knowledge check 4.14.0

Version: 4.14.0
Since: v4.13.1

## Changelog entries

- **Private content scope of the issues log.** `IssuesLogService::enterPrivateContentScope()` / `restorePrivateContentScope()` / `isPrivateContentScopeOpen()`: while code works on content that must not reach the logs, every issue carries its class and place only (`<Type> at <file>:<line>`, no exception text, no cause messages, no code context or full trace; ids and `IssuesLogService::PRIVATE_CONTENT_KEPT_CONTEXT_KEYS` of the call's context stay); a client issue keeps its name. Grouping is unchanged. No host step. — `ddd-issues-log-specialist` › "Private content" (usage with `finally`, what stays, what the service still adds itself) and › "Privacy, before any sink" (pointer); `ddd-service-specialist` › "Structured Error Logging" (pointer)
- **Proxy directory created by two processes at once.** `EntityManagerFactory::create()` no longer fails with "Could not create proxy directory" (after `mkdir(): File exists`) when another process created the directory between the check and the `mkdir`. No host step. — `ddd-cli-command-specialist` › troubleshooting "Could not create proxy directory" (a concurrent create is no cause; the message means a permission problem); `ddd-composer-update-version` › `references/symfony-7.4-migration.md` (deploy-window note)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `IssuesLogService::PRIVATE_CONTENT_KEPT_CONTEXT_KEYS` | src/Infrastructure/Services/IssuesLogService.php | .claude/skills/ddd-issues-log-specialist/SKILL.md |
| `IssuesLogService::buildPrivateContentThrowableMessage()` | src/Infrastructure/Services/IssuesLogService.php | .claude/skills/ddd-issues-log-specialist/SKILL.md |
| `IssuesLogService::enterPrivateContentScope()` | src/Infrastructure/Services/IssuesLogService.php | .claude/skills/ddd-issues-log-specialist/SKILL.md |
| `IssuesLogService::isPrivateContentScopeOpen()` | src/Infrastructure/Services/IssuesLogService.php | .claude/skills/ddd-issues-log-specialist/SKILL.md |
| `IssuesLogService::restorePrivateContentScope()` | src/Infrastructure/Services/IssuesLogService.php | .claude/skills/ddd-issues-log-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-issues-log-specialist` (body section "Private content" from the change; description now names "private content scope" and "Use when … keeping private content out of the logs", 1,002 characters, no hash; the admin-endpoint action list and "forwarding to Sentry" were shortened, Sentry and `app:issues:forward-sentry` stay named); `ddd-service-specialist` (pointer line); `ddd-cli-command-specialist` (proxy directory troubleshooting); descriptions of the last two unchanged
- References and READMEs updated: `ddd-composer-update-version` › `references/symfony-7.4-migration.md` (the proxy directory race of a cold cache no longer fails from 4.14.0); README and AGENTS.md need no change (neither describes the issues log redaction or the proxy directory)
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no symbol renamed or removed. The "Private content" section claimed every issue carries class and place only; the service still adds its own enrichment (route name, `route_parameters`, `setContextValue()` values, `headerPrefixes` headers, and with `includeQueryString` / `includeRequestBody` the query string and request body) — the section now says so. The "Privacy, before any sink" section described redaction only; it now points to the scope. The proxy directory troubleshooting named only the permission cause and stays correct; the race is added as a non-cause
- Trigger questions (1–2 per feature, a fresh session picks the right skill): "An exception thrown while we decrypt and summarise a user's conversation must not put the conversation text into the issues log — how?" → `ddd-issues-log-specialist` (description: "private content scope", "keeping private content out of the logs"). "Do client errors reported during that work keep their message?" → `ddd-issues-log-specialist` › "Private content" (the name only). "Workers fail with Could not create proxy directory right after a deploy" → `ddd-cli-command-specialist` (description: "Could not create proxy directory after a root console run"), which names the permission cause and rules out the concurrent create
