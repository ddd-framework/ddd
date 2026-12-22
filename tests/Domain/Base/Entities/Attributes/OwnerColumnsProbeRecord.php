<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Entities\Attributes;

use DDD\Domain\Base\Entities\Attributes\OwnerColumns;
use DDD\Domain\Base\Entities\Entity;

#[OwnerColumns(['businessId', 'locationId'])]
class OwnerColumnsProbeRecord extends Entity
{
    public ?int $businessId = null;

    public ?int $locationId = null;
}
