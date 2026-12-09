# Knowledge check 3.64.0

Version: 3.64.0
Since: v3.63.2

## Changelog entries

- **Added (`DDD\Infrastructure\Untrusted\SvgSanitizer`, `SvgRasterizer`, `RasterizedSvg`):** an SVG from outside (a website's logo) can be rendered to PNG for a model to look at, without ImageMagick (its policy keeps denying the SVG coder). `SvgSanitizer::sanitize($svgBytes)` (or `sanitizeOrNull()`) removes scripts, `on*` handlers, `foreignObject`, XInclude, stylesheet processing instructions, `xml:base`, every `href` / `xlink:href` other than a local `#fragment` or a `data:image/(png|jpeg|gif|webp)` picture on `<image>`, `@import` and every non-local `url()`; a DOCTYPE with entities is refused, `.svgz` is inflated with a cap. `SvgRasterizer::rasterizeToPng($svgBytes, $maxEdgePixels): ?RasterizedSvg` sanitises, renders with `rsvg-convert` as an `IsolatedProcess` with a time and memory limit (no rendering without `prlimit`: `SvgRasterizer::NO_MEMORY_LIMIT_REASON`; `resvg` is refused even when configured, it reads local files by absolute and `../` paths: `SvgRasterizer::RESVG_REFUSED_REASON`), bounds and checks the PNG (`RasterImageDecoder::probe()`); `rasterizeToPngOrThrow()` tells the reasons apart, `findUnavailabilityReason()` says why rendering is off. Settings `Common.SvgRasterizer.*` (`binaryPath`, `timeoutSeconds`, `addressSpaceBytes`, `maxSvgBytes`, `maxEdgePixels`, `maxPngBytes`). `enshrined/svg-sanitize` is only suggested (GPL-2.0-or-later): when installed it runs as an extra pass. The sanitiser also removes an attribute whose prefix is bound to no namespace (`xlink:href` without `xmlns:xlink`, which an HTML page binds and follows) and CSS functions that take a URL as a plain string (`image-set(`, `image(`, `src(`, `cross-fade(`; `SvgSanitizer::STRING_URL_CSS_FUNCTIONS`) in `<style>`, `style=""` and presentation attributes. — `ddd-untrusted-input-specialist` › Helpers table (clean an SVG, render an SVG to PNG) and › "SVG: clean and render", Traits › "SVG is code"; `ddd-standards` (foreign input row) unchanged; README › untrusted input; AGENTS.md › Untrusted Input
- **Changed (`app:untrusted-input:check-runtime`):** reports `svg-rasterizer`: SAFE when a renderer draws a probe, UNAVAILABLE (new status, does not fail the check; `UntrustedInputRuntimeChecks::isSafe()` accepts it, `hasUnavailableCapabilities()` tells) when none is installed, BROKEN (exit 1) when one is installed but renders no PNG; UNAVAILABLE also when `prlimit` is missing or `binaryPath` names resvg, with the reason as detail. The probe runs at most once per process for `checkRuntime()` / `isSafe()` (health checks); the command and `checkRuntime(probeSvgRasterizerAgain: true)` probe afresh. `IsolatedProcess::isAddressSpaceLimitAvailable()` tells whether a memory cap exists. What a host does: to render SVG, install `librsvg2-bin` and util-linux (`prlimit`) in the PHP image (`apt-get install librsvg2-bin util-linux`; Alpine `librsvg util-linux`) and run the check in the image build; nothing to do otherwise. — `ddd-untrusted-input-specialist` › Enforcement › Runtime check; README › untrusted input (image build step)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `RasterizedSvg` | src/Infrastructure/Untrusted/RasterizedSvg.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `SvgRasterizer` | src/Infrastructure/Untrusted/SvgRasterizer.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `SvgSanitizer` | src/Infrastructure/Untrusted/SvgSanitizer.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheck::STATUS_UNAVAILABLE` | src/Infrastructure/Untrusted/UntrustedInputRuntimeCheck.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheckService::SVG_RASTERIZER_PROBE_BODY` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeCheckService::SVG_RASTERIZER_PROBE_EDGE_PIXELS` | src/Infrastructure/Services/UntrustedInputRuntimeCheckService.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `UntrustedInputRuntimeChecks::hasUnavailableCapabilities()` | src/Infrastructure/Untrusted/UntrustedInputRuntimeChecks.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `IsolatedProcess::isAddressSpaceLimitAvailable()` | src/Infrastructure/Untrusted/IsolatedProcess.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build `0c4adf2` / `514bc00`; read the changelog entries, the diff since
  `v3.63.2`, `ddd-untrusted-input-specialist` and `ddd-standards`, and attacked the sanitiser and the renderers.
- Security review of `SvgSanitizer` (each case now a test in `SvgSanitizerTest`): `uRl(`, comments around and inside
  `url()`, quoted `url("#a)")` followed by a remote one, CDATA in `<style>`, CSS escapes (`\75rl`, `\40import`),
  `<a href="javascript:">`, `<animate attributeName="href">` and `<set>`, `href` with leading whitespace and character
  references, `<use>` / `<image>` with an `image/svg+xml` data URL (nested SVG), UTF-16 with and without a DOCTYPE,
  UTF-8 BOM, nesting deeper than libxml's 256 levels (refused, no recursion issue), aliased xlink prefix, `href` in the
  SVG namespace, `xml:base` on a child. All removed or refused. Billion laughs without a DOCTYPE is not possible (no
  entity can be declared); its renderer analogue, a `<use>` bomb (10^10 instances), is stopped by both renderers'
  element limits (librsvg: 500000 referenced elements, about 1.4 s; resvg: nodes limit) and by the time limit.
- Defects found and fixed in this pass (commit `1b2173f`, tests first shown red on the old code):
  1. An attribute with a prefix bound to no namespace (`<image xlink:href="http://…">` without `xmlns:xlink`) was
     kept: libxml stores it as a plain attribute named `xlink:href`, so neither the `href` rule nor the namespace rule
     saw it. An HTML page that embeds the SVG inline binds `xlink:` itself and fetches. Now removed.
  2. CSS functions that take a URL as a plain string (`image-set("https://…" 1x)`, `-webkit-image-set(`, `src(`,
     `image(`, `cross-fade(`) passed `<style>`, `style=""` and presentation attributes: the check looked only at
     `url(`. Browsers fetch `image-set()` strings. Now refused (`SvgSanitizer::STRING_URL_CSS_FUNCTIONS`).
  3. `SvgRasterizer` gave resvg one edge chosen from the viewBox, while resvg sizes by `width` / `height`: a 162-byte
     SVG (`width="1" height="300" viewBox="0 0 300 1"`) asked resvg 0.45 for a 20 GB pixmap at 4096. With `prlimit`
     it aborted; without `prlimit` it ran into the time limit. Now both `--width` and `--height` (resvg fits into the
     box, verified: 2 x 512 for that SVG); the private viewBox guess is gone.
- Renderers and network (Docker, Debian trixie, rsvg-convert 2.60.0, resvg 0.45.1, container without network for the
  test run): fed RAW hostile SVG (no sanitiser) with `@import`, remote `url()` paint, `<image href="http://…">`,
  `xlink:href`, remote `<use>`, `file:///etc/passwd` against a local listener: no connection from either tool.
  librsvg only loads `data:` and files below the SVG's own directory; resvg has no network code but DOES read local
  files by absolute or relative path (it read `../secret.txt` and tried to decode it). `IsolatedProcess` gives no
  network or file isolation (its own docblock says so); what protects us is the sanitiser (`href` only `#…` or a
  checked raster `data:` URL, `url()` only local), the renderers' own refusal of remote URLs, the fresh working
  directory holding only `input.svg`, and the container's network policy.
- Pixel bound: the output is bounded before rendering by the renderer arguments (rsvg-convert `--width`/`--height`
  `--keep-aspect-ratio`, now resvg `--width`/`--height`) and checked after (`RasterImageDecoder::probe()`). Huge
  `width`/`height`/viewBox, a 3 MB path, tiny scaled patterns: all under 200 ms at 512. A huge filter region:
  librsvg clamps to the canvas (171 ms); resvg tries to allocate it (419 TB, aborted) — see Open points.
- Runtime check (`UNAVAILABLE`): additive. `isSafe()` accepts it and the command exits 0 when rendering is off (no
  rsvg-convert, no `prlimit`, resvg configured), so hosts without a renderer see one extra row and a note, nothing else. Verified in the container:
  SAFE with rsvg-convert (`16 x 8 PNG`), UNAVAILABLE with both renderers removed. New exit 1 only when a renderer is
  installed but cannot draw the probe (BROKEN), which is the intended signal. A host that reads the `--format=json`
  rows itself and treats every status other than SAFE as a failure must accept UNAVAILABLE (changelog says it).
- Decisions on the three design risks, implemented in this pass (commit `ad87a5d`):
  1. No memory cap, no rendering: without `prlimit` (`IsolatedProcess::isAddressSpaceLimitAvailable()`)
     `findUnavailabilityReason()` returns `SvgRasterizer::NO_MEMORY_LIMIT_REASON` and the runtime check shows
     `svg-rasterizer` UNAVAILABLE with it (verified in the container with `prlimit` moved away), not BROKEN.
  2. resvg refused entirely (`SvgRasterizer::RESVG_REFUSED_REASON`), also when `binaryPath` names it: tried first with
     `--resources-dir` set to the empty working directory, resvg 0.45.1 still drew `../secret.png` and
     `/tmp/abs-secret.png` (only `file://` URLs and names not found failed), so the option is no fence. Auto-detection
     looks only for rsvg-convert; rsvg-convert drew neither `../`, an absolute path nor `file://`.
     `testResvgReadsAFileOutsideItsResourcesDirectory` documents the leak (skips once a resvg fences it),
     `testRsvgConvertReadsNoFileOutsideTheWorkingDirectory` holds the fence we rely on. The earlier resvg edge fix
     (`1b2173f`) stays harmless: resvg is no longer run.
  3. The renderer probe runs at most once per process for `checkRuntime()` / `isSafe()` (static memo, a copy handed
     out); `checkRuntime(probeSvgRasterizerAgain: true)` probes afresh and the command always does
     (`testTheRendererProbeRunsOncePerProcessUnlessAskedAfresh`).
- Rasteriser tests in the container (rsvg-convert 2.60.0, resvg 0.45.1, prlimit, no network): `SvgRasterizerTest`
  9/9 green with no skip (no fetch, bound, no memory cap, resvg refused, resvg leak shown, rsvg-convert fence),
  `SvgSanitizerTest` 36/36, the memo test green; `UntrustedInputRuntimeCheckServiceTest` needs Imagick (not in the plain
  image), checked by hand as above. Locally (no renderer, no `prlimit` on macOS) the unit suite is green (1649 tests), the renderer tests skip.
- Standards (`ddd-standards`): no own token, secret or settings format; settings through `Config::getSetting()` in
  `config/app/Common/SvgRasterizer.php`, no env variable; the renderer runs as `IsolatedProcess`; XML through
  `SafeXml`. `enshrined/svg-sanitize` is suggested only (GPL), never required.
- Skills: `ddd-untrusted-input-specialist` updated with the feature (helpers table, "SVG: clean and render", trap,
  runtime check); this pass added the unbound-prefix rule and `STRING_URL_CSS_FUNCTIONS`. Its description already
  names SvgSanitizer, SvgRasterizer and "rendering SVG to PNG" (1019 characters, under the limit). README and
  AGENTS.md name both classes. Stale knowledge: none found; `ddd-files-specialist` ("PREVIEW/THUMBNAIL of a
  non-raster file (SVG, PDF)") still holds, file previews do not use the rasteriser.
- Conventions checked: `declare(strict_types=1)`, no `private` / `final`, one class per file, descriptive names, no
  struct-shaped arrays on public surface (`RasterizedSvg` is a typed result).
- Public repository checked: no application names, people or local paths in the diff.
- Trigger questions (a fresh session picks the right skill):
  1. "How do I render a website's SVG logo to PNG so the model can look at it?" → `ddd-untrusted-input-specialist`,
     helpers table and "SVG: clean and render": `SvgRasterizer::rasterizeToPng($svgBytes, 1024)`.
  2. "The runtime check says svg-rasterizer UNAVAILABLE — is the image broken?" → `ddd-untrusted-input-specialist`,
     Enforcement › Runtime check: no, rendering is off and the detail says why (no rsvg-convert, no `prlimit`, resvg
     configured); install `librsvg2-bin` and util-linux to render SVG.
  4. "Can I set binaryPath to resvg?" → `ddd-untrusted-input-specialist`, "SVG: clean and render": no, resvg is
     refused (`SvgRasterizer::RESVG_REFUSED_REASON`); use rsvg-convert.
  3. "Can I serve an uploaded SVG inline after cleaning it?" → `ddd-untrusted-input-specialist`, helpers table and
     rule 3: `SvgSanitizer::sanitize()` cleans it; `UntrustedContentResponseDto` serves only JPEG, PNG, GIF and WebP
     inline, so an SVG goes out as attachment or is rendered to PNG with `SvgRasterizer`.

## Open points

- Resolved in this pass: no rendering without a memory cap, resvg refused, renderer probe memoised per process (see
  above).
- Not blocking: the final `isFreeOfActiveContent()` refuses a whole logo whose text says "javascript:" or "@import"
  (false positive, safe direction).
- Not blocking: development machines without `prlimit` (macOS) do not render SVG; the renderer tests skip there and
  run in a Linux container with `librsvg2-bin` and util-linux.
