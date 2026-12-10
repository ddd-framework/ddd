<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Libs;

use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Libs\JWTPayload;
use Firebase\JWT\JWT;
use PHPUnit\Framework\TestCase;

/**
 * One key pair signs and verifies every JWT: the secret APP_SECURITY_JWT_SIGNING_KEY and the algorithm
 * Common.Auth.jwtHashMethod (a setting, never read from the environment). Former names are never read.
 */
class JWTPayloadKeyTest extends TestCase
{
    protected const array ENV_NAMES = ['APP_SECURITY_JWT_SIGNING_KEY', 'JWT_HASH_KEY', 'JWT_HASH_METHOD'];

    protected array $environmentBefore = [];

    protected function setUp(): void
    {
        foreach (self::ENV_NAMES as $environmentName) {
            $this->environmentBefore[$environmentName] = $_ENV[$environmentName] ?? null;
            unset($_ENV[$environmentName]);
        }
    }

    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
        foreach ($this->environmentBefore as $environmentName => $value) {
            if ($value === null) {
                unset($_ENV[$environmentName]);
            } else {
                $_ENV[$environmentName] = $value;
            }
        }
    }

    public function testATokenRoundTripsWithTheSigningKeyAndTheMethodSetting(): void
    {
        $_ENV['APP_SECURITY_JWT_SIGNING_KEY'] = 'the-one-key';
        Config::overrideSettingForTest(JWTPayload::CONFIG_PATH_HASH_METHOD, 'HS256');

        $jwt = JWTPayload::createJWTFromParameters(['accountId' => 42], 60);

        $this->assertSame(42, JWTPayload::getParametersFromJWT($jwt)['accountId']);
    }

    public function testATokenSignedWithAnotherKeyIsRejected(): void
    {
        $_ENV['APP_SECURITY_JWT_SIGNING_KEY'] = 'the-one-key';
        Config::overrideSettingForTest(JWTPayload::CONFIG_PATH_HASH_METHOD, 'HS256');
        $foreignJwt = JWT::encode(['accountId' => 42, 'expiresAt' => time() + 60], 'another-key', 'HS256');

        $this->assertFalse(JWTPayload::getParametersFromJWT($foreignJwt));
    }

    public function testTheFormerNamesAreNeverRead(): void
    {
        $_ENV['JWT_HASH_KEY'] = 'the-former-key';
        $_ENV['JWT_HASH_METHOD'] = 'HS256';

        $this->assertSame('', JWTPayload::getHashKey());
        $this->assertSame('', JWTPayload::getHashMethod());
    }

    public function testSigningWithoutAnAlgorithmNamesTheSetting(): void
    {
        $_ENV['APP_SECURITY_JWT_SIGNING_KEY'] = 'a-signing-key-of-enough-length';
        $_ENV['JWT_HASH_METHOD'] = 'HS256';

        $this->expectException(InternalErrorException::class);
        $this->expectExceptionMessage(JWTPayload::CONFIG_PATH_HASH_METHOD);
        JWTPayload::createJWTFromParameters(['accountId' => 42], 60);
    }

    public function testAnAllDigitKeyIsUsedAsAString(): void
    {
        // Config::getEnv() turns an all-digit value into an int; the key must still reach firebase/jwt as a string
        $_ENV['APP_SECURITY_JWT_SIGNING_KEY'] = '1234567890';
        Config::overrideSettingForTest(JWTPayload::CONFIG_PATH_HASH_METHOD, 'HS256');

        $jwt = JWTPayload::createJWTFromParameters(['accountId' => 1], 60);

        $this->assertSame(1, JWTPayload::getParametersFromJWT($jwt)['accountId']);
    }
}
