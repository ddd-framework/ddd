<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Traits\Serializer\Attributes;

use Attribute;
use DDD\Domain\Base\Entities\Attributes\BaseAttributeTrait;

/**
 * Keeps a string of a request body byte-exact: hydration with `sanitizeInput` (a request DTO's JSON body,
 * `RequestDto::setPropertiesFromRequest()`) skips `Datafilter::sanitizeInput()` for this property, and for everything
 * below it (a nested value object, an array of objects). On a class, it holds for every property of the class.
 * It acts on the JSON body only: query, path, header, cookie and form parameters are always sanitized.
 *
 * Such a value is foreign text: it is never printed raw as HTML. Escape it at output (`Datafilter::sanitizeHtml()` when
 * it is printed as HTML, `htmlspecialchars()` for plain text in markup).
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_CLASS)]
class KeepRawInput extends SerializerAttribute
{
    use BaseAttributeTrait;
}
