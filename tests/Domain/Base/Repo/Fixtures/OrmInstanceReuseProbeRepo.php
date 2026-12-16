<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\Fixtures;

use DDD\Domain\Base\Entities\DefaultObject;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineModel;
use DDD\Tests\Integration\Fixtures\Repo\DB\CounterRows\DBCounterRow;

/**
 * Exposes the model reuse decision of a DB repository: the state find() leaves behind is set directly, no database.
 */
class OrmInstanceReuseProbeRepo extends DBCounterRow
{
    public function setOrmInstanceAsLoadedFor(DoctrineModel $ormInstance, ?DefaultObject $entity): void
    {
        $this->ormInstance = $ormInstance;
        $this->rememberEntityOfOrmInstance($entity);
    }

    public function isOrmInstanceReusableForEntityOfProbe(DefaultObject $entity): bool
    {
        return $this->isOrmInstanceReusableForEntity($entity);
    }

    public function prepareOrmInstanceForWritingEntityOfProbe(DefaultObject $entity): DoctrineModel
    {
        return $this->prepareOrmInstanceForWritingEntity($entity);
    }
}
