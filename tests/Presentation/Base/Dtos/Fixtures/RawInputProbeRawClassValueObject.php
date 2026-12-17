<?php

declare(strict_types=1);

namespace DDD\Tests\Presentation\Base\Dtos\Fixtures;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Traits\Serializer\Attributes\KeepRawInput;

/** A value object whose every property stays byte-exact (the class-level form) */
#[KeepRawInput]
class RawInputProbeRawClassValueObject extends ValueObject
{
    /** @var string A raw text */
    public string $text = '';

    /** @var string[] Raw lines */
    public array $lines = [];
}
