<?php

declare(strict_types=1);

namespace DDD\Tests\Presentation\Base\Dtos\Fixtures;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Traits\Serializer\Attributes\KeepRawInput;

/** A frame of a model's answer: the model name stays byte-exact, the label is sanitized */
class RawInputProbeFrameValueObject extends ValueObject
{
    /** @var string The model name as the provider sent it (e.g. `<synthetic>`) */
    #[KeepRawInput]
    public string $model = '';

    /** @var string A label, sanitized like every other body string */
    public string $label = '';
}
