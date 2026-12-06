# Knowledge check 3.58.0

Version: 3.58.0
Since: v3.57.1

## Changelog entries

- **Added:** `FileSourcesService::readFileContent()` takes an optional `$maxSourcePixels`: a picture whose facts name
  more pixels is refused (400) before a byte is read (`requireSourcePixelsWithinCap()`); `renderImagePreview()` passes
  its cap.
  — skill `ddd-files-specialist` › "FileSourcesService" table (both methods) and "Where each check sits" step 7, checklist
  ("`width` / `height` set for pictures"); README › file sources (`FileSourcesService` bullet); covered by
  `tests/Domain/Common/Files/FileSourcesServiceTest.php`
- **Added:** the AI mark is read from WebP (its `XMP ` chunk) and HEIC/AVIF (the uncompressed XMP item):
  `AIImageDigitalSourceType::findAIImageKindOfImageBytes()`, `findXmpPacketOfImageBytes()`.
  — skill `ddd-service-specialist` › image metadata list (formats, 1 MB packet limit) and `references/ai-badge-stamp.md`
  ("Reading the mark back"); class docblock of `AIImageDigitalSourceType`; covered by
  `tests/Domain/Common/MediaItems/AIImageDigitalSourceTypeTest.php`
- **Fixed:** a placeholder of a controller's class route that no request DTO declares is documented as a required path
  parameter (`PathParameter::forUndeclaredRoutePathVariable()`, `PathParameterSchema::forRouteRequirement()`).
  — skill `ddd-endpoint-specialist` › "Path Parameter Request" (typing, precedence of a DTO parameter, route defaults)
  and "Autodocumentation" › "Path parameters"; covered by
  `tests/Presentation/Base/OpenApi/Pathes/PathUndeclaredRoutePathVariableTest.php`
- **Added:** `FileFacts::$aiImageKind`: the AI mark a source's own record holds (null = unknown).
  — skill `ddd-files-specialist` › value objects table (`FileFacts`), source skeleton and checklist; README › file
  sources (`FileSource` bullet); docblock of `FileFacts::$aiImageKind`

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `FileSourcesService::requireSourcePixelsWithinCap()` | src/Domain/Common/Services/Files/FileSourcesService.php | `ddd-files-specialist` › "FileSourcesService", "Where each check sits"; CHANGELOG Unreleased |
| `FileFacts::$aiImageKind` | src/Domain/Common/Entities/Files/Sources/FileFacts.php | `ddd-files-specialist` › value objects, checklist; README; CHANGELOG Unreleased |
| `AIImageDigitalSourceType::findXmpPacketOfImageBytes()` | src/Domain/Common/Entities/MediaItems/AIImageDigitalSourceType.php | `ddd-service-specialist` › image metadata; CHANGELOG Unreleased |
| `AIImageDigitalSourceType::MAX_XMP_PACKET_LENGTH` | src/Domain/Common/Entities/MediaItems/AIImageDigitalSourceType.php | `ddd-service-specialist` › image metadata ("packets up to 1 MB") |
| `PathParameter::forUndeclaredRoutePathVariable()` | src/Presentation/Base/OpenApi/Pathes/PathParameter.php | `ddd-endpoint-specialist` › "Path Parameter Request", "Path parameters"; CHANGELOG Unreleased |
| `PathParameterSchema::forRouteRequirement()` | src/Presentation/Base/OpenApi/Pathes/PathParameterSchema.php | `ddd-endpoint-specialist` › "Path parameters"; CHANGELOG Unreleased |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git diff v3.57.1..HEAD` (`FileSourcesService`,
  `FileFacts`, `AIImageDigitalSourceType`, `Path`, `PathParameter`, `PathParameterSchema`, tests and fixtures, skills,
  changelog), `FileSourcesControllerTrait`, `FileSourcesService::findAIMarkXmpPacketOfImage()`, `AIImageKind`, and
  grepped `src/`, the skills, README and `AGENTS.md` for `readFileContent(`, `aiImageKind`, `findAIImageKindOfImageBytes`
  and path-parameter handling.
- Skills new or updated, their `description` triggers: `ddd-files-specialist` (already names "cap before the read",
  "25 MB / 50 MP", previews), `ddd-service-specialist` (already names "image EXIF/XMP kept on re-encode"),
  `ddd-endpoint-specialist` (already names "debugging generated API/MCP/TS schemas"). No description change needed.
- References and READMEs updated: in the knowledge pass the files skill's step 7 names the pixel cap before the read,
  the source skeleton and checklist name `width` / `height` and `aiImageKind`; the service skill names the WebP chunk,
  the uncompressed HEIC item and the 1 MB limit; the endpoint skill states the schema for the default requirement,
  that a documented DTO parameter of the same name wins, that a route default stays undocumented, and has a short
  "Path parameters" paragraph in the autodocumentation section; README's file-sources bullets name the pixel cap and
  `aiImageKind`; the changelog's OpenAPI entry names `PathParameterSchema::forRouteRequirement()` and the SDK effect.
  `AGENTS.md` describes neither file caps nor path parameters at this depth; no change.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no symbol renamed or
  removed. "JPEG, PNG" as the only formats of `findAIImageKindOfImageBytes()` was updated in the service skill, its
  reference and the class docblock in the same change; the 3.56.0 changelog entry keeps its historical wording.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "Our drive import should refuse a 200-megapixel picture before downloading it — how?" → `ddd-files-specialist` ›
     "FileSourcesService"; answer: `readFileContent($ref, $maxBytes, $maxSourcePixels)` (or
     `requireSourcePixelsWithinCap()`), the source must fill `width` / `height` in its facts.
  2. "Does a WebP or HEIC upload keep showing as AI-generated, and where do I read the mark?" → `ddd-service-specialist`
     (image metadata) / `ddd-files-specialist` (`FileFacts::$aiImageKind`); answer: `findAIImageKindOfImageBytes()`
     reads WebP and HEIC/AVIF since 3.58.0; a source that stores the mark sets `aiImageKind`, a sink reads that first.
  3. "Our controller trait sits under `#[Route('/locations/{locationId}')]` and the OpenAPI document lacks
     `locationId`" → `ddd-endpoint-specialist` › "Path Parameter Request"; answer: documented automatically since
     3.58.0 (integer for a digits requirement); drop the doc-only `#[Before]` method.

## Open points

- Fixed before the tag: a requirement is anchored as a group (`^(?:en|de)$`), `[1-9][0-9]*` is an integer, and the
  pixel refusal names the cap in pixels. A route default is still not documented as the schema's `default`.
- A request DTO property of the route variable's name without `#[Parameter(in: PATH)]` (default `query`) keeps the
  variable from being documented as a path parameter; the document then lacks the path parameter (as before 3.58.0).
- `renderImagePreview()` now always reads the facts once more before the read (`requireSourcePixelsWithinCap()` →
  `requireFileFacts()`), one extra source lookup per preview; the file route already read them.
- The HEIC/AVIF reader scans the whole byte string for the first `<x:xmpmeta` (linear, no copy); a compressed XMP item
  is not found, and the first element found may belong to another item (a thumbnail).
