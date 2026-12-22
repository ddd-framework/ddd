<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Entities\Attributes;

use DDD\Domain\Base\Entities\Attributes\OwnerColumns;

/** A subclass that declares its own owner columns: the nearest attribute wins */
#[OwnerColumns(['locationId'], requireCreateRightsOnNewOwner: true)]
class CreateRightsOwnerColumnsProbeRecord extends OwnerColumnsProbeRecord
{
}
