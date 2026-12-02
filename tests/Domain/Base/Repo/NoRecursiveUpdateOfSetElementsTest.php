<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo;

use DDD\Domain\Base\Entities\Attributes\NoRecursiveUpdate;
use DDD\Domain\Base\Repo\DatabaseRepoEntity;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The recursive save of a holder skips a loaded relation whose class carries #[NoRecursiveUpdate] — and, for a set,
 * also when the class of its ELEMENTS carries it: before, a record with its own save rules (an Account, a Challenge)
 * was still saved through every set of it whose set class lacked the attribute.
 */
class NoRecursiveUpdateOfSetElementsTest extends TestCase
{
    protected static function isExcluded(object $value): bool
    {
        $method = new ReflectionMethod(DatabaseRepoEntity::class, 'isExcludedFromRecursiveUpdate');
        $method->setAccessible(true);
        return $method->invoke(null, $value);
    }

    public function testASetOfMarkedElementsIsNotSavedAlongEvenWithoutTheAttributeOnTheSetClass(): void
    {
        $records = new OwnSaveRulesProbeRecords();
        $record = new OwnSaveRulesProbeRecord();
        $records->add($record);

        self::assertTrue(self::isExcluded($records));
    }

    public function testASubclassOfAMarkedClassIsExcludedAloneAndInASet(): void
    {
        $derivedRecord = new DerivedOwnSaveRulesProbeRecord();
        self::assertTrue(self::isExcluded($derivedRecord));

        $records = new PlainProbeRecords();
        $records->add($derivedRecord);
        self::assertTrue(self::isExcluded($records));
    }

    public function testASetOfPlainElementsIsStillSavedAlong(): void
    {
        $records = new PlainProbeRecords();
        $record = new PlainProbeRecord();
        $records->add($record);

        self::assertFalse(self::isExcluded($records));
        self::assertFalse(self::isExcluded(new PlainProbeRecords()), 'an empty set writes nothing either way');
    }

    public function testTheAttributeOnTheClassItselfStillCounts(): void
    {
        self::assertTrue(self::isExcluded(new OwnSaveRulesProbeRecord()));
        self::assertTrue(self::isExcluded(new MarkedPlainProbeRecords()));
        self::assertFalse(self::isExcluded(new PlainProbeRecord()));
    }
}
