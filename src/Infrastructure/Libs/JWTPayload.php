<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Libs;

use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Throwable;

/**
 * This class encodes in JWT parameters and decodes them. It attaches an expiration timestamp that keeps the jwt valid for a slice of time,
 * e.g. during a 2 month period, e.g. january and february
 *
 * KEYS: every JWT is signed and verified with ONE pair, `JWT_HASH_KEY` / `JWT_HASH_METHOD`
 * ({@see self::getHashKey()}, {@see self::getHashMethod()}) — here and in
 * {@see \DDD\Infrastructure\Services\AuthService::validateJwt()}. The former verify pair `AUTH_JWT_HASH_KEY` /
 * `AUTH_JWT_HASH_METHOD` is read only as a deprecated fallback while `JWT_HASH_*` is empty; it goes in the next minor.
 *
 * Every JWT minted here is signed with the same key, so a token's PURPOSE has to be stated in a claim: a login token
 * carries `tokenType: access` ({@see \DDD\Infrastructure\Services\AuthService::TOKEN_TYPE_ACCESS}) and the bearer
 * authenticators accept nothing else. Never add that claim to a purpose token (image URL, deep link).
 *
 * PURPOSE TOKENS (signed links: content URLs, download links, one-off actions): pass a `$purpose` (e.g.
 * `clouddrive.content`, {@see self::PURPOSE_PATTERN}). Such a token carries the claim `jwtPurpose`
 * ({@see self::PURPOSE_CLAIM}) and is always signed HS256 with a key derived from the base key —
 * `hash_hmac('sha256', 'ddd-jwt-purpose:' . $purpose, getHashKey(), true)` — whatever `JWT_HASH_METHOD` is. The base
 * key is only HMAC input there, so a PEM key of an asymmetric `JWT_HASH_METHOD` works as well. A token of one purpose
 * never verifies for another purpose, nor as a plain token: a read without a purpose refuses every token that carries
 * `jwtPurpose` (a link token never passes as a login or impersonation token).
 */
class JWTPayload
{
    /** @var string The signing / verification key */
    public const string ENV_HASH_KEY = 'JWT_HASH_KEY';

    /** @var string The signing / verification algorithm, e.g. HS256 */
    public const string ENV_HASH_METHOD = 'JWT_HASH_METHOD';

    /** @deprecated The former verification key; read only while JWT_HASH_KEY is empty, removed in the next minor */
    public const string ENV_LEGACY_HASH_KEY = 'AUTH_JWT_HASH_KEY';

    /** @deprecated The former verification algorithm; read only while JWT_HASH_METHOD is empty, removed in the next minor */
    public const string ENV_LEGACY_HASH_METHOD = 'AUTH_JWT_HASH_METHOD';

    /** @var string The claim naming the purpose of a purpose token (not `purpose`: plain tokens use that as a parameter) */
    public const string PURPOSE_CLAIM = 'jwtPurpose';

    /** @var string The algorithm of every purpose token, independent of JWT_HASH_METHOD */
    public const string PURPOSE_HASH_METHOD = 'HS256';

    /** @var string Prefix of the HMAC input that derives a purpose's signing key from the base key */
    public const string PURPOSE_KEY_CONTEXT = 'ddd-jwt-purpose:';

    /** @var string A purpose name: lower case words separated by `.`, `_` or `-`, at most {@see self::PURPOSE_MAX_LENGTH} characters */
    public const string PURPOSE_PATTERN = '/^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*$/';

    public const int PURPOSE_MAX_LENGTH = 64;

    /** @var int A base key shorter than this refuses purpose tokens (plain tokens are unchanged) */
    public const int PURPOSE_MIN_BASE_KEY_LENGTH = 16;

    /** @var int A longer string is refused unread on the purpose path */
    public const int PURPOSE_MAX_JWT_LENGTH = 4096;

    /** @var bool Whether this process already reported the legacy fallback */
    protected static bool $legacyFallbackReported = false;

    /**
     * Days the url is available
     * @var int
     */
    public const int LIFTETIME_IN_MONTHS = 2;

    public static function getPeriodEndTimestamp(
        DateTime $currentDate,
        int $periodInMonths = self::LIFTETIME_IN_MONTHS
    ): DateTime {
        $endOfMonth = (clone $currentDate)->modify('last day of this month')->setTime(23, 59, 59);
        $monthDifference = ((int)$endOfMonth->format('Y') - (int)$currentDate->format('Y')) * 12
            + ((int)$endOfMonth->format('n') - (int)$currentDate->format('n'));

        while ($monthDifference < $periodInMonths) {
            $endOfMonth->modify('+1 month')->modify('last day of this month');
            $monthDifference = ((int)$endOfMonth->format('Y') - (int)$currentDate->format('Y')) * 12
                + ((int)$endOfMonth->format('n') - (int)$currentDate->format('n'));
        }

        return $endOfMonth;
    }

    /**
     * Encodes an array of associative parameters into a JWT.
     *
     * Expiry precedence: an explicit `$expiresAt` (a fixed boundary — e.g. the end of the current hour — which makes
     * the token byte-stable for every call inside that window, so a URL carrying it stays cacheable) wins; else
     * `$validityInSeconds` from now; else the default period end ({@see getPeriodEndTimestamp()}).
     *
     * With a `$purpose` the token is a purpose token (see the class comment): it carries `jwtPurpose`, is signed HS256
     * with the purpose's derived key and is read only by {@see getParametersFromJWT()} with the same purpose.
     *
     * @param array $parameters
     * @param int|null $validityInSeconds
     * @param DateTime|null $expiresAt An explicit expiry timestamp; takes precedence over `$validityInSeconds`.
     * @param string|null $purpose The purpose of a purpose token; null = a plain token signed with JWT_HASH_KEY / JWT_HASH_METHOD
     * @return string
     * @throws InternalErrorException With a purpose: an invalid purpose name or a base key below 16 characters.
     *     Always: a `jwtPurpose` parameter (the claim is set only through `$purpose`).
     */
    public static function createJWTFromParameters(
        array $parameters,
        ?int $validityInSeconds = null,
        ?DateTime $expiresAt = null,
        ?string $purpose = null
    ): string {
        if (array_key_exists(self::PURPOSE_CLAIM, $parameters)) {
            throw new InternalErrorException(sprintf('The JWT parameter %s is reserved: pass the purpose as $purpose.', self::PURPOSE_CLAIM));
        }
        if ($expiresAt !== null) {
            $expirationDate = $expiresAt;
        } elseif ($validityInSeconds) {
            $date = new DateTime();
            $date->modify("+$validityInSeconds seconds");
            $expirationDate = $date;
        } else {
            $expirationDate = self::getPeriodEndTimestamp(new DateTime());
        }
        $parameters['expiresAt'] = $expirationDate->getTimestamp();
        if ($purpose !== null) {
            $signingKey = static::getPurposeSigningKey($purpose);
            $parameters[self::PURPOSE_CLAIM] = $purpose;
            return JWT::encode($parameters, $signingKey, self::PURPOSE_HASH_METHOD);
        }
        return JWT::encode($parameters, self::getHashKey(), self::getHashMethod());
    }

    /**
     * The key every JWT is signed and verified with: `JWT_HASH_KEY`; while that is empty, the deprecated
     * `AUTH_JWT_HASH_KEY`.
     *
     * @return string
     */
    public static function getHashKey(): string
    {
        return self::getEnvWithLegacyFallback(self::ENV_HASH_KEY, self::ENV_LEGACY_HASH_KEY);
    }

    /**
     * The algorithm every JWT is signed and verified with: `JWT_HASH_METHOD`; while that is empty, the deprecated
     * `AUTH_JWT_HASH_METHOD`.
     *
     * @return string
     */
    public static function getHashMethod(): string
    {
        return self::getEnvWithLegacyFallback(self::ENV_HASH_METHOD, self::ENV_LEGACY_HASH_METHOD);
    }

    /**
     * The value of $envName, or — while it is empty — of the deprecated $legacyEnvName, reporting the fallback once
     * per process. Cast to string: Config::getEnv() turns an all-digit value into an int.
     *
     * @param string $envName The current env variable
     * @param string $legacyEnvName The deprecated env variable
     * @return string
     */
    protected static function getEnvWithLegacyFallback(string $envName, string $legacyEnvName): string
    {
        $value = Config::getEnv($envName);
        if ($value !== null && $value !== '' && $value !== false) {
            return (string)$value;
        }
        $legacyValue = Config::getEnv($legacyEnvName);
        if ($legacyValue === null || $legacyValue === '' || $legacyValue === false) {
            return '';
        }
        if (!static::$legacyFallbackReported) {
            static::$legacyFallbackReported = true;
            trigger_deprecation(
                'mgamadeus/ddd',
                '2.70.11',
                'JWTs are signed and verified with %s / %s; %s is empty, so the deprecated %s is used. Set %s (same value) and remove %s / %s — the fallback goes in the next minor.',
                self::ENV_HASH_KEY,
                self::ENV_HASH_METHOD,
                $envName,
                $legacyEnvName,
                $envName,
                self::ENV_LEGACY_HASH_KEY,
                self::ENV_LEGACY_HASH_METHOD
            );
        }
        return (string)$legacyValue;
    }

    /**
     * Decodes JWT into associative parameters, if JWT is valid and if JWT expiration parameter is in the future.
     *
     * Without a purpose: a plain token (JWT_HASH_KEY / JWT_HASH_METHOD); a token that carries `jwtPurpose` is refused.
     * With a purpose: a purpose token of exactly that purpose ({@see getParametersFromJWTIgnoringExpiry()}), unexpired;
     * the parameters come without `expiresAt` and `jwtPurpose`.
     *
     * @param string $jwt
     * @param string|null $purpose The purpose the token must carry; null = a plain token
     * @return array|bool The parameters, false for an invalid or expired token
     * @throws InternalErrorException With a purpose: an invalid purpose name or a base key below 16 characters
     */
    public static function getParametersFromJWT(string $jwt, ?string $purpose = null): array|bool
    {
        if ($purpose !== null) {
            $parameters = static::getParametersFromJWTIgnoringExpiry($jwt, $purpose);
            if ($parameters === false || $parameters['expiresAt'] < time()) {
                return false;
            }
            unset($parameters['expiresAt']);
            return $parameters;
        }
        try {
            $decoded = JWT::decode(
                $jwt,
                new Key(self::getHashKey(), self::getHashMethod())
            );
        } catch (Throwable) {
            return false;
        }
        if (property_exists($decoded, self::PURPOSE_CLAIM)) {
            return false;
        }
        $expiresAt = $decoded->expiresAt ?? null;
        if (!$expiresAt || $expiresAt < time()) {
            return false;
        }
        unset($decoded->expiresAt);
        return (array)$decoded;
    }

    /**
     * The parameters of a purpose token with a valid signature, expired or not, so a caller can tell an expired link
     * (`expiresAt` in the past) from a forged one (false). The parameters keep `expiresAt` (int, unix seconds) and come
     * without `jwtPurpose`. False — never an exception — for a malformed, oversized
     * ({@see self::PURPOSE_MAX_JWT_LENGTH}), altered or foreign token, another algorithm than HS256 (`none`
     * included), another purpose, and a token without an integer `expiresAt`.
     *
     * @param string $jwt
     * @param string $purpose The purpose the token must carry
     * @return array|false
     * @throws InternalErrorException An invalid purpose name or a base key below 16 characters (configuration, not the token)
     */
    public static function getParametersFromJWTIgnoringExpiry(string $jwt, string $purpose): array|false
    {
        $signingKey = static::getPurposeSigningKey($purpose);
        if ($jwt === '' || strlen($jwt) > self::PURPOSE_MAX_JWT_LENGTH) {
            return false;
        }
        try {
            $decoded = JWT::decode($jwt, new Key($signingKey, self::PURPOSE_HASH_METHOD));
        } catch (ExpiredException|BeforeValidException $timeClaimException) {
            // thrown only after the signature was verified: a registered time claim the caller put into the
            // parameters (exp, nbf, iat) does not decide here; expiresAt does
            $decoded = $timeClaimException->getPayload();
        } catch (Throwable) {
            return false;
        }
        if (($decoded->{self::PURPOSE_CLAIM} ?? null) !== $purpose || !is_int($decoded->expiresAt ?? null)) {
            return false;
        }
        unset($decoded->{self::PURPOSE_CLAIM});
        return (array)$decoded;
    }

    /**
     * The signing key of a purpose: HMAC-SHA256 of `ddd-jwt-purpose:<purpose>` keyed with the base key
     * ({@see getHashKey()}). The base key must be SECRET: a private key or an HMAC secret works as HMAC key; a public
     * key or a certificate is refused (anyone holding it could forge purpose tokens).
     *
     * @param string $purpose
     * @return string 32 raw bytes
     * @throws InternalErrorException An invalid purpose name, a base key below 16 characters or a public key
     */
    protected static function getPurposeSigningKey(string $purpose): string
    {
        if (strlen($purpose) > self::PURPOSE_MAX_LENGTH || preg_match(self::PURPOSE_PATTERN, $purpose) !== 1) {
            throw new InternalErrorException(sprintf('Invalid JWT purpose "%s": lower case words separated by ".", "_" or "-", at most %d characters.', $purpose, self::PURPOSE_MAX_LENGTH));
        }
        $baseKey = self::getHashKey();
        if (strlen($baseKey) < self::PURPOSE_MIN_BASE_KEY_LENGTH) {
            throw new InternalErrorException(sprintf('Purpose JWTs derive their keys from %s: set it (at least %d characters).', self::ENV_HASH_KEY, self::PURPOSE_MIN_BASE_KEY_LENGTH));
        }
        if (str_contains($baseKey, 'PUBLIC KEY-----') || str_contains($baseKey, 'BEGIN CERTIFICATE')) {
            throw new InternalErrorException(sprintf('Purpose JWTs derive their keys from %s, which holds a public key: anyone could forge them. Set a secret (an HMAC secret or the private key).', self::ENV_HASH_KEY));
        }
        return hash_hmac('sha256', self::PURPOSE_KEY_CONTEXT . $purpose, $baseKey, true);
    }
}
