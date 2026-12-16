# ImageMagick allow-list policy (ImageMagick 7)

Replace the image's `policy.xml` (`/usr/local/etc/ImageMagick-7/policy.xml` for a source build,
`/etc/ImageMagick-7/policy.xml` for distribution packages; `magick -list policy` shows the path in use). ImageMagick 7
applies the policies in file order and the last match wins: deny everything, then allow the raster coders.

```xml
<policymap>
  <policy domain="resource" name="memory" value="256MiB"/>
  <policy domain="resource" name="map" value="512MiB"/>
  <policy domain="resource" name="disk" value="1GiB"/>
  <policy domain="resource" name="width" value="16KP"/>
  <policy domain="resource" name="height" value="16KP"/>
  <policy domain="resource" name="area" value="128MP"/>
  <policy domain="resource" name="list-length" value="32"/>
  <policy domain="system" name="max-memory-request" value="256MiB"/>

  <policy domain="delegate" rights="none" pattern="*"/>
  <policy domain="filter" rights="none" pattern="*"/>
  <policy domain="path" rights="none" pattern="@*"/>

  <policy domain="module" rights="none" pattern="*"/>
  <policy domain="module" rights="read | write" pattern="{JPEG,PNG,GIF,WEBP,HEIC,jpeg,png,gif,webp,heic}"/>

  <policy domain="coder" rights="none" pattern="*"/>
  <policy domain="coder" rights="read | write" pattern="{JPEG,JPG,PNG,GIF,WEBP,HEIC,HEIF,jpeg,jpg,png,gif,webp,heic,heif}"/>
</policymap>
```

- **Case**: the patterns are case-sensitive. A policy listing only `JPEG` refuses `setImageFormat('jpeg')` ("not
  authorized by the security policy `jpeg'", from `RegisterStaticModule` on a build with the `module` domain) unless
  that coder is already loaded in the process — a fresh worker that read a PNG fails on the first lower-case `jpeg`,
  and anything that loaded all coders first (`Imagick::queryFormats()`) hides the trap. Code sets output formats by
  their upper-case coder name — `RasterImageDecoder::setOutputFormat($imagick, 'jpg')` sets `JPEG` (aliases
  resolved, non-raster names refused); never a lower-case literal in `setImageFormat()`. The template lists both cases
  so vendor code that writes lower case keeps working; a policy with upper-case names only makes
  `app:untrusted-input:check-runtime` report `imagemagick-lower-case-output-format` UNAVAILABLE (no failure: Core's own
  writes are upper-case). Lower-case names add no coder: they name the same raster coders.
- Add a coder only for a format the application writes itself (e.g. `PNG32`); every added coder is reachable by
  foreign bytes through any unpinned read.
- Pseudo-formats (`plasma:`, `xc:`, `label:`, `text:`) are refused by this policy; code that draws with them needs its
  own coder entry and must never get foreign input.
- **Text in images** (`annotateImage()`, `ImagickDraw::annotation()`: labels, tile numbers) needs ImageMagick built
  with Freetype (`magick -list configure` shows `freetype` among the DELEGATES) and a font ImageMagick lists
  (`Imagick::queryFonts()`; install a font package and fontconfig, Debian / Ubuntu `fonts-dejavu-core`). Without
  Freetype ImageMagick falls back to its PostScript renderer, which this policy refuses ("delegate library support
  not built-in (Freetype)", then "not authorized `PS'") — never open `PS` for it. `app:untrusted-input:check-runtime`
  reports `text-rendering` UNAVAILABLE then (no failure); code that draws text catches the failure and leaves the text
  out, with one log line per process.
- Remove Ghostscript (`gs`) from the image when nothing needs it; keep the `libgs` library if another package links it.
- **ImageMagick 6 (Debian / Ubuntu `libmagickwand-6`)**: the same file as `/etc/ImageMagick-6/policy.xml` works
  (6.9.11: `{…}` patterns, `module` domain, last match wins). The distribution's default refuses only PS, EPS, PDF and
  XPS: MVG decodes, and an unpinned read of MSL (segfault) or TEXT (assertion abort) kills the PHP process — always
  replace it.
- Build step after installing the file: `php bin/console app:untrusted-input:check-runtime` (fails the build when a
  coder is open or `gs` is on the PATH). Every ImageMagick probe runs in a PHP CLI child: the image needs the PHP CLI
  binary with the same imagick and ImageMagick as the serving process (a PHP-FPM health check included); no CLI, no
  imagick in the CLI or another ImageMagick there is BROKEN (exit 1), and a coder that crashes the child is UNSAFE.
- `RasterImageDecoder::applyResourceLimits()` stays at or below these ceilings (Imagick can only lower them).
- **No `time` resource** (the template had `time` 60 before): ImageMagick 6 ends the whole PHP process (exit 1, no
  exception) when a read exceeds it, and Imagick cannot raise a `policy.xml` ceiling. Remove the line from an existing
  file; `app:untrusted-input:check-runtime` reports `imagemagick-time-limit` UNSAFE on ImageMagick 6 while it is
  there. Do not set `MAGICK_TIME_LIMIT` either (the decoder lifts it, other Imagick code does not). Bound time by a
  process deadline instead (`IsolatedProcess`, the worker's limits).
