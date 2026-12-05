# Knowledge check 3.57.0

Version: 3.57.0
Since: v3.56.0

## Changelog entries

- **Added: `QueryOptionsSyntaxScope`** and `QueryOptionsSyntax::getSyntaxDocumentation(?QueryOptionsSyntaxScope)`: the
  grammar block for the families a surface shows (`showsFilters`, `showsOrderBy`, `showsExpand`, `showsSelect`), with
  the fulltext operators and score ordering only when `showsFulltext`, dot-notation only when `showsDottedPaths`
  (`forEverything()`, `mergedWith()`, `covers()`, `showsAnyFamily()`). `FiltersOptions::getSyntaxDocumentation()` and
  `OrderByOptions::getSyntaxDocumentation()` take the two flags. Without a scope the block is the whole grammar as
  before (one line changed: the value rules name booleans among the quoted scalars, `isDraft eq 'true'`).
  — skill `ddd-query-options-specialist` › "The grammar text: `QueryOptionsSyntax`" (scope fields table,
  `forEverything()` / `mergedWith()` / `covers()`, the booleans value rule; same commit; the two flags of
  `FiltersOptions` / `OrderByOptions` added in the knowledge pass) and › "Key Classes Reference" row;
  `ddd-endpoint-specialist` › "Generic boilerplate is emitted ONCE per surface, not per parameter" (scoped block for a
  surface that shows only some families, same commit); docblocks of `QueryOptionsSyntax`, `QueryOptionsSyntaxScope`,
  `FiltersOptions` and `OrderByOptions`; covered by
  `tests/Domain/Base/Entities/QueryOptions/QueryOptionsSyntaxScopeTest.php`

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `QueryOptionsSyntaxScope` | src/Domain/Base/Entities/QueryOptions/QueryOptionsSyntaxScope.php | `ddd-query-options-specialist` › "The grammar text: `QueryOptionsSyntax`", "Key Classes Reference"; `ddd-endpoint-specialist` › "Generic boilerplate is emitted ONCE per surface" |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git diff v3.56.0..HEAD` (scope class, the three
  grammar methods, test, both skills, changelog) and grepped Core's skills, README, `AGENTS.md` and `src/` for
  `getSyntaxDocumentation`, `QueryOptionsSyntax`, "all four", "full grammar", "single quotes", "boolean".
- Skills new or updated, their `description` triggers: `ddd-query-options-specialist` (description already names
  "the filter grammar" and QueryOptions; at the 1,024-character limit, unchanged), `ddd-endpoint-specialist`
  (description already names generated OpenAPI / MCP schemas; unchanged). No description change needed.
- References and READMEs updated: in the knowledge pass the `ddd-query-options-specialist` grammar section now names
  the two flags of `FiltersOptions::getSyntaxDocumentation()` / `OrderByOptions::getSyntaxDocumentation()`. README ›
  "QueryOptions (OData-Style Filtering)" documents the wire syntax for API callers, not the documentation generator,
  and never named `QueryOptionsSyntax`; it needs no change. `AGENTS.md` needs none.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no symbol renamed or
  removed. The only text that stated "the full grammar block (all four option families)" as the only form was the
  `QueryOptionsSyntax` docblock, rewritten in the same commit. The skill's value rules ("Single-quote scalars …
  `'true'`", the `bool` row of "Value validation by column kind", "All values in single quotes") agree with the
  booleans note. Code nit fixed in the knowledge pass: `OrderByOptions::getSyntaxDocumentation()` carried two stacked
  docblocks; merged into one.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "Our agent only loads tools with filters and orderBy and no fulltext columns; how do I keep the QueryOptions
     grammar in its system context short?" → `ddd-query-options-specialist` › "The grammar text: `QueryOptionsSyntax`";
     answer: build a `QueryOptionsSyntaxScope` (`showsFilters`, `showsOrderBy` true, the rest false) and pass it to
     `QueryOptionsSyntax::getSyntaxDocumentation()`; `mergedWith()` when another tool set is loaded, `covers()` to skip
     a block already shown.
  2. "How must a boolean be written in a filter, `isDraft eq true` or quoted?" → `ddd-query-options-specialist` ›
     filter value rules; answer: quoted like every scalar, `isDraft eq 'true'`.

## Open points

- None.
