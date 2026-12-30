<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Libs;

use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Libs\JWTPayload;
use Firebase\JWT\JWT;
use PHPUnit\Framework\TestCase;

/**
 * Purpose tokens: signed links whose key is derived per purpose from APP_SECURITY_JWT_SIGNING_KEY, always HS256. A token of one
 * purpose never verifies for another one, nor as a plain token, and a plain token never verifies for a purpose.
 */
class JWTPayloadPurposeTest extends TestCase
{
    protected const array ENV_NAMES = ['APP_SECURITY_JWT_SIGNING_KEY'];

    protected const string BASE_KEY = 'base-key-of-the-purpose-tests-0123456789';

    protected array $environmentBefore = [];

    protected function setUp(): void
    {
        foreach (self::ENV_NAMES as $environmentName) {
            $this->environmentBefore[$environmentName] = $_ENV[$environmentName] ?? null;
            unset($_ENV[$environmentName]);
        }
        $_ENV['APP_SECURITY_JWT_SIGNING_KEY'] = self::BASE_KEY;
        Config::overrideSettingForTest(JWTPayload::CONFIG_PATH_HASH_METHOD, 'HS256');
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

    protected function derivePurposeKey(string $purpose): string
    {
        return hash_hmac('sha256', 'ddd-jwt-purpose:' . $purpose, self::BASE_KEY, true);
    }

    public function testAPurposeTokenRoundTrips(): void
    {
        $jwt = JWTPayload::createJWTFromParameters(['n' => 5, 'p' => 'preview'], 60, purpose: 'clouddrive.content');

        $parameters = JWTPayload::getParametersFromJWT($jwt, 'clouddrive.content');

        $this->assertSame(['n' => 5, 'p' => 'preview'], $parameters);
    }

    public function testATokenOfAnotherPurposeIsRefused(): void
    {
        $jwt = JWTPayload::createJWTFromParameters(['n' => 5], 60, purpose: 'clouddrive.content');

        $this->assertFalse(JWTPayload::getParametersFromJWT($jwt, 'clouddrive.archive'));
        $this->assertFalse(JWTPayload::getParametersFromJWTIgnoringExpiry($jwt, 'clouddrive.archive'));
    }

    public function testAPurposeTokenIsRefusedAsAPlainToken(): void
    {
        $jwt = JWTPayload::createJWTFromParameters(['accountId' => 1, 'tokenType' => 'access'], 60, purpose: 'clouddrive.content');

        $this->assertFalse(JWTPayload::getParametersFromJWT($jwt));
    }

    public function testAPlainTokenCarryingThePurposeClaimIsRefused(): void
    {
        // signed with the raw key, so only the claim check refuses it (defense in depth)
        $jwt = JWT::encode(['accountId' => 1, 'jwtPurpose' => 'x', 'expiresAt' => time() + 60], self::BASE_KEY, 'HS256');

        $this->assertFalse(JWTPayload::getParametersFromJWT($jwt));
    }

    public function testAPlainTokenWithAPurposeParameterStillWorks(): void
    {
        $jwt = JWTPayload::createJWTFromParameters(['purpose' => 'oauth-state', 'accountId' => 3], 60);

        $this->assertSame(['purpose' => 'oauth-state', 'accountId' => 3], JWTPayload::getParametersFromJWT($jwt));
    }

    public function testAPlainTokenIsRefusedForAPurpose(): void
    {
        $jwt = JWTPayload::createJWTFromParameters(['n' => 5], 60);

        $this->assertFalse(JWTPayload::getParametersFromJWT($jwt, 'clouddrive.content'));
    }

    public function testATamperedTokenIsRefused(): void
    {
        $jwt = JWTPayload::createJWTFromParameters(['n' => 5], 60, purpose: 'clouddrive.content');
        [$header, , $signature] = explode('.', $jwt);
        $forgedPayload = rtrim(strtr(base64_encode((string)json_encode(['n' => 6, 'expiresAt' => time() + 60, 'jwtPurpose' => 'clouddrive.content'])), '+/', '-_'), '=');

        $this->assertFalse(JWTPayload::getParametersFromJWT($header . '.' . $forgedPayload . '.' . $signature, 'clouddrive.content'));
        $this->assertFalse(JWTPayload::getParametersFromJWT($jwt . 'x', 'clouddrive.content'));
        $this->assertFalse(JWTPayload::getParametersFromJWT('not-a-token', 'clouddrive.content'));
        $this->assertFalse(JWTPayload::getParametersFromJWT('', 'clouddrive.content'));
    }

    public function testAnExpiredTokenIsReadOnlyIgnoringExpiry(): void
    {
        $jwt = JWTPayload::createJWTFromParameters(['n' => 5], expiresAt: DateTime::fromTimestamp(time() - 10), purpose: 'clouddrive.content');

        $this->assertFalse(JWTPayload::getParametersFromJWT($jwt, 'clouddrive.content'));
        $parameters = JWTPayload::getParametersFromJWTIgnoringExpiry($jwt, 'clouddrive.content');
        $this->assertSame(5, $parameters['n']);
        $this->assertLessThan(time(), $parameters['expiresAt']);
        $this->assertArrayNotHasKey('jwtPurpose', $parameters);
    }

    public function testARegisteredExpClaimDoesNotHideAnExpiredTokenFromTheIgnoringRead(): void
    {
        $jwt = JWT::encode(['n' => 5, 'exp' => time() - 10, 'expiresAt' => time() - 10, 'jwtPurpose' => 'clouddrive.content'], $this->derivePurposeKey('clouddrive.content'), 'HS256');

        $this->assertSame(5, JWTPayload::getParametersFromJWTIgnoringExpiry($jwt, 'clouddrive.content')['n'] ?? null);
        $this->assertFalse(JWTPayload::getParametersFromJWT($jwt, 'clouddrive.content'));
    }

    public function testATokenWithoutExpiresAtIsRefused(): void
    {
        $jwt = JWT::encode(['n' => 5, 'jwtPurpose' => 'clouddrive.content'], $this->derivePurposeKey('clouddrive.content'), 'HS256');

        $this->assertFalse(JWTPayload::getParametersFromJWTIgnoringExpiry($jwt, 'clouddrive.content'));
    }

    public function testAnotherAlgorithmIsRefused(): void
    {
        $payload = ['n' => 5, 'expiresAt' => time() + 60, 'jwtPurpose' => 'clouddrive.content'];
        $encode = static fn (array $part): string => rtrim(strtr(base64_encode((string)json_encode($part)), '+/', '-_'), '=');
        // signed by hand: firebase/php-jwt 7 signs no HS512 token with the 32 bytes of a purpose key
        $signedPart = $encode(['typ' => 'JWT', 'alg' => 'HS512']) . '.' . $encode($payload);
        $signature = hash_hmac('sha512', $signedPart, $this->derivePurposeKey('clouddrive.content'), true);
        $hs512Jwt = $signedPart . '.' . rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
        $noneJwt = $encode(['typ' => 'JWT', 'alg' => 'none']) . '.' . $encode($payload) . '.';

        $this->assertFalse(JWTPayload::getParametersFromJWT($hs512Jwt, 'clouddrive.content'));
        $this->assertFalse(JWTPayload::getParametersFromJWT($noneJwt, 'clouddrive.content'));
    }

    public function testThePurposeTokenIsHs256WhateverTheConfiguredMethod(): void
    {
        Config::overrideSettingForTest(JWTPayload::CONFIG_PATH_HASH_METHOD, 'HS512');
        $jwt = JWTPayload::createJWTFromParameters(['n' => 5], 60, purpose: 'clouddrive.content');

        $header = json_decode((string)base64_decode(strtr(explode('.', $jwt)[0], '-_', '+/')), true);
        $this->assertSame('HS256', $header['alg']);
        $this->assertSame(['n' => 5], JWTPayload::getParametersFromJWT($jwt, 'clouddrive.content'));
    }

    public function testTheKeyIsDerivedPerPurposeFromTheBaseKey(): void
    {
        $jwt = JWTPayload::createJWTFromParameters(['n' => 5], 60, purpose: 'clouddrive.content');
        $expectedJwt = JWT::encode(['n' => 5, 'expiresAt' => JWTPayload::getParametersFromJWTIgnoringExpiry($jwt, 'clouddrive.content')['expiresAt'], 'jwtPurpose' => 'clouddrive.content'], $this->derivePurposeKey('clouddrive.content'), 'HS256');

        $this->assertSame($expectedJwt, $jwt);
        $_ENV['APP_SECURITY_JWT_SIGNING_KEY'] = 'another-base-key-0123456789abcdef';
        $this->assertFalse(JWTPayload::getParametersFromJWT($jwt, 'clouddrive.content'), 'another base key refuses the token');
    }

    public function testAnOversizedTokenIsRefusedUnread(): void
    {
        $this->assertFalse(JWTPayload::getParametersFromJWT(str_repeat('a', JWTPayload::PURPOSE_MAX_JWT_LENGTH + 1), 'clouddrive.content'));
    }

    public function testABaseKeyOfSixteenCharactersSignsPurposeTokens(): void
    {
        $_ENV['APP_SECURITY_JWT_SIGNING_KEY'] = '0123456789abcdef';
        $jwt = JWTPayload::createJWTFromParameters(['n' => 5], 60, purpose: 'clouddrive.content');

        $this->assertSame(['n' => 5], JWTPayload::getParametersFromJWT($jwt, 'clouddrive.content'));
    }

    public function testABaseKeyBelowSixteenCharactersThrowsOnThePurposePath(): void
    {
        $plainJwt = JWTPayload::createJWTFromParameters(['accountId' => 1], 60);
        $_ENV['APP_SECURITY_JWT_SIGNING_KEY'] = 'short-key';

        $this->expectException(InternalErrorException::class);
        $this->expectExceptionMessage('APP_SECURITY_JWT_SIGNING_KEY');
        JWTPayload::getParametersFromJWT($plainJwt, 'clouddrive.content');
    }

    public function testAMissingBaseKeyThrowsOnThePurposePath(): void
    {
        unset($_ENV['APP_SECURITY_JWT_SIGNING_KEY']);

        $this->expectException(InternalErrorException::class);
        JWTPayload::createJWTFromParameters(['n' => 5], 60, purpose: 'clouddrive.content');
    }

    public function testAPublicKeyAsBaseKeyIsRefusedOnThePurposePath(): void
    {
        $_ENV['APP_SECURITY_JWT_SIGNING_KEY'] = "-----BEGIN PUBLIC KEY-----\nMIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA\n-----END PUBLIC KEY-----";

        $this->expectException(InternalErrorException::class);
        $this->expectExceptionMessage('public key');
        JWTPayload::createJWTFromParameters(['n' => 5], 60, purpose: 'clouddrive.content');
    }

    public function testAnInvalidPurposeNameThrows(): void
    {
        foreach (['', 'Upper', 'with space', 'trailing.', '.leading', 'a..b', str_repeat('a', 65)] as $invalidPurpose) {
            try {
                JWTPayload::createJWTFromParameters(['n' => 5], 60, purpose: $invalidPurpose);
                $this->fail("Purpose \"{$invalidPurpose}\" was accepted");
            } catch (InternalErrorException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testThePurposeClaimCannotBeSetAsAParameter(): void
    {
        $this->expectException(InternalErrorException::class);
        JWTPayload::createJWTFromParameters(['jwtPurpose' => 'clouddrive.content'], 60);
    }
}
