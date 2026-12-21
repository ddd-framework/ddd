<?php

declare(strict_types=1);

/**
 * Framework DEFAULT settings of authentication ({@see DDD\Infrastructure\Services\AuthService},
 * {@see DDD\Infrastructure\Libs\AuthRedis}, {@see DDD\Infrastructure\Libs\JWTPayload}). Read per key with
 * `Config::getSetting()`: an application sets a key in its own `config/app/Common/Auth.php` (or a stage file under
 * `config/app/@stages/<APP_STAGE>/`); a key it leaves out keeps this default.
 *
 * NO SECRETS HERE: the keys (`APP_SECURITY_JWT_SIGNING_KEY`, `APP_SECURITY_PASSWORD_HASH_KEY`,
 * `APP_SECURITY_ENCRYPTION_SCOPE_HASH_SALT`, `APP_SECURITY_ENCRYPTION_FINGERPRINT_KEY`) come from the environment only, filled from the secret manager.
 */
return [
    // the auth token type (request header) that means "a JWT"; null = not set
    'tokenTypeJwt' => null,
    // algorithm every JWT is signed and verified with (HS256, RS256, …), the pair of the secret APP_SECURITY_JWT_SIGNING_KEY
    'jwtHashMethod' => null,
    // hash_hmac algorithm of stored passwords (sha256, …), the pair of the secret APP_SECURITY_PASSWORD_HASH_KEY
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
