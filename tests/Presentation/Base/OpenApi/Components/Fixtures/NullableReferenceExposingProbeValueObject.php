<?php

declare(strict_types=1);

namespace DDD\Tests\Presentation\Base\OpenApi\Components\Fixtures;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Traits\Serializer\Attributes\ExposePropertyInsteadOfClass;

/** A value object that is its inner object on the wire */
#[ExposePropertyInsteadOfClass('inner')]
class NullableReferenceExposingProbeValueObject extends ValueObject
{
    /** @var NullableReferenceProbeValueObject The inner object */
    public NullableReferenceProbeValueObject $inner;
}
