<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Logging;

use DDD\Infrastructure\Logging\IssuesLogSettings;
use DDD\Infrastructure\Services\IssuesLogService;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RouterInterface;

/**
 * Context values of the process (e.g. the tenant a worker serves) go into every issue event until removed; the
 * context of a single call wins over them.
 */
class IssuesLogContextValuesTest extends TestCase
{
    protected function setUp(): void
    {
        IssuesLogService::setSettings(new IssuesLogSettings());
    }

    protected function tearDown(): void
    {
        IssuesLogService::setSettings(null);
    }

    public function testAContextValueIsInEveryEventUntilRemoved(): void
    {
        $testHandler = new TestHandler();
        $issuesLogService = new IssuesLogService(new Logger('issues', [$testHandler]), new RequestStack(), $this->createMock(RouterInterface::class));

        $issuesLogService->setContextValue('tenant', 'tenant-a');
        $this->assertSame(['tenant' => 'tenant-a'], $issuesLogService->getContextValues());
        $issuesLogService->logThrowable(new RuntimeException('first'));
        $issuesLogService->logThrowable(new RuntimeException('second'), additionalContext: ['tenant' => 'from-the-call']);
        $issuesLogService->setContextValue('tenant', null);
        $issuesLogService->logThrowable(new RuntimeException('third'));

        $records = $testHandler->getRecords();
        $this->assertSame('tenant-a', $records[0]->context['tenant']);
        $this->assertSame('from-the-call', $records[1]->context['tenant']);
        $this->assertArrayNotHasKey('tenant', $records[2]->context);
        $this->assertSame([], $issuesLogService->getContextValues());
    }
}
