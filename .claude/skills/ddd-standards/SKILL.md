---
name: ddd-standards
description: "Mandatory cross-cutting standards of the DDD ecosystem: one standard per concern for Core, every package and every application; never roll your own, a missing piece is raised with Core. Covers signed tokens and links (JWTPayload with a purpose: a key derived per purpose from APP_SECURITY_JWT_SIGNING_KEY, the jwtPurpose claim, expired vs forged, migrating an own HMAC format) and settings vs secrets (secrets in env from the secret manager, settings in config via Config::getSetting, never env; stage files config/app/@stages/APP_STAGE merged key by key, adds or replaces keys but never removes one; env naming APP_, APP_SECURITY_, PLATFORM_, DEV_; Config::overrideSettingForTest). Use when signing a link, a download URL, a callback, an OAuth state or any short-lived token, writing hash_hmac for a token, adding, naming or renaming any env variable, adding or reading a setting, moving settings out of .env, a value differs per stage, setting a config value in a test, or before building shared infrastructure."
metadata:
  author: mgamadeus
  version: 1.2.0
  framework: mgamadeus/ddd >= 3.60.0
---

# DDD Standards (mandatory)

Cross-cutting concerns have ONE standard in the DDD ecosystem. Core, every package and every application use it; nobody
builds a second one beside it. Every agent that works on a DDD package or application reads this index before writing
code of a concern listed here.

## The general rule

1. **One standard per concern.** If a concern below has a standard, use it, even when an own variant looks shorter.
2. **Never roll your own.** No package- or feature-own format, secret, or helper for a listed concern.
3. **A missing piece is raised with Core.** If the standard lacks something you need, extend the standard in Core (or
   ask the Core maintainer to); every user gains it. Never work around it locally.
4. **Reviews and ingests check it.** A diff that brings an own variant of a listed concern is sent back.

## Standards

| Concern | Standard | Reference |
|---|---|---|
| Short-lived signed tokens and links | `JWTPayload` with a purpose; no own HMAC formats, no secret per feature | [signed-tokens.md](references/signed-tokens.md) |
| Secret values at rest; finding or keeping unique an encrypted value | `#[DatabaseColumn(encrypted: true, encryptionScope: …)]` (scopes of the application in `Common.Encryption.scopes`); `Encrypt::calculateKeyedFingerprint()` with a context for a lookup column; no own cipher, no own HMAC with the hash salt or the fingerprint key | skill `ddd-service-specialist` › `references/encrypted-columns.md` |
| Foreign input (uploads, URLs, XML, archives, model output) | the `DDD\Infrastructure\Untrusted` helpers and the sink scan | skill `ddd-untrusted-input-specialist` |
| Errors of production code | `IssuesLogService` | skill `ddd-issues-log-specialist` |
| Settings vs secrets | secrets in env from the secret manager; every setting in a config file (`Config::getSetting()`, stage files `config/app/@stages/<APP_STAGE>/`); no env variable for a setting; env names `APP_` / `APP_SECURITY_` / `PLATFORM_` / `DEV_` | [settings-and-secrets.md](references/settings-and-secrets.md) |
| Secrets and env files | `op://` references, no plaintext secrets | skill `ddd-secrets-and-env-hardening-specialist` |

Not a standard here: verifying a third party's signature (Stripe, Twilio, Slack or GitHub webhooks) follows that
party's scheme, its body is foreign input (`ddd-untrusted-input-specialist`); presigned storage URLs are
`ObjectStorage::createTemporaryUrl()` (`ddd-service-specialist`).

A new standard gets a row here and, when it needs more than the row, its own file under `references/`.
