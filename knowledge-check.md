# Knowledge check 3.63.1

Version: 3.63.1
Since: v3.63.0

## Changelog entries

- **Fixed:** `FilesystemObjectStorage::putObject()` and `putObjectFromFile()` write to a temporary file next to the
  target and rename it into place; a reader during a write no longer gets part of the object. No action needed. —
  CHANGELOG Unreleased; `ddd-service-specialist` › Object Storage › "Adapters" (the filesystem driver's write by
  rename and the `.part` key a listing may show); method documentation of the two new protected helpers.

## New symbols

- None public. `FilesystemObjectStorage::createTemporaryFilePathNextTo()` and `moveTemporaryFileInPlace()` are
  protected override points (documented in the class); `ddd-knowledge-check` counts 0 new symbols.

Removed symbols: none.

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git show 6061661` (driver, test, changelog) and the
  whole `FilesystemObjectStorage` against the skill `ddd-service-specialist` › Object Storage.
- Rename over an existing target: `rename()` replaces it in one step on POSIX (same directory, so the same file
  system); the new test holds a reader open on the old file across a replace and reads it whole. Windows is out of
  scope (the driver is for tests and development).
- Failure paths: a failed `file_put_contents()` / `copy()` and a failed `rename()` each unlink the `.part`; the test
  checks no `.part` is left after a replace. Only a process killed between write and rename leaves one.
- File mode: a new object gets `0666 & ~umask` as before (`file_put_contents()` and `copy()` both create with the
  default mode). A replaced object is a new inode now: a mode or owner set on the old file by hand is not kept (checked:
  `0600` became `0644` under umask 022), and a hard link to it keeps the old content. Before, the truncate kept both.
- Name length: the temporary name adds 18 characters (`.` + 12 hex + `.part`), so a last key segment above 237
  bytes now fails with "cannot write" where it worked before (checked with a 240-character name). No temporary file
  is left behind.
- Listing: `listObjects()` skips only `.multipart/`, so a running write shows its `<key>.<random>.part` key with the
  size written so far. Already true for `writeStreamToFile()` (`putObjectFromStream()`, `uploadPartFromStream()`) and
  `completeMultipartUpload()`, which wrote through `.part` files before this change; now noted in the skill.
- Not changed by the fix: `putObjectIfAbsent()` still writes in place after `fopen('xb')` (a reader may see the new
  file growing), and a client writing to a presigned `file://` URL writes in place.
- Conventions checked: `declare(strict_types=1)`, both helpers `protected` with documentation, no `private` / `final`,
  descriptive names; the test sits in the existing `FilesystemObjectStorageTest` (one class per file).
- Skills new or updated, their `description` triggers: `ddd-service-specialist` › Object Storage › "Adapters" gains
  one line (write by rename, `.part` keys in a listing). The description already names "storing files or adding a
  storage driver"; no new trigger needed. README and `AGENTS.md` name no write semantics of the driver: no change.
- Public repository checked: no application names, people or local paths in the diff.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "Can a reader of the filesystem object store see a half-written thumbnail?" → `ddd-service-specialist`, Object
     Storage › Adapters: no, puts write a `.part` and rename it into place.
  2. "Why does `listObjects()` on a local store show a key ending in `.part`?" → same section: a write in progress
     (or a process killed mid-write).

## Open points

- Not blocking: `writeStreamToFile()` builds its temporary name inline instead of calling
  `createTemporaryFilePathNextTo()`, so an override of the helper does not reach stream uploads; the multipart
  completion uses `.<uploadId>.part`. A follow-up can route both through the helper.
- Not blocking: `listObjects()` could skip `*.part` keys; left as is, since the s3 driver has no such keys and the
  filesystem driver serves tests and development.
- Not blocking: a replace drops a hand-set mode or owner of the target and fails for a last key segment above 237
  bytes; acceptable for a test and development driver.
