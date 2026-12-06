<?php

declare(strict_types=1);

namespace DDD\Tests\Presentation\Base\OpenApi\Pathes\Fixtures;

use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** The second answer of an action with a union return type */
class UnionReturnSecondResponseDto extends RestResponseDto
{
    /** @var int The second answer's count */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public int $secondCount = 0;
}
