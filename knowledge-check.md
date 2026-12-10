# Knowledge check 4.0.3

Version: 4.0.3
Since: v4.0.2

## Changelog entries

- fix(openapi): an object property that is required (`#[Required]` or a required `#[Parameter]`), whose declared type allows null (`?SomeObject`) and that carries no `#[NotNull]` is documented as `allOf: [{$ref: …}], nullable: true` with its description, instead of a `$ref` whose `nullable` sibling OpenAPI 3.0 ignores (`SchemaProperty::isRequiredAndMayBeNull()`). Generated clients now type such a property as `SomeObject | null` and accept a real `null`; before they typed it non-null and rejected it. Every other object property keeps the plain `$ref` (optional ones, `#[NotNull]` ones, non-nullable ones); scalars, union types (`oneOf`) and array items are unchanged. A required request parameter (`#[Parameter(in: Parameter::BODY, required: true)] public ?SomeObject`) keeps the plain `$ref`: `RequestDto::setPropertiesFromRequest()` refuses a `null` for it as missing (400), so the request schema offers none. A required nullable property whose class is exposed as an object (`#[ExposePropertyInsteadOfClass]`) is wrapped the same way. Host steps: regenerate clients; a client that guarded such a property as never null now sees `| null`. — `ddd-endpoint-specialist` › "How DTOs & Entities Become the API Schema" › "Type → schema mapping (`SchemaProperty`)" (the REQUIRED `?SomeObject` row; request-parameter and exposed-class cases added in this pass)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `SchemaProperty::$allOf` | src/Presentation/Base/OpenApi/Components/SchemaProperty.php | .claude/skills/ddd-endpoint-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build `66f81da`; read the `## Unreleased` entry, the diff since `v4.0.2`,
  `ddd-composer-update-version` › Step 5a, `ddd-endpoint-specialist`.
- Where the shape appears, verified in code and by tests: only for a single (non-union) object property, required
  (`#[Required]`, `#[NotNull]` or a required `#[Parameter]`), with a type that allows null and no `#[NotNull]`
  (`SchemaProperty::isRequiredAndMayBeNull()`); an optional, a `#[NotNull]` and a non-nullable property keep the plain
  `$ref`; scalars, enums, `Date`/`DateTime`, union types and array items are untouched.
- Request DTOs, verified by a probe and pinned by `RequestDtoNullableBodyObjectTest`: a required body parameter
  (`#[Parameter(in: Parameter::BODY, required: true)] public ?SomeObject`) sent as `null` is refused with 400
  "Property … is missing" (`RequestDto::setPropertiesFromRequest()` tests presence with `isset()`), while the built
  change documented it as `nullable` — a schema offering a value the server refuses. Fixed in `fix(openapi)`: a
  property required by a `#[Parameter]` of a request location keeps the plain `$ref`. `#[Required]` with an optional
  `#[Parameter(in: Parameter::BODY)]` is not checked for presence, a `null` is hydrated as `null`; it keeps the new
  shape (tested). Not changed, pre-existing: a required body SCALAR of a nullable type (`?string`) is still documented
  `nullable: true` and refused as missing when sent as `null`.
- Exposed-property branch (`#[ExposePropertyInsteadOfClass]`): the built change copied an exposed property's own
  `allOf` (correct), but a required nullable property whose class exposes a non-null object still got a plain `$ref`
  with an ignored `nullable` — the same defect. Fixed in `fix(openapi)` with a test (`settlement` / `optionalSettlement`
  in the probe DTO).
- Consumers of `SchemaProperty` output that could expect a top-level `$ref`, checked: Core builds components while
  building properties (`Components::addSchemaForClass()` is called for the wrapped reference too, after the
  if/elseif/else), never by walking `$ref`s afterwards, so no referenced component can go missing; no walker in Core
  reads `$ref` (`RequestBodySchema` / `ResponseBodySchema` only write one); `DocumentationController` only hands over
  the route collection; no schema cache of the document in Core. Modules: `ddd-agents` builds MCP tool schemas with
  its own `MCPObjectProperty`, not `SchemaProperty`; no other module reads the document. `@mgamadeus/ddd-web` codegen
  already emits this very shape itself (option `nullableRefs`: `{allOf: [{$ref}], nullable: true}`), its
  `referencedName()` resolves a single `allOf` member, and its `nullableRefs` rewrite only touches a top-level `$ref`,
  so the new properties pass through unchanged.
- OpenAPI validity: the document declares `openapi: 3.0.0`; a Schema Object may carry `allOf`, `nullable` and
  `description` together (only a Reference Object ignores siblings). `$ref` never sits beside `allOf`: the wrapped
  branches set `ref` to null and `getSchemaFragment()` returns either `$ref` or `allOf` + `nullable`. Note: the 3.0.3
  wording ties `nullable` to an explicit `type`; generators (openapi-typescript, RTK codegen, openapi-generator) read
  `allOf` + `nullable` as `T | null`, which is the convention the change relies on.
- Prod compile gate: no Symfony attribute, constraint, kernel, bundle or DI file is touched; the change acts while
  the documentation is built. Not required.
- Standards: no own token, HMAC, secret or env setting.
- Skills new or updated, their `description` triggers: no new skill; `ddd-endpoint-specialist` updated in its body
  (the mapping row: request parameters, exposed classes); its description already triggers on "debugging generated
  API/MCP/TS schemas", within the limits.
- References and READMEs updated: none needed (README and the `ddd-web` docs name no `$ref` / `nullable` rule of
  Core's documenter).
- Stale knowledge removed: the `SchemaProperty.php:<line>` references in `ddd-endpoint-specialist` (the `object`
  guard, the nested `addSchemaForClass()` calls, the `#[Length]` / `#[ClassName]` defect note) were off after the
  change and are now named by place and method; the comment in `PathParameter` pointed to a line of a vendor path
  and now uses `{@see SchemaProperty::normalizeExamplesForOpenApi()}`. The defect note itself still holds (the guards
  still run before the type is assigned). Nothing renamed or removed; no package links to the changed sections.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "Our generated TypeScript client types `acknowledgment` as non-null although the API returns `null` for it; the
     DTO says `#[Required] public ?Acknowledgment $acknowledgment = null`." → `ddd-endpoint-specialist` › "Type →
     schema mapping (`SchemaProperty`)".
  2. "The OpenAPI document now shows `allOf` + `nullable` for a response property instead of `$ref` — why, and will
     a request with `null` for a required body object be accepted?" → `ddd-endpoint-specialist` (same row: a
     required `#[Parameter]` of a request keeps `$ref`, `null` answers 400).
