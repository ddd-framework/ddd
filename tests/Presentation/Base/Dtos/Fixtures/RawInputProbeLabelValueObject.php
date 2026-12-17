<?php

declare(strict_types=1);

namespace DDD\Tests\Presentation\Base\Dtos\Fixtures;

use DDD\Domain\Base\Entities\ValueObject;

/** A value object without any attribute: sanitized, unless the property holding it keeps raw input */
class RawInputProbeLabelValueObject extends ValueObject
{
    /** @var string A text */
    public string $text = '';
}
