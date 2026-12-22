<?php

declare(strict_types=1);

namespace DDD\Domain\Base\Entities\Attributes;

use Attribute;
use DDD\Infrastructure\Reflection\ReflectionClass;
use ReflectionException;

/**
 * Names the properties (columns) that say who owns a row: a business id, a location id, a parent id. An update that
 * changes one of them is tested against the rights a second time, on the row AS WRITTEN.
 *
 * Without the attribute an update is tested only on the STORED row (`applyUpdateRightsQuery()` in the rights-scoped
 * write): an account that may edit a row could hand it to an owner it has no rights for by changing an owner column,
 * also inside a nested save. With it, {@see \DDD\Domain\Base\Repo\DatabaseRepoEntity::update()} reads the stored owner
 * values (locked, in the write's transaction), writes, and — when an owner value changed — runs the rights query again
 * with the row's id in the same transaction. A row outside the rights rolls the write back and throws a
 * ForbiddenException (403).
 *
 * - New side: the UPDATE rights by default; `requireCreateRightsOnNewOwner: true` tests the CREATE rights
 *   (`applyCreateRightsQuery()`) instead (moving a row to an owner is like creating it there).
 * - Not tested: an insert (already tested on the new row), an update with rights restrictions off (system moves), an
 *   update that leaves every owner value as stored, `updatePartialIgnoringRights()` (ignores rights by definition).
 * - Counts on the class or any parent class: an application's subclass of a marked entity stays marked.
 *
 * ```php
 * #[OwnerColumns(['businessId', 'locationId'])]
 * class Product extends Entity { … }
 *
 * #[OwnerColumns(['locationId'], requireCreateRightsOnNewOwner: true)]
 * class Table extends Entity { … }
 * ```
 */
#[Attribute(Attribute::TARGET_CLASS)]
class OwnerColumns
{
    use BaseAttributeTrait;

    /** @var string[] Property names whose columns say who owns the row */
    public array $propertyNames = [];

    /** @var bool Whether the row as written must satisfy the CREATE rights instead of the UPDATE rights */
    public bool $requireCreateRightsOnNewOwner = false;

    /** @var OwnerColumns[]|false[] The attribute of an entity class (own or inherited), false for none, by class name */
    protected static array $ownerColumnsByClassName = [];

    /**
     * @param string[] $propertyNames Property names whose columns say who owns the row
     * @param bool $requireCreateRightsOnNewOwner Test the CREATE rights on the row as written instead of the UPDATE rights
     */
    public function __construct(array $propertyNames, bool $requireCreateRightsOnNewOwner = false)
    {
        $this->propertyNames = array_values(array_filter($propertyNames, 'is_string'));
        $this->requireCreateRightsOnNewOwner = $requireCreateRightsOnNewOwner;
    }

    /**
     * The attribute of $className or of its nearest parent class that carries one. PHP does not inherit attributes:
     * an application's subclass of a marked module entity keeps the module's owner columns this way.
     *
     * @param string $className Entity class
     * @return OwnerColumns|null
     * @throws ReflectionException
     */
    public static function getForEntityClass(string $className): ?OwnerColumns
    {
        if (isset(static::$ownerColumnsByClassName[$className])) {
            return static::$ownerColumnsByClassName[$className] ?: null;
        }
        $ownerColumns = false;
        for ($checkedClassName = $className; $checkedClassName !== false; $checkedClassName = get_parent_class($checkedClassName)) {
            /** @var OwnerColumns|null $attributeInstance */
            $attributeInstance = ReflectionClass::instance($checkedClassName)->getAttributeInstance(self::class);
            if ($attributeInstance) {
                $ownerColumns = $attributeInstance;
                break;
            }
        }
        static::$ownerColumnsByClassName[$className] = $ownerColumns;
        return $ownerColumns ?: null;
    }
}
