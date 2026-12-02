<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Entities\LazyLoad\Fixtures;

use DDD\Domain\Base\Entities\ValueObject;

/** A value object a holder loads from a remote service (never one of its columns) */
class RemoteLoadedSummary extends ValueObject
{
    public ?string $title = null;
}
