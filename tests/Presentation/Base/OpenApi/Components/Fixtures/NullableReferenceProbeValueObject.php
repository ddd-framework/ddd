<?php

declare(strict_types=1);

namespace DDD\Tests\Presentation\Base\OpenApi\Components\Fixtures;

use DDD\Domain\Base\Entities\ValueObject;

class NullableReferenceProbeValueObject extends ValueObject
{
    /** @var string The acknowledged reference */
    public string $reference = '';
}
