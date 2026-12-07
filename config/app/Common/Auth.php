<?php

declare(strict_types=1);

/**
 * Framework DEFAULT settings of authentication ({@see DDD\Infrastructure\Services\AuthService},
 * {@see DDD\Infrastructure\Libs\AuthRedis}, {@see DDD\Infrastructure\Libs\JWTPayload}). Read per key with
 * `Config::getSetting()`: an application sets a key in its own `config/app/Common/Auth.php` (or a stage file under
 * `config/app/@stages/<APP_STAGE>/`); a key it leaves out keeps this default.
 *
 * NO SECRETS HERE: the keys (`JWT_HASH_KEY`, `AUTH_PASSWORD_HASH_KEY`, `PASSWORD_HASH`) come from the environment only,
 * filled from the secret manager.
 *
 * Legacy env variables (deprecated, read only while the application's config does not set the key):
 * AUTH_JWT_HASH_TOKEN_TYPE_JWT (→ `tokenTypeJwt`), JWT_HASH_METHOD (→ `jwtHashMethod`), AUTH_PASSWORD_HASH_METHOD
 * (→ `passwordHashMethod`), AUTH_REFRESH_TOKEN_TTL / _SHORT_TTL (→ `refreshTokenTtlSeconds` /
 * `refreshTokenShortTtlSeconds`), AUTH_LOGIN_TOKEN_TTL / _SHORT_TTL (→ `loginTokenTtlSeconds` /
 * `loginTokenShortTtlSeconds`), AUTH_SESSION_NAMESPACE / _COOKIE_NAME / _ACCOUNT_ID_KEY (→ `sessionNamespace` /
 * `sessionCookieName` / `sessionAccountIdKey`).
 */
return [
    // the auth token type (request header) that means "a JWT"; null = not set
    'tokenTypeJwt' => null,
    // algorithm every JWT is signed and verified with (HS256, RS256, …), the pair of the secret JWT_HASH_KEY
    'jwtHashMethod' => null,
    // hash_hmac algorithm of stored passwords (sha256, …), the pair of the secret AUTH_PASSWORD_HASH_KEY
    'passwordHashMethod' => null,
    // validity of refresh / access tokens in seconds; null = JWTPayload's default
    'refreshTokenTtlSeconds' => null,
    'refreshTokenShortTtlSeconds' => null,
    'loginTokenTtlSeconds' => null,
    'loginTokenShortTtlSeconds' => null,
    // Redis session login (AuthRedis)
    'sessionNamespace' => null,
    'sessionCookieName' => null,
    'sessionAccountIdKey' => null,
];
