# Knowledge check 4.13.1

Version: 4.13.1
Since: v4.13.0

## Changelog entries

- fix(schema-diff): a generated column whose expression or storage changed is dropped and added again by the apply; dropping it took its indexes with it (PostgreSQL drops every index on the column, MariaDB drops a single-column one and shrinks a composite one), and the same apply did not re-create them — a UNIQUE index on the column was missing until the next diff. The diff now carries a DROP (before the column drop) and an ADD (after the column is added again) for every index of the target on such a column, single or composite, unique or not; the same for a VECTOR column rebuilt by a full reset. The table's severity is then `MIXED` instead of `DESTRUCTIVE`. Nothing to adopt. — `ddd-database-schema-diff-specialist` › Phase-Ordered SQL Assembly › "Indexes of a rebuilt column" (which indexes, phases 2/9, target definition, UNIQUE on duplicate values, `MIXED`); VECTOR Column Reset Semantics step 4

## New symbols

None: no public symbol is new since v4.13.0.

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: no new skill. `ddd-database-schema-diff-specialist` body only
  ("Indexes of a rebuilt column"; knowledge pass added the target-definition and UNIQUE-duplicates sentences). Its
  description already names "13-phase SQL assembler", "VECTOR resets", "severity" and "computing or applying schema
  diffs" — no new trigger needed for a fix without new API.
- References and READMEs updated: none needed — `references/admin-screen-guide.md` confirms on DESTRUCTIVE and MIXED
  alike (unchanged); README and AGENTS.md do not describe severity rules.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no symbol renamed
  or removed (new methods are protected). Contradiction fixed: VECTOR Column Reset Semantics said "Severity always
  `DESTRUCTIVE`" — now `MIXED` when an index on the column is re-created. `grep -R DESTRUCTIVE` over `.claude/skills`,
  README, AGENTS.md: no other statement contradicts. ddd-admin-ui (`isRiskyDiff`) treats MIXED like DESTRUCTIVE.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "After applying the schema diff that changed a generated column's expression, its UNIQUE index is gone and the
    next diff wants to add it again — why?" → `ddd-database-schema-diff-specialist` (description: "13-phase SQL
    assembler", "applying schema diffs"; body: "Indexes of a rebuilt column").
  - "Why does the diff of a table with a VECTOR dimension change show MIXED instead of DESTRUCTIVE?" →
    `ddd-database-schema-diff-specialist` (description: "VECTOR resets, severity").
