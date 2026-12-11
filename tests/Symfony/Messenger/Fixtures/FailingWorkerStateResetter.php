<?php

declare(strict_types=1);

namespace DDD\Tests\Symfony\Messenger\Fixtures;

use DDD\Symfony\Messenger\WorkerStateResetterInterface;
use RuntimeException;

class FailingWorkerStateResetter implements WorkerStateResetterInterface
{
    public int $resetCalls = 0;

    public function resetWorkerStateForNewJob(): void
    {
        $this->resetCalls++;
        throw new RuntimeException('resetter failed');
    }
}
