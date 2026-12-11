<?php

declare(strict_types=1);

namespace DDD\Tests\Symfony\Messenger\Fixtures;

use DDD\Domain\Base\Entities\MessageHandlers\AppMessageHandler;
use RuntimeException;

/** A handler base whose reset is counted and can be made to fail; it opts out of the per-job reset */
class ScopeResetProbeHandler extends AppMessageHandler
{
    public const bool RESET_WORKER_STATE_BEFORE_JOB = false;

    public static int $resetCalls = 0;

    public static bool $failReset = false;

    public static function resetWorkerStateForNewJob(): void
    {
        self::$resetCalls++;
        if (self::$failReset) {
            throw new RuntimeException('reset failed');
        }
    }
}
