---
name: ddd-message-handler-specialist
description: "Symfony Messenger in mgamadeus/ddd. Covers AppMessage and slim AppMessageHandler pairs, the bool async pattern, auth context, fresh worker state per message, the workspace-origin guard, transports and routing, supervisor consumers, worker recycling limits, the worker list (workers.yaml) and worker monitoring with app:workers:* commands (check, list, overview, transport, history, processes, runs, queues, stats, sample, restart), WorkersOverviewService, admin endpoints and screen guide, and recording a run (MessageDispatchCapture, RecordedRunMessageQueue, the write-statement audit). Use when adding an async job, a worker switches tenant databases, wiring a transport or consumer, messages wait and nothing consumes them, workers crash-loop or run stale config, state leaks between messages, a message refused for another workspace, which message fails or is slow, restarting workers, a process shows LOST, SILENT or BUSY, building a workers admin screen, or capturing and replaying dispatches or database writes."
metadata:
  author: mgamadeus
  version: "2.2.0"
  framework: mgamadeus/ddd
---

# DDD Message Handler Specialist

Symfony Messenger in `mgamadeus/ddd`: the message and its handler, the transport and its consumer, the worker list,
and the worker monitoring. This file holds the rules and the map; read the reference file of your task before you
write or run anything.

## Rules that always hold

- **The handler is a thin dispatcher** (about 20–30 lines): set the auth context, load by id, call ONE service method
  with `async: false`, catch and log. No business logic, no helper methods with logic.
- **The logic lives in a service method with `bool $async`**: `true` dispatches the message and returns, `false` does
  the work. The caller decides.
- **Payload = ids and primitives.** The handler reloads the entity.
- **Raise the memory limit, never set it:** `DDDService::instance()->raiseMemoryLimitToAtLeast('512M')`, not
  `ini_set('memory_limit', …)` — a handler may run in-process from a command with a higher limit.
- **`$this->setAuthAccountFromMessage($message)` first**, in every handler.
- **Never reset state in a handler.** The framework gives every consumed message fresh process state (database
  session, unit of work, entity registries, `throwErrors`). State of your own: a `WorkerStateResetterInterface`
  service. A checked lookup uses `enableThrowErrors()` / `restoreThrowErrors()` in `finally`.
- **No workspace logic in a handler.** Each checkout has its own broker vhost; a message another workspace dispatched
  is refused, never rerouted.
- **`#[AsMessageHandler(fromTransport: …)]` names a transport that exists** and that the message is routed to; a
  wrong name disconnects the handler without an error.
- **The worker list (`config/system/workers.yaml`) is the source of truth** for which transport gets workers. A new
  transport gets a consumer entry; `app:workers:check` in CI finds a transport without one.
- **After a code or transport change: `cache:clear` before the workers restart.** A `--no-debug` worker does not
  rebuild its container.
- **The framework observes workers and asks for a restart.** It never starts, stops or scales a process.
- **A worker that switches database scopes** (one database per tenant) gets a fail-closed reset on every switch
  (`WorkerStateReset`; a failed part stops the job), and runs without the worker monitoring.
- **The monitoring is off by default** (`Common.Workers` `enabled`) and needs its four tables and
  the sampler every minute. One monitoring per database: of several hosts sharing one database, exactly one enables
  it (`references/monitoring-and-settings.md`).
- Never `private`; services from the container, never cached in a property.

## Task or symptom → reference

| Task or symptom | Read |
|---|---|
| Write a message, a handler, the service method; checklist | [references/writing-messages-and-handlers.md](references/writing-messages-and-handlers.md) |
| State leaks between messages, stale reads in a worker, own state to reset, a worker switching tenant databases (fail-closed reset), a message refused for another workspace, a missing workspace vhost, `app:process-cli-message` | [references/worker-state-and-workspace-origin.md](references/worker-state-and-workspace-origin.md) |
| Add a transport and routing, a supervisor consumer, the stale-container trap, own cache dir for a worker pool | [references/transports-routing-and-consumers.md](references/transports-routing-and-consumers.md) |
| `workers.yaml` keys, `app:workers:check` codes, `--limit` / `--time-limit` / `--memory-limit`, `busySilentSeconds` | [references/worker-list-and-limits.md](references/worker-list-and-limits.md) |
| Switch the monitoring on, its settings, what is stored, transport and process states, `WorkersOverviewService`, the admin controller | [references/monitoring-and-settings.md](references/monitoring-and-settings.md) |
| Ask what the workers do or did: failing or slow messages, throughput, processes, queue counts; JSON shapes | [references/console-for-agents.md](references/console-for-agents.md) |
| Build a workers admin screen: endpoints, payloads, rules | [references/admin-screen-guide.md](references/admin-screen-guide.md) |
| Wireframes and component sketches of that screen (live row, throughput table, charts, restart flow, wording) | [references/admin-screen-examples.md](references/admin-screen-examples.md) |
| Nothing consumes, crash loops, LOST / SILENT / BUSY after a kill, nothing is written, gaps in a chart | [references/troubleshooting.md](references/troubleshooting.md) |
| Record and replay a run: keep dispatches instead of sending them, run them in-process, audit the statements that write, compare two runs | [references/recorded-runs.md](references/recorded-runs.md) |

## Commands

`php bin/console app:workers:<name>` — reads take `--format=json` (the payload of the matching admin endpoint):

| | |
|---|---|
| `check`, `list` | the worker list against the Messenger configuration (exit 1 on an error) / as the framework reads it |
| `overview`, `transport T`, `history` | now and the last hour / one transport over time / all transports over time |
| `processes`, `runs` | which processes ran and why they stopped / which messages failed, with which error |
| `queues`, `stats` | waiting messages at the broker right now (works with the monitoring off) / totals per message class |
| `sample`, `restart [T]` | one sample plus prune (every minute) / ask the live processes to stop after their message |

`app:process-cli-message` replays one serialized message by hand.

## Cross-Reference

- The service behind a handler, `enableThrowErrors()`: `ddd-service-specialist` · loading by id: `ddd-entity-specialist`
- Console commands, Crons (the sampler): `ddd-cli-command-specialist`
- The monitoring's tables: `ddd-database-schema-diff-specialist` · errors of a message run: `ddd-issues-log-specialist`
