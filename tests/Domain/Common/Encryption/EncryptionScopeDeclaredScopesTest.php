<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Common\Encryption;

use DDD\Domain\Common\Entities\Encryption\EncryptionScope;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Libs\Config;
use PHPUnit\Framework\TestCase;

/**
 * An application declares encryption scopes of its own in `Common.Encryption.scopes` beside the SCOPE_* constants.
 */
class EncryptionScopeDeclaredScopesTest extends TestCase
{
    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
    }

    public function testTheConstantsAreScopesWithoutAnyDeclaration(): void
    {
        $scopeNames = EncryptionScope::getScopes();

        $this->assertContains(EncryptionScope::SCOPE_AI_CHANNELS_CREDENTIALS, $scopeNames);
        $this->assertNotContains(true, $scopeNames);
    }

    public function testADeclaredScopeJoinsTheConstants(): void
    {
        Config::overrideSettingForTest(EncryptionScope::SETTING_SCOPES, ['ADS.OAUTH.TOKENS' => 'OAuth tokens of ad accounts']);

        $scopeNames = EncryptionScope::getScopes();

        $this->assertContains('ADS.OAUTH.TOKENS', $scopeNames);
        $this->assertContains(EncryptionScope::SCOPE_AI_CHANNELS_CREDENTIALS, $scopeNames);
        $this->assertSame('OAuth tokens of ad accounts', EncryptionScope::getScopeDescription('ADS.OAUTH.TOKENS'));
        $this->assertNull(EncryptionScope::getScopeDescription('UNKNOWN.SCOPE'));
    }

    public function testADeclaredScopeWithAnInvalidNameThrows(): void
    {
        Config::overrideSettingForTest(EncryptionScope::SETTING_SCOPES, ['ads oauth tokens' => 'invalid name']);

        $this->expectException(InternalErrorException::class);
        EncryptionScope::getScopes();
    }

    public function testADeclarationThatIsNoMapThrows(): void
    {
        Config::overrideSettingForTest(EncryptionScope::SETTING_SCOPES, 'ADS.OAUTH.TOKENS');

        $this->expectException(InternalErrorException::class);
        EncryptionScope::getScopes();
    }
}
