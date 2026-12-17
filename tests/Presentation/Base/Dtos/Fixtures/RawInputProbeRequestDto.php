<?php

declare(strict_types=1);

namespace DDD\Tests\Presentation\Base\Dtos\Fixtures;

use DDD\Infrastructure\Traits\Serializer\Attributes\KeepRawInput;
use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** A JSON route's DTO with byte-exact and sanitized body strings */
class RawInputProbeRequestDto extends RequestDto
{
    /** @var string A prompt to a coding tool: byte-exact */
    #[Parameter(in: Parameter::BODY)]
    #[KeepRawInput]
    public string $prompt = '';

    /** @var string A note: sanitized */
    #[Parameter(in: Parameter::BODY)]
    public string $note = '';

    /** @var RawInputProbeFrameValueObject|null A frame whose own property keeps raw input */
    #[Parameter(in: Parameter::BODY)]
    public ?RawInputProbeFrameValueObject $frame = null;

    /** @var RawInputProbeMessageValueObject[] Messages whose content keeps raw input */
    #[Parameter(in: Parameter::BODY)]
    public array $messages = [];

    /** @var RawInputProbeRawClassValueObject|null A value object raw as a whole (class-level attribute) */
    #[Parameter(in: Parameter::BODY)]
    public ?RawInputProbeRawClassValueObject $rawObject = null;

    /** @var RawInputProbeLabelValueObject|null An object below a property that keeps raw input */
    #[Parameter(in: Parameter::BODY)]
    #[KeepRawInput]
    public ?RawInputProbeLabelValueObject $rawLabel = null;

    /** @var RawInputProbeLabelValueObject|null The same object without the attribute: sanitized */
    #[Parameter(in: Parameter::BODY)]
    public ?RawInputProbeLabelValueObject $label = null;
}
