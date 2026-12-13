# Knowledge check 4.6.0

Version: 4.6.0
Since: v4.5.0

## Changelog entries

- feat(files): a file source may answer pictures of its files itself. The optional extension `ReadyImagePreviewFileSourceInterface` (`findReadyImagePreview($id, $previewVariant, $maxEdgePixels)`) returns the store's ready picture (`FileImagePreview`, bytes only) or null; `FileSourcesService::findReadyImagePreview()` asks it and measures type and size from the bytes (no inline raster picture, over `READY_PREVIEW_MAX_BYTES` or above 2048 px: dropped with a warning, the picture rendered instead), `findOrRenderImagePreview()` falls back to the server's render. The variants are `FilePreviewVariant` (`THUMBNAIL` 320 px, `TILE` 960 px, `PREVIEW` 2048 px). A source that does not implement it is unchanged. — `ddd-files-specialist` › SKILL.md (table rows `FilePreviewVariant`, `FileImagePreview` with `$isReadyInSource` / `$cacheMaxAgeSeconds`; Reading files: `findReadyImagePreview()`, `findOrRenderImagePreview()`; section "Ready pictures of a source" with skeleton and rules; Troubleshooting "a ready picture is not used"; description names ReadyImagePreviewFileSourceInterface and THUMBNAIL/TILE/PREVIEW); README › file sources (`FileSourcesService` bullet, added in this pass)
- feat(files): the file route (`FileSourcesControllerTrait`) takes `variant=TILE` (960 px, hook `getFileTileEdgePixels()`), serves the source's ready picture first (also for a PDF or another document that has one) with `Cache-Control: private, max-age=<the source's, at most getFileReadyPreviewMaxCacheSeconds(), one day>` and an `ETag`, and renders the others compactly: `FileSourcesService::renderCompactImagePreview()` / `renderCompactImagePreviewOfContent()` keep the bytes within a cap per edge (`findCompactImagePreviewMaxBytes()`: 64 KB at 320 px, 225 KB at 960 px, 1 MB at 2048 px) — JPEG without transparency, with transparency PNG only while small, else WebP — and lower quality, then size until the picture fits. Before, a transparent picture came back as a PNG of any size (4.7 MB for one preview). `renderImagePreview()` / `renderImagePreviewOfContent()` keep JPEG and PNG for readers that need them (models). Nothing to do for an application; one that overrides the route's `getFileContent()` adopts `findReadyImagePreview()` and `renderCompactImagePreview()` there. — `ddd-files-specialist` › SKILL.md (Reading files: `renderCompactImagePreview()` / `renderCompactImagePreviewOfContent()` row with the caps and constants, `renderImagePreviewOfContent()` PNG for models; FileSourcesControllerTrait: `variant=…|TILE|…`, hooks, cache headers; Troubleshooting "a preview is a large PNG"); README › `FileSourcesControllerTrait` bullet (TILE added in this pass)
- `variant=TILE` is new: a host still on Core before 4.6.0 answers 400 for it (the variant is no allowed choice there); a client that asks TILE moves with its host or falls back to THUMBNAIL / PREVIEW. The tile edge is the route hook `getFileTileEdgePixels()`, default `FilePreviewVariant::TILE_EDGE_PIXELS` (960 px; clamped to 16–2048 like the others) — a controller override, no config setting, no env variable. — `ddd-files-specialist` › SKILL.md (FileSourcesControllerTrait: TILE, `getFileTileEdgePixels()`; Troubleshooting row "`variant=TILE` answers 400", added in this pass)
- Caching: a source's ready picture is served `Cache-Control: private, max-age=<the source's FileImagePreview::$cacheMaxAgeSeconds, at most getFileReadyPreviewMaxCacheSeconds(): 86 400 = one day>` with an `ETag` (sha256 of its bytes); the route still answers every request with 200 and the bytes (no 304). A ready picture without a cache time, and every rendered picture, keep `private, max-age=300`; a PERSONAL file keeps `private, no-store`. Never a shared cache. — `ddd-files-specialist` › SKILL.md (FileSourcesControllerTrait: `private, max-age=300`, ready picture with `getFileReadyPreviewMaxCacheSeconds()` and ETag, `private, no-store` for PERSONAL; description trigger "how long a browser keeps a file's picture", added in this pass)
- A rendered browser picture may now be WebP (a large transparent picture) and aims at a byte cap per edge (64 KB, 225 KB, 1 MB); ImageMagick without a WebP coder gives JPEG on white instead. No breaking change: no setting, no schema, no new dependency; a source without `ReadyImagePreviewFileSourceInterface` and every caller of `renderImagePreview()` are unchanged. — `ddd-files-specialist` › SKILL.md (compact preview row: WebP, JPEG on white without a WebP coder); no breaking change, nothing else to teach

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `FileImagePreview::$cacheMaxAgeSeconds` | src/Domain/Common/Entities/Files/Sources/FileImagePreview.php | .claude/skills/ddd-files-specialist/SKILL.md |
| `FileImagePreview::$isReadyInSource` | src/Domain/Common/Entities/Files/Sources/FileImagePreview.php | .claude/skills/ddd-files-specialist/SKILL.md |
| `FilePreviewVariant` | src/Domain/Common/Entities/Files/Sources/FilePreviewVariant.php | .claude/skills/ddd-files-specialist/SKILL.md |
| `FileSourceFileContentGetRequestDto::VARIANT_TILE` | src/Presentation/Api/Admin/Common/Files/Dtos/FileSourceFileContentGetRequestDto.php | .claude/skills/ddd-files-specialist/SKILL.md |
| `FileSourcesService::COMPACT_PREVIEW_DOWNSCALE_FACTOR` | src/Domain/Common/Services/Files/FileSourcesService.php | .claude/skills/ddd-files-specialist/SKILL.md |
| `FileSourcesService::COMPACT_PREVIEW_MAX_DOWNSCALE_ROUNDS` | src/Domain/Common/Services/Files/FileSourcesService.php | .claude/skills/ddd-files-specialist/SKILL.md |
| `FileSourcesService::COMPACT_PREVIEW_MIN_MAX_BYTES` | src/Domain/Common/Services/Files/FileSourcesService.php | .claude/skills/ddd-files-specialist/SKILL.md |
| `FileSourcesService::COMPACT_PREVIEW_PNG_SHARE_OF_MAX_BYTES` | src/Domain/Common/Services/Files/FileSourcesService.php | .claude/skills/ddd-files-specialist/SKILL.md |
| `FileSourcesService::COMPACT_PREVIEW_QUALITY_STEPS` | src/Domain/Common/Services/Files/FileSourcesService.php | .claude/skills/ddd-files-specialist/SKILL.md |
| `FileSourcesService::READY_PREVIEW_FORMATS` | src/Domain/Common/Services/Files/FileSourcesService.php | .claude/skills/ddd-files-specialist/SKILL.md |
| `FileSourcesService::READY_PREVIEW_MAX_BYTES` | src/Domain/Common/Services/Files/FileSourcesService.php | .claude/skills/ddd-files-specialist/SKILL.md |
| `FileSourcesService::findCompactImagePreviewMaxBytes()` | src/Domain/Common/Services/Files/FileSourcesService.php | .claude/skills/ddd-files-specialist/SKILL.md |
| `FileSourcesService::findOrRenderImagePreview()` | src/Domain/Common/Services/Files/FileSourcesService.php | .claude/skills/ddd-files-specialist/SKILL.md |
| `FileSourcesService::findReadyImagePreview()` | src/Domain/Common/Services/Files/FileSourcesService.php | .claude/skills/ddd-files-specialist/SKILL.md |
| `FileSourcesService::renderCompactImagePreview()` | src/Domain/Common/Services/Files/FileSourcesService.php | .claude/skills/ddd-files-specialist/SKILL.md |
| `FileSourcesService::renderCompactImagePreviewOfContent()` | src/Domain/Common/Services/Files/FileSourcesService.php | .claude/skills/ddd-files-specialist/SKILL.md |
| `ReadyImagePreviewFileSourceInterface` | src/Domain/Common/Services/Files/ReadyImagePreviewFileSourceInterface.php | .claude/skills/ddd-files-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change since v4.5.0 (one commit, `36fb296` feat(files)). Loaded
  `ddd-composer-update-version` (Step 5a), `ddd-skill-creator`, `ddd-files-specialist`,
  `ddd-untrusted-input-specialist`; read the `## Unreleased` entries, the net diff `v4.5.0..HEAD` and the skill,
  README and AGENTS.md text on file sources.
- Verified against code: `FilePreviewVariant` 320 / 960 / 2048; the route's `#[Choice]` takes TILE; the route asks
  `findReadyImagePreview()` first for every variant, also for a file that is no picture, and renders only pictures;
  edges clamped to 16–2048 in the service; a ready answer is capped at `READY_PREVIEW_MAX_BYTES` (8 MB) before any
  probe, its type, width and height measured by `RasterImageDecoder::probe()` (magic bytes, `getimagesizefromstring`
  or an Imagick ping: header only, no pixel decode) and limited to JPEG, PNG, GIF, WebP at most 2048 px, a negative
  cache time dropped; the render path checks the source pixels from the facts before the read, the byte cap at the
  read, the pixel count from the probe before the decode, and decodes through `RasterImageDecoder` (first frame,
  upright, metadata removed). Cache headers: PERSONAL `private, no-store` also for a ready picture; a ready picture
  with a cache time `private, max-age=min(source, 86 400)` and an ETag; everything else `private, max-age=300`.
- Untrusted-input review (no blocking finding): a source's bytes are measured, not trusted (the declared
  `contentType` / `width` / `height` are overwritten); served through `UntrustedContentResponseDto` (nosniff,
  sandbox CSP). The ETag is the first 32 hex characters of the sha256 of the bytes the caller receives: it carries
  nothing the response does not, and the cache is private, so it cannot reveal another tenant's file. Notes, not
  bugs: (1) the route sends an ETag but never answers `If-None-Match` with 304 (always 200 with the bytes) — the
  changelog now says so; a 304 is a follow-up; (2) a ready picture is served as the source answers it: "without
  metadata" is the source's duty (stated in the interface), Core does not strip it; an animated GIF / WebP passes as is.
- Skills new or updated, their `description` triggers: no new skill. `ddd-files-specialist` (updated by the change)
  names ready pictures, ReadyImagePreviewFileSourceInterface, THUMBNAIL/TILE/PREVIEW and "a preview is a huge PNG";
  a fresh routing test sent the cache question to `ddd-endpoint-specialist` (RequestCache), so this pass added
  "(cache time, ETag)" and the trigger "how long a browser keeps a file's picture" and shortened other words: 1,011
  characters (limit 1,024), no hash character. Body 436 lines.
- References and READMEs updated: README › file sources (`FileSourcesService` answers ready or rendered pictures in a
  variant; route `variant=ORIGINAL|THUMBNAIL|TILE|PREVIEW`); `ddd-files-specialist` Troubleshooting (the route's new
  "no picture and has no picture of it ready" message, TILE answering 400 on an older host); CHANGELOG
  `**Host / operator:**` for 4.6.0 (TILE and older hosts, the tile-edge hook and default, cache behaviour, WebP, no
  breaking change).
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): README listed the
  route as `variant=ORIGINAL|PREVIEW|THUMBNAIL` and said previews are always rendered through `RasterImageDecoder` —
  both corrected. The skill's troubleshooting row named only the render message for a non-picture. No symbol was
  renamed or removed (`renderImagePreview()` keeps its contract; the DTO's `VARIANT_THUMBNAIL` / `VARIANT_PREVIEW`
  keep their values). Older CHANGELOG entries (3.x) that list THUMBNAIL|PREVIEW|ORIGINAL describe their release and
  stay. Packages that link here (ddd-clouddrive's drive source, ddd-agents' `viewImages`) are unchanged until they
  implement the interface.
- Standards (`ddd-standards`): no token, no signed link, no secret, no setting; the tile edge and the cache cap are
  controller hooks.
- Server messages: `bin/ddd-server-messages build --check` had 43 problems (the manifest was never committed, 42
  hints empty); fixed in its own commit (`fix(i18n): server messages carry hints`): 0 problems.

## Trigger questions

A session given only the skill descriptions; the skill it picked:

| Question | Picked | Expected |
|---|---|---|
| Our drive service already stores WebP thumbnails per file version. How do we make the admin file route serve those instead of rendering the original on every request? | ddd-files-specialist (+ ddd-endpoint-specialist) | ddd-files-specialist |
| A file source answers preview bytes from its own store. Does Core check those bytes before they reach the browser, or must the source? | ddd-files-specialist (+ ddd-untrusted-input-specialist) | ddd-files-specialist |
| The admin file grid shows transparent PNG logos that come back as 4 MB PNGs, and 320 px is too small for large cards. Is there a medium-size variant and how are the bytes kept small? | ddd-files-specialist (+ ddd-untrusted-input-specialist) | ddd-files-specialist |
| How long may a browser keep a picture from the file content route, and why is a person's own file never cached? | before this pass: ddd-endpoint-specialist (+ ddd-files-specialist); after the description fix: ddd-files-specialist | ddd-files-specialist |
| Our thumbnails from `/{source}/{id}/content?variant=THUMBNAIL` are downloaded again on every page load; what Cache-Control and ETag does that route send? | ddd-files-specialist (+ ddd-endpoint-specialist) | ddd-files-specialist |
