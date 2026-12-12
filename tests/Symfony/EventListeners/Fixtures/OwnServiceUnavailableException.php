<?php

declare(strict_types=1);

namespace DDD\Tests\Symfony\EventListeners\Fixtures;

use DDD\Infrastructure\Exceptions\Exception;
use Symfony\Component\HttpFoundation\Response;

/**
 * A package's own 503 exception, derived from Core's base exception before Core had one: it keeps working unchanged.
 */
class OwnServiceUnavailableException extends Exception
{
    protected static int $defaultCode = Response::HTTP_SERVICE_UNAVAILABLE;

    public ?string $reasonCode = 'DATABASE_UNAVAILABLE';
}
