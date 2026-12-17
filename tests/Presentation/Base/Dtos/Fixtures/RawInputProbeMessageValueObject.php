<?php

declare(strict_types=1);

namespace DDD\Tests\Presentation\Base\Dtos\Fixtures;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Traits\Serializer\Attributes\KeepRawInput;

/** One message of a list in the body: its content stays byte-exact, its author is sanitized */
class RawInputProbeMessageValueObject extends ValueObject
{
    /** @var string The message text */
    #[KeepRawInput]
    public string $content = '';

    /** @var string The author */
    public string $author = '';
}
