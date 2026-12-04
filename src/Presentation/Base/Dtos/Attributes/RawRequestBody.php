<?php

declare(strict_types=1);

namespace DDD\Presentation\Base\Dtos\Attributes;

use Attribute;

/**
 * The request body of a route that takes this request DTO is raw bytes (the content of a file, a part of it, audio, an
 * image) and never a JSON document: {@see \DDD\Presentation\Base\Dtos\RequestDto::setPropertiesFromRequest()} leaves it
 * unread whatever `Content-Type` the client sends (also none, `application/json`, `text/plain`, `multipart/…`), so no
 * byte of the body can set a property of the DTO, and the controller streams it with `$request->getContent(true)`.
 * Path, query, header and cookie parameters are read as usual. Inherited by subclasses of the DTO.
 */
#[Attribute(Attribute::TARGET_CLASS)]
class RawRequestBody
{
}
