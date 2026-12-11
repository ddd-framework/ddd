<?php

declare(strict_types=1);

namespace DDD\Symfony\Messenger\Exceptions;

use DDD\Domain\Base\Repo\DB\Dialect\DatabaseConfigurationException;

/**
 * The worker monitoring (`Common.Workers` `enabled`) is switched on in a process that serves several databases
 * (`Base.Database.requireActiveScope` true): its buffers live across jobs and would be written through whatever scope
 * is active when they flush, i.e. into another tenant's database. Such a process runs without the monitoring; the
 * worker refuses to start ({@see \DDD\Domain\Common\Services\WorkerMonitoringService::registerWorker()}).
 */
class WorkerMonitoringNotAllowedException extends DatabaseConfigurationException
{
}
