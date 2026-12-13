# Knowledge check 4.5.0

Version: 4.5.0
Since: v4.4.0

## Changelog entries

- feat(untrusted): `DocumentTextExtractionService` (`DDD\Infrastructure\Services`) reads the text of a foreign document page by page — PDF (poppler, OCR by tesseract), Word, Excel, PowerPoint (OOXML), OpenDocument, plain text — with the kind taken from the bytes, the ZIP checked by `ArchiveInspector` (a bomb refused), the XML parsed by `SafeXml` (a DOCTYPE or entity refused), caps on bytes, pages, characters, columns and repeats; every kind but PDF in PHP alone. `extractDocumentText($bytes, $fileName, $contentType)`, `extractDocumentTextOfFileContent($fileContent)`; result `DocumentText` (`renderPagesForModel()` → `DocumentTextPagesRead`); settings `Common.DocumentTextExtraction` (`DocumentTextExtractionSettings`; `cacheTtlSeconds` 0 = not cached). Moved from ddd-agents, so a package without ddd-agents reads document text; nothing to do for an application. — `ddd-untrusted-input-specialist` › SKILL.md (helper table row, section "Document text": kind from the bytes, PDF, Office / ODF, caps, result, settings, seams; description names `DocumentTextExtractionService` and "reading a document's text"); `ddd-files-specialist` › SKILL.md ("Who builds on it": `extractDocumentTextOfFileContent()`); AGENTS.md (Untrusted Input, Key Files)
- fix(untrusted): `DocumentTextExtractionService` holds its caps against amplification inside a small file: each sheet or slide part is read once (a workbook naming one sheet 9 000 times took 1.4 GB from 45 KB; a second reference is now an empty page), only the first `maxExtractedPages` are read and together at most `DocumentTextExtractionService::MAX_TOTAL_PAGE_PART_BYTES` (200 MB); a row stops at `MAX_PAGE_CHARACTERS` while it is built (one shared string or OpenDocument cell repeated over columns and rows: a 150 KB `.ods` exhausted 1 GB); `pdftotext` output is read up to `DocumentTextExtractionService::MAX_PDF_TEXT_BYTES` (64 MB) and the process stopped there. — `ddd-untrusted-input-specialist` › SKILL.md (Document text: PDF output cap, sheet and slide parts read once / page cap / byte budget, row cap while built; added in this pass)
- fix(untrusted): `DocumentTextExtractionService` streams every Office and OpenDocument XML part (`SafeXml::createReader()`, no document tree: a 49 MB sheet part fell from 1.6 GB to under 200 MB of process memory) and reads each text node once (nested `t` elements counted text twice); a `DocumentTextOutputBudget` of `DocumentTextExtractionService::MAX_DOCUMENT_CHARACTERS` (20 million) stops collection across the whole document, shared strings stop at `DocumentTextExtractionService::MAX_SHARED_STRINGS` / `DocumentTextExtractionService::MAX_SHARED_STRINGS_CHARACTERS`; OpenDocument sheets and slides past `maxExtractedPages` are counted, never built; `MAX_PAGE_CHARACTERS` counts characters again (a byte cut kept half a page of multibyte text); the error output of poppler and tesseract is discarded as it is read (it was buffered whole, spilling into a temporary file) and their standard output capped at `DocumentTextExtractionService::MAX_TOOL_OUTPUT_BYTES`; a Symfony process exception (timeout, start failure, signal) is a failure reason instead of escaping. — `ddd-untrusted-input-specialist` › SKILL.md (Document text: PDF streams and process exceptions, Office / ODF streaming and text nodes once, shared-string caps, Caps: `DocumentTextOutputBudget` and characters not bytes, Seams: `createToolProcess()`)
- fix(untrusted): `DocumentTextExtractionService` bounds collection and work, not only kept text: a work budget of `DocumentTextExtractionService::MAX_DOCUMENT_WORK_UNITS` (every paragraph, row, cell, shared string, line, empty ones included; `DocumentTextOutputBudget::chargeWork()`) — 3 million empty Word paragraphs took 82 MB as a list, an OpenDocument cell of 2 million paragraphs 83 MB, a sheet cell written 40 000 times over one column 6 s; Word, OpenDocument text and plain text go paragraph by paragraph into `DocumentTextFlowPages` (no paragraph list; a paragraph buffered only as far as the pages can take it); only the relationships of the first `maxExtractedPages` sheets or slides are kept (200 000 relationships took 45 MB); a cell's characters count toward its page whether or not a later cell replaces it. Foreign bytes no longer throw past the boundary: an empty XML part is no text, an OpenDocument element without a namespace is read (both were a `ValueError`), and any other `Throwable` of a reader becomes a failure reason (logged). `SafeXml::readNextNode()` refuses a DOCTYPE in any encoding (a UTF-16 part passed the byte check) and `SafeXml::createReader()` an empty document. OCR stops once the document budget or the new setting `maxOcrSeconds` (300) is spent, each process getting at most the seconds left. A long paragraph is cut into flow pages of `DocumentText::FLOW_PAGE_CHARACTERS` (with one page allowed, 8 000 characters came back as one page of 5 999 without a word); text a cap cut or left out sets the new `DocumentText::$isTruncated`. — `ddd-untrusted-input-specialist` › SKILL.md (Document text: PDF OCR budget and `maxOcrSeconds`, Office / ODF `SafeXml::readNextNode()` and only referenced relationships, Caps: `MAX_DOCUMENT_WORK_UNITS` / `chargeWork()`, `DocumentTextFlowPages`, `isTruncated`, Result `isTruncated`, Settings `maxOcrSeconds`; helper table row for `SafeXml::readNextNode()`); `config/app/Common/DocumentTextExtraction.php` (`maxOcrSeconds`)
- PDF text needs poppler-utils (`pdftotext`, `pdfinfo`; `pdftoppm` for OCR) and OCR `tesseract` (plus its language packs for `ocrLanguages`, e.g. `tesseract-ocr-deu`); without them a PDF comes back with a failure reason and every other kind is still read in PHP (`ext-dom`; Office and OpenDocument also need `ext-zip`, which Core does not require: without it they come back with a failure reason). `prlimit` (util-linux) caps the processes' memory where installed. Nothing runs Ghostscript or LibreOffice. — `ddd-untrusted-input-specialist` › SKILL.md (Document text: poppler, tesseract, `buildOcrArguments()`, failure reasons incl. poppler or ext-zip missing); `config/app/Common/DocumentTextExtraction.php` (header comment)
- New settings `Common.DocumentTextExtraction` (`config/app/Common/DocumentTextExtraction.php`, per key, stage files apply): `maxDocumentBytes` (25 MB), `maxExtractedPages` (500), `ocr` (true), `ocrLanguages` ([] = English), `maxOcrPages` (50), `maxOcrSeconds` (300: all OCR of one document), `textFileExtensions`, `cacheGroup` (null = default group), `cacheTtlSeconds` (86 400; 0 = not cached). No env variable. The extracted text is cached by the sha256 of the bytes in that cache group. — `ddd-untrusted-input-specialist` › SKILL.md (Document text › Settings); `config/app/Common/DocumentTextExtraction.php`; `ddd-standards` (settings via `Config::getSetting()`, no env)
- The XML of an Office file is streamed (no document tree): a worker reading a 50 MB sheet part stays under about 200 MB of process memory; the kept text is at most 20 million characters per document, the work at most 10 million units; OCR of one document at most `maxOcrSeconds`. — `ddd-untrusted-input-specialist` › SKILL.md (Document text › Office / ODF: streamed, memory of a 49 MB part; Caps: document budget)
- No breaking change: new classes only; nothing changes for an application that does not call the service. — none needed (no breaking change)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DocumentText` | src/Infrastructure/Untrusted/DocumentText.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `DocumentTextExtractionService` | src/Infrastructure/Services/DocumentTextExtractionService.php | .claude/skills/ddd-files-specialist/SKILL.md |
| `DocumentTextFlowPages` | src/Infrastructure/Untrusted/DocumentTextFlowPages.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `SafeXml::readNextNode` | src/Infrastructure/Untrusted/SafeXml.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `DocumentTextExtractionSettings` | src/Infrastructure/Untrusted/DocumentTextExtractionSettings.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `DocumentTextOutputBudget` | src/Infrastructure/Untrusted/DocumentTextOutputBudget.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |
| `DocumentTextPagesRead` | src/Infrastructure/Untrusted/DocumentTextPagesRead.php | .claude/skills/ddd-untrusted-input-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change since v4.4.0 (commits `33cca7b` docs(endpoint), `b0b3947`
  the extraction). Loaded `ddd-composer-update-version` (Step 5a), `ddd-untrusted-input-specialist`,
  `ddd-skill-creator`; read the `## Unreleased` entries, the net diff `v4.4.0..HEAD` and the skills that teach it.
- Verified against code: kind from the magic bytes (`isPdf()`, `PK\x03\x04`, OLE refused), plain text only for valid
  UTF-8 without NUL and a text extension or `text/*` type; PDF through `IsolatedProcess::create()` (`pdfinfo`,
  `pdftotext`, `pdftoppm` + `tesseract`, argument arrays, server-generated paths); ZIP through
  `ArchiveInspector::inspectZip()` (entries, 1 GB expanded, ratio 200) before any entry is read; each XML part through
  `ArchiveInspector::readEntry()` (50 MB) and `SafeXml::loadXml()` (DOCTYPE / entity refused: XXE test); macros never
  read; external relationships skipped; settings per key through `Config::getSetting()`; cache by sha256 + settings,
  a cache outage only costs the extraction. Sink scan green (no raw sink).
- Attacker review, findings fixed in this pass (`fix(untrusted)` commit, tests added; each new test fails on the
  reviewed code): (1) a workbook or presentation naming one sheet / slide part thousands of times parsed it every time
  (45 KB → 1.4 GB, 9 000 parses; a 500 KB file with one 49 MB sheet named 20 times: 64 s, 3 GB RSS) — now each part
  once, the first `maxExtractedPages` only, `MAX_TOTAL_PAGE_PART_BYTES` together; (2) a row was checked against the
  page cap only after it was built: one shared string or ODF cell repeated over 200 columns / 100 rows multiplied it
  (a 150 KB `.ods` exhausted 1 GB) — now the row stops at the cap; (3) `pdftotext` output was buffered whole — now read
  up to `MAX_PDF_TEXT_BYTES` and the process stopped; (4) `ext-zip` is no Core requirement: without it an Office file
  threw an `Error` — now a failure reason.
- Second round after an independent review of that fix (five findings, all fixed, each with a test that fails on the
  first fix): (1) OpenDocument sheets and slides were all built before the page cap — now counted, never built, past
  `maxExtractedPages`; (2) shared strings, slide paragraphs and Word paragraphs collected without an output budget, and
  nested `t` elements counted text twice — every XML part is now streamed (`SafeXml::createReader()`, no DOM: a 49 MB
  sheet part 1.6 GB → under 200 MB RSS), each text node read once, a `DocumentTextOutputBudget` of
  `MAX_DOCUMENT_CHARACTERS` across the document, shared strings capped by count and characters; (3) poppler's error
  output was buffered whole (temp-file spill) — now discarded as read, standard output of every tool capped; (4) Symfony
  timeout / start / signal exceptions escaped — now a failure reason (OCR pages fail singly); (5) the page cap was
  enforced in bytes (`mb_strcut`) — characters again.
- Third round after a second independent review (six findings, all fixed in `DocumentTextExtractionLimitsTest` and
  `SafeXmlTest`, each test failing on the second-round code): (1) empty Word / ODT paragraphs, the paragraphs of one
  ODS cell, all relationships and all page references were collected without cost (82 / 83 / 45 MB) — a work budget
  `MAX_DOCUMENT_WORK_UNITS` charged per entry, flow text built page by page in `DocumentTextFlowPages`, ODS cell text
  joined while read, only the relationships of the first `maxExtractedPages` references kept; (2) a sheet column
  written over and over subtracted the old length, so the work grew without bound (40 000 overwrites: 6 s) — every
  cell counts toward the page and costs work, and is converted only up to what the page can take; (3) an empty XML
  part and an OpenDocument element without a namespace threw a `ValueError` past the boundary — guarded, and any
  other `Throwable` of a reader is a failure reason (logged to the issues log); (4) the DOCTYPE byte check missed a
  UTF-16 part — `SafeXml::readNextNode()` refuses the DOCTYPE node itself; (5) OCR collected every page before the
  budget and had no total time — charged page by page, `maxOcrSeconds` (300) for all of it; (6) a long flow paragraph
  with one page allowed came back as 5 999 characters on one page without a word — cut into pages of
  `FLOW_PAGE_CHARACTERS`, and every cut by a cap sets `DocumentText::$isTruncated`.
- Fourth round after a third independent review (three P2 findings, each with a test in `DocumentTextExtractionLimitsTest`
  failing on the third-round code): (1) OCR rendered every page at 200 dpi in one `pdftoppm` run without a pixel cap —
  now one page at a time (`-f N -l N -singlefile`), at most `MAX_OCR_PAGE_PIXELS` (resolution from the page size,
  `buildOcrRenderSizeArguments()`), the image checked against `MAX_OCR_PAGE_IMAGE_BYTES` and deleted after OCR;
  checked with real poppler and tesseract; (2) the flow page count ignored the room left at paragraph boundaries and
  dropped text was not marked — `DocumentTextFlowPages` paginates the whole document, and `isTruncated` is set for
  pages past `maxExtractedPages` too; (3) a repeated OpenDocument cell was clamped at `MAX_ODF_REPEAT`, losing a
  repetition and shifting later cells — every column kept up to `MAX_SHEET_COLUMNS`, a row cut, never shifted.
- Open, not blocking: poppler / tesseract run as `IsolatedProcess::create()` (time limit, `prlimit` where installed,
  descriptors closed, stripped env), not in the bubblewrap sandbox; a streamed
  part is still walked to its end for counting (CPU bounded by `MAX_XML_PART_BYTES`: about 4.6 s for 3.8 million
  cells).
- Skills new or updated, their `description` triggers: no new skill. `ddd-untrusted-input-specialist`: the change had
  shortened the description and still left it at 1,033 characters (over the 1,024 limit) while dropping "no env
  proxy", "for a model", "read-only root" and `UntrustedSinkScanTestCase`; rewritten to 1,024 with all of them back and
  `DocumentTextExtractionService` (PDF/Office text) and "reading a document's text" kept. The skill body is 560 lines
  (497 at v4.4.0, over the 500-line budget): moving the GuardedHttpFetchService and HtmlMarkdownConverter sections
  into `references/` is a follow-up. `ddd-files-specialist` points at the service from "Who builds on it".
- References and READMEs updated: `ddd-untrusted-input-specialist` › SKILL.md (Document text: PDF output and error
  streams, process exceptions, part budget, streaming, text nodes once, shared-string caps, document budget
  `DocumentTextOutputBudget`, characters not bytes, `createToolProcess()` seam, ext-zip; third round: work budget,
  `DocumentTextFlowPages`, `isTruncated`, `maxOcrSeconds`, `SafeXml::readNextNode()`). README: no change (it lists no untrusted helpers individually).
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): four statements named
  members that do not exist and failed the consistency check: `ddd-entity-specialist` (an application's `Account`
  `worldId` named as a Core member), `ddd-composer-update-version` › references/ddd-3.0-migration.md (the removed
  `persistCron()`), references/symfony-7.4-migration.md (the removed `sortByPhase()`), AGENTS.md (`getDefaultQueryOptions()`
  named on `Entity`); reworded so they name no missing member. The endpoint docs commit (`expand()` on every route that
  accepts expand) contradicts nothing. ddd-agents keeps its own copy of the extraction until it moves onto Core's
  (different namespace, no clash).
- Standards (`ddd-standards`): no token, no secret; settings in `config/app/Common/DocumentTextExtraction.php` read
  per key through `Config::getSetting()`, no env variable. Untrusted-input rule: foreign bytes parsed only through
  `SafeXml` / `ArchiveInspector` / `IsolatedProcess`; no finding left.

## Trigger questions

A session given only the skill descriptions; the skill it picked:

| Question | Picked | Expected |
|---|---|---|
| A user uploads a Word file or a PDF and our agent must read its text page by page for the model. What do we use and how? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |
| Our worker ran out of memory while reading the text of an uploaded Excel workbook. What limits does the extraction have? | ddd-untrusted-input-specialist (+ ddd-message-handler-specialist) | ddd-untrusted-input-specialist |
| I have a file reference like drive/123 from a file source; how do I get the text of that document? | ddd-files-specialist (+ ddd-untrusted-input-specialist) | ddd-files-specialist → points at the service |
