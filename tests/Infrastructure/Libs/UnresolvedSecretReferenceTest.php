<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Libs;

use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Libs\Encrypt;
use DDD\Infrastructure\Libs\JWTPayload;
use DDD\Infrastructure\ObjectStorage\ObjectStorageSettings;
use DDD\Symfony\Extended\EncryptedCookie;
use PHPUnit\Framework\TestCase;

/**
 * Key material that is still a secret-manager reference (`op://…`, a process that did not resolve it) never keys,
 * signs or encrypts anything: every reader of key material throws instead of using the public reference text.
 */
class UnresolvedSecretReferenceTest extends TestCase
{
    protected const string REFERENCE = 'op://Vault/env-webapp/APP_SECURITY_ENCRYPTION_FINGERPRINT_KEY';

    protected const array ENVIRONMENT_NAMES = [
        Encrypt::ENVIRONMENT_HASH_SALT,
        Encrypt::ENVIRONMENT_FINGERPRINT_KEY,
        JWTPayload::ENV_HASH_KEY,
        'APP_SECURITY_ENCRYPTION_SCOPE_TEST_SECRETS_PASSWORD',
        EncryptedCookie::ENV_COOKIE_PASSWORD,
        'PLATFORM_STORAGE_REFERENCETEST_SECRET_ACCESS_KEY',
        'APP_SECURITY_TEST_FLAG',
    ];

    /** @var array<string, string|null> */
    protected array $environmentBefore = [];

    protected function setUp(): void
    {
        foreach (static::ENVIRONMENT_NAMES as $environmentName) {
            $this->environmentBefore[$environmentName] = $_ENV[$environmentName] ?? null;
            unset($_ENV[$environmentName]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->environmentBefore as $environmentName => $value) {
            if ($value === null) {
                unset($_ENV[$environmentName]);
            } else {
                $_ENV[$environmentName] = $value;
            }
        }
    }

    public function testAReferenceIsRecognizedAndAnythingElseIsNot(): void
    {
        self::assertTrue(Config::isUnresolvedSecretReference(static::REFERENCE));
        self::assertTrue(Config::isUnresolvedSecretReference(' ' . static::REFERENCE));
        self::assertFalse(Config::isUnresolvedSecretReference('a-real-secret-op://-inside'));
        self::assertFalse(Config::isUnresolvedSecretReference(42));
        self::assertFalse(Config::isUnresolvedSecretReference(null));
    }

    public function testASecretReaderPassesARealValueAndThrowsForAReference(): void
    {
        $_ENV[Encrypt::ENVIRONMENT_HASH_SALT] = 'a-salt-of-sixteen-or-more';
        self::assertSame('a-salt-of-sixteen-or-more', Config::getSecretEnv(Encrypt::ENVIRONMENT_HASH_SALT));
        self::assertNull(Config::getSecretEnv('APP_SECURITY_NOT_SET_AT_ALL'));

        $_ENV[Encrypt::ENVIRONMENT_HASH_SALT] = static::REFERENCE;
        $this->expectException(InternalErrorException::class);
        $this->expectExceptionMessage(Encrypt::ENVIRONMENT_HASH_SALT . ' holds an unresolved secret reference');
        Config::getSecretEnv(Encrypt::ENVIRONMENT_HASH_SALT);
    }

    public function testAFingerprintKeyThatIsAReferenceThrows(): void
    {
        $_ENV[Encrypt::ENVIRONMENT_HASH_SALT] = 'a-salt-of-sixteen-or-more';
        $_ENV[Encrypt::ENVIRONMENT_FINGERPRINT_KEY] = static::REFERENCE;

        $this->expectException(InternalErrorException::class);
        Encrypt::calculateKeyedFingerprint('ads.refresh-token', 'token-1');
    }

    public function testAHashSaltThatIsAReferenceThrows(): void
    {
        $_ENV[Encrypt::ENVIRONMENT_HASH_SALT] = static::REFERENCE;

        $this->expectException(InternalErrorException::class);
        Encrypt::hashWithSalt('a holder password');
    }

    public function testAScopePasswordThatIsAReferenceThrows(): void
    {
        $_ENV['APP_SECURITY_ENCRYPTION_SCOPE_TEST_SECRETS_PASSWORD'] = static::REFERENCE;

        $this->expectException(InternalErrorException::class);
        Encrypt::getEnvironmentPasswordForScope('TEST.SECRETS');
    }

    public function testAJwtSigningKeyThatIsAReferenceThrows(): void
    {
        $_ENV[JWTPayload::ENV_HASH_KEY] = static::REFERENCE;

        $this->expectException(InternalErrorException::class);
        JWTPayload::getHashKey();
    }

    public function testAPlainJwtReadSurfacesAReferenceKeyInsteadOfReadingAsAnInvalidToken(): void
    {
        $_ENV[JWTPayload::ENV_HASH_KEY] = static::REFERENCE;

        $this->expectException(InternalErrorException::class);
        JWTPayload::getParametersFromJWT('a.b.c');
    }

    public function testACookiePasswordThatIsAReferenceThrows(): void
    {
        $_ENV[EncryptedCookie::ENV_COOKIE_PASSWORD] = static::REFERENCE;

        $this->expectException(InternalErrorException::class);
        EncryptedCookie::createEncryptedCookie('session', 'value');
    }

    public function testAStorageSecretKeyThatIsAReferenceThrows(): void
    {
        $_ENV[ObjectStorageSettings::getEnvName('referencetest', ObjectStorageSettings::SETTING_SECRET_KEY)] = static::REFERENCE;

        $this->expectException(InternalErrorException::class);
        ObjectStorageSettings::fromEnvironment('referencetest');
    }

    public function testASecretReaderKeepsTheTypesOfTheEnvironmentReader(): void
    {
        $_ENV['APP_SECURITY_TEST_FLAG'] = 'true';
        self::assertTrue(Config::getSecretEnv('APP_SECURITY_TEST_FLAG'));
        $_ENV['APP_SECURITY_TEST_FLAG'] = '1234';
        self::assertSame(1234, Config::getSecretEnv('APP_SECURITY_TEST_FLAG'));
    }
}
