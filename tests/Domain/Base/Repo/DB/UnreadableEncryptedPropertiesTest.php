<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB;

use DDD\Domain\Base\Repo\DB\Database\UnreadableEncryptedProperties;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * The record of encrypted properties a load could not read is kept per object and goes with it.
 */
class UnreadableEncryptedPropertiesTest extends TestCase
{
    public function testARecordedPropertyIsUnreadableUntilForgotten(): void
    {
        $entity = new stdClass();

        UnreadableEncryptedProperties::recordUnreadableProperty(
            $entity,
            'refreshToken',
            UnreadableEncryptedProperties::REASON_NO_SCOPE_PASSWORD
        );

        $this->assertTrue(UnreadableEncryptedProperties::isPropertyUnreadable($entity, 'refreshToken'));
        $this->assertSame(['refreshToken'], UnreadableEncryptedProperties::getUnreadablePropertyNames($entity));
        $this->assertSame(
            UnreadableEncryptedProperties::REASON_NO_SCOPE_PASSWORD,
            UnreadableEncryptedProperties::findUnreadableReason($entity, 'refreshToken')
        );

        UnreadableEncryptedProperties::forgetUnreadableProperty($entity, 'refreshToken');

        $this->assertFalse(UnreadableEncryptedProperties::isPropertyUnreadable($entity, 'refreshToken'));
        $this->assertSame([], UnreadableEncryptedProperties::getUnreadablePropertyNames($entity));
    }

    public function testTheRecordBelongsToOneObject(): void
    {
        $entity = new stdClass();
        $otherEntity = new stdClass();

        UnreadableEncryptedProperties::recordUnreadableProperty(
            $entity,
            'refreshToken',
            UnreadableEncryptedProperties::REASON_NOT_DECRYPTABLE
        );

        $this->assertSame([], UnreadableEncryptedProperties::getUnreadablePropertyNames($otherEntity));
        $this->assertNull(UnreadableEncryptedProperties::findUnreadableReason($otherEntity, 'refreshToken'));
    }
}
