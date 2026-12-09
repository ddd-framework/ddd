# Knowledge check 3.64.0

Version: 3.64.0
Since: v3.63.2

## Changelog entries

- **Added (`DDD\Infrastructure\Untrusted\SvgSanitizer`, `SvgRasterizer`, `RasterizedSvg`):** an SVG from outside (a website's logo) can be rendered to PNG for a model to look at, without ImageMagick (its policy keeps denying the SVG coder). `SvgSanitizer::sanitize($svgBytes)` (or `sanitizeOrNull()`) removes scripts, `on*` handlers, `foreignObject`, XInclude, stylesheet processing instructions, `xml:base`, every `href` / `xlink:href` other than a local `#fragment` or a `data:image/(png|jpeg|gif|webp)` picture on `<image>`, `@import` and every non-local `url()`; a DOCTYPE with entities is refused, `.svgz` is inflated with a cap. `SvgRasterizer::rasterizeToPng($svgBytes, $maxEdgePixels): ?RasterizedSvg` sanitises, renders with `rsvg-convert` (else `resvg`) as an `IsolatedProcess` with a time and memory limit, bounds and checks the PNG (`RasterImageDecoder::probe()`); `rasterizeToPngOrThrow()` tells the reasons apart, `findUnavailabilityReason()` says why rendering is off. Settings `Common.SvgRasterizer.*` (`binaryPath`, `timeoutSeconds`, `addressSpaceBytes`, `maxSvgBytes`, `maxEdgePixels`, `maxPngBytes`). `enshrined/svg-sanitize` is only suggested (GPL-2.0-or-later): when installed it runs as an extra pass. The sanitiser also removes an attribute whose prefix is bound to no namespace (`xlink:href` without `xmlns:xlink`, which an HTML page binds and follows) and CSS functions that take a URL as a plain string (`image-set(`, `image(`, `src(`, `cross-fade(`; `SvgSanitizer::STRING_URL_CSS_FUNCTIONS`) in `<style>`, `style=""` and presentation attributes. — `ddd-untrusted-input-specialist` › Helpers table (clean an SVG, render an SVG to PNG) and › "SVG: clean and render", Traits › "SVG is code"; `ddd-standards` (foreign input row) unchanged; README › untrusted input; AGENTS.md › Untrusted Input
- **Changed (`app:untrusted-input:check-runtime`):** reports `svg-rasterizer`: SAFE when a renderer draws a probe, UNAVAILABLE (new status, does not fail the check; `UntrustedInputRuntimeChecks::isSafe()` accepts it, `hasUnavailableCapabilities()` tells) when none is installed, BROKEN (exit 1) when one is installed but renders no PNG. What a host does: to render SVG, install `librsvg2-bin` in the PHP image (`apt-get install librsvg2-bin`; Alpine `librsvg`) and run the check in the image build; nothing to do otherwise. — `ddd-untrusted-input-specialist` › Enforcement › Runtime check; README › untrusted input (image build step)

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
- Runtime check (`UNAVAILABLE`): additive. `isSafe()` accepts it and the command exits 0 when no renderer is
  installed, so hosts without a renderer see one extra row and a note, nothing else. Verified in the container:
  SAFE with rsvg-convert (`16 x 8 PNG`), UNAVAILABLE with both renderers removed. New exit 1 only when a renderer is
  installed but cannot draw the probe (BROKEN), which is the intended signal. A host that reads the `--format=json`
  rows itself and treats every status other than SAFE as a failure must accept UNAVAILABLE (changelog says it).
- Rasteriser tests in the container: `SvgRasterizerTest` 5/5 green (incl. the no-fetch test and the new both-renderer
  bound test), `SvgSanitizerTest` 36/36; `UntrustedInputRuntimeCheckServiceTest` needs Imagick (not in the plain
  image), checked by hand as above. Locally (no renderer) the unit suite is green, the renderer tests skip.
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
     Enforcement › Runtime check: no, no renderer is installed; install `librsvg2-bin` to render SVG.
  3. "Can I serve an uploaded SVG inline after cleaning it?" → `ddd-untrusted-input-specialist`, helpers table and
     rule 3: `SvgSanitizer::sanitize()` cleans it; `UntrustedContentResponseDto` serves only JPEG, PNG, GIF and WebP
     inline, so an SVG goes out as attachment or is rendered to PNG with `SvgRasterizer`.

## Open points

- Not blocking, design risk: without `prlimit` (macOS, images without util-linux) the renderer has no memory cap,
  only the time limit. resvg allocates a filter region of the user's choosing (librsvg clamps it to the canvas), so a
  small SVG can make resvg ask for gigabytes there. Options: refuse resvg (or any renderer) when `prlimit` is missing,
  or keep rsvg-convert the only renderer in production; the runtime check could report a missing `prlimit` as BROKEN
  for the renderer. Owner decision.
- Not blocking: resvg reads local files named by an `href` (absolute or `../`); only the sanitiser stands in front of
  that. A second fence would be resvg's `--resources-dir` set to the working directory (check whether it also stops
  absolute paths) or preferring rsvg-convert, which refuses files outside the SVG's directory.
- Not blocking: a health check that calls `checkRuntime()->isSafe()` now starts the renderer once per call (probe,
  about 10 ms, up to `timeoutSeconds`). Fine for the image build and deploys; a frequently polled health endpoint
  might cache the result.
- Not blocking: the final `isFreeOfActiveContent()` refuses a whole logo whose text says "javascript:" or "@import"
  (false positive, safe direction).
