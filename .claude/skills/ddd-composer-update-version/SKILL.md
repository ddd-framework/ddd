---
name: ddd-composer-update-version
description: "Release DDD packages and move apps onto them: knowledge gate before every tag (ddd-knowledge-check, knowledge-check.md), version only at release (PRs: only an Unreleased entry), Conventional Commits, bump, tag (tags never moved), Packagist. Apps pin every mgamadeus/* exactly; freeze = a maintenance branch from the pinned tag; hotfix = patch release, a Composer patch the exception. Covers the platform-flag policy (apps pin config.platform.php, plain composer update -W; broad --ignore-platform-reqs poisons the lock), never release from vendor/, the module release order, the dependency-floor cascade, troubleshooting a version not landing. Use when releasing any DDD package, the knowledge or server-messages check fails, merging a PR that set a version, pinning or moving an app's mgamadeus/* versions, an app lags behind a release, a freeze or hotfix, running composer update in an app, platform flags, propagating a fix through the module chain, or moving an app to Symfony 7.4, php-jwt 7, dompdf 3, Predis 3."
metadata:
  author: mgamadeus
  version: "1.0.0"
---

# DDD Composer Version Update & Release

Bump the version in `composer.json`, commit, push, and tag to trigger a Packagist release.

## When to Use

- Releasing a new version of a DDD package after code changes
- After committing feature/fix changes, to bump version and tag
- When asked to "release", "bump version", "tag", or "publish"
- Running `composer update` in a consuming app after a release, or deciding which platform-req flags to pass (see "Updating Consuming Apps" — default is a plain `composer update -W`, no platform flag)
- Propagating a bugfix through dependent modules (see "Propagating a fix downstream" — requires floor bumps + re-releases, not just `composer update`)

## How Packagist Auto-Update Works

Packagist watches for git tags matching `v*` (e.g., `v2.10.12`). When a tag is pushed, Packagist automatically picks up the new version. The `version` field in `composer.json` must match the tag (without the `v` prefix).

## Release Process

### Step 1: Verify Clean State

> ⚠️ **cwd hazard — run every `git` command in this procedure from the package's OWN source checkout, never from a consuming app's `vendor/mgamadeus/<pkg>` copy.** A `vendor/` copy is **not its own git repository**: `git rev-parse --show-toplevel` there resolves to the *consuming application*, and `git status` / `git tag` / `git push` operate on the app. Following these steps verbatim from a vendor path will commit to, tag, and push the **wrong repository** (e.g. tagging the app `v4.7.0` instead of the package `v2.x`). Confirm your cwd first:
> ```bash
> git rev-parse --show-toplevel   # must be the package repo, NOT a consuming app
> python3 -c "import json; print(json.load(open('composer.json'))['name'])"  # must be the package you're releasing
> ```

```bash
git status
git log --oneline -3
```

Ensure all changes are committed. If there are uncommitted changes, commit them first before bumping the version.

**Prod-mode compile gate (Core releases that touch Symfony constraints, attributes, the kernel, bundles or DI).**
Dev mode hides a whole class of failures: Symfony >= 7.4 instantiates constraint attributes while compiling the
container ONLY when `kernel.debug` is off, so a constructor that reaches the container fatals in prod and nowhere
else. Unit tests, a class-load sweep, `lint:container` in dev and a dev workspace all stay green — v2.70.0 shipped
exactly that way and broke the first prod build. Before tagging, compile a **scratch copy** of one consuming app in
prod mode — never the app checkout itself, not even its vendor and not temporarily:

```bash
cp -a <app> /abs/scratch/app-gate                                       # the copy, never the checkout
rsync -a src/ /abs/scratch/app-gate/vendor/mgamadeus/ddd/src/            # the changed Core into the copy's vendor
cd /abs/scratch/app-gate
APP_ENV=prod APP_DEBUG=0 APP_CACHE_DIR=/abs/scratch/prod-cache php bin/console cache:clear     # must print [OK]
APP_ENV=prod APP_DEBUG=0 APP_CACHE_DIR=/abs/scratch/prod-cache php bin/console lint:container  # must print [OK]
```

New Core dependencies (a `require` change) must be in the copy's vendor as well — `composer require` inside the copy.

`APP_CACHE_DIR` (absolute path, read by `DDDKernel`) keeps the app's own `var/cache` untouched. The cache dir must
start EMPTY — a dump left by an earlier build keeps its error tags.

**Moving an app to ddd 4.0:** follow [references/ddd-4.0-migration.md](references/ddd-4.0-migration.md) — every env variable is renamed (no fallback), settings are read from config only; carry the JWT signing key's value over.

**Moving an app to ddd 3.0:** follow [references/ddd-3.0-migration.md](references/ddd-3.0-migration.md) — a root filter on an expanded collection no longer cuts the collection down; where that shows up and how to keep the old output.

**Moving an app to Symfony 7.4 / ddd 2.70.x:** follow [references/symfony-7.4-migration.md](references/symfony-7.4-migration.md) — every trap the first production upgrades hit, in order.

### Step 2: Determine Version Bump

Read the current version from `composer.json`:

```bash
python3 -c "import json; print(json.load(open('composer.json'))['version'])"
```

**Version format:** `MAJOR.MINOR.PATCH` (e.g., `2.10.11`)

| Change Type | Bump | Example |
|-------------|------|---------|
| Bug fix, minor improvement | PATCH | `2.10.11` -> `2.10.12` |
| New feature, backward-compatible | MINOR | `2.10.11` -> `2.11.0` |
| Breaking change | MAJOR | `2.10.11` -> `3.0.0` |

**Default: bump PATCH** unless the user specifies otherwise.

### Step 3: Update composer.json

```bash
python3 -c "
import json
with open('composer.json', 'r') as f:
    d = json.load(f)
v = d['version'].split('.')
v[-1] = str(int(v[-1]) + 1)  # Bump patch
d['version'] = '.'.join(v)
print(f'Version: {d[\"version\"]}')
with open('composer.json', 'w') as f:
    json.dump(d, f, indent=4, ensure_ascii=False)
    f.write('\n')
"
```

For MINOR bump, replace the version update line with:
```python
v[1] = str(int(v[1]) + 1); v[2] = '0'
```

For MAJOR bump:
```python
v[0] = str(int(v[0]) + 1); v[1] = '0'; v[2] = '0'
```

### Step 4: Commit

```bash
git add composer.json
git commit -m "$(cat <<'EOF'
chore(release): X.Y.Z

Co-Authored-By: Claude <noreply@anthropic.com>
EOF
)"
```

If your environment specifies an exact `Co-Authored-By` trailer (e.g. in the system prompt), use that verbatim instead of the generic line above.

The release commit carries the version files, the changelog heading and `knowledge-check.md`; feature and
documentation changes are their own Conventional Commits before it:

```bash
git add composer.json CHANGELOG.md knowledge-check.md
git commit -m "$(cat <<'EOF'
chore(release): X.Y.Z

Co-Authored-By: Claude <noreply@anthropic.com>
EOF
)"
```

### Step 5a: Knowledge gate (before the tag, every package)

No version is tagged before its knowledge is complete. In order:

1. **With the feature:** the change updates the skill, reference or README that documents the behaviour (the same
   commit; a handoff names its documentation delta).
2. **Knowledge pass:** a session that did not build the change (a fresh one) gets the release's changelog entries and
   the diff since the last tag, and runs `vendor/bin/ddd-knowledge-check report`. The draft takes its entries from
   `## Unreleased` while it has any; run before the bump (`composer.json` still names the released version), it writes
   `Version: TODO`: set the target version there and in the heading. It fills in `knowledge-check.md`:
   each changelog entry → the skill or reference that teaches it; new skill or update of an existing one (its
   `description` triggers, the limits of `ddd-skill-creator`); stale knowledge removed — renamed or deleted symbols,
   contradictions, sections that no longer hold, also in packages that link here.
   The pass also checks the diff against `ddd-standards`: no own variant of a concern that has a standard (an own
   HMAC token or link format, a secret per feature); such a diff goes back before the tag.
3. **Trigger questions:** 1–2 typical questions per feature; a fresh session must pick the right skill. The questions
   and the skill picked go into `knowledge-check.md`.
4. **Gate:** `vendor/bin/ddd-knowledge-check release` passes — every public symbol new since the last tag is named by
   the knowledge (or left out with a reason in `knowledge-check.json`): new classes, commands and npm exports, and new
   public members of classes the tag had (methods, properties incl. promoted ones, constants, enum cases; not
   protected, inherited or magic ones), named as `Class::method()`, `Class::$property`, `Class::CONSTANT`; a class
   left out takes its members with it, every symbol and link the knowledge names
   exists, `knowledge-check.md` names this version and has no `MISSING` / `TODO` as a word (a name such as
   `CONTENT_OBJECT_MISSING` does not count). Commit `knowledge-check.md` with the release commit. Red means no tag. The CI of every package runs `vendor/bin/ddd-knowledge-check` on `main`, so the
   tag waits for that job as for the tests.

5. **Server messages:** a PHP package with `i18n/server-messages.json` runs `vendor/bin/ddd-server-messages build
   --check` beside the knowledge check (CI runs it too). It is red when the manifest is outdated, a hint has fewer
   than 40 characters, or a message cannot be an app translation key: longer than 255 characters
   (`ServerMessagesManifest::MAXIMUM_KEY_LENGTH`) or holding markup like `<path>`
   (`ServerMessagesManifest::MARKUP_IN_KEY_PATTERN`). Fix the message in `src/` (shorter, detail into a `%s` value or
   the hint, `PATH` / `ID` instead of `<path>` / `<id>`), then `build` again. README › "Server messages of packages
   (text export)".

Core has no CI: run `bin/ddd-knowledge-check release` in Core before its tag. Tool, settings and what counts:
README › "Knowledge check of packages (release gate)".

### Step 5: Push and Tag

```bash
git push
git tag vX.Y.Z
git push origin vX.Y.Z
```

The tag **must** have the `v` prefix (e.g., `v2.10.12`). Packagist matches tags like `v*`.

### Step 6: Verify

```bash
echo "Released: $(python3 -c "import json; print(json.load(open('composer.json'))['version'])")"
git tag --list 'v*' | tail -3
```

Packagist usually updates within a few minutes after the tag push.

## Complete One-Liner (Patch Bump)

For a quick patch release after changes are already committed. It bumps and tags in one go, so it skips the knowledge
gate: a package release stops after the bump, passes Step 5a (`knowledge-check.md` for the new version committed,
`ddd-knowledge-check release` green) and only then tags.

```bash
NEW_VERSION=$(python3 -c "
import json
with open('composer.json', 'r') as f: d = json.load(f)
v = d['version'].split('.')
v[-1] = str(int(v[-1]) + 1)
d['version'] = '.'.join(v)
with open('composer.json', 'w') as f: json.dump(d, f, indent=4, ensure_ascii=False); f.write('\n')
print(d['version'])
") && git add composer.json && git commit -m "chore(release): $NEW_VERSION

Co-Authored-By: Claude <noreply@anthropic.com>" && git push && git tag "v$NEW_VERSION" && git push origin "v$NEW_VERSION" && echo "Released v$NEW_VERSION"
```

## Applications: exact pins, freezes, hotfixes

- **Every `mgamadeus/*` package is pinned to an exact version** in a consuming application's `composer.json`
  (`"mgamadeus/ddd": "3.49.1"`, no `^` / `~`). Moving to a new release is an explicit change of the pin:
  `composer require mgamadeus/ddd:3.49.1 -W` (then the update steps below), so no dependency moves by accident.
- **An adoption moves every lagging package, not only the lane's.** Before pinning, compare EVERY `mgamadeus/*` in
  `composer.json` and every `@mgamadeus/*` in the web `package.json` with the newest release (Packagist
  `https://repo.packagist.org/p2/<name>.json`, `npm view <name> version`), read the changelogs and move all that lag.
  Turning a range (`^0.18.0`) into an exact pin means the NEWEST release, never the version the lock happens to hold.
  A package held back on purpose is recorded in the app (version, reason, who decided); otherwise lagging is a defect.
  An app may enforce this with a check script in its pre-commit hook.
- **Release freeze:** at a freeze the application keeps its pins. Needs it a fix on a line where the package's `main`
  already carries newer features, the maintainer branches a maintenance branch from the pinned tag, releases a patch
  there (e.g. `3.48.5` from `v3.48.4`), merges the fix forward into `main`, and the application pins that patch. No
  permanent `N.x` branches.
- **Hotfix:** the normal way is a patch release of the package and a new pin. A temporary Composer patch in the
  application (`extra.patches`) is the exception — for an emergency until the patch release exists, with a TODO that
  names the release, and removed with the next pin. Never hand-edited files in `vendor/`.
- Tags are never moved or deleted; a broken release is followed by a new patch version.

## Updating Consuming Apps After a Release

After tagging and pushing a new version, the consuming apps need a `composer update` to pick it up.

**Default: plain `composer update`, no platform flag — the app's `config.platform.php` already pins resolution.**

```bash
cd /path/to/consuming-app && composer update mgamadeus/ddd-... -W
```

`-W` also moves every dependency of the package that has a newer allowed version (e.g. `mgamadeus/ddd`,
`doctrine/doctrine-bundle`, `guzzlehttp/psr7` when only a module was meant). To change just the package in the lock,
leave `-W` out; add it when the resolver refuses because the new version needs newer dependencies.

### Moving to php-jwt 7, dompdf 3 and Predis 3 (ddd 4.16.0)

ddd 4.16.0 allows the lines without a security advisory beside the old ones: `predis/predis` `2.0.0 || ^3.9`,
`dompdf/dompdf` `^2.0 || ^3.1.6`, `firebase/php-jwt` `^6.10 || ^7.0`.

```bash
composer update mgamadeus/ddd predis/predis dompdf/dompdf firebase/php-jwt   # without -W: nothing else moves
```

`composer update mgamadeus/ddd -W` moves them as well. An own requirement that pins an old line is widened first; to
stay on an old line for now, name it in the application's own `require` (`"firebase/php-jwt": "^6.10"`). After the move,
drop their entries from the ignored advisories.

- **php-jwt 7, before the move:** check the length of `APP_SECURITY_JWT_SIGNING_KEY` (32 / 48 / 64 bytes for HS256 /
  HS384 / HS512, RSA 2048 bits). A shorter key fails every login with an `InternalErrorException`; a new key logs
  everyone out once and ends open signed links. Skill `ddd-service-specialist` › "JWT for Secure Tokens".
- **dompdf 3:** `PDFDocument::fromHTML()` renders for the media type `print`. These no longer apply: `@media screen`,
  `<style media="screen">`, a list in the attribute (`<style media="print, screen">`), width queries that do not fit the
  page. Move such rules to `@media print` or drop the media type, or override `PDFDocument::getHtmlMediaType()`. In own
  Dompdf code `defaultMediaType` must be a string, and a missing image no longer prints "Image not found or type
  unknown". `phenx/php-font-lib` / `phenx/php-svg-lib` are now `dompdf/php-font-lib` / `dompdf/php-svg-lib`: drop own
  requirements of the old names.
- **Predis 3 in own code:** a failed connect throws `Predis\Connection\Resource\Exception\StreamInitException` (a
  `PredisException`, neither `ConnectionException` nor `CommunicationException`): widen catch blocks. A plain
  `Predis\Client` with Sentinel waits longer after every failed try, without an upper limit; the framework's client does
  not (skill `ddd-service-specialist`, cache groups). An own `OptionsInterface` implementation needs `__set()`.

### Why — `config.platform.php` is the mechanism now

Every DDD-consuming app in this ecosystem pins the deployment PHP in its `composer.json`:

```json
"config": { "platform": { "php": "8.3" } }
```

With that pin present, `composer update` resolves against **8.3** regardless of the local runtime (even a local 8.4/8.5), and writes an 8.3-safe `composer.lock`. No flag is required, and the lock stays deployable.

> ⚠️ **Do NOT reflexively add `--ignore-platform-reqs`.** The broad form overrides the `config.platform.php` pin as well, so composer becomes free to resolve packages that only run on a **newer** PHP than the target and commit them to the lock — exactly how five PHP-8.4-only packages (`doctrine/instantiator 2.1`, `symfony/mime|property-access|property-info|type-info v8.1.x`) once landed in a committed 8.3 lock. The old "ALWAYS `--ignore-platform-reqs`" rule predates the `config.platform.php` pins and has been **revised out** across the apps; it is no longer needed and is now a footgun.

### When you DO need a targeted ignore

Only when the resolver stops on an **extension** that is genuinely absent on the local machine **and** not already listed in `config.platform` — ignore that one extension, never `php`:

```bash
composer update mgamadeus/ddd -W --ignore-platform-req=ext-redis   # only the missing ext
```

| Command | Effect |
|---------|--------|
| `composer update X -W` (no flag) | ✅ Default. `config.platform.php` pins resolution to the target PHP; lock stays deployable. |
| `composer update X -W --ignore-platform-req=ext-<name>` | ✅ Only when that extension is genuinely missing locally and not in `config.platform`. Never ignores `php`. |
| `composer update X --ignore-platform-reqs` | ❌ Overrides the `config.platform.php` pin too — can pull newer-PHP-only packages into the lock. Avoid. |
| `composer update X --ignore-platform-req=php` | ❌ Defeats the very pin that expresses the production target. Avoid. |

If a lock was already poisoned by the broad form, re-run a plain `composer update` (with `config.platform.php` set) to re-resolve back onto the pinned PHP.

### Non-debug containers after an install

A kernel booted without debug — `bin/console --no-debug`, `APP_DEBUG=0`, or a check script doing
`new DDDKernel($env, false)` — loads the compiled `…<Env>Container` from the cache directory whenever it exists and
never checks it against `vendor/` or the config. A debug boot builds its own `…<Env>DebugContainer` beside it and does
not refresh the non-debug one, and the app's `post-install-cmd` / `post-update-cmd` clear only the cache directory of
the env they run in (`APP_ENV` of `.env`): a script booting another env or another `APP_CACHE_DIR` keeps its old
container. After an install or update, before such a script or a `--no-debug` worker runs:

```bash
APP_ENV=<env> php bin/console cache:clear --no-debug    # the same env (and APP_CACHE_DIR) the script uses
```

Run it as the PHP-FPM user and with no other process writing that cache directory at the same time (a worker or a
second `cache:clear` booting in parallel).

### Verify the new version landed

```bash
composer show mgamadeus/ddd-... | grep '^versions'
```

If the version did not advance, the most common causes are:
1. A transitive dependency constraint blocks the new version — diagnose with `composer prohibits mgamadeus/ddd-... <new-version>`.
2. Stale Packagist cache — clear with `composer clear-cache` and retry.
3. The tag was pushed but Packagist hasn't picked it up yet (usually within a few minutes).

## Multi-Module Release

When releasing multiple DDD modules, process in dependency order:

1. **mgamadeus/ddd** (core) -- no deps
2. **mgamadeus/ddd-common-money** -- depends on ddd
3. **mgamadeus/ddd-argus** -- depends on ddd
4. **mgamadeus/ddd-common-political** -- depends on ddd, argus
5. **mgamadeus/ddd-ai** -- depends on ddd, argus, money
6. **mgamadeus/ddd-common-geo** -- depends on ddd, political
7. **mgamadeus/ddd-common-translations** -- depends on ddd, ai, money, political

If updating dependency version constraints (e.g., requiring a new core version), update `composer.json` `require` entries before bumping.

### Propagating a fix downstream = floor bump + re-release (NOT just `composer update`)

A `composer update` in a dependent only refreshes that dependent's own lock; it does **not** change the published
`require` floor, so downstream apps can still resolve the old (buggy) upstream version. To actually force a fix
through the ecosystem you must, for **every transitive dependent** (walk the reverse-dependency graph in the
`ddd-module-orchestrator` skill): raise its `require` floor to the **exact fixed version** (`^1.1.1`, not `^1.1` —
the latter re-admits the buggy `1.1.0`), bump its own version (PATCH for a pure floor raise), and re-release it. The
re-release makes that dependent a new upstream release, so the cascade repeats for its children down to the leaves.
Only then `composer update` the consuming apps. See **Dependency-Floor Cascade** in `ddd-module-orchestrator` for the
full rule and a worked example (money `1.1.1` → `ddd-ai 1.4.1` → `ddd-translations 1.0.23`).

## DDD Module Packages

See the `ddd-module-orchestrator` skill for the complete module ecosystem, dependency graph, and release order.

## Cross-Reference

- **Pre-release static analysis** — run a Qodana/IntelliJ inspection pass and clear findings before bumping; see `ddd-code-inspect-with-qodana`.

## Rules

- **No tag before the knowledge gate passes** (Step 5a): `ddd-knowledge-check release` green, `knowledge-check.md`
  complete for the version, filled in by a session that did not build the change.
- **Only the release sets a version.** A pull request (and every change that is not the release) leaves
  `composer.json` / `package.json` `version` alone and writes its changelog entry under `## Unreleased`; the release
  bumps the version, renames `## Unreleased` to it and tags. Merging a PR that set a version anyway: keep `main`'s
  version fields, move its entry under `## Unreleased`. Every package repository states this in its `AGENTS.md`
  (section "Contributing: versions and commit messages").
- **Commit messages follow Conventional Commits** (`feat:`, `fix:`, `docs:`, `refactor:`, `test:`, `chore:`; `!` or a
  `BREAKING CHANGE:` footer for a breaking change) — the release commit too, e.g. `chore(release): 3.49.1`.

- **Consumers fix `mgamadeus/*` by a patch release.** A DDD bug is fixed in the DDD repo and released as a patch version; the app moves its exact pin. A temporary Composer patch (`extra.patches`) is the exception for an emergency, with a TODO naming the target release, removed with the next pin; never hand-edited `vendor/mgamadeus/` files. A patch found in an app is an ingest candidate: upstream it, release, then the app drops the patch.
- **Never** push a tag without first committing the version bump to `composer.json`
- The tag version (`vX.Y.Z`) must match `composer.json` version (`X.Y.Z`)
- Always include `Co-Authored-By` in commits
- Default to PATCH bump unless told otherwise
- **Never** use `--force` on tags or pushes unless explicitly asked
- **Prefer a plain `composer update -W`** in consuming apps — every app sets `config.platform.php`, which pins resolution to the deployment PHP. Do **not** reflexively add `--ignore-platform-reqs`: the broad form overrides that pin and can commit newer-PHP-only packages into the lock. Ignore only a genuinely-missing local **extension** (`--ignore-platform-req=ext-<name>`), never `php`. (See "Updating Consuming Apps" above.)
