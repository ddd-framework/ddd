# Knowledge check 3.54.0

Version: 3.54.0
Since: v3.53.5

## Changelog entries

- **Fixed: a request body that is valid JSON but no object** (a number, a string, a boolean, a non-empty list) ended
  in a `TypeError` (HTTP 500) in `RequestDto::setPropertiesFromRequest()`. Now only a JSON object sets properties;
  `[]`, `null` and an empty body are an empty body; any other value answers 400 when the DTO declares a
  `Parameter::BODY` property (`RequestDto::hasBodyParameters()`) and is ignored otherwise. Nothing to do in an
  application.
  — skill `ddd-endpoint-specialist` › "Streamed downloads and uploads" ("Body shapes of a JSON route"), added in the
  same commit; › "Body Payload Request" (short rule, the protected hook `RequestDto::findBodyObject()`), added in the
  knowledge pass; description trigger "a JSON body answers 400"; covered by
  `tests/Presentation/Base/Dtos/RequestDtoBodyShapesTest.php`
- **Added: `#[RawRequestBody]`** (`DDD\Presentation\Base\Dtos\Attributes\RawRequestBody`) on a request DTO (inherited,
  `RequestDto::hasRawRequestBody()`): the body is raw bytes and never read as JSON, whatever `Content-Type` arrives.
  An application with a route that takes file bytes, audio or images in the body puts the attribute on its DTO.
  — skill `ddd-endpoint-specialist` › "Streamed downloads and uploads" (upload paragraph), added in the same commit;
  › "Body Payload Request" and the description ("raw bodies via RawRequestBody", "taking raw upload bytes"), added in
  the knowledge pass; skill `ddd-untrusted-input-specialist` › "What Core already does for you" (body never decoded,
  a JSON file cannot set DTO properties), added in the knowledge pass; covered by
  `tests/Presentation/Base/Dtos/RequestDtoBodyShapesTest.php`

## New symbols

| Symbol | Where the knowledge names it |
|---|---|
| `DDD\Presentation\Base\Dtos\Attributes\RawRequestBody` | `ddd-endpoint-specialist` › "Streamed downloads and uploads", "Body Payload Request", description; `ddd-untrusted-input-specialist` › "What Core already does for you" |
| `RequestDto::hasRawRequestBody()` | `ddd-endpoint-specialist` › "Streamed downloads and uploads" |
| `RequestDto::hasBodyParameters()` | `ddd-endpoint-specialist` › "Streamed downloads and uploads" ("Body shapes of a JSON route") |
| `RequestDto::findBodyObject()` (protected static) | `ddd-endpoint-specialist` › "Body Payload Request" |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git diff v3.53.5..HEAD` (attribute, `RequestDto`,
  tests), the endpoint skill's request DTO and streamed upload sections, the untrusted-input skill, the serializer
  skill's hydration list, README and `AGENTS.md`.
- Skills new or updated, their `description` triggers: `ddd-endpoint-specialist` — description now names "raw bodies
  via RawRequestBody" and the triggers "taking raw upload bytes" and "a JSON body answers 400" (shortened elsewhere to
  stay under 1024 characters, no `#`); `ddd-untrusted-input-specialist` — one bullet, no description change ("Use when
  handling an upload" already routes it).
- References and READMEs updated: none; README and `AGENTS.md` do not describe request body decoding. The serializer
  skill names `setPropertiesFromRequest()` only as a hydration entry point and needed no change.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): the upload paragraph
  said only `application/octet-stream` keeps a body unread; it now names `#[RawRequestBody]` beside it. No other skill
  claims a non-object JSON body is accepted.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "My upload route takes file bytes in the body; a client sent them as `application/json` and the DTO picked up
     values from the file. How do I stop that?" → `ddd-endpoint-specialist` › "Streamed downloads and uploads" (also
     reachable from `ddd-untrusted-input-specialist`); answer: put `#[RawRequestBody]` on the request DTO and stream
     the body with `$request->getContent(true)`.
  2. "A POST with the body `42` returned a 500 TypeError; what does the framework do now?" → `ddd-endpoint-specialist`
     › "Body shapes of a JSON route"; answer: since 3.54.0 a non-object JSON body answers 400 on a DTO with a
     `Parameter::BODY` property and is ignored otherwise; `[]`, `null` and an empty body stay empty.

## Open points

None.
