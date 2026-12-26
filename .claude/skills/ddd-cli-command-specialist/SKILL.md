---
name: ddd-cli-command-specialist
description: "Create Symfony console commands in mgamadeus/ddd AND use its built-in CLI commands: app:db:read (read-only SQL over stored rows, no raw PDO one-liners), app:entity:show-sql (generated DDL), app:entity:list, app:generate-doctrine-models-for-entities, app:process-cli-message, app:crons:list / execute / upsert (--dryRun) / activate / deactivate / executions; the crons admin endpoints (CronsControllerTrait: list, runs, timeline, CRUD, run now, CronSchedulable) and screen guide. Covers running bin/console as the PHP-FPM user (never root), command structure, options, admin auth context, service access, SymfonyStyle output, progress bars, batch jobs, limits, signals. Use when writing a console command, inspecting database content or entity DDL from the CLI, regenerating Doctrine models, processing a CLI message, registering, changing, pausing or resuming a cron job, checking why a cron failed, mounting a crons admin API or building its screen, or Could not create proxy directory after a root console run."
metadata:
  author: mgamadeus
  version: "1.0.2"
  framework: mgamadeus/ddd
---

# DDD CLI Command Specialist

Symfony console commands within the DDD Core framework (`mgamadeus/ddd`).

## When to Use

- Creating new console commands for data processing, maintenance, or automation
- Implementing batch operations (imports, recalculations, migrations)
- Creating scheduled/cron-triggered jobs
- Understanding command structure and output patterns
- Running the framework's built-in commands — `app:db:read` (read-only SQL over stored rows), `app:entity:show-sql` / `app:entity:list` (entity DDL and discovery), doctrine-model generation, CLI message processing, cron registration (`app:crons:upsert`) and cron run history (`app:crons:executions`) — see [Framework-Provided Commands](#framework-provided-commands) below

## Namespace & Location

**Framework commands:** `DDD\Symfony\Commands\{Base|Common}\`
**Application commands:** `App\Symfony\Commands\{Domain}\`

**Directory structure:**
```
src/Symfony/Commands/
+-- Base/
|   +-- Database/ShowEntitySql.php, ListEntities.php, RunReadOnlyQuery.php (app:db:read), FillMissingUpdatedFromCreated.php
|   +-- DoctrineModels/CreateDoctrineModels.php
|   +-- Messages/ProcessCLIMessage.php
+-- Common/
|   +-- Crons/CronsExecute.php, CronsList.php
```

Application commands follow the same pattern under `src/Symfony/Commands/{Domain}/`.

---

## Command Template

```php
<?php
declare(strict_types=1);

namespace {Namespace}\Symfony\Commands\{Domain};

use DDD\Infrastructure\Services\AuthService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:domain:action-name',
    description: 'Short description of what the command does'
)]
class ActionNameCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('worldId', null, InputOption::VALUE_REQUIRED, 'The World ID')
            ->addOption('dateFrom', null, InputOption::VALUE_OPTIONAL, 'Start date (Y-m-d)')
            ->addOption('dryRun', null, InputOption::VALUE_NONE, 'Preview changes without applying');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        ini_set('memory_limit', '1024M');
        set_time_limit(3600);

        // 1. Set up admin auth context for CLI operations
        $defaultAccount = DDDService::instance()->getDefaultAccountForCliOperations();
        if ($defaultAccount) {
            AuthService::instance()->setAccount($defaultAccount);
        }

        // 2. Parse input
        $worldId = (int) $input->getOption('worldId');
        $symfonyStyle = new SymfonyStyle($input, $output);

        // 3. Execute business logic via service
        try {
            /** @var MyService $myService */
            $myService = MyEntities::getService();
            $myService->throwErrors = true;
            $myService->doWork($worldId, $symfonyStyle);

            $symfonyStyle->success('Operation completed successfully.');
            return Command::SUCCESS;
        } catch (\Throwable $t) {
            $symfonyStyle->error($t->getMessage());
            return Command::FAILURE;
        }
    }
}
```

---

## Critical Patterns

### Run `bin/console` as the PHP-FPM / worker user — never as root

Every `bin/console` call — `cache:clear`, any `app:*` command, composer scripts that boot the kernel
(`post-install-cmd`, `post-update-cmd`) — runs as the SAME user as PHP-FPM and the workers. A run as root in a container
whose FPM runs as `www-data` rebuilds `var/cache` as root; FPM, the workers and `issues-sync` then cannot write it and
fail (HTTP 500) with:

```
Could not create proxy directory "…/var/cache/<env>/doctrine/orm/Proxies".
… must be writable …
```

```bash
# in the container (a plain `kubectl exec` / `docker exec` is root):
su -s /bin/sh www-data -c 'cd /var/www/app && php bin/console cache:clear --no-debug'
# repair after a root run: give the cache back to the FPM user (uid:gid of www-data, e.g. 33:33)
chown -R 33:33 var/cache
```

Tooling that opens a shell or runs console commands in a container (dev-env helpers, CI steps, cron wrappers) switches
to that user first.

### Admin Auth Context Setup

CLI commands run without an HTTP request, so there's no authenticated user. Most commands need admin privileges to access entities:

```php
$defaultAccount = DDDService::instance()->getDefaultAccountForCliOperations();
if ($defaultAccount) {
    AuthService::instance()->setAccount($defaultAccount);
}
```

This loads a pre-configured admin account (from env/config) and sets it as the authenticated user for the command's execution context. **Without this, entity rights restrictions will block most queries.**

### Memory & Time Limits

Set appropriate limits based on the operation:

```php
ini_set('memory_limit', '1024M');   // Standard batch operations
ini_set('memory_limit', '2048M');   // Heavy operations (geo processing, large imports)
set_time_limit(3600);               // 1 hour for large batch jobs
set_time_limit(120);                // 2 minutes for quick operations
```

### Service Access

Use the same patterns as the rest of the framework:

```php
// Via Entity shorthand
$myService = MyEntities::getService();

// Via DDDService
/** @var MyService $myService */
$myService = DDDService::instance()->getService(MyService::class);
```

**Never** instantiate services directly with `new`.

### Overriding a framework or module command — names are inherited

`#[AsCommand]` is not inherited by PHP, but the framework passes the names on (`FrameworkCommandsYieldPass`):

- **By class.** A command of the application (or of another package) whose class EXTENDS a command of the framework or
  of a registered DDD module replaces it: the package's service is removed, and the subclass is registered under ALL
  names of the package command (name and aliases) after its own — its own primary name first, each name once. A
  subclass without `#[AsCommand]` takes over the package command's name, aliases and description.
- **Repeat `#[AsCommand]` only to ADD a name.** A subclass that copies the package's name freezes it: when the package
  renames the command (old name kept as alias), the copy still works and the new name — the one package code starts by
  constant — reaches the subclass too. Leave the attribute out unless the host needs a name of its own.
- **By name.** An application command sharing a name with a framework command (class under `DDD\Symfony\Commands\`,
  module commands there included) still replaces it without extending it.
- A package command is a class of Core's `src/` (or below `DDD\Symfony\Commands\`) or a class file below a module's
  `getSourcePath()`. Two commands of the same package extending each other are not affected. Two application
  subclasses of one package command both get its names; the last registered wins each shared name — keep one.

```php
// no #[AsCommand]: replaces the module command and is registered under its name and every alias it declares
class AgentEvalSuiteCommand extends \DDD\Symfony\Commands\Agents\AgentEvalSuiteCommand
{
    protected function configure(): void { parent::configure(); /* host options */ }
}
```

---

## Arguments & Options

### Arguments (Positional, Required by Default)

```php
use Symfony\Component\Console\Input\InputArgument;

$this->addArgument('operation', InputArgument::REQUIRED, 'The operation to execute');
$this->addArgument('file', InputArgument::OPTIONAL, 'Optional file path');
```

### Options (Named, Prefixed with --)

```php
use Symfony\Component\Console\Input\InputOption;

// Required value
$this->addOption('worldId', null, InputOption::VALUE_REQUIRED, 'The World ID');

// Optional value with default
$this->addOption('dateFrom', null, InputOption::VALUE_OPTIONAL, 'Start date', date('Y-01-01'));

// Boolean flag (no value)
$this->addOption('dryRun', null, InputOption::VALUE_NONE, 'Preview without applying');

// With shortcut
$this->addOption('suite', 's', InputOption::VALUE_OPTIONAL, 'Test suite name');
```

### Reading Input

```php
$operation = $input->getArgument('operation');
$worldId = (int) $input->getOption('worldId');
$dateFrom = $input->getOption('dateFrom') ?? date('Y-01-01');
$dryRun = $input->getOption('dryRun');  // bool for VALUE_NONE
```

---

## Output Patterns

### SymfonyStyle (Preferred for Formatted Output)

```php
$symfonyStyle = new SymfonyStyle($input, $output);

$symfonyStyle->title('Command Title');
$symfonyStyle->section('Section Name');
$symfonyStyle->success('Operation completed.');
$symfonyStyle->error('Something failed.');
$symfonyStyle->warning('Check the results.');
$symfonyStyle->note('Additional info.');
$symfonyStyle->text('Regular text output.');
$symfonyStyle->newLine();
```

### Tables

```php
use Symfony\Component\Console\Helper\Table;

$table = new Table($output);
$table->setHeaders(['Name', 'Status', 'Created']);
foreach ($items as $item) {
    $table->addRow([$item->name, $item->status, $item->created?->format('Y-m-d H:i:s') ?? '-']);
}
$table->render();
```

### Progress Bars (for Batch Operations)

```php
$symfonyStyle->progressStart(count($items));
foreach ($items as $item) {
    // process item...
    $symfonyStyle->progressAdvance();
}
$symfonyStyle->progressFinish();
```

### Direct Output (Simple Status Messages)

```php
$output->writeln("Processing entity {$entity->id}...");
$output->writeln("<info>Done.</info>");
$output->writeln("<error>Failed: {$error}</error>");
```

### Passing Output to Services

Services can accept `OutputInterface` or `SymfonyStyle` to provide progress feedback during long operations:

```php
// In command
$myService->recalculateAll($worldId, $symfonyStyle);

// In service
public function recalculateAll(int $worldId, ?SymfonyStyle $output = null): void
{
    $entities = $this->findAll();
    $output?->progressStart($entities->count());
    foreach ($entities->getElements() as $entity) {
        // process...
        $output?->progressAdvance();
    }
    $output?->progressFinish();
}
```

---

## Common Command Types

### Data Processing / Recalculation

```php
#[AsCommand(name: 'app:recalculate-journals', description: 'Recalculates journals for current year')]
class RecalculateJournals extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('worldId', null, InputOption::VALUE_OPTIONAL, 'Limit to specific World')
            ->addOption('year', null, InputOption::VALUE_OPTIONAL, 'Year', date('Y'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        ini_set('memory_limit', '1024M');

        $defaultAccount = DDDService::instance()->getDefaultAccountForCliOperations();
        AuthService::instance()->setAccount($defaultAccount);

        $symfonyStyle = new SymfonyStyle($input, $output);
        $journalsService = Journals::getService();
        $journalsService->recalculateForYear(
            (int) $input->getOption('year'),
            $input->getOption('worldId') ? (int) $input->getOption('worldId') : null,
            $symfonyStyle
        );

        return Command::SUCCESS;
    }
}
```

### Scheduled / Cron Jobs

```php
#[AsCommand(name: 'app:send-scheduled-notifications', description: 'Sends pending scheduled notifications')]
class SendScheduledNotifications extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        ini_set('memory_limit', '2048M');

        $defaultAccount = DDDService::instance()->getDefaultAccountForCliOperations();
        AuthService::instance()->setAccount($defaultAccount);

        $notificationsService = Notifications::getService();
        $notificationsService->sendScheduledNotifications();

        return Command::SUCCESS;
    }
}
```

**How a Cron row runs** (`app:crons:execute`, every minute): each due, active Cron runs its command in a child
process. One Cron never blocks itself or the tick, and every failure reaches the issues log as ERROR (section CLI,
context `cronName`, `cronId`, `cronCommand`; one issues group per Cron and kind):
- a command this application does not register is caught before any execution row: one ERROR (at most hourly per
  Cron, kind `KIND_COMMAND_NOT_REGISTERED`), the next slot advanced, the next Cron runs — the row stays active until an
  operator switches it off (`app:crons:deactivate`, which never checks the command) or deletes it;
- a non-zero exit or a timeout closes the execution as FAILED and logs `exitCode` / `timedOut` and the output's last
  2 000 characters; a throwable is logged as itself;
- the bookkeeping stamps (`lastExecutionStartedAt`, `nextExecutionScheduledAt`) are partial writes without entity
  validation, and every way out after the RUNNING row closes it and advances the slot.
- a runner killed mid-run (a rollout replaced its container) leaves no Cron blocked for long: a runner that gets
  SIGTERM / SIGQUIT (the stop signal of the official PHP images) / SIGINT / SIGHUP stops the command and closes its execution as FAILED naming the signal; a row whose runner
  died without a signal (SIGKILL) is closed as FAILED ("Abandoned") by the next tick once it is older than the timeout
  per command (360 s) plus 60 s — a command never runs longer, so such a row has no runner any more.
A command that should fail its Cron exits non-zero (`Command::FAILURE`) and writes the reason to stderr.

### Import / Migration

```php
#[AsCommand(name: 'app:import-data', description: 'Imports data from config or external source')]
class ImportData extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('operation', InputArgument::REQUIRED, 'Import operation')
            ->addOption('dryRun', null, InputOption::VALUE_NONE, 'Preview only');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        ini_set('memory_limit', '1024M');
        set_time_limit(3600);

        $defaultAccount = DDDService::instance()->getDefaultAccountForCliOperations();
        AuthService::instance()->setAccount($defaultAccount);

        $operation = $input->getArgument('operation');
        $symfonyStyle = new SymfonyStyle($input, $output);

        match ($operation) {
            'allergens' => Allergens::getService()->importFromConfig(),
            'ingredients' => Ingredients::getService()->importFromConfig(Allergens::getService()),
            default => $symfonyStyle->error("Unknown operation: {$operation}"),
        };

        $symfonyStyle->success("Import '{$operation}' completed.");
        return Command::SUCCESS;
    }
}
```

### Async Dispatch (Trigger Background Processing)

```php
#[AsCommand(name: 'app:process-geo-hashes', description: 'Dispatches geo hash processing for tracks')]
class ProcessGeoHashes extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        ini_set('memory_limit', '2048M');

        $defaultAccount = DDDService::instance()->getDefaultAccountForCliOperations();
        AuthService::instance()->setAccount($defaultAccount);

        // Dispatch async -- the actual work happens in message handlers
        $tracksService = Tracks::getService();
        $tracksService->processGeoHashesForTracks(async: true);

        $output->writeln('<info>Async processing dispatched.</info>');
        return Command::SUCCESS;
    }
}
```

---

## Advanced Patterns

### Signal Handling for Graceful Interruption

For long-running batch operations, handle SIGINT for clean shutdown:

```php
protected function execute(InputInterface $input, OutputInterface $output): int
{
    $interrupted = false;
    if (function_exists('pcntl_signal')) {
        pcntl_signal(SIGINT, function () use (&$interrupted, $output) {
            $output->writeln("\n<comment>Interrupt received, finishing current item...</comment>");
            $interrupted = true;
        });
    }

    foreach ($items as $item) {
        if ($interrupted) {
            break;
        }
        // process item...
        if (function_exists('pcntl_signal_dispatch')) {
            pcntl_signal_dispatch();
        }
    }

    return Command::SUCCESS;
}
```

### Distributed Execution via Fraction Parameter

For commands that run on multiple servers or schedules:

```php
$this->addOption('fraction', null, InputOption::VALUE_OPTIONAL, 'Fraction of items to process (0.0-1.0)', '1');

// In execute:
$fraction = (float) $input->getOption('fraction');
$totalConnections = count($connections);
$connectionsToProcess = (int) ceil($totalConnections * $fraction);
$connections = array_slice($connections, 0, $connectionsToProcess);
```

Run `* * * * * app:import --fraction=0.25` four times per hour to cover all items.

---

## Framework-Provided Commands

The DDD Core framework ships these commands — run them via the consuming app's `bin/console`.

### Schema & content inspection — the SQL an entity produces, and the rows in the database

The three built-in read-only introspection commands: the first two read **structure** (entities, generated DDL), the third reads **content** (rows).

| Command | Arguments | Purpose |
|---------|-----------|---------|
| `app:entity:show-sql [entity]` | `entity` (optional): short name (`Account`) or FQN; omit ⇒ every entity | Prints the generated `CREATE TABLE` + index / foreign-key DDL for the entity, derived from its attributes (a relation with `#[DatabaseForeignKey(applyForeignKeyConstraint: false)]` gets its column and index, no FOREIGN KEY). **Read-only — executes nothing.** The fastest way to see the *exact* schema an entity maps to: default per-column indexes, FK indexes, spatial/vector/fulltext indexes, and trait columns (`id`, `created`/`updated`). |
| `app:entity:list [filter]` | `filter` (optional): case-insensitive substring over name / table / FQN | Lists every DB-mapped entity with its SQL table name and FQN. Use it to discover entity names/tables before `show-sql`. STI subclasses are shown as folding into their parent table. |
| `app:db:read "<statement>" [--scope=DEFAULT\|LEGACY_DB] [--limit=200] [--format=json\|table]` | `statement` (required): ONE read-only SQL statement | Reads database **content** (rows) — the counterpart to the two structure commands above. Runs ONE read-only statement (`SELECT` / `WITH` / `SHOW` / `EXPLAIN` / `DESCRIBE` / `DESC`) against a Doctrine connection and prints the rows (JSON on stdout by default; `--format=table` for a console table). Writes, a second `;`-statement, `INTO OUTFILE`/`DUMPFILE` and the shared-lock clauses (`LOCK IN SHARE MODE`, `FOR SHARE`) are rejected before a connection opens; everything else runs inside one `START TRANSACTION READ ONLY` that is rolled back, so a writing stored function or `FOR UPDATE` is refused by the database (error 1792). A `LIMIT` is appended to row-returning statements that carry none. A scope without `PLATFORM_DB_<SCOPE>_HOST` (or without its `Base.Database.scopes.<SCOPE>.driver` setting) is reported as not configured (exit 2) — where the legacy tables live in the default database, use `--scope=DEFAULT`. A scope whose configuration is refused (e.g. an invalid `statementTimeoutSeconds`, a timeout on a pooled PostgreSQL scope) is reported with the refusal's reason (`EntityManagerFactory::findScopeConfigurationRefusalReason()`, exit 2). A SELECT-only DB user is still the strongest boundary. |

```bash
# What SQL does the Account entity generate?
php bin/console app:entity:show-sql Account
# Ambiguous short name? pass the fully-qualified class name:
php bin/console app:entity:show-sql 'DDD\Domain\Common\Entities\Accounts\Account'
# The whole target schema (all entities):
php bin/console app:entity:show-sql
# Find an entity / its table name:
php bin/console app:entity:list memory
# Read actual ROWS (content, not schema) — read-only, LIMIT auto-appended:
php bin/console app:db:read "SELECT id, email FROM users WHERE id = 581"
# Console table instead of JSON; SHOW/EXPLAIN/DESCRIBE carry their own row count (no LIMIT added):
php bin/console app:db:read "SHOW COLUMNS FROM user_subscriptions" --format=table
```

> **Agentic tip:** when reasoning about an entity's persistence, run `app:entity:show-sql <Entity>` to see the *exact* DDL the generator emits instead of guessing from the PHP; to inspect the actual stored data, `app:db:read "SELECT …"` (read-only by construction — writes rejected, one statement in a READ ONLY transaction, LIMIT enforced; a SELECT-only DB user is still the strongest boundary). For *how* those indexes/columns are decided, see `ddd-entity-specialist` → "Database Indexes & Virtual Columns"; for migrating a live database to this target schema, see `ddd-database-schema-diff-specialist`.

### Code generation, messaging, scheduling

| Command | Arguments | Purpose |
|---------|-----------|---------|
| `app:db:fill-missing-updated-from-created [--dry-run] [--table=<name> …] [--batch-size=5000]` | — | Sets `updated = created` on rows whose ChangeHistory `updated` is NULL and `created` set (rows inserted by releases that wrote `updated` only on an update) in every table of a DB entity with ChangeHistory, excluded tables left out. MariaDB and PostgreSQL, idempotent, one UPDATE per id window; a table or column the database lacks is skipped. `--dry-run` counts only. Service: `ChangeHistoryUpdatedTimeBackfillService` (`fillMissingUpdatedFromCreated()` over the entity tables, `fillMissingUpdatedFromCreatedInTables()` over named tables) returns `UpdatedTimeBackfillTableResults`, one `UpdatedTimeBackfillTableResult` per table (`rowsMissingUpdated`, `rowsFilled`, `skippedReason`). |
| `app:generate-doctrine-models-for-entities` | — | Generates `DB*Model.php` Doctrine model classes from entity attributes (wired into the apps' composer `post-update-cmd`) |
| `app:process-cli-message <message> [--useTempFile]` | `message` (required), `--useTempFile` (flag) | Decodes an `AppMessage` and invokes its handler (cross-workspace / CLI message handling) |
| `app:crons:execute` | — | The tick: runs every Cron row whose `nextExecutionScheduledAt` has passed, each in a child process via `Cron::execute()`, and records a `CronExecution`. Rows live in the `Cron` / `CronExecution` entities. A command that exceeds the timeout (360 s) or cannot start is closed as `FAILED` with its stdout, stderr and a `[cron executor] …` reason, and the Cron still moves to its next slot; one failing Cron never stops the others of the tick. |
| `app:crons:list` | — | Lists all registered cron jobs with status; the column `Command registered` shows `NO` for a Cron whose command this console does not register (a release removed it), and a warning below the table names those Crons with the way out (`app:crons:deactivate`, or delete) |
| `app:crons:upsert --name="<unique name>" [--description=… --schedule="*/5 * * * *" --command="app:x:y --flag" --active=1\|0] [--dryRun]` | `--name` (required) | Creates or updates ONE Cron, addressed by its unique name: absent → created (`--description`, `--schedule`, `--command` required), present → only the options passed change. The **entity** validates (expression grammar, the command must exist in THIS console, description 16 to 255 chars) and the violations are printed before anything is written; `--dryRun` shows the resulting row and writes nothing. A new or re-scheduled Cron gets `nextExecutionScheduledAt` computed from the expression, so the next tick picks it up at its next slot. The command check runs in the console that executes the upsert, also with `--active=0` on a NEW Cron: a Cron cannot be registered before that console has the command's code. **An existing Cron switched off (`--active=0`) that keeps its command is never refused for its command** — a Cron whose command a release removed can be switched off; switching on (`--active=1`) and a changed command are checked (`Cron::isCommandRegistrationCheckRequired()`, used by `CronCommandConstraintValidator`). **When the upsert runs on a host that has the code and the tick host does not yet, register with `--active=0` and switch it on after the deploy** (`app:crons:activate`, or `--active=1` here — both re-anchor the next slot). |
| `app:crons:activate "<name>" ["<name>" …] [--dryRun]` · `app:crons:deactivate "<name>" ["<name>" …] [--dryRun]` | `names` (one or several unique Cron names, quoted) | **Switch Crons on or off without re-stating their definition.** Both go through `Cron::activate()` / `Cron::deactivate()`: switching a Cron ON whose stored `nextExecutionScheduledAt` has passed moves it to the schedule's NEXT slot — the tick runs every active Cron whose slot has passed, so a Cron paused for weeks would otherwise fire at the next tick. A slot still ahead is kept. Prints a table per name (active before/after, next execution, result); a name that is not found fails the call (exit 1), an already-matching state counts as unchanged. The entity validation runs also on `--dryRun`: deactivating never checks the command (a Cron whose command a release removed is switched off normally), activating a Cron whose command is not registered is `REFUSED` with the reason (exit 1). No `--all` on purpose. Editing schedule/command/description stays `app:crons:upsert`. |
| `app:crons:executions [--cron=<name\|id>] [--limit=20] [--state=SUCCESSFUL\|FAILED] [--output]` | — | What the scheduler actually DID: recent executions newest first, with start, duration, state and the first output line; `--output` prints each full captured output, which is where a failing command's real error text is. Read-only. Executions are cleaned up after 14 days, so an empty result can also mean "ran longer ago than that". |
| `app:workers:list` / `check` / `sample` / `stats` / `restart` | — | Worker list, its check against the Messenger configuration, and the worker monitoring — see `ddd-message-handler-specialist`. |

### Crons admin endpoints — `CronsControllerTrait`

An admin API mounts the Crons endpoints with one controller (`#[Route('/common/crons')]` + `use CronsControllerTrait;`):
list with health status and runner summary, runs (page, detail with output, timeline), schedulable commands, schedule
preview, create / update / delete, activate / deactivate, run now. Run now makes the Cron due now — the next tick runs
it through `Cron::execute()` (execution row, result, issues log); the command never runs in the request. Only commands
marked `#[CronSchedulable]` (`DDD\Symfony\Commands\Common\Crons\CronSchedulable`) can be scheduled over HTTP. The trait
checks no roles: restrict the path to operators; an account predicate goes into the overridable access hook
`throwForbiddenUnlessCronsAccessAllowed()` (called first by every action, throws `ForbiddenException`). Routes, DTOs, write rules, errors:
[references/crons-admin-endpoints.md](references/crons-admin-endpoints.md); screen:
[references/crons-admin-screen-guide.md](references/crons-admin-screen-guide.md).

**`Could not create proxy directory "…/doctrine/orm/Proxies"` / "must be writable" (HTTP 500, workers crash):** the
cache was rebuilt by another user than PHP-FPM — usually a `bin/console` run as root. `chown -R <fpm uid>:<fpm gid>
var/cache` repairs it; run console commands as the FPM user from then on (see Critical Patterns above). Two processes
creating the directory at the same moment (a cold cache under traffic) are no cause: `EntityManagerFactory::create()`
fails only when the directory is still missing after its own attempt.

**A framework command "is not defined" after `composer update`:** `bin/console --no-debug` (and `APP_ENV=prod`) runs
from a compiled container that is not rebuilt when `vendor/` changes, so commands added by a new Core release stay
unregistered until `php bin/console cache:clear --no-debug` (with the same `APP_ENV`). The debug container notices the
change and rebuilds itself — and does not refresh the non-debug container beside it. The same holds for a script
that boots `new DDDKernel($env, false)` (a check script): it reads the existing non-debug container of that env's
cache directory. After an install, run `cache:clear --no-debug` for that env (no other process writing the cache at
the same time) before such a script. Deployments clear the cache in the image build or the composer `post-install-cmd`.

**The generator output is the model.** A hand-edited `DB*Model.php` is not supported: the next `composer update` regenerates it, and a restore-from-git routine is a bug waiting for the one time it is forgotten. Every deviation must be expressible on the entity — a default the model must not carry is `#[PreserveOnOmission]`, nullability is `#[NotNull]`, column details are `#[DatabaseColumn]`. After an update, `git status -- '*DB*Model.php'` shows only what the entities changed.

---

## Naming Conventions

| Element | Convention | Example |
|---------|-----------|---------|
| Command name | `app:{domain}:{action}` | `app:challenges:recalculate-journals` |
| Class name | PascalCase action | `RecalculateJournals` |
| Options | camelCase | `--worldId`, `--dateFrom`, `--dryRun` |
| Arguments | camelCase | `operation`, `filePath` |

---

## Checklist

- [ ] Uses `#[AsCommand]` attribute with `name` and `description`
- [ ] Sets `memory_limit` and `set_time_limit()` appropriate to the operation
- [ ] Sets admin auth context via `DDDService::instance()->getDefaultAccountForCliOperations()`
- [ ] Uses `SymfonyStyle` for formatted output
- [ ] Returns `Command::SUCCESS` or `Command::FAILURE`
- [ ] Services accessed via service locator (never `new`)
- [ ] Long batch operations use progress bars
- [ ] Error handling with try/catch and formatted error output
- [ ] Never use `private` -- always `protected`
- [ ] Run as the PHP-FPM / worker user (`su -s /bin/sh www-data -c '…'`), never as root

---

## Cross-Reference

- **Service resolution & business logic** — commands are thin entry points that delegate to services; see `ddd-service-specialist`.
- **Async dispatch from a command** — when a command enqueues background work (`async: true`), the message + handler side lives in `ddd-message-handler-specialist`.
- **Loading entities by ID / sets** — see `ddd-entity-specialist` for the `byId` / repository patterns commands use after setting the auth context.
