<?php

declare(strict_types=1);

namespace DDD\Symfony\Messenger;

use DDD\Domain\Base\Entities\MessageHandlers\AppMessageHandler;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Infrastructure\Services\ServicesThrowErrorsResetter;
use DDD\Symfony\Messenger\Exceptions\WorkerStateResetFailedException;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Throwable;

/**
 * The fail-closed reset of a worker's process state between two database scopes (tenants). The per-job reset of
 * {@see \DDD\Symfony\Messenger\Middleware\FreshWorkerStateMiddleware} is fail-soft — a part that fails is skipped,
 * because the next job works for the same data. Between two scopes a skipped part may leave the previous tenant's
 * state for the next one, so here every part must succeed:
 *
 * 1. the reset of the message's handler class ({@see AppMessageHandler::resetWorkerStateForNewJob()}: unit of work,
 *    connections, entity registries, default query options),
 * 2. every {@see WorkerStateResetterInterface} (tag {@see WorkerStateResetterInterface::TAG}),
 * 3. `throwErrors` of every instantiated service ({@see ServicesThrowErrorsResetter}).
 *
 * The first part that throws stops the reset with {@see WorkerStateResetFailedException}; the caller must not work for
 * the new scope then (a consumer ends without acknowledging the message).
 *
 * Callable outside the middleware: a receiver that switches the tenant before it fetches calls
 * {@see self::resetForScopeChange()} right after {@see EntityManagerFactory::setActiveScope()}. The scope key the state
 * belongs to is noted, so the middleware does not reset a second time for the same switch
 * ({@see self::isScopeChangedSinceLastReset()}). A process that never switches scopes never takes this path.
 *
 * Inject it (constructor) where it is needed; it is not fetched with `getService()`.
 */
class WorkerStateReset
{
    /** @var string|null The scope key the process state belongs to ({@see EntityManagerFactory::getActiveScopeKey()}) */
    protected ?string $scopeKeyOfWorkerState = null;

    /**
     * @param ServicesThrowErrorsResetter|null $servicesThrowErrorsResetter Puts `throwErrors` of every instantiated service back
     * @param iterable<WorkerStateResetterInterface> $workerStateResetters Every service tagged {@see WorkerStateResetterInterface::TAG}
     */
    public function __construct(
        protected ?ServicesThrowErrorsResetter $servicesThrowErrorsResetter = null,
        #[AutowireIterator(WorkerStateResetterInterface::TAG)]
        protected iterable $workerStateResetters = [],
    ) {
    }

    /**
     * Resets every part of the process state; throws on the first part that fails. Notes the active scope key as the
     * one the state belongs to when every part succeeded.
     *
     * @param class-string<AppMessageHandler>|null $handlerClass The handler class whose reset runs (its application base
     *     may add statics); null = the framework's base handler
     * @return void
     * @throws WorkerStateResetFailedException
     */
    public function resetForScopeChange(?string $handlerClass = null): void
    {
        $resetClass = $handlerClass ?? AppMessageHandler::class;
        try {
            $resetClass::resetWorkerStateForNewJob();
        } catch (Throwable $throwable) {
            throw new WorkerStateResetFailedException(
                "The reset of $resetClass failed: " . $throwable->getMessage(),
                0,
                $throwable
            );
        }
        try {
            foreach ($this->workerStateResetters as $workerStateResetter) {
                try {
                    $workerStateResetter->resetWorkerStateForNewJob();
                } catch (Throwable $throwable) {
                    throw new WorkerStateResetFailedException(
                        'The worker state resetter ' . $workerStateResetter::class . ' failed: ' . $throwable->getMessage(),
                        0,
                        $throwable
                    );
                }
            }
        } catch (WorkerStateResetFailedException $workerStateResetFailedException) {
            throw $workerStateResetFailedException;
        } catch (Throwable $throwable) {
            throw new WorkerStateResetFailedException(
                'The worker state resetters cannot be instantiated: ' . $throwable->getMessage(),
                0,
                $throwable
            );
        }
        try {
            $this->servicesThrowErrorsResetter?->resetThrowErrorsOfInstantiatedServices();
        } catch (Throwable $throwable) {
            throw new WorkerStateResetFailedException(
                'The throwErrors reset of the services failed: ' . $throwable->getMessage(),
                0,
                $throwable
            );
        }
        $this->noteScopeOfWorkerState();
    }

    /**
     * Whether the active scope key differs from the one the process state belongs to — the state may hold data of
     * another scope. False in a process that never sets a scope.
     */
    public function isScopeChangedSinceLastReset(): bool
    {
        return EntityManagerFactory::getActiveScopeKey() !== $this->scopeKeyOfWorkerState;
    }

    /** Notes the active scope key as the one the process state belongs to */
    public function noteScopeOfWorkerState(): void
    {
        $this->scopeKeyOfWorkerState = EntityManagerFactory::getActiveScopeKey();
    }

    /** The scope key the process state belongs to; null = none (or no scope ever active) */
    public function getScopeKeyOfWorkerState(): ?string
    {
        return $this->scopeKeyOfWorkerState;
    }
}
