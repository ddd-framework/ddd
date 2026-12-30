# Short-lived signed tokens and links

**Standard:** every short-lived token or link that our own code mints and our own code checks is a JWT made by
`DDD\Infrastructure\Libs\JWTPayload` with a purpose. No own HMAC format (`<payload>.<hmac>`, `<exp>.<sig>`), no
`*_TOKEN_SECRET` env per feature, no `APP_SECRET` as a signing key.

## Why

- One key (`APP_SECURITY_JWT_SIGNING_KEY`, the secret; its algorithm is the setting `Common.Auth.jwtHashMethod`) that every deployment already has; nothing new to provision, rotate or leak per feature. The algorithm has no package default: without it, signing a plain token throws an `InternalErrorException` naming the setting, reading one answers `false` (purpose tokens use their own fixed algorithm and need no setting).
- A key derived per purpose: a token of one purpose never verifies for another, and never as a login token.
- One reviewed implementation of algorithm pinning, expiry, size limits and constant-time checks.

## Minting and reading

```php
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Libs\JWTPayload;

// mint: claims of your own, a lifetime, a purpose
$token = JWTPayload::createJWTFromParameters(['fileId' => 42], 600, purpose: 'clouddrive.content');

// read: your claims (without expiresAt and jwtPurpose), or false for anything forged, expired, of another
// purpose or malformed
$claims = JWTPayload::getParametersFromJWT($token, 'clouddrive.content');
if ($claims === false) {
    throw new ForbiddenException('The link is not valid.');
}
```

- `createJWTFromParameters(array $parameters, ?int $validityInSeconds = null, ?DateTime $expiresAt = null, ?string $purpose = null)`.
- `getParametersFromJWT(string $jwt, ?string $purpose = null): array|bool`.
- The token carries the claim `jwtPurpose` and is signed HS256 with the raw
  `hash_hmac('sha256', 'ddd-jwt-purpose:' . $purpose, APP_SECURITY_JWT_SIGNING_KEY, true)`, whatever the JWT algorithm (`Common.Auth.jwtHashMethod`) is.
- A bad token never throws (false). Configuration throws `InternalErrorException` on mint and read: an invalid purpose
  name, an `APP_SECURITY_JWT_SIGNING_KEY` shorter than 16 characters, or a public key or certificate as `APP_SECURITY_JWT_SIGNING_KEY`.
  An `APP_SECURITY_JWT_SIGNING_KEY` that is still an unresolved `op://` reference throws on every mint and read, plain
  tokens included (`Config::getSecretEnv()`), instead of reading every token as invalid.
- A plain token (no purpose) is signed with the key itself, and `firebase/php-jwt` 7 wants at least 32 bytes for HS256,
  48 for HS384, 64 for HS512 (RSA 2048 bits, ES256 256 bits, ES384 384 bits); a shorter key
  throws an `InternalErrorException` on mint and read. Purpose tokens keep the 16 characters: their derived key is always
  32 bytes. Provision 64 random characters, not digits only (the environment reader turns digits into a number).
- Never pass `jwtPurpose` as a parameter yourself (it throws); a plain parameter named `purpose` is yours to use.

## Reading without a purpose

`getParametersFromJWT($jwt)` without a purpose is the login and plain-token read; it refuses every token that carries
`jwtPurpose`. A link token can therefore never pass as a login, refresh or impersonation token.

## Expired vs forged

`getParametersFromJWTIgnoringExpiry(string $jwt, string $purpose)` returns the claims of a correctly signed token of the
purpose even after its expiry, with `expiresAt`. Use it only to tell the user "the link expired" apart from "the link
is invalid"; compare `expiresAt` with the current time yourself and never act on an expired token.

Rotating `APP_SECURITY_JWT_SIGNING_KEY` invalidates every open link with the logins.

## Purpose names

- Pattern `^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*$`, at most 64 characters, lower case only.
- `<package-or-app>.<area>.<what>`: `clouddrive.content`, `agents.voice.answer`, `designstudio.content`,
  `<app>.account.registration-challenge`.
- One purpose per kind of token; never reuse a purpose for a token with other claims or another check.

## What this standard does not cover

- **Verifying a third party's signature** (webhooks of Twilio, Stripe, Slack, GitHub; S3 presigned URLs): follow the
  third party's scheme (its SDK's verifier, its secret); the body stays foreign input (skill
  `ddd-untrusted-input-specialist`). Presigned storage URLs come from `ObjectStorage::createTemporaryUrl()`.
- **Protocols between deployments** with their own key management (asymmetric call contexts, broker tokens with key
  ids and rotation): documented as a protocol of the package that owns both sides.
- **Opaque random tokens stored in the database** (login tokens, approval tokens): no signature involved.
- **Passwords, encryption, id or cache hashes**: not tokens.

## Migrating an own format

1. Mint and read through `JWTPayload` with a purpose; keep the claims your code needs.
2. Widen a URL route's token requirement for three dot-separated base64url segments.
3. Remove the own secret env and its docs; say in the changelog that open links become invalid once at the switch.
4. A token that crossed a browser keeps a short lifetime; the switch then costs at most one lifetime of open links.
