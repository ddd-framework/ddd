<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Libs;

use DDD\Infrastructure\Libs\JWTPayload;
use Firebase\JWT\JWT;
use PHPUnit\Framework\TestCase;

/**
 * One key pair signs and verifies every JWT: JWT_HASH_KEY / JWT_HASH_METHOD. The former pair AUTH_JWT_HASH_KEY /
 * AUTH_JWT_HASH_METHOD is never read.
 */
class JWTPayloadKeyTest extends TestCase
{
    protected const array ENV_NAMES = ['JWT_HASH_KEY', 'JWT_HASH_METHOD', 'AUTH_JWT_HASH_KEY', 'AUTH_JWT_HASH_METHOD'];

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
        foreach ($this->environmentBefore as $environmentName => $value) {
            if ($value === null) {
                unset($_ENV[$environmentName]);
            } else {
                $_ENV[$environmentName] = $value;
            }
        }
    }

    /** @return string[] The deprecation messages raised while $callable ran */
    protected function deprecationsRaisedBy(callable $callable): array
    {
        $deprecations = [];
        set_error_handler(static function (int $type, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;
            return true;
        }, E_USER_DEPRECATED);
        try {
            $callable();
        } finally {
            restore_error_handler();
        }
        return $deprecations;
    }

    public function testATokenRoundTripsWithOnlyTheJwtHashPairSet(): void
    {
        $_ENV['JWT_HASH_KEY'] = 'the-one-key';
        $_ENV['JWT_HASH_METHOD'] = 'HS256';

        $deprecations = $this->deprecationsRaisedBy(function (): void {
            $jwt = JWTPayload::createJWTFromParameters(['accountId' => 42], 60);
            $this->assertSame(42, JWTPayload::getParametersFromJWT($jwt)['accountId']);
        });

        $this->assertSame([], $deprecations);
    }

    public function testATokenSignedWithAnotherKeyIsRejected(): void
    {
        $_ENV['JWT_HASH_KEY'] = 'the-one-key';
        $_ENV['JWT_HASH_METHOD'] = 'HS256';
        $foreignJwt = JWT::encode(['accountId' => 42, 'expiresAt' => time() + 60], 'another-key', 'HS256');

        $this->assertFalse(JWTPayload::getParametersFromJWT($foreignJwt));
    }

    public function testTheFormerAuthJwtPairIsNeverRead(): void
    {
        $_ENV['AUTH_JWT_HASH_KEY'] = 'the-former-key';
        $_ENV['AUTH_JWT_HASH_METHOD'] = 'HS256';

        $this->assertSame('', JWTPayload::getHashKey());
        $this->assertSame('', JWTPayload::getHashMethod());
    }

    public function testAnAllDigitKeyIsUsedAsAString(): void
    {
        // Config::getEnv() turns an all-digit value into an int; the key must still reach firebase/jwt as a string
        $_ENV['JWT_HASH_KEY'] = '1234567890';
        $_ENV['JWT_HASH_METHOD'] = 'HS256';

        $jwt = JWTPayload::createJWTFromParameters(['accountId' => 1], 60);

        $this->assertSame(1, JWTPayload::getParametersFromJWT($jwt)['accountId']);
    }
}
