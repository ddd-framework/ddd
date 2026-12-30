<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Libs;

use Composer\InstalledVersions;
use DDD\Domain\Common\Services\AccountsService;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Libs\JWTPayload;
use DDD\Infrastructure\Services\AuthService;
use DomainException;
use PHPUnit\Framework\TestCase;

/**
 * firebase/php-jwt 7 refuses keys below the minimum of their algorithm. A plain token then ends in a configuration error
 * that names the variable and the length, never in "invalid token" (which would log every account out silently);
 * firebase/php-jwt 6 takes such a key as before.
 */
class JWTPayloadKeyLengthTest extends TestCase
{
    protected const string SIGNING_KEY_ENV_NAME = 'APP_SECURITY_JWT_SIGNING_KEY';

    protected mixed $signingKeyBefore = null;

    protected function setUp(): void
    {
        $this->signingKeyBefore = $_ENV[self::SIGNING_KEY_ENV_NAME] ?? null;
    }

    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
        unset($_ENV[self::SIGNING_KEY_ENV_NAME]);
        if ($this->signingKeyBefore !== null) {
            $_ENV[self::SIGNING_KEY_ENV_NAME] = $this->signingKeyBefore;
        }
    }

    protected function isKeyLengthEnforced(): bool
    {
        return version_compare((string)InstalledVersions::getVersion('firebase/php-jwt'), '7.0.0', '>=');
    }

    protected function useSigningKey(string $signingKey, string $hashMethod): void
    {
        $_ENV[self::SIGNING_KEY_ENV_NAME] = $signingKey;
        Config::overrideSettingForTest(JWTPayload::CONFIG_PATH_HASH_METHOD, $hashMethod);
    }

    /** A valid token signed without the library, which signs none with a short key */
    protected function buildHmacJwt(array $parameters, string $signingKey, string $hashMethod): string
    {
        $encode = static fn (string $part): string => rtrim(strtr(base64_encode($part), '+/', '-_'), '=');
        $signedPart = $encode((string)json_encode(['typ' => 'JWT', 'alg' => $hashMethod])) . '.' . $encode((string)json_encode($parameters));
        return $signedPart . '.' . $encode(hash_hmac(str_replace('HS', 'sha', $hashMethod), $signedPart, $signingKey, true));
    }

    protected function assertRefusedAsTooShort(callable $call, string $signingKey, string $requiredLength): void
    {
        try {
            $call();
        } catch (InternalErrorException $internalErrorException) {
            $this->assertStringContainsString(self::SIGNING_KEY_ENV_NAME, $internalErrorException->getMessage());
            $this->assertStringContainsString($requiredLength, $internalErrorException->getMessage());
            $this->assertStringNotContainsString($signingKey, $internalErrorException->getMessage());
            return;
        }
        $this->fail('A too short signing key is a configuration error');
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function provideHmacMethods(): array
    {
        return ['HS256' => ['HS256', 32], 'HS384' => ['HS384', 48], 'HS512' => ['HS512', 64]];
    }

    /** @dataProvider provideHmacMethods */
    public function testAnHmacKeyOfTheMinimumLengthSignsAndReads(string $hashMethod, int $minimumBytes): void
    {
        $this->useSigningKey(str_repeat('k', $minimumBytes), $hashMethod);

        $jwt = JWTPayload::createJWTFromParameters(['accountId' => 42], 60);

        $this->assertSame(['accountId' => 42], JWTPayload::getParametersFromJWT($jwt));
    }

    /** @dataProvider provideHmacMethods */
    public function testAShorterHmacKeyIsAConfigurationErrorOnlyWhereTheLibraryRefusesIt(string $hashMethod, int $minimumBytes): void
    {
        $signingKey = str_repeat('k', $minimumBytes - 1);
        $this->useSigningKey($signingKey, $hashMethod);
        $jwt = $this->buildHmacJwt(['accountId' => 42, 'expiresAt' => time() + 60], $signingKey, $hashMethod);
        if (!$this->isKeyLengthEnforced()) {
            $this->assertSame(['accountId' => 42], JWTPayload::getParametersFromJWT($jwt));
            $this->assertIsString(JWTPayload::createJWTFromParameters(['accountId' => 42], 60));
            return;
        }

        $authService = new AuthService($this->createMock(AccountsService::class));
        $requiredLength = "at least {$minimumBytes} bytes";
        $this->assertRefusedAsTooShort(static fn () => JWTPayload::createJWTFromParameters(['accountId' => 42], 60), $signingKey, $requiredLength);
        $this->assertRefusedAsTooShort(static fn () => JWTPayload::getParametersFromJWT($jwt), $signingKey, $requiredLength);
        $this->assertRefusedAsTooShort(static fn () => $authService->validateJwt($jwt), $signingKey, $requiredLength);
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: string}> */
    public static function provideShortAsymmetricKeys(): array
    {
        return [
            'RS256' => ['RS256', ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 1024], '2048 bits'],
            'ES384' => ['ES384', ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'], '384 bits'],
        ];
    }

    /** @dataProvider provideShortAsymmetricKeys */
    public function testAShortAsymmetricKeyNamesItsRequiredBits(string $hashMethod, array $keyOptions, string $requiredLength): void
    {
        if (!$this->isKeyLengthEnforced()) {
            $this->markTestSkipped('firebase/php-jwt 6 has no minimum');
        }
        openssl_pkey_export(openssl_pkey_new($keyOptions), $privateKey);
        $this->useSigningKey($privateKey, $hashMethod);

        $this->assertRefusedAsTooShort(static fn () => JWTPayload::createJWTFromParameters(['accountId' => 42], 60), $privateKey, $requiredLength);
    }

    public function testAnotherFailureOfTheLibraryIsNoConfigurationError(): void
    {
        $this->useSigningKey(str_repeat('k', 32), 'HS256');

        JWTPayload::throwIfSigningKeyRefusedAsTooShort(new DomainException('Syntax error, malformed JSON'));
        $this->assertFalse(JWTPayload::getParametersFromJWT('no.jwt.atall'));
    }
}
