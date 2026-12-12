<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Exceptions;

/**
 * An exception that carries HTTP response headers (e.g. `Retry-After` of a 503). {@see \DDD\Symfony\EventListeners\ExceptionListener}
 * adds them to the JSON error response; the body is unchanged.
 */
interface ExceptionWithResponseHeadersInterface
{
    /**
     * @return string[] header values by header name; an empty array adds no header
     */
    public function getResponseHeaders(): array;
}
