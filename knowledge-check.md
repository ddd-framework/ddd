# Knowledge check 3.53.5

Version: 3.53.5
Since: v3.53.4

## Changelog entries

- **Fixed: the MariaDB table SQL** (`app:entity:show-sql`, `DatabaseModel::getSql()`) emitted a FOREIGN KEY for a
  relation declared with `#[DatabaseForeignKey(applyForeignKeyConstraint: false)]`; the PostgreSQL DDL and the schema
  diff already left it out. Such a relation now gets its column and index only — a table whose column type differs
  from the target id (errno 150) is created again. Nothing to do in an application.
  — skill `ddd-entity-specialist` › attribute quick reference (line `#[DatabaseForeignKey(applyForeignKeyConstraint:
  false)]`: column + index, no FOREIGN KEY on MariaDB, PostgreSQL and in the schema diff), added in the same commit;
  skill `ddd-cli-command-specialist` › "Framework-Provided Commands" (`app:entity:show-sql` row names the exception),
  added in the knowledge pass; covered by `tests/Domain/Base/Repo/DB/Database/ForeignKeyWithoutConstraintTest.php`

## New symbols

None: no public symbol is new since v3.53.4.

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git diff v3.53.4..HEAD`, the entity skill's
  attribute reference, the CLI skill's `show-sql` row and the schema-diff skill's foreign key passages.
- Skills new or updated, their `description` triggers: `ddd-entity-specialist` (one reference line) and
  `ddd-cli-command-specialist` (the `show-sql` row); no description change needed — both already route "defining
  indexes" / "inspecting entity DDL from the CLI".
- References and READMEs updated: none; README and `AGENTS.md` list `#[DatabaseForeignKey]` only in general.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): the CLI skill said
  `show-sql` prints the foreign-key DDL without the exception; now named. No other skill or reference claims a FOREIGN
  KEY for a relation without constraint; the schema-diff skill compares foreign keys logically and needed no change.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "How do I declare a relation that keeps its id column and index but gets no FOREIGN KEY constraint?" →
     `ddd-entity-specialist` › attribute reference; answer: `#[DatabaseForeignKey(applyForeignKeyConstraint: false)]`,
     honoured by the MariaDB and PostgreSQL DDL and the schema diff.
  2. "`app:entity:show-sql` printed an `ALTER TABLE … FOREIGN KEY` for a relation declared without constraint and the
     CREATE fails with errno 150; is that expected?" → `ddd-cli-command-specialist` › "Framework-Provided Commands";
     answer: no, since 3.53.5 such a relation gets no FOREIGN KEY; upgrade.

## Open points

None.
