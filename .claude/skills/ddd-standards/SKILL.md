---
name: ddd-standards
description: "Mandatory cross-cutting standards of the DDD ecosystem: one standard per concern, used by Core, every package and every application; never roll your own. Covers the general rule (a missing standard is raised with Core, not built locally), and short-lived signed tokens and links: JWTPayload with a purpose (a key derived per purpose from JWT_HASH_KEY, the jwtPurpose claim, purpose naming, reading with and without a purpose, expired vs forged via getParametersFromJWTIgnoringExpiry, what does not count such as third-party webhook signatures and protocols between deployments, migrating an own HMAC format, no extra secret per feature). Use when signing a link, a download or content URL, a callback or answer token, an OAuth state, a registration or invitation challenge, any short-lived token, writing hash_hmac or hash_equals for a token, adding a *_TOKEN_SECRET env, or before building any cross-cutting infrastructure that may already have a standard."
metadata:
  author: mgamadeus
  version: 1.0.0
  framework: mgamadeus/ddd >= 3.59.0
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
| Foreign input (uploads, URLs, XML, archives, model output) | the `DDD\Infrastructure\Untrusted` helpers and the sink scan | skill `ddd-untrusted-input-specialist` |
| Errors of production code | `IssuesLogService` | skill `ddd-issues-log-specialist` |
| Secrets and env files | `op://` references, no plaintext secrets | skill `ddd-secrets-and-env-hardening-specialist` |

Not a standard here: verifying a third party's signature (Stripe, Twilio, Slack or GitHub webhooks) follows that
party's scheme, its body is foreign input (`ddd-untrusted-input-specialist`); presigned storage URLs are
`ObjectStorage::createTemporaryUrl()` (`ddd-service-specialist`).

A new standard gets a row here and, when it needs more than the row, its own file under `references/`.
