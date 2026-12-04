<?php

declare(strict_types=1);

namespace DDD\Tests\Presentation\Base\Dtos\Fixtures;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** A DTO without body parameters and without {@see \DDD\Presentation\Base\Dtos\Attributes\RawRequestBody} */
class PathOnlyProbeRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveBlobId;
}
