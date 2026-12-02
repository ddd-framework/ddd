<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo;

use DDD\Domain\Base\Entities\Attributes\NoRecursiveUpdate;
use DDD\Domain\Base\Entities\Entity;

#[NoRecursiveUpdate]
class OwnSaveRulesProbeRecord extends Entity
{
}
