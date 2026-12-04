<?php

declare(strict_types=1);

namespace DDD\Tests\Presentation\Base\Dtos\Fixtures;

use DDD\Presentation\Base\Dtos\Attributes\RawRequestBody;
use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** A byte route's DTO: the body is the content of a file, the blob and part come from the path */
#[RawRequestBody]
class RawBodyProbeRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveBlobId;

    #[Parameter(in: Parameter::PATH, required: false)]
    public ?int $partNumber = null;

    /** @var string[]|null declared as BODY on purpose: a raw DTO never reads it */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?array $parts = null;
}
