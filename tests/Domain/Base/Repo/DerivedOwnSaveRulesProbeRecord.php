<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo;

/** An application's subclass of a marked record: carries no attribute of its own (PHP attributes are not inherited) */
class DerivedOwnSaveRulesProbeRecord extends OwnSaveRulesProbeRecord
{
}
