<?php

declare(strict_types=1);

namespace DDD\Tests\Integration\Fixtures\Repo\DB\OwnerRightsRows;

use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineQueryBuilder;

/**
 * The rights of the OwnerRights fixtures: a row is within the rights when its `ownerId` is in the list of the
 * operation (null = no restriction). Counts the calls of each rights method, so a test sees whether a second test ran.
 */
class OwnerRightsFixtureRights
{
    /** @var int[]|null Owners whose rows the account may update; null = no restriction */
    public static ?array $ownerIdsWithUpdateRights = null;

    /** @var int[]|null Owners under which the account may create rows; null = as the update rights */
    public static ?array $ownerIdsWithCreateRights = null;

    public static int $updateRightsQueryCount = 0;

    public static int $createRightsQueryCount = 0;

    public static function reset(): void
    {
        static::$ownerIdsWithUpdateRights = null;
        static::$ownerIdsWithCreateRights = null;
        static::$updateRightsQueryCount = 0;
        static::$createRightsQueryCount = 0;
    }

    /**
     * @param DoctrineQueryBuilder $queryBuilder
     * @param string $modelAlias
     * @param int[]|null $allowedOwnerIds
     * @return bool Whether a restriction was added
     */
    public static function restrictToOwnerIds(DoctrineQueryBuilder &$queryBuilder, string $modelAlias, ?array $allowedOwnerIds): bool
    {
        if ($allowedOwnerIds === null) {
            return false;
        }
        $queryBuilder->andWhere("$modelAlias.ownerId IN (:fixtureAllowedOwnerIds)")
            ->setParameter('fixtureAllowedOwnerIds', $allowedOwnerIds === [] ? [0] : $allowedOwnerIds);
        return true;
    }
}
