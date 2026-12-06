# Knowledge check 3.58.1

Version: 3.58.1
Since: v3.58.0

## Changelog entries

- **Fixed:** a class-route placeholder added in 3.58.0 is typed and placed like a declared one: the framework's default
  requirement `\d*` of an `{…Id}` placeholder documents as an integer, and where a placeholder is added the path
  parameters follow the route template (`[locationId, source, id]`), so a generated client keeps its argument order.
  Routes whose DTOs declare every path variable are unchanged.
  — skill `ddd-endpoint-specialist` › "Path Parameter Request" (the `\d*` default of the `Route` attribute, the order
  rule and when it applies) and "Autodocumentation" › "Path parameters" (`Path::orderPathParametersByRouteTemplate()`);
  docblocks of `PathParameterSchema::forRouteRequirement()` and `Path::orderPathParametersByRouteTemplate()`; covered by
  `tests/Presentation/Base/OpenApi/Pathes/PathUndeclaredRoutePathVariableTest.php` (fixture
  `Fixtures/ParameterOrderProbePath.php`)
- **Added:** `FileSourcesControllerTrait::getFileContentMaxSourcePixels()` (default null: the original is served as
  bytes, never decoded): a host that serves originals to a decoding client sets a pixel cap, refused before the read.
  — skill `ddd-files-specialist` › "Serving files by reference" (`variant=ORIGINAL` next to
  `getFileContentMaxBytes()`) and "Where each check sits" step 7 (`readFileContent($ref, $maxBytes, $maxSourcePixels)`); docblock of the method

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `Path::orderPathParametersByRouteTemplate()` | src/Presentation/Base/OpenApi/Pathes/Path.php | `ddd-endpoint-specialist` › "Path Parameter Request", "Path parameters"; CHANGELOG Unreleased |
| `FileSourcesControllerTrait::getFileContentMaxSourcePixels()` | src/Presentation/Api/Admin/Common/Files/FileSourcesControllerTrait.php | `ddd-files-specialist` › "Serving files by reference"; CHANGELOG Unreleased |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git diff v3.58.0..HEAD` (`Path`,
  `PathParameterSchema`, `FileSourcesControllerTrait`, the test and its fixture, the endpoint skill, the changelog),
  `Route::addRouteParamRequirements()` (the `\d*` default), the DTO loop of `Path` (precedence, `in` of a DTO
  parameter), and grepped the skills, README and `AGENTS.md` for `getFileContentMaxBytes`, `maxSourcePixels` and
  path-parameter handling.
- Skills new or updated, their `description` triggers: `ddd-endpoint-specialist` (already names "debugging generated
  API/MCP/TS schemas"), `ddd-files-specialist` (already names "serving a file by reference", "cap before the read",
  "25 MB / 50 MP"). No description change needed.
- References and READMEs updated: in the knowledge pass the endpoint skill names the `\d*` default as the one the
  framework's `Route` attribute gives an `{…Id}` placeholder, and its "Path parameters" paragraph names the template
  order and `Path::orderPathParametersByRouteTemplate()`; the files skill's file route names
  `getFileContentMaxSourcePixels()` beside `getFileContentMaxBytes()`. README's `FileSourcesControllerTrait` bullet
  names no caps (it never named `getFileContentMaxBytes()` either) and `AGENTS.md` describes neither path parameters
  nor file caps at this depth; no change.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no symbol renamed or
  removed. The 3.58.0 wording "an integer when its requirement is digits only (`\d+`, `[0-9]+`)" was extended in the
  same change; the 3.58.0 changelog entry keeps its historical wording.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "The generated TypeScript client takes `(source, id, locationId)` for our file route under
     `#[Route('/locations/{locationId}')]`, and `locationId` is a string" → `ddd-endpoint-specialist` › "Path Parameter
     Request"; answer: since 3.58.1 an added placeholder puts the path parameters in template order
     (`locationId, source, id`) and the `\d*` default of an `{…Id}` placeholder is an integer; regenerate the client.
  2. "Our admin screen hands originals from the file route to an image decoder — how do we refuse a 200-megapixel
     picture before it is read?" → `ddd-files-specialist` › "Serving files by reference"; answer: override
     `getFileContentMaxSourcePixels()` in the controller that uses `FileSourcesControllerTrait`; the source must fill
     `width` / `height` in its facts.

## Open points

- `\d*` also matches an empty segment (Symfony then matches `/locations//files/…`); it is documented as a required
  integer, which an empty value is not. Only placeholders whose name ends in `Id` get the default, and only through the
  framework's `Route` attribute (`Route.php:65`, `:86`); a class route with Symfony's own attribute stays `[^/]++`
  (string).
- `orderPathParametersByRouteTemplate()` places only parameters with `in === path` (`Path.php:290`): a DTO property of
  the route variable's name without `#[Parameter(in: PATH)]` (default `query`) blocks the undeclared path parameter
  (`Path.php:187`) and stays among the other parameters, so the document lacks that path parameter (as in 3.58.0).
- The reorder runs only when a placeholder was added (`Path.php:195`): an action whose DTOs declare every path variable
  keeps DTO order, so two actions of one controller may list path parameters differently; the other parameters keep
  their added order (stable).
- A route default is still not documented as the schema's `default`; `renderImagePreview()` still reads the facts once
  more before the read (both from 3.58.0).
