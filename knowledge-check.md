# Knowledge check 3.62.1

Version: 3.62.1
Since: v3.62.0

## Changelog entries

- **Fixed (`app:crons:execute`):** the runner also handles SIGQUIT, the stop signal of the official PHP images
  (`STOPSIGNAL SIGQUIT`): a runner started as the container command without a shell in front closes its running
  execution as FAILED and advances the slot, as on SIGTERM (`CronsExecute::getSubscribedSignals()`,
  `Cron::closeCronExecutionInProgressOnRunnerStop()`). — CHANGELOG Unreleased; `ddd-cli-command-specialist` › the
  runner rules (killed mid-run bullet); the class documentation of `CronsExecute::getSubscribedSignals()` and
  `Cron::closeCronExecutionInProgressOnRunnerStop()`

## New symbols

None. The change adds a signal to `CronsExecute::getSubscribedSignals()`; no class, method, constant or property is
new.

Removed symbols: none.

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git diff v3.62.0..HEAD` (`CronsExecute`, `Cron`,
  the skill, the changelog) against Symfony Console 7.4's signal path (`Application::doRunCommand()`,
  `SignalRegistry`) and `CronRunnerStopTest`.
- Signal path checked: SIGQUIT is one of the console's application signals; the application's handler dispatches the
  signal event, then calls `handleSignal()` for a subscribed signal. `CronsExecute::handleSignal()` closes the
  execution and answers `128 + signal`, so the runner exits with 131 on SIGQUIT (143 on SIGTERM). Before this change a
  SIGQUIT ended the runner through the application alone (exit 0) and left the row RUNNING until the abandoned-row
  pass. `getSubscribedSignals()` answers `[15, 2, 1, 3]` with pcntl.
- Child stop and grace checked: `closeCronExecutionInProgressOnRunnerStop()` does not depend on the signal it
  receives: the running command gets `Process::stop(STOP_GRACE_SECONDS_ON_RUNNER_STOP)` (3 s, SIGTERM to the child,
  then SIGKILL), the row is closed as ENDED / FAILED, the slot advances, a second signal finds nothing in progress —
  the same for SIGQUIT as for SIGTERM.
- Signal in the output checked: there is no number-to-name mapping. The output reads "The runner received signal 3
  and stopped; the command was stopped with it" (the number, written as is), so SIGQUIT is covered like every other
  signal; `CronRunnerStopTest` asserts `signal 15` for SIGTERM.
- Skills new or updated, their `description` triggers: `ddd-cli-command-specialist` updated in the body (killed
  mid-run bullet names SIGQUIT); its description already names signals and "why a cron failed"; unchanged.
- References and READMEs: no README section names the runner's signals. Stale knowledge: none lists only SIGTERM,
  SIGINT and SIGHUP for the runner except the 3.31.0 entry of `ddd-composer-update-version` ›
  `references/ddd-3.0-migration.md`, which records that release as shipped (history, kept).
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "After a rollout on the official PHP image a cron execution stays RUNNING for minutes" →
     `ddd-cli-command-specialist` (runner rules); answer: since 3.62.1 SIGQUIT closes it at once; before, the next
     tick closes it after 360 s + 60 s.

## Open points

- Not blocking: no test asserts SIGQUIT in `CronsExecute::getSubscribedSignals()` (`CronRunnerStopTest` covers the
  close with SIGTERM only; the list was checked by hand here).
- Not blocking: the skill says the row is closed "naming the signal"; the output carries the signal number
  ("signal 3"), not its name.
