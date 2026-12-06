# Knowledge check 3.57.1

Version: 3.57.1
Since: v3.57.0

## Changelog entries

- **Fixed:** an action with a union return type (`FooResponseDto|BarResponseDto`) no longer breaks the OpenAPI document
  of its audience ("Call to undefined method ReflectionUnionType::getName()", answered 500). Each class is documented
  under its status (200, a `RedirectResponseDto` 302); several of one status become one response whose content is, per
  media type, `oneOf` their schemas; `null` in the union is left out. The MCP tool schema still refuses a union return
  type.
  — skill `ddd-endpoint-specialist` › "Response DTOs" (opening paragraph: statuses, `oneOf` per media type, side-by-side
  media types, joined descriptions, built-in and intersection types, the MCP limit; the last three added in the
  knowledge pass); docblocks of `Path::getResponseDtoClassNamesOfMethod()` and `PathResponse::withAlternative()`;
  covered by `tests/Presentation/Base/OpenApi/Pathes/PathUnionReturnTypeTest.php`

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `Path::getResponseDtoClassNamesOfMethod()` | src/Presentation/Base/OpenApi/Pathes/Path.php | `ddd-endpoint-specialist` › "Response DTOs"; CHANGELOG 3.57.1 |
| `PathResponse::withAlternative()` | src/Presentation/Base/OpenApi/Pathes/PathResponse.php | `ddd-endpoint-specialist` › "Response DTOs"; CHANGELOG 3.57.1 |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git diff v3.57.0..HEAD` (`Path`, `PathResponse`,
  test and fixtures, skill, changelog), `PathResponse` / `ResponseBodySchema` / `RedirectResponseDto` /
  `Document::buildDocumentation()`, and grepped `src/` for `getReturnType` and `ReflectionUnionType`, the endpoint skill,
  README and `AGENTS.md` for "union", "oneOf" and "return type".
- Skills new or updated, their `description` triggers: `ddd-endpoint-specialist` (description already names response
  DTOs, OpenAPI documentation and "debugging generated API/MCP/TS schemas"; unchanged). No description change needed.
- References and READMEs updated: in the knowledge pass the "Response DTOs" paragraph now also states that classes of
  one status but different media types sit side by side, that descriptions are joined, that built-in types other than
  `null` are dropped too, that an intersection type fails as "No ResponseDto defined", and that the MCP tool documenter
  still refuses a union return; the changelog entry names the two methods, the 302 status and the MCP limit. README
  and `AGENTS.md` never described how an action's return type is documented; no change.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no symbol renamed or
  removed. The schema table row `T1|T2` (union) → `oneOf` (section "How a class becomes the schema") is about DTO
  properties and agrees with the new response behaviour. The error text "No ResponeDto defined" was corrected to "No
  ResponseDto defined" in the same commit; no skill quoted the old spelling.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "Our action returns `FooGetResponseDto|RedirectResponseDto`; will the OpenAPI document and the TypeScript SDK
     cope?" → `ddd-endpoint-specialist` › "Response DTOs"; answer: yes since 3.57.1, the DTO under 200 and the redirect
     under 302; two DTOs of one status become `oneOf` per media type. Not as an MCP tool: that documenter still refuses
     union returns.
  2. "The openApi endpoint answers 500 with `ReflectionUnionType::getName()`" → `ddd-endpoint-specialist` › "Response
     DTOs"; answer: a union return type on an action before 3.57.1; upgrade, or return one class.

## Open points

- Fixed before the tag (maintainer follow-up, with a test): `Path` read each action parameter with
  `getType()->getName()`; an untyped or union-typed parameter now names no class (`Path::getClassNameOfParameter()`)
  instead of breaking the document.
- The MCP tool documenter of the agents package (`MCPSchema`) refuses a union return type with
  `TypeDefinitionMissingOrWrong`; its message ends after "in function " without the function name.
- Not verified here: how the TypeScript SDK generator names a response whose JSON schema is a two-member `oneOf`
  (its request-body helper resolves only single-member `oneOf` to a named schema).
