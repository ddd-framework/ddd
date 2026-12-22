<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Entities\Attributes;

/** An application's subclass of a marked record: no attribute of its own (PHP attributes are not inherited) */
class DerivedOwnerColumnsProbeRecord extends OwnerColumnsProbeRecord
{
}
