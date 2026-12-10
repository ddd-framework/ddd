<?php

declare(strict_types=1);

namespace DDD\Tests\Presentation\Base\OpenApi\Components\Fixtures;

use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;
use DDD\Presentation\Base\OpenApi\Attributes\Required;
use Symfony\Component\Validator\Constraints\NotNull;

class NullableReferenceProbeResponseDto extends RestResponseDto
{
    /** @var NullableReferenceProbeValueObject|null The acknowledgment, null while none was given */
    #[Required]
    public ?NullableReferenceProbeValueObject $acknowledgment = null;

    /** @var NullableReferenceProbeValueObject|null The confirmation, null while none was given */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public ?NullableReferenceProbeValueObject $confirmation = null;

    /** @var NullableReferenceProbeValueObject|null The receipt, never null on the wire */
    #[Required]
    #[NotNull]
    public ?NullableReferenceProbeValueObject $receipt = null;

    /** @var NullableReferenceProbeValueObject|null The optional note */
    public ?NullableReferenceProbeValueObject $note = null;

    /** @var NullableReferenceProbeValueObject The mandatory record */
    #[Required]
    public NullableReferenceProbeValueObject $record;

    /** @var NullableReferenceExposingProbeValueObject|null The settlement, exposed as its inner object, null while none was given */
    #[Required]
    public ?NullableReferenceExposingProbeValueObject $settlement = null;

    /** @var NullableReferenceExposingProbeValueObject|null The optional settlement, exposed as its inner object */
    public ?NullableReferenceExposingProbeValueObject $optionalSettlement = null;

    /** @var string|null A required scalar that may be null */
    #[Required]
    public ?string $remark = null;
}
