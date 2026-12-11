<?php

declare(strict_types=1);

namespace DDD\Symfony\Messenger\Exceptions;

use RuntimeException;

/**
 * A part of the fail-closed worker reset between two database scopes failed
 * ({@see \DDD\Symfony\Messenger\WorkerStateReset::resetForScopeChange()}): the process may still hold state of the
 * previous scope, so it must not work for the next one. The previous exception is the part's own.
 */
class WorkerStateResetFailedException extends RuntimeException
{
}
