<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Libs;

use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Libs\Encrypt;
use PHPUnit\Framework\TestCase;

/**
 * Authenticated values (AES-256-GCM, versioned prefix) beside the old CBC values, and the keyed fingerprint.
 */
class EncryptAuthenticatedTest extends TestCase
{
    protected ?string $saltBefore = null;

    protected ?string $fingerprintKeyBefore = null;

    protected function setUp(): void
    {
        $this->saltBefore = $_ENV[Encrypt::ENVIRONMENT_HASH_SALT] ?? null;
        $this->fingerprintKeyBefore = $_ENV[Encrypt::ENVIRONMENT_FINGERPRINT_KEY] ?? null;
        unset($_ENV[Encrypt::ENVIRONMENT_FINGERPRINT_KEY]);
    }

    protected function tearDown(): void
    {
        if ($this->saltBefore === null) {
            unset($_ENV[Encrypt::ENVIRONMENT_HASH_SALT]);
        } else {
            $_ENV[Encrypt::ENVIRONMENT_HASH_SALT] = $this->saltBefore;
        }
        if ($this->fingerprintKeyBefore === null) {
            unset($_ENV[Encrypt::ENVIRONMENT_FINGERPRINT_KEY]);
        } else {
            $_ENV[Encrypt::ENVIRONMENT_FINGERPRINT_KEY] = $this->fingerprintKeyBefore;
        }
    }

    public function testAnAuthenticatedValueRoundTripsAndCarriesItsPrefix(): void
    {
        $encryptedValue = Encrypt::encryptAuthenticated('refresh-token-1', 'scope-password');

        $this->assertStringStartsWith(Encrypt::AUTHENTICATED_VALUE_PREFIX, $encryptedValue);
        $this->assertTrue(Encrypt::isAuthenticatedValue($encryptedValue));
        $this->assertSame('refresh-token-1', Encrypt::decrypt($encryptedValue, 'scope-password'));
        $this->assertSame('refresh-token-1', Encrypt::decryptAuthenticated($encryptedValue, 'scope-password'));
    }

    public function testTheSameValueEncryptsDifferentlyEachTime(): void
    {
        $this->assertNotSame(
            Encrypt::encryptAuthenticated('value', 'scope-password'),
            Encrypt::encryptAuthenticated('value', 'scope-password')
        );
    }

    public function testAnEmptyValueRoundTrips(): void
    {
        $this->assertSame('', Encrypt::decrypt(Encrypt::encryptAuthenticated('', 'scope-password'), 'scope-password'));
    }

    public function testAnotherPasswordDoesNotDecryptAnAuthenticatedValue(): void
    {
        $encryptedValue = Encrypt::encryptAuthenticated('refresh-token-1', 'scope-password');

        $this->assertFalse(Encrypt::decrypt($encryptedValue, 'another-password'));
    }

    public function testAnAlteredAuthenticatedValueIsRefused(): void
    {
        $encryptedValue = Encrypt::encryptAuthenticated('refresh-token-1', 'scope-password');
        $payload = base64_decode(substr($encryptedValue, strlen(Encrypt::AUTHENTICATED_VALUE_PREFIX)));
        $lastByteIndex = strlen($payload) - 1;
        $payload[$lastByteIndex] = chr(ord($payload[$lastByteIndex]) ^ 1);
        $alteredValue = Encrypt::AUTHENTICATED_VALUE_PREFIX . base64_encode($payload);

        $this->assertFalse(Encrypt::decrypt($alteredValue, 'scope-password'));
    }

    public function testATruncatedOrMalformedAuthenticatedValueIsRefused(): void
    {
        $this->assertFalse(Encrypt::decrypt(Encrypt::AUTHENTICATED_VALUE_PREFIX . base64_encode('short'), 'scope-password'));
        $this->assertFalse(Encrypt::decrypt(Encrypt::AUTHENTICATED_VALUE_PREFIX . '***', 'scope-password'));
    }

    public function testAnOldCbcValueStaysReadable(): void
    {
        $cbcValue = Encrypt::encrypt('old-secret', 'scope-password');

        $this->assertFalse(Encrypt::isAuthenticatedValue($cbcValue));
        $this->assertSame('old-secret', Encrypt::decrypt($cbcValue, 'scope-password'));
        $this->assertFalse(Encrypt::decryptAuthenticated($cbcValue, 'scope-password'));
    }

    public function testAFingerprintIsStablePerContextAndDiffersAcrossContexts(): void
    {
        $_ENV[Encrypt::ENVIRONMENT_HASH_SALT] = 'a-salt-of-sixteen-or-more';

        $fingerprint = Encrypt::calculateKeyedFingerprint('ads.refresh-token', 'token-1');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $fingerprint);
        $this->assertSame($fingerprint, Encrypt::calculateKeyedFingerprint('ads.refresh-token', 'token-1'));
        $this->assertNotSame($fingerprint, Encrypt::calculateKeyedFingerprint('ads.refresh-token', 'token-2'));
        $this->assertNotSame($fingerprint, Encrypt::calculateKeyedFingerprint('mail.refresh-token', 'token-1'));
        $this->assertSame(
            hash_hmac('sha256', "ads.refresh-token\0token-1", 'a-salt-of-sixteen-or-more'),
            $fingerprint
        );
    }

    public function testAFingerprintDependsOnTheSalt(): void
    {
        $_ENV[Encrypt::ENVIRONMENT_HASH_SALT] = 'a-salt-of-sixteen-or-more';
        $fingerprint = Encrypt::calculateKeyedFingerprint('ads.refresh-token', 'token-1');
        $_ENV[Encrypt::ENVIRONMENT_HASH_SALT] = 'another-salt-of-sixteen';

        $this->assertNotSame($fingerprint, Encrypt::calculateKeyedFingerprint('ads.refresh-token', 'token-1'));
    }

    public function testAFingerprintWithoutASaltThrows(): void
    {
        unset($_ENV[Encrypt::ENVIRONMENT_HASH_SALT]);

        $this->expectException(InternalErrorException::class);
        Encrypt::calculateKeyedFingerprint('ads.refresh-token', 'token-1');
    }

    public function testAFingerprintWithAShortSaltThrows(): void
    {
        $_ENV[Encrypt::ENVIRONMENT_HASH_SALT] = 'short';

        $this->expectException(InternalErrorException::class);
        Encrypt::calculateKeyedFingerprint('ads.refresh-token', 'token-1');
    }

    public function testAFingerprintWithASaltOfDigitsOnlyThrows(): void
    {
        $_ENV[Encrypt::ENVIRONMENT_HASH_SALT] = '12345678901234567890123';

        $this->expectException(InternalErrorException::class);
        Encrypt::calculateKeyedFingerprint('ads.refresh-token', 'token-1');
    }

    public function testAFingerprintWithAnInvalidContextThrows(): void
    {
        $_ENV[Encrypt::ENVIRONMENT_HASH_SALT] = 'a-salt-of-sixteen-or-more';

        $this->expectException(InternalErrorException::class);
        Encrypt::calculateKeyedFingerprint("Ads Token\0", 'token-1');
    }

    public function testAFingerprintKeyReplacesAShortSalt(): void
    {
        $_ENV[Encrypt::ENVIRONMENT_HASH_SALT] = 'short';
        $_ENV[Encrypt::ENVIRONMENT_FINGERPRINT_KEY] = 'a-dedicated-fingerprint-key-of-32-or-more';

        $this->assertSame(
            hash_hmac('sha256', "ads.refresh-token\0token-1", 'a-dedicated-fingerprint-key-of-32-or-more'),
            Encrypt::calculateKeyedFingerprint('ads.refresh-token', 'token-1')
        );
    }

    public function testAFingerprintKeyWinsOverTheSalt(): void
    {
        $_ENV[Encrypt::ENVIRONMENT_HASH_SALT] = 'a-salt-of-sixteen-or-more';
        $fingerprintWithSalt = Encrypt::calculateKeyedFingerprint('ads.refresh-token', 'token-1');
        $_ENV[Encrypt::ENVIRONMENT_FINGERPRINT_KEY] = 'a-dedicated-fingerprint-key-of-32-or-more';

        $this->assertNotSame($fingerprintWithSalt, Encrypt::calculateKeyedFingerprint('ads.refresh-token', 'token-1'));
    }

    public function testAnAbsentFingerprintKeyUsesTheSalt(): void
    {
        $_ENV[Encrypt::ENVIRONMENT_HASH_SALT] = 'a-salt-of-sixteen-or-more';

        $this->assertSame(
            hash_hmac('sha256', "ads.refresh-token\0token-1", 'a-salt-of-sixteen-or-more'),
            Encrypt::calculateKeyedFingerprint('ads.refresh-token', 'token-1')
        );
    }

    /**
     * @dataProvider provideUnusableFingerprintKeys
     */
    public function testAPresentButUnusableFingerprintKeyThrowsInsteadOfFallingBack(string $fingerprintKey): void
    {
        $_ENV[Encrypt::ENVIRONMENT_HASH_SALT] = 'a-salt-of-sixteen-or-more';
        $_ENV[Encrypt::ENVIRONMENT_FINGERPRINT_KEY] = $fingerprintKey;

        $this->expectException(InternalErrorException::class);
        Encrypt::calculateKeyedFingerprint('ads.refresh-token', 'token-1');
    }

    public static function provideUnusableFingerprintKeys(): array
    {
        return [
            'empty' => [''],
            'blank' => [str_repeat(' ', 40)],
            'true' => ['true'],
            'false' => ['FALSE'],
            'exponent' => ['1e5'],
        ];
    }

    public function testAShortFingerprintKeyThrowsInsteadOfFallingBack(): void
    {
        $_ENV[Encrypt::ENVIRONMENT_HASH_SALT] = 'a-salt-of-sixteen-or-more';
        $_ENV[Encrypt::ENVIRONMENT_FINGERPRINT_KEY] = 'only-twenty-characters';

        $this->expectException(InternalErrorException::class);
        Encrypt::calculateKeyedFingerprint('ads.refresh-token', 'token-1');
    }

    public function testAFingerprintKeyOfDigitsOnlyThrows(): void
    {
        $_ENV[Encrypt::ENVIRONMENT_HASH_SALT] = 'a-salt-of-sixteen-or-more';
        $_ENV[Encrypt::ENVIRONMENT_FINGERPRINT_KEY] = '123456789012345678901234567890123456';

        $this->expectException(InternalErrorException::class);
        Encrypt::calculateKeyedFingerprint('ads.refresh-token', 'token-1');
    }
}
