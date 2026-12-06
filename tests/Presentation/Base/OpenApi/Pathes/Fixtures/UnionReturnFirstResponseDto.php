<?php

declare(strict_types=1);

namespace DDD\Tests\Presentation\Base\OpenApi\Pathes\Fixtures;

use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** The first answer of an action with a union return type */
class UnionReturnFirstResponseDto extends RestResponseDto
{
    /** @var string The first answer's text */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public string $firstText = '';
}
