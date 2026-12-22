<?php

declare(strict_types=1);

namespace DDD\Tests\Integration\Fixtures\Repo\DB\OwnerRightsRows;

use DDD\Domain\Base\Repo\DB\DBEntity;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineQueryBuilder;
use DDD\Tests\Integration\Fixtures\Entities\OwnerRightsRows\OwnerRightsParent;

class DBOwnerRightsParent extends DBEntity
{
    public const string BASE_ENTITY_CLASS = OwnerRightsParent::class;
    public const string BASE_ORM_MODEL = DBOwnerRightsParentModel::class;

    public static function applyUpdateRightsQuery(DoctrineQueryBuilder &$queryBuilder): bool
    {
        if (!self::$applyRightsRestrictions) {
            return false;
        }
        OwnerRightsFixtureRights::$updateRightsQueryCount++;
        return OwnerRightsFixtureRights::restrictToOwnerIds(
            $queryBuilder,
            static::getBaseModelAlias(),
            OwnerRightsFixtureRights::$ownerIdsWithUpdateRights
        );
    }

    public static function applyCreateRightsQuery(DoctrineQueryBuilder &$queryBuilder): bool
    {
        if (!self::$applyRightsRestrictions) {
            return false;
        }
        OwnerRightsFixtureRights::$createRightsQueryCount++;
        return OwnerRightsFixtureRights::restrictToOwnerIds(
            $queryBuilder,
            static::getBaseModelAlias(),
            OwnerRightsFixtureRights::$ownerIdsWithCreateRights ?? OwnerRightsFixtureRights::$ownerIdsWithUpdateRights
        );
    }
}
