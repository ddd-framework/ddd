<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Entities\Attributes;

use DDD\Domain\Base\Entities\Attributes\OwnerColumns;
use DDD\Tests\Domain\Base\Repo\PlainProbeRecord;
use PHPUnit\Framework\TestCase;

/**
 * {@see OwnerColumns::getForEntityClass()}: the attribute of the class or of its nearest marked parent class, so an
 * application's subclass of a marked entity stays marked; none for an unmarked class.
 */
class OwnerColumnsTest extends TestCase
{
    public function testTheAttributeOfTheClassItself(): void
    {
        $ownerColumns = OwnerColumns::getForEntityClass(OwnerColumnsProbeRecord::class);

        self::assertNotNull($ownerColumns);
        self::assertSame(['businessId', 'locationId'], $ownerColumns->propertyNames);
        self::assertFalse($ownerColumns->requireCreateRightsOnNewOwner);
    }

    public function testASubclassWithoutAttributeKeepsTheParentsOwnerColumns(): void
    {
        $ownerColumns = OwnerColumns::getForEntityClass(DerivedOwnerColumnsProbeRecord::class);

        self::assertNotNull($ownerColumns);
        self::assertSame(['businessId', 'locationId'], $ownerColumns->propertyNames);
    }

    public function testTheNearestAttributeWins(): void
    {
        $ownerColumns = OwnerColumns::getForEntityClass(CreateRightsOwnerColumnsProbeRecord::class);

        self::assertSame(['locationId'], $ownerColumns->propertyNames);
        self::assertTrue($ownerColumns->requireCreateRightsOnNewOwner);
    }

    public function testAnUnmarkedClassHasNone(): void
    {
        self::assertNull(OwnerColumns::getForEntityClass(PlainProbeRecord::class));
        self::assertNull(OwnerColumns::getForEntityClass(PlainProbeRecord::class), 'the cached answer stays none');
    }
}
