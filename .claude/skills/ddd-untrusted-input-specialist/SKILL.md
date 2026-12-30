---
name: ddd-untrusted-input-specialist
description: "Keeps foreign input (uploads, mail, URLs, API bodies, model output, drive files) from being run as code. Covers the rule and helpers: RasterImageDecoder, GuardedHttpFetchService (SSRF-safe, batch), HtmlMarkdownConverter, SafeXml, ContainedPath, IsolatedProcess (bubblewrap, gVisor), ArchiveInspector, DocumentTextExtractionService, UntrustedContentResponseDto, ExcelDocument, Datafilter sanitizeHtml, UnsafeNameCharacters, SvgSanitizer, SvgRasterizer; sink scan UntrustedSinkScanTestCase + allowlist, ImageMagick policy.xml (no time limit), app:untrusted-input:check-runtime. Use when handling an upload or image, fetching user URLs, turning a page into text for a model, serving an attachment, parsing XML, SVG, PDF, Office or ZIP, reading a document's text, rendering SVG to PNG, running a converter, an Excel export, HTML to PDF loses styles, a worker or PHP-FPM exits on an image (time limit exceeded), showing or creating a file name, sink scan fails, Ghostscript is found, or ImageMagick refuses jpeg or draws no text."
metadata:
  author: mgamadeus
  version: "1.0.0"
  framework: mgamadeus/ddd
---

# DDD Untrusted Input Specialist

No byte or string from outside is ever executed or interpreted as code by our servers, and nothing surprises us.

**Foreign** = everything our own code did not produce: uploads, inbound mail, URLs and what they answer, third-party API
bodies, model output, files in a drive or workspace, and anything a client sends ABOUT them (name, type, size,
dimensions).

## The rule (8 points)

1. Foreign bytes never reach an interpreter: no PostScript / PDF / SVG / MVG / MSL decode by ImageMagick, no Office
   conversion outside a sandbox, no `unserialize` without `allowed_classes`, no YAML object tags, no `include`, no
   template from a string, no formula, no `eval`.
2. The type comes from the magic bytes against an allow-list, the decoder is pinned to it, resource limits are set
   first. A client-declared type, extension, size or dimension is never stored or served.
3. Foreign bytes are served as attachment with a server-chosen type, `X-Content-Type-Options: nosniff` and
   `Content-Security-Policy: ... sandbox`; inline only for JPEG, PNG, GIF, WebP.
4. A URL from outside is fetched only through `GuardedHttpFetchService`. A path from outside is contained
   (`ContainedPath`) before any file function sees it.
5. XML and HTML from outside are parsed only through `SafeXml` (no network, no DTD, no entities, no `PARSEHUGE`, size cap).
6. Processes are `IsolatedProcess`: argument array, server-generated paths, stripped environment, timeout.
7. Strings written into spreadsheets are text (`ExcelDocument::writeCellValue()`). HTML is sanitised once, at output
   (`Datafilter::sanitizeHtml()`), and never edited afterwards. A request string marked `#[KeepRawInput]` was not
   sanitised on input: it is escaped at output like any foreign text.
8. A raw call to a sink outside the helpers needs an entry with its reason in the package's
   `config/untrusted-sinks-allowlist.php`; the sink scan test enforces it.

## Helpers (`DDD\Infrastructure\Untrusted\…`, static unless noted)

| Need | Use | Never |
|---|---|---|
| decode an image | `RasterImageDecoder::readBlob($bytes)` / `readFirstFrameOfFile($path)`; `probe($bytes)` → `RasterImageInfo` (width, height, mimeType from the bytes); `detectFormat()` / `isAllowed()`; encode with `setOutputFormat($imagick, 'jpg')` (upper-case coder name); every read sets the pixel, area, memory and disk limits (`applyResourceLimits()`) and NO time limit (`liftTimeLimit()`, below) | `new Imagick()` + `readImageBlob()` (the magic bytes pick the coder: PostScript runs Ghostscript); `Imagick::setResourceLimit(Imagick::RESOURCETYPE_TIME, …)` |
| fetch a URL from outside | `GuardedHttpFetchService::fetch($url, $maxBytes, $timeout, $maxRedirects, $allowedContentTypes, $requestHeaders, $totalTimeoutSeconds, $followMetaRefresh, $crossOriginRequestHeaderNames)` (container service) → `GuardedHttpFetchResult` (`isSuccessful()`, `body`, `charset`, `refusalReason`); several at once: `fetchMultiple($urls, …, $maxConcurrency)` → `GuardedHttpFetchResults`; the next checked address after a failed connect (below) | Guzzle / `file_get_contents($url)` / `get_headers()` on a user URL |
| a fetched HTML page as text for a model | `HtmlMarkdownConverter::convertHtmlToMarkdown($html, $baseUrl, $charset)` → `HtmlMarkdown` (`title`, `markdown`, `isTruncated`); `convertPlainTextToMarkdown()`; below | an own DOM walk, a third-party HTML parser, `strip_tags()` |
| parse XML / HTML | `SafeXml::loadXml()` / `loadSimpleXml()` / `loadHtml()` (reads UTF-8 whatever the page declares, `SafeXml::HTML_PARSE_IGNORE_ENCODING`: convert first with `HtmlMarkdownConverter::convertToUtf8()`; invalid UTF-8 is replaced by U+FFFD, never read as Latin-1) / `createReader()` read node by node with `SafeXml::readNextNode()` (refuses a DOCTYPE in any encoding: the byte check before the parse sees only ASCII-compatible text; an empty document is refused before the parser); no libxml error is collected or reported (`SafeXml::LIBXML_SILENT_FLAGS`, internal error list off during the parse) | `DOMDocument::loadXML()` with `LIBXML_NOENT` / `DTDLOAD` / `PARSEHUGE`, `simplexml_load_string()`, `libxml_use_internal_errors(true)` around a parse of foreign bytes (every error kept in memory) |
| a path from a request | `ContainedPath::resolveExistingFile($root, $relative, ['svg'])` / `resolveNewFile()` | `file_get_contents($root . $requestDto->path)` |
| run a converter / scanner | `IsolatedProcess::create($binary, $arguments, $workingDirectory, $timeout)` + `createWorkingDirectory()` / `removeWorkingDirectory()` | `exec()`, `shell_exec()`, `Process::fromShellCommandline()`, foreign names on a command line |
| run a converter without network, other processes or host files (Linux) | `IsolatedProcess::createSandboxed($binary, $arguments, $workingDirectory, $isolatedSandboxSettings)` → `IsolatedSandboxProcess` (bubblewrap; below) | a converter of a shared worker on the host's network |
| look into a ZIP (OOXML, ODF) | `ArchiveInspector::inspectZip($path)` → `ArchiveInspection` (entry names, sizes, `hasUnsafeEntryNames`); `readEntry()` with a cap | `ZipArchive::extractTo()`, `PharData` |
| the text of a document (PDF, Word, Excel, PowerPoint, OpenDocument, plain text) | `DocumentTextExtractionService::extractDocumentText($bytes, $fileName, $contentType)` / `extractDocumentTextOfFileContent($fileContent)` (container service, `DDD\Infrastructure\Services`) → `DocumentText` (`pageTexts`, `pageNames`, `documentKind`, `failureReason`, `renderPagesForModel()` → `DocumentTextPagesRead`); below | an own `ZipArchive` / `DOMDocument` walk over an Office file, `pdftotext` through `exec()`, PhpWord / PhpSpreadsheet readers on foreign bytes |
| serve foreign bytes | `new UntrustedContentResponseDto($bytes, $serverType, $fileName, $inlineWanted)` or `UntrustedContentHeaders::applyToResponse()` | the stored client type as Content-Type, a raw file name in `Content-Disposition` |
| a spreadsheet export | `ExcelDocument::fromArray()` / `addSheetFromData()`; own sheets: `ExcelDocument::writeCellValue()`, `createXlsxWriter()` | `$sheet->setCellValue()` / `fromArray()` with user strings |
| HTML printed raw | `Datafilter::sanitizeHtml($html)` | `sanitizeInput()` for output (it decodes entities back into tags) |
| clean an SVG (to serve inline or render) | `SvgSanitizer::sanitize($svgBytes)` (throws `UntrustedContentException`) / `sanitizeOrNull()` | a regex over the SVG, `strip_tags()`, ImageMagick's SVG coder |
| render an SVG to PNG (a logo a model looks at) | `SvgRasterizer::rasterizeToPng($svgBytes, $maxEdgePixels): ?RasterizedSvg` (`pngBytes`, `rasterImageInfo`); `rasterizeToPngOrThrow()`; `findUnavailabilityReason()` | `Imagick` with `setFormat('SVG')`, `rsvg-convert` on raw bytes, `resvg`, Inkscape or a browser on the server |
| a name people read (file, folder, drive, connection, path) | refuse a new name: `UnsafeNameCharacters::findUnsafeNameCharactersReason($name)` (null = fine; reason code `UnsafeNameCharacters::REASON_CODE`); show a name or a line of names: `UnsafeNameCharacters::escapeUnsafeNameCharacters($line)` | a raw name on a consent card, a refusal or a list (`Invoice\u{202E}fdp.exe` reads `Invoiceexe.pdf`) |

### Document text (`DocumentTextExtractionService`)

`extractDocumentText(string $bytes, string $fileName = '', ?string $contentType = null, ?DocumentTextExtractionSettings
$settings = null): DocumentText` (container service) reads a foreign document page by page; it never throws for the
document: an unreadable one comes back with `DocumentText::$failureReason` (too large, legacy Office, a plain ZIP, a
damaged or hostile file, poppler or PHP ext-zip missing, a tool that timed out, could not start or was ended by a
signal), or a reader failing on the content in a way of its own (a `ValueError`: answered as a reason and logged).
`extractDocumentTextOfFileContent(FileContent)` takes a file of a file source (`ddd-files-specialist`).

- **Kind from the bytes:** `%PDF-` (`isPdf()`), `PK\x03\x04` (OOXML by `word/document.xml`, `xl/workbook.xml`,
  `ppt/presentation.xml`; OpenDocument by `mimetype` + `content.xml`), OLE (refused: legacy Office), else plain text
  only when the bytes are valid UTF-8 without NUL AND the extension (`textFileExtensions`) or a `text/*` type says
  text. Name and type never pick another kind.
- **PDF:** poppler `pdfinfo` / `pdftotext` as `IsolatedProcess` (time limit `PROCESS_TIMEOUT_SECONDS`, `prlimit`
  address-space cap where installed; not the bubblewrap sandbox). Both output streams are read while the tool runs:
  standard output up to `DocumentTextExtractionService::MAX_PDF_TEXT_BYTES` (`pdftotext`) or
  `DocumentTextExtractionService::MAX_TOOL_OUTPUT_BYTES` (`pdfinfo`, `pdftoppm`, `tesseract`), the process stopped
  there; the error output is discarded as it comes (nothing is buffered, nothing spills into a temporary file). A
  Symfony process exception (timeout, start failure, signal) becomes the failure reason; an OCR page that fails reads
  as empty. A text layer under `MIN_TEXT_LAYER_CHARACTERS` is read by `pdftoppm` + `tesseract` (`ocr`, `maxOcrPages`,
  `ocrLanguages` → `buildOcrArguments()`) one page at a time: `pdftoppm -f N -l N -singlefile -gray` at
  `OCR_RESOLUTION_DPI`, lowered from the page size `pdfinfo` reports so a page stays at most `MAX_OCR_PAGE_PIXELS`
  (25 MP; `buildOcrRenderSizeArguments()`, unknown size: `-scale-to OCR_FALLBACK_LONGEST_SIDE_PIXELS`), the image
  checked against `MAX_OCR_PAGE_IMAGE_BYTES`, read and deleted before the next page; charged against the document
  budget and `maxOcrSeconds` for all of it (each process gets at most the seconds left): OCR stops when either is
  spent, the pages left unread mark the result truncated. Every other kind is pure PHP.
- **Office / ODF:** the ZIP is checked by `ArchiveInspector::inspectZip()` with `MAX_ARCHIVE_ENTRIES`,
  `MAX_ARCHIVE_UNCOMPRESSED_BYTES`, `MAX_ARCHIVE_COMPRESSION_RATIO` (a bomb is refused before an entry is read), each
  XML part read with `readEntry()` up to `MAX_XML_PART_BYTES` and streamed through `SafeXml::createReader()` and `SafeXml::readNextNode()` (a
  DOCTYPE in any encoding, an entity: refused; an empty part is no text; no document tree, so a 49 MB part stays under 200 MB of process memory); every text node is read
  once (nested `t` or paragraph elements never repeat text); macros (`vbaProject.bin`) are never read; external
  relationships are skipped; only the relationships the first `maxExtractedPages` sheet or slide references name are
  kept (later references only counted). Sheets and slides: each part read once (a second reference to it is an empty page), the
  first `maxExtractedPages` only (the rest counted), together at most
  `DocumentTextExtractionService::MAX_TOTAL_PAGE_PART_BYTES` (later pages stay empty); OpenDocument sheets and slides
  past `maxExtractedPages` are counted in the same stream, never built. Shared strings: at most
  `DocumentTextExtractionService::MAX_SHARED_STRINGS` strings and
  `DocumentTextExtractionService::MAX_SHARED_STRINGS_CHARACTERS` characters (later ones read as empty).
- **Caps:** `maxDocumentBytes` (larger: unread, failure reason), `maxExtractedPages` (`totalPageCount` still counts
  all), `DocumentTextExtractionService::MAX_DOCUMENT_CHARACTERS` kept for the whole document (a
  `DocumentTextOutputBudget`, charged as text is collected: `DocumentTextOutputBudget::takeText()`,
  `DocumentTextOutputBudget::$remainingCharacters`, `DocumentTextOutputBudget::$isExhausted`),
  `DocumentTextExtractionService::MAX_DOCUMENT_WORK_UNITS` of work for the whole document
  (`DocumentTextOutputBudget::chargeWork()`: every paragraph, sheet row and cell, shared string and line costs, empty
  ones too, a cell or string also per 100 characters; a cell written over the same column still counts toward the
  page), `MAX_PAGE_CHARACTERS` per page in characters, not bytes (held while a row or an OpenDocument cell is built, a
  cell converted only up to what the page can still take), `MAX_SHEET_COLUMNS` per row (a repeated OpenDocument
  cell keeps every column up to it; a row is cut, never shifted), `MAX_ODF_REPEAT` per repeated row. Text without pages of its own (Word, OpenDocument text, plain text) goes paragraph by paragraph into
  `DocumentTextFlowPages`: pages of `DocumentText::FLOW_PAGE_CHARACTERS`, a longer paragraph cut into several pages,
  runs of empty paragraphs kept as one empty line; the pagination runs over the whole document, the first
  `maxExtractedPages` pages kept and the later ones counted as the pages they really are. Text not in `pageTexts` sets
  `DocumentText::$isTruncated` (`DocumentTextOutputBudget::isTruncated()`, `markTruncated()`), pages past
  `maxExtractedPages` included (they also raise `totalPageCount`). Nothing is shortened silently.
- **Result:** `DocumentText` (`sha256`, `documentKind` `KIND_PDF` / `KIND_WORD` / `KIND_SPREADSHEET` /
  `KIND_PRESENTATION` / `KIND_TEXT` / `KIND_UNSUPPORTED`, `pageWord` page / sheet / slide, `pageTexts`, `pageNames`,
  `totalPageCount`, `readByOcr`, `isTruncated`, `failureReason`; `hasText()`, `countExtractedPages()`, `getShortDocumentId()`,
  `renderPagesForModel($fromPage, $toPage, $maxCharacters)` → `DocumentTextPagesRead` with `nextPage`). The text is
  foreign: a model reads it as data.
- **Settings** `Common.DocumentTextExtraction` (`config/app/Common/DocumentTextExtraction.php`, per key through
  `Config::getSetting()`; `getSettings()` → `DocumentTextExtractionSettings`, `fromConfigNode()`): `maxDocumentBytes`
  25 MB, `maxExtractedPages` 500, `ocr`, `ocrLanguages`, `maxOcrPages` 50, `maxOcrSeconds` 300, `textFileExtensions`, `cacheGroup`,
  `cacheTtlSeconds` 86400 (0 = not cached). The text is cached by the sha256 of the bytes; a cache outage only costs the
  extraction.
- **Seams:** every step is a protected method (`extractWordText()`, `readSheetText()`, `walkXmlPart()`, …); tests
  override `readSetting()`, `resolveCacheGroup()` and `createToolProcess()` (the poppler / tesseract process).

### Foreign URLs (`GuardedHttpFetchService`)

`fetch($url, $maxBytes, $timeoutSeconds, $maxRedirects, $allowedContentTypes, $requestHeaders, $totalTimeoutSeconds,
$followMetaRefresh, $crossOriginRequestHeaderNames)` (container service) answers a `GuardedHttpFetchResult`; it never throws for a foreign URL.

- **Never through a proxy:** every request sets `no_proxy` to `*` (`GuardedHttpFetchService::NO_PROXY_FOR_ANY_HOST`):
  `HTTP_PROXY`, `HTTPS_PROXY`, `ALL_PROXY` of the environment are ignored by the curl, native and amp clients. A proxy
  connects by name and would bypass the pinned, checked address. (The `proxy` option cannot do it: `null` means "from
  the environment", and an empty proxy fails on the native client.)
- **Credentials stay with their origin:** `$requestHeaders` go to every hop of the same origin (scheme, host, port;
  `GuardedHttpFetchService::isSameOrigin()`); from the first redirect or meta refresh to another origin on, only the
  harmless ones are sent: `Accept`, `Accept-Language`, `Accept-Encoding`, `User-Agent`
  (`GuardedHttpFetchService::CROSS_ORIGIN_KEPT_REQUEST_HEADERS`) and the names given in `$crossOriginRequestHeaderNames`
  (a parameter of `fetch()` and `fetchMultiple()`, e.g. a trace id). Every other header, a credential under any name
  (`X-Api-Key`) included, is dropped, also when a later hop comes back; `Authorization`, `Cookie`,
  `Proxy-Authorization` (`GuardedHttpFetchService::CROSS_ORIGIN_NEVER_KEPT_REQUEST_HEADERS`) even when listed. Prefer
  passing no credentials at all.
- **Total time:** `$totalTimeoutSeconds` (null = none) is the budget of the whole fetch, every hop included: each hop
  gets at most what is left (`min($timeoutSeconds, remaining)`), a hop that would start with less than
  `GuardedHttpFetchService::MIN_CONNECT_ATTEMPT_SECONDS` left answers `REASON_TIMEOUT` without a request. Without it,
  `$timeoutSeconds` per hop only (hops × timeout).
- **DNS is outside the hard bound:** the guard resolves names synchronously in the PHP process (`dns_get_record()`,
  `gethostbyname()` through the system resolver); PHP cannot interrupt them or give them a timeout. So a resolution
  starts only while at least `MIN_CONNECT_ATTEMPT_SECONDS` of the budget are left, a refused name past the deadline
  is not resolved a second time for its reason (`REASON_TIMEOUT` instead of `REASON_UNRESOLVABLE` /
  `REASON_BLOCKED`), and nothing is requested after a resolution that ended past the deadline. A fetch (or a batch)
  therefore ends at most one resolution after its budget; one resolution lasts at most the system resolver's limit
  (`options timeout:` × `attempts:` per nameserver in `resolv.conf`; glibc default 5 s × 2). A host that needs a
  tighter bound sets e.g. `options timeout:1 attempts:2` (Docker `dns_opt`, Kubernetes `dnsConfig.options`).
- **Charset:** `GuardedHttpFetchResult::$charset` is the `charset` parameter of the last hop's Content-Type, lower case,
  null when none or not a plain name (`UntrustedContentHeaders::findCharsetOfContentType()`); `contentType` stays the
  base type.
- **Meta refresh (opt-in):** with `$followMetaRefresh`, a successful answer of a
  `GuardedHttpFetchService::META_REFRESH_CONTENT_TYPES` type (`text/html`, `application/xhtml+xml`) whose
  first `GuardedHttpFetchService::META_REFRESH_SCAN_BYTES` (64 KB, parsed through `SafeXml::loadHtml()`) carry
  `<meta http-equiv="refresh" content="N;url=…">` outside `<noscript>` (the bytes converted to UTF-8 from the
  answer's charset, else the page's `<meta charset>`; a non-ASCII target is requested percent-encoded), with N at most
  `GuardedHttpFetchService::META_REFRESH_MAX_DELAY_SECONDS` (5), is followed like a redirect: the target is guarded and
  pinned again and counts against `$maxRedirects` (`redirectCount` counts both, `GuardedHttpFetchResult::$metaRefreshCount`
  the refreshes; `GuardedHttpFetchResult::clearAnswerOfLastHop()` empties the refresh page's answer before the next hop).
  A target that is not http(s) (`javascript:`, `data:`) or the page itself is not followed: the page is the result.
  `GuardedHttpFetchService::parseMetaRefreshTarget()` reads a `content` value.
- **Several URLs (`GuardedHttpFetchService::fetchMultiple()`):** the same parameters plus `$maxConcurrency` (default
  `GuardedHttpFetchService::DEFAULT_MAX_CONCURRENCY` 4, at most `GuardedHttpFetchService::MAX_CONCURRENCY` 16); answers
  `GuardedHttpFetchResults` (an `ObjectSet`, one result per URL in the order given, a URL asked twice has two;
  `findByRequestedUrl()`, `getSuccessfulResults()`). Each URL runs exactly the single-URL fetch in its own fiber: while one waits (`GuardedHttpFetchService::BATCH_STREAM_SLICE_SECONDS`), the others progress. Name resolution
  (DNS) runs one after another and blocks the other fetches of the batch while it runs. `$totalTimeoutSeconds` there is the budget of the whole batch: a URL not done
  by then answers `REASON_TIMEOUT`. Only fibers of the batch are suspended; a fetch inside a fiber of someone else (an
  event loop) blocks as before.

- **Guard per hop:** http/https only, every A / AAAA address of the host public (`PublicUrlGuard::resolvePublicIps()`; besides private, loopback,
  link-local and reserved ranges also multicast, class E, site-local and the `PublicUrlGuard::NON_PUBLIC_SUBNETS`);
  one private address refuses the host (`REASON_BLOCKED`). Redirects are followed by hand (`max_redirects` 0): each
  target is guarded again and pinned again. A relative `Location` or meta refresh target resolves against the URL it
  came from as RFC 3986 5.2 says (`UrlReferenceResolver::resolveReference()` in `DDD\Infrastructure\Http`: at
  `/landing?page=1`, `?page=2` is `/landing?page=2`; dot segments removed, `//host/x` keeps the scheme); a refresh to a
  fragment of the page itself is no navigation.
- **Pinned connect, several addresses:** the checked addresses are tried IPv4 first, resolver order within a family
  (`GuardedHttpFetchService::orderConnectCandidateIps()`), at most `GuardedHttpFetchService::MAX_CONNECT_ATTEMPTS` (3) per hop; each attempt is
  pinned to its one address (`resolve`) and runs on an HTTP client of its own (`createHttpClient()` per attempt, also
  per redirect hop and per URL of a batch): curl reuses a connection by host name, not by the `resolve` address, and
  the native and amp clients keep one DNS override map per client, so a shared client could serve a pin with another
  pin's connection. The next address is tried only after a failed connect before any answer:
  refused, network or host unreachable, or a connect timeout (curl errors 7 and 28 in the connect phase,
  `GuardedHttpFetchService::CONNECT_FAILURE_MESSAGE_PATTERN`; the timeouts among them
  `GuardedHttpFetchService::CONNECT_TIMEOUT_MESSAGE_PATTERN`). Once an address connects nothing is retried: a 500, a TLS error, a timeout
  while waiting for the answer stay final. An address that resolves to a private range is never tried.
- **Time:** `$timeoutSeconds` is the budget of one hop, all attempts included. While further addresses remain, a
  connect gets its share of the remaining budget (a dead address leaves time for the next); a connected request may
  wait the whole budget. A further address is tried only while `GuardedHttpFetchService::MIN_CONNECT_ATTEMPT_SECONDS` remain. The connect
  timeout needs curl's `connect_time` (the default client); another client only falls back on the error messages.
- **Cause:** a failed connect is a `GuardedHttpConnectFailedException` inside the fetcher (`pinnedIp`,
  `isConnectTimeout`, `getPhase()`, `getAddressFamily()`, `getCurlErrorCode()`); it never reaches the caller. The result
  keeps `REASON_FETCH_FAILED` (refused, unreachable) or `REASON_TIMEOUT` (the last attempt timed out); the log gets
  the phase, address family, curl error code and every attempt: a warning when no address connected, info when a
  later one did (`logConnectFailures()`, logger from `getFetchLogger()`). URLs in the log, also inside curl's
  messages, lose user info, query and fragment (`GuardedHttpFetchService::redactUrlForLog()`, `GuardedHttpFetchService::redactUrlsInLogText()`):
  a signed link's token never reaches the log.
- **Subclasses:** `fetchHop()` keeps its 3.64.0 signature (an override must add `no_proxy` itself, and its idle
  timeout as `user_data` under `GuardedHttpFetchService::USER_DATA_IDLE_TIMEOUT_SECONDS` for `readBody()` to yield to the
  other fetches of a batch); the attempt's connect timeout and total time are the
  protected `$hopConnectTimeoutSeconds` / `$hopMaxDurationSeconds`. The guard of a hop is
  `findGuardedConnectCandidateIps()` (every checked address); a narrower guard overrides that method, not
  `findGuardedPublicIp()`, which `fetch()` no longer calls.
- **Seams for tests:** `resolvePublicIps()`, `classifyHost()`, `createHttpClient()` (a `MockHttpClient`; a
  `MockResponse` with `'error' => 'Failed to connect to … : Connection refused'` is a failed connect),
  `getFetchLogger()`.

### HTML as markdown for a model (`HtmlMarkdownConverter`)

`HtmlMarkdownConverter::convertHtmlToMarkdown($html, $baseUrl, $charset = null, $maxHtmlBytes, $maxMarkdownCharacters):
HtmlMarkdown` (pure, static) turns a foreign page (typically the body of a `GuardedHttpFetchResult`, with its
`finalUrl` and `charset`) into markdown a model reads:

- Tokenized once by the converter, the way an HTML5 tokenizer reads a page, and handed to `SafeXml::loadHtml()` as
  plain tags and text only: comments (`<!--` … `-->`), DOCTYPEs (internal subset included), `<![CDATA[`, processing
  instructions, `<meta>` and the raw text of `HtmlMarkdownConverter::DROPPED_RAW_TEXT_ELEMENTS` (script, style,
  textarea, iframe, noembed, noframes) never reach the parser; `<title>` and `<xmp>` content is text. So what the caps
  count is exactly what the parser sees, whatever its own lexing (before, `<!-- <x a=" -->` hid every later attribute
  from the count: 208 s, 203 MB). A tag or attribute name longer than `HtmlMarkdownConverter::MAX_MARKUP_NAME_BYTES`
  (64) drops the tag or the attribute (libxml reads 100 characters of a name and parses the rest as further, uncounted
  attributes). The nesting the parser gets is balanced as libxml and browsers read it (an end tag closes the elements
  above its own, unless one of them has a higher end priority — `div`, cells, rows, table sections, `table` —: a stray
  `</a>` never closes a `<main>` or a table; an unclosed list item, cell, row or paragraph is closed by its next
  sibling; `HtmlMarkdownConverter::VOID_ELEMENTS` stay empty, `embed`, `source`, `track`, `wbr` are written empty;
  `<html>`, `<head>`, `<body>` only while no element is open, their end tags and `<frameset>` never; a page without
  `<body>` gets one before its first content tag), and past `HtmlMarkdownConverter::MAX_PARSER_NESTING_DEPTH` (200)
  open elements start tags are left out with their text kept (a block tag leaves a line end): libxml ends the whole
  page silently at 256. A page the parser did not read to its end (an end marker appended to its HTML is missing) is
  marked `isTruncated`. Entities are never expanded (`&secret;` stays text).
- Charset: the given one (the server's), else a `<meta charset>` in the first
  `HtmlMarkdownConverter::CHARSET_PRESCAN_BYTES` (`HtmlMarkdownConverter::findDeclaredCharsetOfHtml()`, a forward scan),
  else UTF-8; the parser then reads the converted UTF-8 and ignores every declaration (`<meta>` dropped,
  `SafeXml::HTML_PARSE_IGNORE_ENCODING`), also one written with entities (`charset="&#117;tf-7"`).
  Only text encodings are decoded (`HtmlMarkdownConverter::TEXT_CHARSETS`: UTF-8, ISO-8859-x, Windows-1251/1252/1254,
  KOI8, Shift_JIS, EUC-JP, ISO-2022-JP, EUC-KR, GBK, GB18030, Big5); any other name (UTF-7, BASE64, HTML-ENTITIES,
  UUENCODE, Quoted-Printable, UTF-16, unknown) reads as UTF-8, so a declaration cannot turn text into markup. Invalid
  bytes are replaced, `iso-8859-1` reads as Windows-1252 (as browsers do).
- Main region: the first `main`, `[role=main]` or `article` (in that order) that is neither hidden nor inside a
  skipped element and holds at least `HtmlMarkdownConverter::MAIN_REGION_MIN_CHARACTERS` characters of text (the first
  `HtmlMarkdownConverter::MAX_MAIN_REGION_CANDIDATES` of each kind are measured), else `body`.
- **Safe by construction.** All of the page's text, inline `<code>` included, is escaped text
  (`HtmlMarkdownConverter::escapeMarkdownText()`): every ASCII punctuation markdown reads as syntax anywhere in a line
  (backslash, backtick, `*`, `_`, `[`, `]`, `(`, `)`, `!`, `|`, `~`, `$`) is backslash-escaped everywhere; `<`, `>`
  and `&` are the entities `&lt;`, `&gt;`, `&amp;` (a GFM autolink runs up to the next `<` and swallowed the backslash
  of `\<`: raw HTML and a `javascript:` link in cmark-gfm and pandoc); the triggers of GFM autolinks are broken by
  entities across the nodes of a line (`www&#46;`, `ftp&#58;//` — every `scheme://` but exactly `http` / `https` —,
  `@&#8203;` before anything but white space, `HtmlMarkdownConverter::AUTOLINK_BREAKING_AT_SIGN`), so no `www.`,
  `ftp:`, `mailto:` or `xmpp:` link comes out of text; and a line that would open a block (`#`, `-`, `+`, `=`, `1.`,
  `:-` of a table delimiter row) gets its first character escaped after the paragraph is put together — so text split
  over several nodes (`<span>~</span><span>~</span>…`) cannot join into a fence, a table, a code span or a link. The only markup is the converter's own: emphasis (with a space before and after), links,
  headings, list and quote markers, tables, `***` rules and fences. Every block stands on its own lines with a blank
  line before and after it, inside lists and quotes too (every line of a block carries the container's marker or
  indentation, so a table never takes the next line as a row and fenced code never leaves its item).
- Kept: headings, paragraphs, bold / italic, quotes and lists (at most `HtmlMarkdownConverter::MAX_CONTAINER_DEPTH`
  levels; deeper ones are written as plain blocks), tables (`|` of the text escaped, nested tables kept as the text of
  their cell), links, and `pre` as a backtick fence longer than any backtick run inside (never a tilde fence; line ends
  normalised, controls removed). Inline code, a `pre` inside a line and any block inside a line (a `<div>` in a link)
  become escaped text. Which elements are part of a line: `HtmlMarkdownConverter::INLINE_ELEMENTS`; every other one is
  a block. Dropped with their subtree: `HtmlMarkdownConverter::SKIPPED_ELEMENTS` (script, style, noscript, template,
  svg, iframe, object, nav, footer, aside, forms, pictures, media) and hidden elements (`hidden`, `aria-hidden="true"`,
  inline `display:none` / `visibility:hidden`).
- Links: `HtmlMarkdownConverter::resolveHttpUrl()` — absolute http(s) only, resolved against the page URL or an http(s)
  `<base href>` as RFC 3986 5.2 says (`UrlReferenceResolver::resolveReference()`, `UrlReferenceResolver::removeDotSegments()`); `javascript:`, `data:`, `mailto:`, `file:`, fragments, targets with white space
  or controls and targets over `HtmlMarkdownConverter::MAX_LINK_URL_CHARACTERS` keep their text (escaped) without a
  link. The target percent-encodes every byte outside the URL characters (`A-Z a-z 0-9 - . _ ~ : / ? # [ ] @ ! $ & *
  + , ; = %`): no space, backslash, parenthesis, pipe, quote, backtick, brace, `<`, `>` or non-ASCII byte, so it can
  neither end early nor run into what follows; `&` is written `&amp;`, so a renderer, which decodes entities in a
  target, gets the page's URL back (`&#64;` of the page never becomes an `@` that changes the host). A `!` before a
  link is escaped text: no link becomes an image.
- Title (`HtmlMarkdown::$title`): one line of escaped markdown text like the page's text, at most
  `HtmlMarkdownConverter::MAX_TITLE_CHARACTERS` characters before escaping: safe to put into markdown (`# {title}`),
  and a consumer that shows it as plain text shows the backslashes and entities.
- Caps: the HTML is cut at `$maxHtmlBytes` (`HtmlMarkdownConverter::DEFAULT_MAX_HTML_BYTES`, 2 MB) before parsing, and
  before the markup past `HtmlMarkdownConverter::MAX_HTML_TAGS` (100 000 `<`), a tag of more than
  `HtmlMarkdownConverter::MAX_TAG_ATTRIBUTES` (256) attributes or past `HtmlMarkdownConverter::MAX_HTML_ATTRIBUTES`
  (200 000 attributes in all): the parser's memory lies outside PHP's memory limit, and it compares the attributes of
  one tag with each other (quadratic). Measured on 2 MB pages: under 0.35 s and 75 MB of process memory (before: 5 MB
  of `<p>` reached 331 MB; one tag of 2 MB of attributes ran for minutes). No regular expression runs over the whole
  HTML (a charset pattern and a DOCTYPE pattern backtracked over white space: 61 s and 13 s); a regular expression
  that fails anyway (a PCRE limit) never lets text through: the result is then empty and marked truncated. The markdown is cut at
  `$maxMarkdownCharacters` (`HtmlMarkdownConverter::DEFAULT_MAX_MARKDOWN_CHARACTERS`, 100 000); any cap sets
  `isTruncated`. The markdown cap holds while the markdown is built: every piece, markup and line breaks included
  (text, link targets, markers, indentation, table padding, block separators), is charged to an
  `HtmlMarkdownOutputBudget` and the walk stops once it is spent, so a page never costs more memory than its cap
  (`HtmlMarkdownOutputBudget::chargeMarkdown()`, `HtmlMarkdownOutputBudget::chargeCharacters()`,
  `HtmlMarkdownOutputBudget::isExhausted()`, `HtmlMarkdownOutputBudget::$isTruncated`; text and `pre` are read only up
  to `HtmlMarkdownOutputBudget::findPieceCharacterLimit()`). No regular expression runs over the whole markdown: the
  work is linear in the input. The final cut never splits a construct: no open link, emphasis or dangling backslash,
  no marker without its content, a cut fenced block is closed within the cap. Tables keep at most
  `HtmlMarkdownConverter::MAX_TABLE_COLUMNS` (64) columns and `HtmlMarkdownConverter::MAX_TABLE_ROWS` (1000) rows,
  bounded before any row is padded. Elements deeper than `HtmlMarkdownConverter::MAX_NESTING_DEPTH` contribute their
  visible text only (walked without recursion).
- `HtmlMarkdown` (value object): `title`, `markdown`, `baseUrl`, `isTruncated`. The markdown is still foreign text: a
  model reads it as data, never as instructions; rendered as HTML it goes through `Datafilter::sanitizeHtml()`.
  Checked with markdown-it (CommonMark + tables), cmark-gfm (unsafe, autolink extension) and pandoc's gfm: no link to
  anything but http(s), no image, no raw HTML, no code span, no forged table. What GFM renderers still do with text: an
  `http(s)://` in text is an autolink (target http(s); its trailing `~`, `*`, `_` lose their backslash and may format
  as strikethrough or emphasis), and pandoc shows `:x:` shortcodes as emoji. A linkify plugin that finds more than GFM
  (linkify-it: bare domains, e-mail addresses with other characters) makes links the escapes cannot stop: render with
  it off, or treat those links as foreign. markdown-it with `linkify: true` decodes entities before it links, so it
  still links `ftp://`, an explicit `mailto:` and a scheme-relative `//host` of the text; keep linkify off, or check
  every link target it makes (http(s) only) before showing it.
- `convertPlainTextToMarkdown($text, $baseUrl, $charset, $maxMarkdownCharacters, $maxTextBytes)` for a `text/plain`
  answer: the text cut at `$maxTextBytes` (default `DEFAULT_MAX_HTML_BYTES`), read line by line up to the markdown
  budget (a run of line ends at once), controls removed, every line through `escapeMarkdownText()`, blank runs
  collapsed. 5 MB of line ends: under 0.01 s and 7 MB (before: 482 MB, a fatal error at 128 MB).

```php
$guardedHttpFetchResult = $guardedHttpFetchService->fetch($url, totalTimeoutSeconds: 15.0, followMetaRefresh: true,
    allowedContentTypes: ['text/html', 'application/xhtml+xml', 'text/plain']);
if ($guardedHttpFetchResult->isSuccessful()) {
    $htmlMarkdown = $guardedHttpFetchResult->contentType === 'text/plain'
        ? HtmlMarkdownConverter::convertPlainTextToMarkdown($guardedHttpFetchResult->body, $guardedHttpFetchResult->finalUrl, $guardedHttpFetchResult->charset)
        : HtmlMarkdownConverter::convertHtmlToMarkdown($guardedHttpFetchResult->body, $guardedHttpFetchResult->finalUrl, $guardedHttpFetchResult->charset);
}
```

### Names people read (`UnsafeNameCharacters`)

A name from outside (a drive item, a connection label, a model's argument) can hold characters that reverse or hide
text: `Invoice<U+202E>fdp.exe` shows as `Invoiceexe.pdf`, a tag character (U+E0000–U+E007F) is invisible ASCII for a
model, a name of joiners only shows blank. `UnsafeNameCharacters` (pure, static) carries the one rule:

- `UNSAFE_NAME_CHARACTERS_PATTERN`: refused in a new or changed name — C0/C1 controls and DEL, the text-direction
  controls U+200E, U+200F, U+061C, U+202A–U+202E, U+2066–U+2069, U+2028/U+2029, the invisible U+200B, U+2060, U+FEFF,
  U+180E, the tags U+E0000–U+E007F. Allowed: the joiners U+200C/U+200D and the variation selectors U+FE0E/U+FE0F
  (U+2061–U+2064 are not in the list).
- `JOINERS_ONLY_NAME_PATTERN`: a name of joiners and blanks only is refused too.
- `ESCAPED_NAME_CHARACTERS_PATTERN`: what the escape writes visibly — the refused set plus the two joiners.
- `findUnsafeNameCharactersReason($name): ?string` — the reason (`"Invoice<U+202E>fdp.exe": a name cannot contain
  control, text-direction or invisible characters (U+202E)`), null for a clean name; invalid UTF-8 is refused. Refuse
  with the reason code `REASON_CODE` (`NAME_UNSAFE_CHARACTERS`) before any card or provider call. A stored name that
  breaks the rule stays usable; only a name the caller gives meets it.
- `escapeUnsafeNameCharacters($text): string` — every escaped character as `<U+XXXX>`; a clean line comes back
  byte-identical (its hash stays), invalid UTF-8 comes back with the invalid bytes replaced. Escape at display: consent
  card lines, refusals, lists of names; never the stored name.

The drive packages' `DriveNode` keeps the same rule byte-identically (a parity fixture in Core's tests,
`tests/Infrastructure/Untrusted/Fixtures/unsafe-name-characters-parity.json`, holds its inputs and results); a package
that shows or creates names without the drive packages uses `UnsafeNameCharacters`.

### SVG: clean and render (`SvgSanitizer`, `SvgRasterizer`)

ImageMagick's policy denies the SVG coder on purpose; an SVG from outside is cleaned by Core's own sanitiser and drawn
by librsvg's `rsvg-convert` under a memory cap, never by ImageMagick and never by `resvg`.

- `SvgSanitizer::sanitize($svgBytes, $maxSvgBytes = DEFAULT_MAX_SVG_BYTES): string` — `.svgz` (gzip magic) inflated
  in 1 KB steps with a cap (`inflateIfGzipped()`, no decompression bomb); a plain `<!DOCTYPE svg PUBLIC …>` dropped,
  any DOCTYPE with an internal subset or `<!ENTITY` refused; parsed through `SafeXml`; root `<svg>` in the SVG namespace.
  Elements: allow-list `ALLOWED_ELEMENTS` (shapes, text, gradients, patterns, masks, filters without `feImage`,
  `image`, `style`), `<a>` unwrapped, everything else removed with its children (script, `foreignObject`, XInclude,
  editor namespaces); comments and processing instructions removed. Attributes: no `on*`, no `xml:base`, only the
  null / xlink / xml namespaces (a prefix bound to no namespace, `xlink:href` without `xmlns:xlink`, is removed: an
  HTML page would follow it); `href` / `xlink:href` only `#fragment`, on `<image>` also a base64
  `data:image/(png|jpeg|gif|webp)` whose bytes ARE that format; no other `javascript:` / `vbscript:` / `data:`; every
  `url(…)` local. `<style>` / `style=""`: no `@import`, no `expression(`, no CSS escape (`\40import`), no function
  that takes a URL as a plain string (`STRING_URL_CSS_FUNCTIONS`: `image-set(`, `image(`, `src(`, `cross-fade(`, also
  in presentation attributes), local `url()` only. A final `isFreeOfActiveContent()` check. `sanitizeOrNull()` answers null instead of throwing.
- Optional extra pass: `enshrined/svg-sanitize` is only suggested (GPL-2.0-or-later, Core is MIT); when installed
  (`isEnshrinedSanitizerAvailable()`) it runs over the already cleaned copy, never over the raw bytes.
- `SvgRasterizer::rasterizeToPng($svgBytes, $maxEdgePixels): ?RasterizedSvg` — sanitise, write the clean copy into a
  fresh private working directory, render with `IsolatedProcess` (time limit `timeoutSeconds`, address space
  `addressSpaceBytes` through `prlimit`, stripped environment), read the PNG back only up to `maxPngBytes`, check
  it with `RasterImageDecoder::probe()` (PNG, both edges within the bound). The picture is fitted into a square of
  `$maxEdgePixels` (aspect kept). null = refused, rendering off, or failed; `rasterizeToPngOrThrow()` throws
  `UntrustedContentException` (the SVG) or `InternalErrorException` (the renderer); an edge below 1 or above the
  setting `maxEdgePixels` is an `InvalidArgumentException`. `RasterizedSvg`: `pngBytes`, `rasterImageInfo`
  (`RasterImageInfo`), `rasterizerBinary`; raw binary, never serialised.
- Renderer: only `rsvg-convert` — the setting `Common.SvgRasterizer.binaryPath` (a config key, no env variable; the
  tool is told by its file name, `findRendererOfBinary()`), else `rsvg-convert` on the PATH (`findRasterizerBinary()`).
  librsvg loads no remote URL and no file outside the SVG's own directory (the working directory holds only the
  clean copy). `resvg` is refused even when configured (`SvgRasterizer::RESVG_REFUSED_REASON`): it reads local files
  by absolute and `../` paths, and `--resources-dir` does not fence them.
- No memory cap, no rendering: without `prlimit` (`IsolatedProcess::isAddressSpaceLimitAvailable()`) nothing is
  rendered (`SvgRasterizer::NO_MEMORY_LIMIT_REASON`) — macOS development machines included.
- `findUnavailabilityReason()`: null when rendering is on, else why (no rsvg-convert, resvg configured, binary not
  executable, no memory cap; with the install hint `INSTALL_HINT`). Hosts install `librsvg2-bin` (Debian / Ubuntu;
  `librsvg` on Alpine) and `prlimit` (util-linux).

### Processes (`IsolatedProcess`)

`IsolatedProcess::create()` runs a tool with an argument array, a server-generated working directory, a stripped
environment, `timeout -k` and `prlimit --as` (when installed). Before the tool starts, every descriptor above stderr
is closed: PHP opens files and sockets without close-on-exec, so a converter would otherwise hold the worker's database,
cache and broker connections and its lock files. The closing step is a constant shell script
(`IsolatedProcess::DESCRIPTOR_CLOSING_SCRIPT`, run as `IsolatedProcess::DESCRIPTOR_CLOSING_PROCESS_NAME`, every value
an argument) in front of the command (`IsolatedProcess::buildDescriptorClosingPrefix()`); it needs bash or busybox — dash cannot close a
descriptor above 9 (`IsolatedProcess::findDescriptorClosingShellCommand()`,
`IsolatedProcess::isInheritedDescriptorClosingAvailable()`; without one the
tool starts as before, and `app:untrusted-input:check-runtime` reports `inherited-descriptor-closing` UNAVAILABLE).

`IsolatedProcess::createSandboxed()` (Linux, `bwrap` installed) adds a bubblewrap sandbox
(`IsolatedProcess::buildBubblewrapArguments()`): fresh user, pid, ipc, mount, uts, net and cgroup namespaces (cgroup
only where the kernel has them: `--unshare-cgroup-try`; no address, no route),
`--disable-userns`, a new session, killed with its parent, no capabilities, a cleared environment, fresh `/proc` and
`/dev`, the system directories read-only, a tmpfs `/tmp` of `IsolatedSandboxSettings::$tmpfsSizeBytes` (default 64 MiB),
the working directory read-write, nothing else of the host. The sandbox's root and `/dev` are read-only
(`--remount-ro` after the last mount: bubblewrap's own tmpfs mounts there have no size cap); a remount is not recursive,
so `/tmp`, the device nodes, the working directory, `readWriteBindPaths` and the inode-capped `/tmp` stay writable.
`/dev/shm` is a read-only directory unless `IsolatedSandboxSettings::$sharedMemorySizeBytes` is set: then it is a tmpfs
of that size (an enforcement gap: no inode cap). A tool that writes to `/`, `/dev` or `/dev/shm` gets `EROFS`.
`IsolatedSandboxSettings`: `readOnlyBindPaths`, `readWriteBindPaths`, `tmpfsSizeBytes`, `sharedMemorySizeBytes`,
`uid` / `gid` inside the user namespace, `seccompProgramPath` (a compiled BPF
program, passed as descriptor `IsolatedProcess::SANDBOX_SECCOMP_DESCRIPTOR`). bubblewrap writes its info (child pid,
namespace inodes) to descriptor `IsolatedProcess::SANDBOX_INFO_DESCRIPTOR`, a file beside the working directory:

```php
$isolatedSandboxProcess = IsolatedProcess::createSandboxed('pdftoppm', ['-png', 'in.pdf', 'page'], $workingDirectory);
$isolatedSandboxProcess->process->run();
$survivingProcessIds = $isolatedSandboxProcess->findSurvivingProcessIds();   // [] expected: the PID namespace died with it
$isolatedSandboxProcess->killSurvivingProcesses();
$isolatedSandboxProcess->removeSandboxInfoFile();
```

- `IsolatedSandboxProcess`: `getPidNamespaceInode()`, `getNetworkNamespaceInode()`, `getIpcNamespaceInode()`,
  `getSandboxChildProcessId()`; survivors are found by the PID-namespace inode (`/proc/<pid>/ns/pid`), zombies not
  counted.
- **Network namespace** (`IsolatedProcess::findSandboxNetworkNamespaceMode($settings)`, probed once per process and
  sandbox uid / gid, the probe with that identity; null = no sandbox): (1) `IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_UNSHARE`
  — util-linux `unshare --user --map-user=<uid> --map-group=<gid> --net` (2.36.1+, `IsolatedProcess::buildNetworkNamespacePrefix()`)
  before bubblewrap, which nests its user namespace with `--disable-userns`; no route; loopback down on runc and gVisor release-20261109.0+, up under release-20261102.0 (the new namespace's own, not the host's; [references/sandbox-under-gvisor.md](references/sandbox-under-gvisor.md)).
  (2) `IsolatedProcess::SANDBOX_NETWORK_NAMESPACE_BY_BUBBLEWRAP` — bubblewrap's own `--unshare-net` (loopback up,
  127.0.0.1 only) where `unshare` is missing or too old; never where gVisor runs or cannot be ruled out
  (`IsolatedProcess::isPossiblyRunningUnderGvisor()`). A mode is passed over only for a lasting refusal
  (`IsolatedProcess::SANDBOX_PROBE_REFUSED`); a passing failure (`IsolatedProcess::SANDBOX_PROBE_TRANSIENT`: time-out,
  `EAGAIN`, `ENOMEM`, `ENOSPC`, an unknown text) is retried (`IsolatedProcess::SANDBOX_PROBE_ATTEMPTS`) and never
  caches the fallback. Never the host's network. Arguments: `IsolatedProcess::buildBubblewrapArgumentsForNetworkNamespaceMode()`
  adapts `buildBubblewrapArguments()` (the method a subclass overrides). `IsolatedSandboxProcess::$networkNamespaceMode`,
  `IsolatedSandboxProcess::isNetworkNamespaceCreatedBeforeBubblewrap()` (then `getNetworkNamespaceInode()` is null; for
  a mode: `IsolatedProcess::isNetworkNamespaceCreatedBeforeBubblewrap()`).
- **gVisor (runsc):** bubblewrap's own loopback setup (`loopback: Failed RTM_NEWADDR`) fails on every start before
  runsc release-20261109.0 and for a share of concurrent sandboxes in every release up to release-20261207.4 at least;
  the `unshare` mode runs (arm64 / systrap and x86_64 / kvm). No cgroup namespace, no `/proc/sysvipc`. Details and the
  manual reproduction: [references/sandbox-under-gvisor.md](references/sandbox-under-gvisor.md).
- `IsolatedProcess::isSandboxAvailable()`: bubblewrap present and a probe sandbox runs in one of the modes (memoized);
  a service that must not convert unsandboxed checks it at start. In a container bubblewrap needs user namespaces
  (Docker: seccomp and AppArmor unconfined or a profile that allows them, an unmasked `/proc`).
- **What it does not enforce by default** (`IsolatedProcess::findSandboxEnforcementGaps($settings, $workingDirectory)`,
  one line per gap): no seccomp filter (Core ships no BPF program — it is specific to the architecture and the tools;
  a deployment compiles one and sets `seccompProgramPath`), no inode cap on `/tmp` (bubblewrap's tmpfs takes a byte size
  only), a working directory on the host's file system without a byte or inode cap, and a sized `/dev/shm` (byte size
  only; left out, `/dev/shm` is read-only and no gap). For the inode cap the
  deployment mounts a tmpfs with `nr_inodes` and sets `IsolatedSandboxSettings::$inodeCappedTmpDirectory` to a
  directory on it: it is bound as `/tmp` instead of bubblewrap's tmpfs and checked at start
  (`IsolatedProcess::assertIsOnInodeCappedTmpfs()`, from `/proc/self/mountinfo`; `IsolatedProcess::isPathOnInodeCappedTmpfs()`);
  it creates the job's working directory inside it too. `IsolatedSandboxSettings::$requireEnforcedLimits = true` makes
  `createSandboxed()` refuse a sandbox with any gap.
- The info file is created exclusively before bubblewrap writes it (`IsolatedProcess::createSandboxInfoFile()`, mode
  0600; `IsolatedProcess::createSandboxInfoFileAtPath()` for an exact path): a name planted beside the working
  directory refuses the sandbox. Every run gets its own name (`<workingDirectory>` +
  `IsolatedProcess::SANDBOX_INFO_FILE_INFIX` + random + `.json`), so several sandbox runs in one working directory
  (text, then OCR page by page) are fine, also when the caller keeps only `->process`.
  `IsolatedProcess::removeWorkingDirectory()` removes the info files of its working directory
  (`IsolatedProcess::removeSandboxInfoFiles()`). The survivor check never treats the caller's own PID namespace as the
  sandbox's.

Errors: refused content throws `UntrustedContentException` (a 400); a refused image format throws
`UnsupportedImageFormatException` (an `ImagickException`, so existing "could not decode" handling keeps working).

## What Core already does for you

- `PhotoUtils::adjustImageToRequirements()` / `sliceImageVertically()` decode through the decoder (non-raster → null);
  `getImageBase64FromUrl()` fetches through the guarded fetcher.
- `MediaItemContentTrait`: `isMediaItemContentInfoGenerated()` is false while bytes exist that the server has not
  measured; `populateMediaItemContentInfo()` measures from the bytes; `loadFromUploadedFile()` decodes pinned;
  `loadFromSource()` fetches guarded and refuses stream wrappers (`phar://`, `php://`, `data:`).
- `PDFDocument`: pages by poppler `pdftoppm`, text by `pdftotext`, OCR by `tesseract`, each an `IsolatedProcess`; never
  Imagick or Ghostscript. `fromHTML()`: Dompdf without PHP, JavaScript and remote resources (`data:` images work),
  with dompdf 3 rendered for the media type `print` (not applied: `@media screen`, `<style media="screen">`, a list in
  the attribute such as `<style media="print, screen">`, width queries that do not fit the page), with dompdf 2 with the
  styles of every media type; a subclass overrides `PDFDocument::getHtmlMediaType()` (`print`, or `true` on dompdf 2).
- `FileResponseDto` (and every subclass) sends `nosniff` and the sandbox CSP (PDF without CSP); `ImageResponseDto`
  serves only image types, anything else as `application/octet-stream` attachment; PDF / Excel downloads encode the
  file name.
- `RequestDto` reads only a JSON object from a body (any other JSON value: 400 or ignored) and leaves an
  `application/octet-stream` body unread. A route that takes file bytes, audio or an image in the body puts
  `#[RawRequestBody]` (`DDD\Presentation\Base\Dtos\Attributes\RawRequestBody`) on its DTO: the body is then never
  decoded whatever `Content-Type` the client sends, so a file that happens to be JSON cannot set DTO properties
  (skill `ddd-endpoint-specialist` › "Streamed downloads and uploads").
- `#[RequestCache]` varies the key by the signed-in account by default (a cached answer never skips the controller's
  own access check for another account); `considerCurrentAuthAccountForCacheKey: false` only for routes whose answer
  is the same for every account and whose access is decided by the firewall.
- The Redis cache marshaller unserialises only classes under `DDD\`, `App\`, Symfony HttpFoundation, Doctrine
  collections, Brick and a few PHP built-ins; anything else is a cache miss (`Marshaller::ALLOWED_CLASS_NAMESPACE_PREFIXES`).

## Enforcement

- **Sink scan** — every package and app adds one test (needs `nikic/php-parser`, a Core dependency):
  ```php
  class UntrustedSinkScanTest extends \DDD\Testing\UntrustedInput\UntrustedSinkScanTestCase
  {
      protected function getPackageRootDirectory(): string { return dirname(__DIR__); }
  }
  ```
  It parses `src/` and fails on each raw sink call not covered by `config/untrusted-sinks-allowlist.php`
  (`['file' => 'src/…', 'sink' => 'process', 'lines' => [10, 20], 'reason' => '…']`, `lines` optional), and on
  entries that no longer match a call. Sink names and what they catch: [references/sinks.md](references/sinks.md).
- **Behaviour tests** — `use \DDD\Testing\UntrustedInput\UntrustedInputBehaviourTestTrait;` in a test class of the
  app (on the base that boots its framework objects): PostScript / EPS / PDF / SVG / MVG / MSL / HTML refused by the
  decoder, a GIF polyglot decoded only as GIF, private and redirected-to-private URLs refused, `=` strings stay text in
  XLSX, the security headers present. Bodies for own tests: `UntrustedInputFixtures::INTERPRETER_BODIES`.
- **Runtime check** — `php bin/console app:untrusted-input:check-runtime` (`--format=json`) in the image build and
  deploy: ImageMagick must refuse PS/EPS/PDF/SVG/MVG/MSL/TEXT, `gs` must not be on the PATH, PNG/JPEG must work; exit 1
  otherwise. It also reports `svg-rasterizer`: SAFE when the renderer draws a probe, UNAVAILABLE (no failure; status
  `UntrustedInputRuntimeCheck::STATUS_UNAVAILABLE`, `UntrustedInputRuntimeChecks::hasUnavailableCapabilities()`) when
  rendering is off — the detail is `findUnavailabilityReason()` (no rsvg-convert, resvg configured, no `prlimit`) —,
  BROKEN (exit 1) when it is on but renders no PNG. The probe is
  `UntrustedInputRuntimeCheckService::SVG_RASTERIZER_PROBE_BODY`, drawn at
  `UntrustedInputRuntimeCheckService::SVG_RASTERIZER_PROBE_EDGE_PIXELS`. Health checks call
  `UntrustedInputRuntimeCheckService::checkRuntime()->isSafe()`: the renderer probe and the coder probes run at most
  once per process (static memo); `checkRuntime(probeSvgRasterizerAgain: true, probeImageMagickCodersAgain: true)`
  probes afresh, which the command always does (a BROKEN result is never kept). Every ImageMagick probe — each
  interpreter coder and the PNG/JPEG check — runs in a PHP child process of its own, never in the calling process
  (`UntrustedInputRuntimeCheckService::IMAGEMAGICK_PROBE_CHILD_CODE`, an `IsolatedProcess`, modes
  `UntrustedInputRuntimeCheckService::IMAGEMAGICK_PROBE_MODE_CODER` / `UntrustedInputRuntimeCheckService::IMAGEMAGICK_PROBE_MODE_RASTER`; at most
  `UntrustedInputRuntimeCheckService::IMAGEMAGICK_PROBE_TIMEOUT_SECONDS` each, all of them within
  `UntrustedInputRuntimeCheckService::IMAGEMAGICK_PROBES_BUDGET_SECONDS`). An open coder that crashes natively —
  ImageMagick 6.9.11 under Debian's default policy, which refuses PS/EPS/PDF only: MSL segfaults, TEXT aborts — is
  UNSAFE (`crashed while reading MSL (signal 11)`, a signal of `UntrustedInputRuntimeCheckService::CRASH_SIGNALS`)
  instead of ending the command with exit 139 and no output. It fails closed: the child gets the ImageMagick and PHP
  configuration of the environment (`UntrustedInputRuntimeCheckService::IMAGEMAGICK_PROBE_ENVIRONMENT_NAMES`,
  `UntrustedInputRuntimeCheckService::IMAGEMAGICK_PROBE_ENVIRONMENT_NAME_PATTERN`) and answers exactly one
  `ImageMagickProbeAnswer` record (`ImageMagickProbeAnswer::RECORD_PREFIX`, `ImageMagickProbeAnswer::fromChildOutput()`)
  that names its ImageMagick version, imagick version and format list; a child with another ImageMagick or imagick
  version ("the CLI's ImageMagick differs from this process's"; the format lists are not compared: `queryFormats()`
  names the coder modules a process has loaded so far, a fresh process none), without imagick, without a PHP CLI binary, with no or a malformed
  record, a non-zero exit or past the budget is BROKEN, never SAFE. "Unable to set format" is refused only for a coder
  missing from the child's `Imagick::queryFormats()` (`ImageMagickProbeAnswer::$isFormatListed`;
  `UntrustedInputRuntimeCheckService::UNKNOWN_FORMAT_MESSAGE_PATTERN`), a listed one is BROKEN.
  `imagemagick-time-limit` is UNSAFE when ImageMagick 6 keeps a time limit from `policy.xml` (it would end the
  process; below).
  Two ImageMagick entries whose findings on the runtime do not fail it: `imagemagick-lower-case-output-format`
  (`UntrustedInputRuntimeCheckService::IMAGEMAGICK_LOWER_CASE_OUTPUT_FORMAT_CHECK_NAME`; mode
  `UntrustedInputRuntimeCheckService::IMAGEMAGICK_PROBE_MODE_LOWER_CASE_OUTPUT`, one fresh child per format of
  `UntrustedInputRuntimeCheckService::LOWER_CASE_OUTPUT_PROBES`: it decodes a probe of another format, then sets
  `jpeg` / `png` in lower case; the JPEG probe is `UntrustedInputRuntimeCheckService::RASTER_PROBE_JPEG_BASE64`;
  answers `ImageMagickProbeAnswer::ANSWER_LOWER_CASE_WORKS` / `ImageMagickProbeAnswer::ANSWER_LOWER_CASE_REFUSED`) is
  SAFE when lower case works, UNAVAILABLE when a case-sensitive policy refuses it while
  the upper-case name works ("the policy pattern is case-sensitive: use RasterImageDecoder::setOutputFormat()
  (upper-case) or add lower-case names to the policy"), BROKEN (exit 1) when the upper-case name fails too or a probe
  child gives no valid answer, like the other ImageMagick probes; `text-rendering` (never a failure, also UNAVAILABLE
  when its child gives no valid answer)
  (`UntrustedInputRuntimeCheckService::TEXT_RENDERING_CHECK_NAME`, mode
  `UntrustedInputRuntimeCheckService::IMAGEMAGICK_PROBE_MODE_TEXT`: `annotateImage()` on a blank image,
  `ImageMagickProbeAnswer::$fontCount`, answers `ImageMagickProbeAnswer::ANSWER_TEXT_RENDERED` /
  `ImageMagickProbeAnswer::ANSWER_TEXT_FAILED`) is SAFE when text is drawn with a listed font, UNAVAILABLE otherwise with
  `UntrustedInputRuntimeCheckService::TEXT_RENDERING_INSTALL_HINT`.
  Two more entries, never a failure: `inherited-descriptor-closing` (SAFE when bash or busybox closes the inherited
  descriptors, UNAVAILABLE when isolated processes inherit them as before) and `process-sandbox` (UNAVAILABLE when
  bubblewrap does not run here — the detail names util-linux `unshare` 2.36.1 and gVisor —, and also when it runs with
  the default settings' gaps — the detail names them; SAFE only without a gap; while bubblewrap runs, the detail ends
  `(network namespace by unshare)` or `(network namespace by bubblewrap)`).

## The ImageMagick policy (second fence)

The decoder is the first fence; the image's `policy.xml` must deny every coder except the raster ones, every
delegate and `@file` lists, and set resource ceilings — so vendor code or a forgotten call cannot reach Ghostscript
either. Template and install notes: [references/imagemagick-policy.md](references/imagemagick-policy.md). Remove
Ghostscript from images that do not need it (LibreOffice and ClamAV do not).

**No time limit in ImageMagick — ever.** When its `time` resource is exceeded, ImageMagick 6 (6.9.11, Debian /
Ubuntu) does not throw: it exits the whole PHP process with code 1 (`time limit exceeded … GetImagePixelCache` on
stderr; no exception, no `finally`, no shutdown function). A Messenger worker dies mid-message; a PHP-FPM child ends
mid-request (502, nothing logged). The clock is process-wide, not per image: it starts at the first pixel access after
the limit was last set, so a worker that set 30 s at boot dies on a 1×1 PNG an hour later. ImageMagick 7 throws a
catchable `ImagickException` instead (7.1.1 measures per image); ImageMagick 7.1.2 reports "time limit exceeded" at
once when 2^63 − 1 (its own "unlimited") is set explicitly.

- `RasterImageDecoder::applyResourceLimits()` sets no time limit; it calls `RasterImageDecoder::liftTimeLimit()`: an
  unlimited resource stays untouched, a finite one (`MAGICK_TIME_LIMIT`, `policy.xml`, other code) is set to
  `RasterImageDecoder::TIME_LIMIT_LIFTED_SECONDS` (one year), which also restarts the clock. An environment limit is
  lifted; a `policy.xml` limit is a ceiling Imagick cannot raise — remove it (the template has none).
  `RasterImageDecoder::TIME_SECONDS` is deprecated and no longer applied.
- Decode time is bounded by the pixel, area, width / height, memory and disk limits and by `probe()` before a decode.
  A hard bound on time belongs to a process: run the work as an `IsolatedProcess` (its timeout) or rely on the
  worker's own deadline — never ImageMagick's time resource.
- `app:untrusted-input:check-runtime` reports `imagemagick-time-limit`
  (`UntrustedInputRuntimeCheckService::IMAGEMAGICK_TIME_LIMIT_CHECK_NAME`): a probe child names the time resource
  left after the decoder's limits (`ImageMagickProbeAnswer::$timeLimitSeconds`,
  `ImageMagickProbeAnswer::hasTimeLimitCeiling()`); UNSAFE (exit 1) on ImageMagick 6 with a `policy.xml` ceiling,
  SAFE without one or on ImageMagick 7.

## Traps

- **Lower-case output formats** (`setImageFormat('jpeg')`) are refused by a case-sensitive allow-list policy unless
  the coder is already loaded in the process (works in one request, fails in a fresh worker): use
  `RasterImageDecoder::setOutputFormat()` (upper-case coder name).
- **Text in images** needs ImageMagick with Freetype and a font; without them `annotateImage()` throws (PostScript
  fallback refused by the policy) or draws nothing. Catch it, leave the text out, log once per process (`text-rendering` in the
  runtime check).
- **Setting the format AFTER the read** does nothing: `setFormat()` must precede `readImageBlob()` — use the decoder.
- **A client's `fileFormat`, `width`, `fileSize`** are never trusted: measure (`RasterImageDecoder::probe()`).
- **Exact-match deny-lists of types** (`text/html` vs `text/html; charset=utf-8`): normalise
  (`UntrustedContentHeaders::normalizeContentType()`) and use allow-lists.
- **`html_entity_decode()` after a purifier** turns `&lt;script&gt;` into a tag: sanitise for output with
  `sanitizeHtml()` and never edit sanitised HTML by string replacement.
- **`#[KeepRawInput]` strings are raw:** a request DTO property with it skips the input sanitizing (a prompt, a raw
  model frame stays byte-exact); print it as HTML only through `Datafilter::sanitizeHtml()`, never raw
  (`ddd-serializer-specialist`).
- **HTMLPurifier "Serializer ... not writable" warnings** came from its definition cache below a read-only `vendor/`:
  `sanitizeHtml()` now caches in `htmlpurifier` below the kernel cache directory, else below the temp directory
  (`Datafilter::findWritablePurifierSerializerPath()`); neither writable → no definition cache, no warning. A
  purifier built outside `Datafilter` sets `Cache.SerializerPath` the same way.
- **Redirects**: following them in the HTTP client skips the guard for the new host — the fetcher re-guards each hop.
- **Route requirement `.+`** on a parameter that reaches a file function = path traversal: contain it.
- **SVG is code, not a picture:** scripts, handlers, `<use>` / `<image>` / `feImage` / XInclude / `@import` /
  `url()` / `<?xml-stylesheet?>` reach files and hosts, entities expand. Never hand raw SVG to a renderer or a browser
  inline: `SvgSanitizer` first, `SvgRasterizer` to draw. A renderer gets the clean copy as a file in its own working
  directory (a relative reference finds nothing there to include).
- **`gzdecode()` on an `.svgz`** inflates without bound: `SvgSanitizer::inflateIfGzipped()` stops at the cap.
- **Model output** is foreign: a URL, markdown image or file path an agent produced goes through the same helpers.
- **Office files**: macros live in OLE storages (`Macros`, `_VBA_PROJECT_CUR`) and in OOXML parts typed
  `application/vnd.ms-office.vbaProject` — decide by `[Content_Types].xml`, not by an entry name.

## Cross-Reference

- Files in object storage, presigned URLs: `ddd-service-specialist` › Object Storage · response DTOs: `ddd-endpoint-specialist`
- MediaItem entities: `ddd-entity-specialist` · secrets in the environment of child processes: `ddd-secrets-and-env-hardening-specialist`
