<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Libs;

use DDD\Infrastructure\Exceptions\InternalErrorException;

use function openssl_digest;

class Encrypt
{
    /** @var string The cipher of {@see self::encrypt()}: unauthenticated, kept for cookies, scope holders and old values */
    public const string METHOD = 'AES-256-CBC';

    /** @var string The cipher of {@see self::encryptAuthenticated()} */
    public const string AUTHENTICATED_METHOD = 'aes-256-gcm';

    /**
     * @var string Prefix of a value written by {@see self::encryptAuthenticated()}. A value of {@see self::encrypt()}
     * is plain base64, which never holds a colon, so {@see self::decrypt()} tells the two apart by this prefix.
     */
    public const string AUTHENTICATED_VALUE_PREFIX = 'ddd-gcm1:';

    /** @var int Bytes of the random nonce of an authenticated value */
    public const int AUTHENTICATED_NONCE_BYTES = 12;

    /** @var int Bytes of the authentication tag of an authenticated value */
    public const int AUTHENTICATED_TAG_BYTES = 16;

    /** @var string HKDF info of the key of an authenticated value (the key is derived from the password, never the password) */
    public const string AUTHENTICATED_KEY_DERIVATION_INFO = 'ddd-encrypt-aes-256-gcm';

    /** @var string What a fingerprint context looks like: lower case words separated by `.`, `_` or `-`, at most 64 characters */
    public const string FINGERPRINT_CONTEXT_PATTERN = '/^(?=.{1,64}$)[a-z0-9]+(?:[._-][a-z0-9]+)*$/';

    /** @var int The shortest hash salt {@see self::calculateKeyedFingerprint()} accepts */
    public const int MIN_FINGERPRINT_SALT_LENGTH = 16;

    /** @var string Current password used for encrpytion */
    public static ?string $password = null;

    /**
     * @var string Prefix of the per-scope environment variable a headless process authenticates with:
     * `APP_SECURITY_ENCRYPTION_SCOPE_<SCOPE>_PASSWORD`
     */
    public const string ENVIRONMENT_SCOPE_PASSWORD_PREFIX = 'APP_SECURITY_ENCRYPTION_SCOPE_';

    /** @var string Suffix of the per-scope environment variable (after the scope name) */
    public const string ENVIRONMENT_SCOPE_PASSWORD_SUFFIX = '_PASSWORD';

    /** @var string The salt of {@see self::hashWithSalt()} (a secret) */
    public const string ENVIRONMENT_HASH_SALT = 'APP_SECURITY_ENCRYPTION_SCOPE_HASH_SALT';

    /**
     * The password a HEADLESS process uses to unlock ONE encryption scope.
     *
     * The scope machinery is built around a human: an admin types a password, the browser keeps it in the
     * `encryptionPassword` cookie, and a Messenger job carries it along because a human started that job. A
     * webhook or a polling worker has none of those — no cookie, no session, nobody to ask — so its password
     * comes from the environment instead.
     *
     * This is NOT a new credential model. {@see \DDD\Domain\Common\Entities\Encryption\EncryptionScopePassword}
     * already stores the same scope key once per holder, found by the hash of that holder's password; a service
     * simply becomes one more holder. Nothing about the encryption itself changes.
     *
     * DELIBERATELY PER SCOPE, never one global variable: `AI.CHANNELS.CREDENTIALS` resolves to
     * `APP_SECURITY_ENCRYPTION_SCOPE_AI_CHANNELS_CREDENTIALS_PASSWORD`, so a leak of that value leaves every other scope
     * (contractor data, invoices, contracts) shut.
     *
     * @param string $scopeName One of the {@see \DDD\Domain\Common\Entities\Encryption\EncryptionScope} SCOPE_* values.
     * @return string|null The configured password, or null when this scope has no headless holder.
     */
    public static function getEnvironmentPasswordForScope(string $scopeName): ?string
    {
        $environmentKey = self::ENVIRONMENT_SCOPE_PASSWORD_PREFIX
            . strtoupper(str_replace(['.', '-'], '_', $scopeName))
            . self::ENVIRONMENT_SCOPE_PASSWORD_SUFFIX;
        $environmentPassword = Config::getEnv($environmentKey);

        return is_string($environmentPassword) && $environmentPassword !== '' ? $environmentPassword : null;
    }

    /**
     * Hashes data with the salt of the environment (`APP_SECURITY_ENCRYPTION_SCOPE_HASH_SALT`, a secret)
     * @param string $data
     * @return string
     */
    public static function hashWithSalt(string $data): string
    {
        $salt = Config::getEnv(self::ENVIRONMENT_HASH_SALT);
        return hash('sha256', $salt . $data);
    }

    /**
     * A keyed fingerprint of a value: HMAC-SHA256 over the context and the value with the hash salt of the environment
     * (`APP_SECURITY_ENCRYPTION_SCOPE_HASH_SALT`), as 64 hex characters. Equal values of one context give equal
     * fingerprints, so an encrypted column can be looked up or kept unique through a fingerprint column beside it,
     * while nobody without the salt can test a guess against it. The context (e.g. `ads.refresh-token`) keeps the
     * fingerprints of different fields apart: the same value in two contexts never gives the same fingerprint.
     *
     * @param string $context What the value is, lower case words separated by `.`, `_` or `-`
     * @param string $data
     * @return string
     * @throws InternalErrorException When the salt is missing, shorter than {@see self::MIN_FINGERPRINT_SALT_LENGTH}
     *                                or all digits, or the context is not a valid name
     */
    public static function calculateKeyedFingerprint(string $context, string $data): string
    {
        if (!preg_match(self::FINGERPRINT_CONTEXT_PATTERN, $context)) {
            throw new InternalErrorException('Invalid fingerprint context: ' . $context);
        }
        // Config::getEnv() turns a numeric value into a number (a long one loses digits): such a salt is refused, never
        // used changed
        $salt = Config::getEnv(self::ENVIRONMENT_HASH_SALT);
        if (!is_string($salt) || strlen($salt) < self::MIN_FINGERPRINT_SALT_LENGTH) {
            throw new InternalErrorException('A keyed fingerprint needs a hash salt of at least 16 characters, not only digits, in the environment');
        }
        return hash_hmac('sha256', $context . "\0" . $data, $salt);
    }

    /**
     * Encrypts data with AES-256-GCM: a tampered or wrongly keyed value fails {@see self::decrypt()} instead of
     * reading as garbage. The key is derived from the password with HKDF-SHA256; the value is
     * {@see self::AUTHENTICATED_VALUE_PREFIX} + base64(nonce, tag, ciphertext). Releases before this method cannot
     * read such a value.
     *
     * @param string $data
     * @param string $password
     * @return string
     * @throws InternalErrorException When the cipher is not available
     */
    public static function encryptAuthenticated(string $data, string $password): string
    {
        $key = self::deriveAuthenticatedKey($password);
        $nonce = random_bytes(self::AUTHENTICATED_NONCE_BYTES);
        $tag = '';
        $encrypted = openssl_encrypt(
            $data,
            self::AUTHENTICATED_METHOD,
            $key,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            '',
            self::AUTHENTICATED_TAG_BYTES
        );
        if ($encrypted === false) {
            throw new InternalErrorException('Authenticated encryption failed');
        }
        return self::AUTHENTICATED_VALUE_PREFIX . base64_encode($nonce . $tag . $encrypted);
    }

    /**
     * Whether an encrypted value was written by {@see self::encryptAuthenticated()}
     * @param string $encryptedData
     * @return bool
     */
    public static function isAuthenticatedValue(string $encryptedData): bool
    {
        return str_starts_with($encryptedData, self::AUTHENTICATED_VALUE_PREFIX);
    }

    /**
     * Decrypts a value of {@see self::encryptAuthenticated()}
     * @param string $encryptedData
     * @param string $password
     * @return string|false false when the value is malformed, altered or encrypted with another password
     */
    public static function decryptAuthenticated(string $encryptedData, string $password): string|false
    {
        if (!self::isAuthenticatedValue($encryptedData)) {
            return false;
        }
        $payload = base64_decode(substr($encryptedData, strlen(self::AUTHENTICATED_VALUE_PREFIX)), true);
        if ($payload === false || strlen($payload) < self::AUTHENTICATED_NONCE_BYTES + self::AUTHENTICATED_TAG_BYTES) {
            return false;
        }
        $nonce = substr($payload, 0, self::AUTHENTICATED_NONCE_BYTES);
        $tag = substr($payload, self::AUTHENTICATED_NONCE_BYTES, self::AUTHENTICATED_TAG_BYTES);
        $encrypted = substr($payload, self::AUTHENTICATED_NONCE_BYTES + self::AUTHENTICATED_TAG_BYTES);
        return openssl_decrypt(
            $encrypted,
            self::AUTHENTICATED_METHOD,
            self::deriveAuthenticatedKey($password),
            OPENSSL_RAW_DATA,
            $nonce,
            $tag
        );
    }

    /**
     * The AES-256 key of an authenticated value, derived from the password
     * @param string $password
     * @return string 32 raw bytes
     */
    protected static function deriveAuthenticatedKey(string $password): string
    {
        return hash_hkdf('sha256', $password, 32, self::AUTHENTICATED_KEY_DERIVATION_INFO);
    }

    /**
     * Encrypts data with password, if no password is given, tries to use static $currentPassword
     * @param string $data
     * @param string|null $password
     * @return string|bool
     */
    public static function encrypt(string $data, ?string $password = null): string|bool
    {
        if (!$password && self::$password) {
            $password = self::$password;
        } elseif (!$password) {
            return false;
        }
        $key = openssl_digest($password, 'SHA256', true);
        $ivLength = openssl_cipher_iv_length(self::METHOD);
        $iv = openssl_random_pseudo_bytes($ivLength);

        $encrypted = openssl_encrypt($data, self::METHOD, $key, OPENSSL_RAW_DATA, $iv);
        return base64_encode($iv . $encrypted);
    }

    /**
     * Decrypts data with password, if no password is given, tries to use static $currentPassword. Reads both formats:
     * a value of {@see self::encryptAuthenticated()} (by its prefix) and a value of {@see self::encrypt()}.
     * @param string $encryptedData
     * @param string|null $password
     * @return string|bool false when it cannot be decrypted (an authenticated value also when it was altered)
     */
    public static function decrypt(string $encryptedData, ?string $password = null): string|bool
    {
        if (!$password && self::$password) {
            $password = self::$password;
        } elseif (!$password) {
            return false;
        }
        if (self::isAuthenticatedValue($encryptedData)) {
            return self::decryptAuthenticated($encryptedData, $password);
        }
        $ivLength = openssl_cipher_iv_length(self::METHOD);
        $dataWithIv = base64_decode($encryptedData);
        $iv = substr($dataWithIv, 0, $ivLength);
        $encrypted = substr($dataWithIv, $ivLength);

        $key = openssl_digest($password, 'SHA256', true);
        return openssl_decrypt($encrypted, self::METHOD, $key, OPENSSL_RAW_DATA, $iv);
    }
}
