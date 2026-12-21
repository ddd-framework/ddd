<?php

declare(strict_types=1);

namespace DDD\Tests\Presentation\Base\Dtos\Fixtures;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** A JSON route's DTO with a body property of type `mixed` */
class MixedPayloadProbeRequestDto extends RequestDto
{
    /** @var mixed A free-form value: a scalar, a list or an object */
    #[Parameter(in: Parameter::BODY)]
    public mixed $payload = null;
}
