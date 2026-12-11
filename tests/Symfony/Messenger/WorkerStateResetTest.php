<?php

declare(strict_types=1);

namespace DDD\Tests\Symfony\Messenger;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Symfony\Messenger\Exceptions\WorkerStateResetFailedException;
use DDD\Symfony\Messenger\Middleware\FreshWorkerStateMiddleware;
use DDD\Symfony\Messenger\WorkerStateReset;
use DDD\Tests\Symfony\Messenger\Fixtures\FailingWorkerStateResetter;
use DDD\Tests\Symfony\Messenger\Fixtures\ScopeResetProbeHandler;
use DDD\Tests\Symfony\Messenger\Fixtures\ScopeResetProbeMessage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Handler\HandlersLocatorInterface;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Middleware\StackMiddleware;
use Symfony\Component\Messenger\Stamp\ConsumedByWorkerStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * A worker whose active database scope changed between two jobs resets its state fail-closed: every part must
 * succeed, the handler's opt-out does not count, a failure stops the job. A worker that never switches keeps the
 * fail-soft per-job reset.
 */
class WorkerStateResetTest extends TestCase
{
    protected function setUp(): void
    {
        ScopeResetProbeHandler::$resetCalls = 0;
        ScopeResetProbeHandler::$failReset = false;
        EntityManagerFactory::setActiveScope(null);
    }

    protected function tearDown(): void
    {
        EntityManagerFactory::setActiveScope(null);
    }

    protected function handlersLocator(): HandlersLocatorInterface
    {
        return new class () implements HandlersLocatorInterface {
            public function getHandlers(Envelope $envelope): iterable
            {
                yield new HandlerDescriptor([ScopeResetProbeHandler::class, 'resetWorkerStateForNewJob']);
            }
        };
    }

    /** @return bool whether the job ran */
    protected function consume(FreshWorkerStateMiddleware $freshWorkerStateMiddleware): bool
    {
        $jobRan = false;
        $terminator = new class ($jobRan) implements MiddlewareInterface {
            public function __construct(protected bool &$jobRan)
            {
            }

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                $this->jobRan = true;
                return $envelope;
            }
        };
        $freshWorkerStateMiddleware->handle(
            new Envelope(new ScopeResetProbeMessage(), [new ReceivedStamp('async'), new ConsumedByWorkerStamp()]),
            new StackMiddleware([$freshWorkerStateMiddleware, $terminator])
        );
        return $jobRan;
    }

    public function testWithoutAScopeSwitchTheHandlersOptOutHoldsAndNothingIsReset(): void
    {
        $this->assertTrue($this->consume(new FreshWorkerStateMiddleware($this->handlersLocator())));
        $this->assertSame(0, ScopeResetProbeHandler::$resetCalls);
    }

    public function testAScopeSwitchResetsEvenAHandlerThatOptedOutOnceForTheSwitch(): void
    {
        $workerStateReset = new WorkerStateReset();
        $freshWorkerStateMiddleware = new FreshWorkerStateMiddleware($this->handlersLocator(), null, [], $workerStateReset);

        EntityManagerFactory::setActiveScope('TENANT_A');
        $this->assertTrue($workerStateReset->isScopeChangedSinceLastReset());
        $this->assertTrue($this->consume($freshWorkerStateMiddleware));
        $this->assertSame(1, ScopeResetProbeHandler::$resetCalls);
        $this->assertSame('TENANT_A', $workerStateReset->getScopeKeyOfWorkerState());

        // the next job of the same scope: no second reset
        $this->assertTrue($this->consume($freshWorkerStateMiddleware));
        $this->assertSame(1, ScopeResetProbeHandler::$resetCalls);

        EntityManagerFactory::setActiveScope('TENANT_B', 'g2');
        $this->assertTrue($this->consume($freshWorkerStateMiddleware));
        $this->assertSame(2, ScopeResetProbeHandler::$resetCalls);
        $this->assertSame('TENANT_B@g2', $workerStateReset->getScopeKeyOfWorkerState());
    }

    public function testAFailedHandlerResetAfterAScopeSwitchStopsTheJob(): void
    {
        $workerStateReset = new WorkerStateReset();
        $freshWorkerStateMiddleware = new FreshWorkerStateMiddleware($this->handlersLocator(), null, [], $workerStateReset);
        ScopeResetProbeHandler::$failReset = true;
        EntityManagerFactory::setActiveScope('TENANT_A');

        try {
            $this->consume($freshWorkerStateMiddleware);
            $this->fail('the job must not run on a half-reset state');
        } catch (WorkerStateResetFailedException $workerStateResetFailedException) {
            $this->assertStringContainsString('reset failed', $workerStateResetFailedException->getMessage());
        }
        // not noted: the next job tries again
        $this->assertTrue($workerStateReset->isScopeChangedSinceLastReset());
    }

    public function testAFailedResetterAfterAScopeSwitchStopsTheJobButNotWithoutASwitch(): void
    {
        $failingWorkerStateResetter = new FailingWorkerStateResetter();
        $workerStateReset = new WorkerStateReset(null, [$failingWorkerStateResetter]);
        $freshWorkerStateMiddleware = new FreshWorkerStateMiddleware(null, null, [$failingWorkerStateResetter], $workerStateReset);

        // no switch: fail-soft as before
        $this->assertTrue($this->consume($freshWorkerStateMiddleware));
        $this->assertSame(1, $failingWorkerStateResetter->resetCalls);

        EntityManagerFactory::setActiveScope('TENANT_A');
        $this->expectException(WorkerStateResetFailedException::class);
        $this->consume($freshWorkerStateMiddleware);
    }
}
