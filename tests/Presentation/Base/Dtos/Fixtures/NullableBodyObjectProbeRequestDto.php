<?php

declare(strict_types=1);

namespace DDD\Tests\Presentation\Base\Dtos\Fixtures;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;
use DDD\Presentation\Base\OpenApi\Attributes\Required;
use DDD\Tests\Presentation\Base\OpenApi\Components\Fixtures\NullableReferenceProbeValueObject;

/** A JSON route's DTO with body objects whose declared type allows null */
class NullableBodyObjectProbeRequestDto extends RequestDto
{
    /** @var NullableReferenceProbeValueObject|null A required body object: RequestDto refuses a null for it */
    #[Parameter(in: Parameter::BODY, required: true)]
    public ?NullableReferenceProbeValueObject $acknowledgment = null;

    /** @var NullableReferenceProbeValueObject|null Documented as required, not checked for presence by RequestDto */
    #[Parameter(in: Parameter::BODY)]
    #[Required]
    public ?NullableReferenceProbeValueObject $confirmation = null;
}
