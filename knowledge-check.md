# Knowledge check 4.7.5

Version: 4.7.5
Since: v4.7.4

## Changelog entries

- feat(serializer): `#[KeepRawInput]` (`DDD\Infrastructure\Traits\Serializer\Attributes\KeepRawInput`) keeps a string of a request DTO's JSON body byte-exact. `RequestDto::setPropertiesFromRequest()` hydrates the body with `sanitizeInput: true`, so every string ran through `Datafilter::sanitizeInput()` (HTMLPurifier, then `html_entity_decode`): a prompt "write a <div> component" gained a `</div>`, a model name `<synthetic>` became empty. A property with the attribute skips that step, and so does everything below it; it works on a property of a nested value object and of each element of an array of objects, and on a class (every property; an `ObjectSet` with it keeps its elements raw). Applications: mark the properties that must stay exact, and escape them at output — such a value is foreign text, never printed raw as HTML (`Datafilter::sanitizeHtml()`). Nothing changes for unmarked properties. — `ddd-serializer-specialist` › "`#[KeepRawInput]` -- A request body string stays byte-exact" (where it acts, class and `ObjectSet` form, body only, escape at output) and description ("KeepRawInput skips input sanitizing", trigger "a request string loses its tags"); `ddd-endpoint-specialist` › request body (every body string is sanitized, the exception, body only); `ddd-untrusted-input-specialist` › rule 7 and Traps ("`#[KeepRawInput]` strings are raw"); AGENTS.md › Untrusted Input and Entity Attributes Reference; README › Untrusted Input (point 4) and Entity Attributes table; docblock of `KeepRawInput`

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `KeepRawInput` | src/Infrastructure/Traits/Serializer/Attributes/KeepRawInput.php | .claude/skills/ddd-endpoint-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change. `git log v4.7.4..HEAD`: `011baa4a` feat(serializer).
  Loaded `ddd-composer-update-version` (Step 5a); read `## Unreleased`, the net diff `v4.7.4..HEAD` (attribute,
  `SerializerTrait` hydration plan, `ObjectSet::setPropertiesFromObject()`, fixtures, test, three skills, AGENTS.md)
  and `RequestDto::setPropertiesFromRequest()`.
- Verified against code: the hydration plan marks a property `keepsRawInput` when it or its class (or a parent class)
  carries the attribute, and `setPropertyFromObject()` gets `sanitizeInput` off for it, so everything below it is
  raw; an `ObjectSet` with the attribute clears `sanitizeInput` for its elements. Only the JSON body is hydrated
  through that path: query, path, header, cookie and form (`Parameter::POST`) values are passed through
  `Datafilter::sanitizeInput()` directly in `RequestDto::setPropertiesFromRequest()`, the attribute does not reach them.
- Gaps fixed (knowledge): (1) no text said that the attribute acts on the JSON body only; a developer marking a query
  or form parameter would expect it to stay raw. Stated in `ddd-serializer-specialist`, `ddd-endpoint-specialist` and
  the `KeepRawInput` docblock. (2) The escape-at-output rule stood only in the serializer section and a trap near the
  end of `ddd-untrusted-input-specialist`; it is now also in that skill's rule 7 (read first), in AGENTS.md › Untrusted
  Input (loaded in every session) and in README › Untrusted Input ("What an application does", point 4). (3) README's
  Entity Attributes table lacked the attribute; row added.
- Skills new or updated, their `description` triggers: no new skill. `ddd-serializer-specialist` (in the change:
  "KeepRawInput skips input sanitizing", trigger "a request string loses its tags"); `ddd-endpoint-specialist` and
  `ddd-untrusted-input-specialist` body text only. The untrusted-input description is at 1,024 characters (limit); no
  trigger added there, the serializer description routes the symptom.
- References and READMEs updated: README (this pass); no reference file touched.
- Stale knowledge removed: searched skills, references, README and AGENTS.md for `sanitizeInput`, "sanitiz",
  "purifier", `html_entity_decode`; the only statement that every body string is sanitized
  (`ddd-endpoint-specialist`) carries the exception in the same paragraph. No text elsewhere claims request strings are
  always sanitized. No symbol renamed or removed.
- Standards (`ddd-standards`, untrusted input): no setting, env variable, secret, token or HMAC format added. The
  attribute opens a raw path for foreign text; the rule to escape it at output is now stated where a developer meets
  it first (AGENTS.md › Untrusted Input, `ddd-untrusted-input-specialist` rule 7) besides the attribute's own docs.
- Server messages: no new exception text; see Gate.

## Trigger questions

A session given only the skill descriptions; the skill it picked:

| Question | Picked | Expected |
|---|---|---|
| A prompt posted to our endpoint as "write a <div> component" arrives in the DTO as "write a <div> component</div>". How do I keep the string exactly as sent? | ddd-serializer-specialist | ddd-serializer-specialist |
| We now keep a request field raw; may we print it in our admin HTML page as it is? | ddd-untrusted-input-specialist | ddd-untrusted-input-specialist |

## Gate

Run with `composer.json` temporarily at 4.7.5 (reverted; the release commit bumps it):

- `bin/ddd-knowledge-check release`: coverage since v4.7.4: 1 new symbol (0 members of classes the tag had), 1 named
  by the knowledge, 0 left out, 0 not named; consistency: 1626 symbols and 45 links checked, 0 findings; OK.
- `bin/ddd-server-messages build --check`: 42 server messages, 0 problems.
- `vendor/bin/phpunit`: 2031 tests, 22937 assertions, 24 skipped, no failures (first run, no flaky test).
