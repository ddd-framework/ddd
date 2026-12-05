# Knowledge check 3.56.0

Version: 3.56.0
Since: v3.55.0

## Changelog entries

- **Changed: `FileSourcesService::removeImageMetadata()` keeps the AI mark.** A picture whose XMP names an AI digital
  source type (IPTC `trainedAlgorithmicMedia` or `compositeWithTrainedAlgorithmicMedia`) keeps exactly the fixed XMP
  packet of `AIImageIptcTag` for its kind; every other XMP field, EXIF and IPTC still goes. JPEG, PNG and WebP; HEIC
  becomes a JPEG with the mark; a GIF cannot carry it; C2PA does not survive. An application that must remove the mark
  too overrides `isAIMarkKeptOnMetadataRemoval()` (false).
  — skill `ddd-files-specialist` › "Security model" ("Metadata goes only when a file becomes public": the AI mark
  stays) and › the `FileSourcesService` table (`removeImageMetadata()` row: formats, fixed packet, hook), same commit;
  › sink checklist step 9 ("the AI mark stays"), added in the knowledge pass; `ddd-service-specialist` ›
  `references/ai-badge-stamp.md` ("Reading the mark back"), same commit; README › "Files and file sources"
  (`FileSourcesService` bullet, same commit; sink order paragraph, knowledge pass); method docblock; covered by
  `tests/Domain/Common/Files/FileSourcesServiceTest.php` (`testTheAIMarkSurvivesTheRemovalOfMetadataInEveryFormat`)
- **Added: `AIImageDigitalSourceType`** (`DDD\Domain\Common\Entities\MediaItems`): `findAIImageKindOfImageBytes()`
  (JPEG, PNG) and `findAIImageKindOfXmpPacket()` (attribute, element, `rdf:resource`) give the AI kind
  (`AIImageKind::GENERATED` / `EDITED`) or null. An application that kept its own reader switches to this one.
  — skill `ddd-service-specialist` › "Image bytes: metadata and structure without Imagick" (bullet added in the
  knowledge pass) and `references/ai-badge-stamp.md` ("Reading the mark back"); `ddd-files-specialist` ›
  `FileSourcesService` table; README › "Files and file sources"; class docblock; covered by
  `tests/Domain/Common/MediaItems/AIImageDigitalSourceTypeTest.php`

## New symbols

| Symbol | Where the knowledge names it |
|---|---|
| `AIImageDigitalSourceType` | `ddd-service-specialist` › "Image bytes: metadata and structure without Imagick", `references/ai-badge-stamp.md`; `ddd-files-specialist` › `FileSourcesService` table; README › "Files and file sources" |
| `FileSourcesService::isAIMarkKeptOnMetadataRemoval()` (protected hook) | `ddd-files-specialist` › `FileSourcesService` table; CHANGELOG |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git diff v3.55.0..HEAD` (service, new class,
  tests, files skill, badge reference, README, changelog) and grepped Core's skills, README, `AGENTS.md` and `src/` for
  `removeImageMetadata`, `KEPT_IMAGE_PROFILES`, "metadata removed", `stripsMetadata`, "XMP".
- Skills new or updated, their `description` triggers: `ddd-files-specialist` (description already names
  `removeImageMetadata` and "deciding who may copy a file where"; unchanged), `ddd-service-specialist` (description
  already names "image EXIF/XMP kept on re-encode", which routes the reader; unchanged). No description change needed.
- References and READMEs updated: `ddd-service-specialist/references/ai-badge-stamp.md` and README (same commit);
  in the knowledge pass: the reader bullet in `ddd-service-specialist` › "Image bytes", step 9 of the sink checklist in
  `ddd-files-specialist`, the sink order paragraph of README › "Files and file sources". `ddd-untrusted-input-specialist`
  does not describe metadata removal and needed no change; `AGENTS.md` needed none.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no symbol renamed or
  removed. The remaining "metadata removed" lines in Core describe previews (`renderImagePreview()`), which still drop
  every profile but the colour profile, and are correct. No text left that claims a PUBLIC copy loses the AI mark.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "We copy an AI-generated picture into a public store; does the IPTC digital source type survive the metadata
     removal, and how do I turn that off?" → `ddd-files-specialist` › `FileSourcesService` table; answer: yes, the fixed
     XMP packet of `AIImageIptcTag` for its kind stays (JPEG, PNG, WebP; HEIC → JPEG; not GIF); override
     `isAIMarkKeptOnMetadataRemoval()` to return false.
  2. "How do I find out whether uploaded image bytes are marked as AI-generated or AI-edited?" →
     `ddd-service-specialist` › "Image bytes: metadata and structure without Imagick"; answer:
     `AIImageDigitalSourceType::findAIImageKindOfImageBytes($bytes)` (JPEG, PNG) or `findAIImageKindOfXmpPacket()`.

## Open points

- Code nit, no knowledge item: in `FileSourcesService` the old docblock of `removeMetadataOfImage()` ("Removes every
  profile and property … except its colour profile", `@throws ImagickException`) now stands directly above the new
  docblock of `isAIMarkKeptOnMetadataRemoval()`; it should be merged into the new `removeMetadataOfImage()` docblock.
