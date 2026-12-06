# Knowledge check 3.59.0

Version: 3.59.0
Since: v3.58.1

## Changelog entries

- **Added:** purpose tokens for signed links in `JWTPayload`: `createJWTFromParameters(…, purpose: …)`,
  `getParametersFromJWT($jwt, $purpose)` and `getParametersFromJWTIgnoringExpiry($jwt, $purpose)`; claim `jwtPurpose`,
  HS256 with a key derived per purpose from `JWT_HASH_KEY`; a read without a purpose refuses a token that carries
  `jwtPurpose`; a `jwtPurpose` parameter throws. Nothing changes for an application that passes no purpose.
  — skill `ddd-service-specialist` › "JWT for Secure Tokens" › "Signed links (purpose tokens)" (derivation, isolation
  of purposes and from login tokens, `expiresAt` as the only expiry, the ignoring-expiry read leaves the check to its
  caller, the base key must be secret, failure modes); `AGENTS.md` › "JWT Tokens"; class and method docblocks of
  `JWTPayload`; covered by `tests/Infrastructure/Libs/JWTPayloadPurposeTest.php`, the plain path by
  `JWTPayloadKeyTest` and `AuthServiceTokenTypeTest`
- **BREAKING (removed):** the fallback to `AUTH_JWT_HASH_KEY` / `AUTH_JWT_HASH_METHOD` and the constants
  `JWTPayload::ENV_LEGACY_HASH_KEY` / `ENV_LEGACY_HASH_METHOD`; `JWT_HASH_KEY` / `JWT_HASH_METHOD` are the only names.
  — CHANGELOG Unreleased (set `JWT_HASH_*` before the update, then delete the old pair; `AUTH_JWT_HASH_TOKEN_TYPE_JWT`
  stays); skill `ddd-secrets-and-env-hardening-specialist` rule 12, `references/rotation-and-cleanup.md`,
  `scripts/rotate_env_secrets.py` (no default mirror); `ddd-composer-update-version` ›
  `references/symfony-7.4-migration.md` (2.70.11 note); class docblock of `JWTPayload`; covered by
  `tests/Infrastructure/Libs/JWTPayloadKeyTest.php` (`testTheFormerAuthJwtPairIsNeverRead`)
- **Added:** the skill `ddd-standards`, the mandatory index of cross-cutting standards; first reference
  `references/signed-tokens.md` (signed tokens and links are `JWTPayload` with a purpose). — `AGENTS.md` › "Standards
  (mandatory)"; the topic line in `.claude/hooks/skill-gate/skill_gate.py`; `ddd-composer-update-version` › Step 5a
  (the knowledge pass checks a diff against `ddd-standards`); `ddd-service-specialist` › "Signed links" points to it;
  CHANGELOG Unreleased (the one line an application adds to its rules)
- Docs only (no changelog entry): `ObjectSet::add()`, `remove()`, `replace()` and their siblings take elements by
  reference — skill `ddd-entity-specialist` › "Other Critical Rules"; the schema-diff troubleshooting row points there.

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `JWTPayload::getParametersFromJWTIgnoringExpiry()` | src/Infrastructure/Libs/JWTPayload.php | `ddd-service-specialist` › "Signed links (purpose tokens)"; `AGENTS.md` › "JWT Tokens"; CHANGELOG Unreleased |
| `JWTPayload::getPurposeSigningKey()` | src/Infrastructure/Libs/JWTPayload.php | `ddd-service-specialist` › "Signed links (purpose tokens)" (the derivation formula); class docblock |
| `JWTPayload::PURPOSE_CLAIM` | src/Infrastructure/Libs/JWTPayload.php | `ddd-service-specialist` › "Signed links (purpose tokens)" |
| `JWTPayload::PURPOSE_HASH_METHOD`, `PURPOSE_KEY_CONTEXT`, `PURPOSE_PATTERN`, `PURPOSE_MAX_LENGTH`, `PURPOSE_MIN_BASE_KEY_LENGTH` | src/Infrastructure/Libs/JWTPayload.php | `ddd-service-specialist` › "Signed links (purpose tokens)" (HS256, `ddd-jwt-purpose:`, name rule, 64, 16) |
| `JWTPayload::PURPOSE_MAX_JWT_LENGTH` | src/Infrastructure/Libs/JWTPayload.php | `ddd-service-specialist` › "Signed links (purpose tokens)" |

Removed symbols: `JWTPayload::ENV_LEGACY_HASH_KEY`, `ENV_LEGACY_HASH_METHOD`, `getEnvWithLegacyFallback()`,
`$legacyFallbackReported` — no knowledge names them except the changelog entry that announces the removal.

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git diff v3.58.1..HEAD` (`JWTPayload`, its new
  test, `AGENTS.md`, the service, entity and schema-diff skills, the changelog), every reader of tokens in Core
  (`TokenAuthenticator::authenticate()`, `AuthService::validateJwt()` with the raw key, the refresh exchange,
  `isAccessTokenPayload()` / `isRefreshTokenPayload()`), `firebase/php-jwt` 6.11 `JWT::decode()` (alg bound to the
  key, exp / nbf / iat exceptions carrying the payload since 6.9), and grepped the sibling module repositories for
  callers of `JWTPayload` (positional arguments, `jwtPurpose`, a second argument to `getParametersFromJWT()`).
- Skills new or updated, their `description` triggers: `ddd-service-specialist` — "JWT signed links" added to the
  utilities of the description (1023 characters); `ddd-entity-specialist` (by-reference `add()`, already names
  entity sets). Every SKILL.md description is at most 1024 characters.
- References and READMEs updated: in the knowledge pass the service skill states that the base key must be secret
  (never a public key with an asymmetric method), that only `expiresAt` decides the expiry, and that the ignoring-expiry
  read leaves the check to its caller; `AGENTS.md` › "JWT Tokens" says the same in one comment; the changelog says
  what an application gains and that nothing changes without a purpose. README names JWT only as a utility; no change.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no symbol renamed or
  removed. "a PEM key of an asymmetric method works too" in the service skill was replaced (it held only for a private
  key). The schema-diff skill's pointer to an AGENTS.md "by-ref `add()` pattern" section that does not exist now points
  to the entity skill.
- Second pass (after `c147933`: the `ddd-standards` skill and the removed fallback): read `git diff c147933..HEAD`, the
  new skill against `JWTPayload.php` (signatures, the HS256 derivation with raw HMAC output, the claim, the 16-character
  minimum, the public-key and certificate refusal, exceptions only for configuration), and grepped `src`, `.claude`,
  `tests`, `AGENTS.md`, `README.md`, `CHANGELOG.md` for the removed names. Fixed: the derivation formula in
  `signed-tokens.md` (raw output), the exceptions and the claims a read returns, the missing `ForbiddenException`
  import of its example; the service skill still said a public base key "must not be used" — it is refused since
  `c147933`; `AUTH_JWT_HASH_*` as a wildcard in the changelog and the 7.4 migration note would also delete
  `AUTH_JWT_HASH_TOKEN_TYPE_JWT` (still read by `AuthService::checkLogin()`): both name the pair exactly now; the
  standards index names what it does not cover (third-party webhook signatures, presigned storage URLs) and where to go.
  `ddd-standards` description: 957 characters, double-quoted, no space-hash.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "We put a download URL with a JWT into an e-mail — how do we make sure that token can never be used as a bearer
     login, and that a preview link cannot open the archive download?" → `ddd-service-specialist` › "Signed links
     (purpose tokens)"; answer: mint it with `purpose: '<feature>.download'` and read it with the same purpose; a
     plain read (every authenticator) refuses tokens carrying `jwtPurpose`, and each purpose has its own derived key.
  2. "Our link endpoint should answer 410 for an expired link and 404 for a forged one" → `ddd-service-specialist` ›
     "Signed links (purpose tokens)"; answer: `getParametersFromJWTIgnoringExpiry($jwt, $purpose)` — false is forged,
     an array with `expiresAt < time()` is expired; the caller does that comparison.
  3. "I need a signed download link for an e-mail, valid one hour" → `ddd-standards` › signed tokens (then
     `ddd-service-specialist` › "Signed links"); answer: `JWTPayload::createJWTFromParameters([...], 3600, purpose:
     '<package-or-app>.<area>.download')`, no own HMAC, no new secret.
  4. "How do I verify a Stripe webhook signature?" → `ddd-standards` sends the reader away: not covered; use Stripe's
     scheme and secret, treat the body as foreign input (`ddd-untrusted-input-specialist`).
  5. "We upgrade to 3.59.0 and still have `AUTH_JWT_HASH_KEY` in the vault — what now?" →
     `ddd-secrets-and-env-hardening-specialist` rule 12 / CHANGELOG; answer: set `JWT_HASH_KEY` / `JWT_HASH_METHOD`
     to the same values before the update, then delete the old pair (keep `AUTH_JWT_HASH_TOKEN_TYPE_JWT`).

## Open points

- Resolved in `c147933`: `getPurposeSigningKey()` refuses a base key holding a public key or a certificate.
- The release carries a breaking change (the removed fallback) as a minor (3.59.0); `AGENTS.md` › Release Rules 5
  asks for a major for a package at 1.0 or above. The maintainer decides (the removal was announced since 2.70.11).
- `AUTH_JWT_HASH_TOKEN_TYPE_JWT` (`AuthService::checkLogin()`): not a key, the token-type string that routes a login
  to `validateJwt()` instead of the Redis login; unchanged. Its `AUTH_JWT_HASH_` prefix invites deleting it with the
  removed pair; the docs now name the pair exactly.
- `validityInSeconds: 0` falls through to the two-month period end (`JWTPayload.php:125`, unchanged since before), for
  purpose tokens too.
- The ignoring-expiry read also ignores a registered `nbf` / `iat` in the future (`JWTPayload.php:260-264`), so a
  caller-set not-before does not hold on the purpose path; only `expiresAt` is a documented time claim.
- `AuthService::validateJwt()` (raw key, `user_id`, no `tokenType` or `expiresAt` check) is unchanged; a purpose token
  fails there by signature (and by the algorithm bound to the key), not by a claim check.
- The plain read has no length cap (unchanged); the purpose path refuses more than 4096 characters unread.
