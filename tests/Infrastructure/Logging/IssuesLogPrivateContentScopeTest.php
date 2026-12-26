<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Logging;

use DDD\Domain\Common\Entities\Issues\Client\ClientIssueContext;
use DDD\Domain\Common\Entities\Issues\Client\ClientIssueEvent;
use DDD\Domain\Common\Entities\Issues\Client\ClientIssueEvents;
use DDD\Domain\Common\Entities\Issues\Client\ClientIssueReport;
use DDD\Infrastructure\Logging\IssuesLogSettings;
use DDD\Infrastructure\Services\IssuesLogService;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RouterInterface;

/** While private content is worked on, an issue carries its class and place only, never the content it may quote */
class IssuesLogPrivateContentScopeTest extends TestCase
{
    protected const string PRIVATE_MARKER = 'PRIVATE-CONTENT-MARKER-7f3a';

    protected TestHandler $testHandler;

    protected IssuesLogService $issuesLogService;

    protected function setUp(): void
    {
        IssuesLogService::setSettings(new IssuesLogSettings());
        $this->testHandler = new TestHandler();
        $this->issuesLogService = new IssuesLogService(new Logger('issues', [$this->testHandler]), new RequestStack(), $this->createMock(RouterInterface::class));
    }

    protected function tearDown(): void
    {
        IssuesLogService::setSettings(null);
    }

    public function testAnIssueInsideTheScopeCarriesNoTextOfTheContent(): void
    {
        $scopeOpenBefore = $this->issuesLogService->enterPrivateContentScope();
        try {
            $this->issuesLogService->logThrowable(
                new RuntimeException('Could not parse ' . self::PRIVATE_MARKER, 0, new RuntimeException('cause ' . self::PRIVATE_MARKER)),
                additionalContext: ['conversationId' => 42, 'account.id' => 7, 'note' => self::PRIVATE_MARKER, 'messenger.attempt' => 2],
                includeFullStackTrace: true
            );
        } finally {
            $this->issuesLogService->restorePrivateContentScope($scopeOpenBefore);
        }

        $record = $this->testHandler->getRecords()[0];
        $this->assertStringNotContainsString(self::PRIVATE_MARKER, $record->message . json_encode($record->context));
        $this->assertMatchesRegularExpression('/^RuntimeException at .+IssuesLogPrivateContentScopeTest\.php:\d+$/', $record->message);
        $this->assertSame(42, $record->context['conversationId']);
        $this->assertSame(7, $record->context['account.id']);
        $this->assertSame(2, $record->context['messenger.attempt']);
        $this->assertArrayNotHasKey('note', $record->context);
        $this->assertArrayNotHasKey('error.full_stack_trace', $record->context);
        $this->assertSame(RuntimeException::class, $record->context['error.causes'][0]['type']);
        $this->assertFalse($this->issuesLogService->isPrivateContentScopeOpen());
    }

    public function testTheGroupOfAnIssueIsTheSameInsideAndOutsideTheScope(): void
    {
        $throwableOutside = $this->buildThrowableAtOnePlace('outside');
        $throwableInside = $this->buildThrowableAtOnePlace('inside ' . self::PRIVATE_MARKER);

        $this->issuesLogService->logThrowable($throwableOutside);
        $scopeOpenBefore = $this->issuesLogService->enterPrivateContentScope();
        $this->issuesLogService->logThrowable($throwableInside);
        $this->issuesLogService->restorePrivateContentScope($scopeOpenBefore);

        $records = $this->testHandler->getRecords();
        $this->assertSame($records[0]->context['error.group_hash'], $records[1]->context['error.group_hash']);
        $this->assertStringContainsString('outside', $records[0]->message);
    }

    public function testScopesNestAndOutsideAnIssueKeepsItsText(): void
    {
        $outerBefore = $this->issuesLogService->enterPrivateContentScope();
        $innerBefore = $this->issuesLogService->enterPrivateContentScope();
        $this->issuesLogService->restorePrivateContentScope($innerBefore);
        $this->assertTrue($this->issuesLogService->isPrivateContentScopeOpen());
        $this->issuesLogService->restorePrivateContentScope($outerBefore);

        $this->issuesLogService->logThrowable(new RuntimeException('visible text'));

        $this->assertFalse($outerBefore);
        $this->assertSame('RuntimeException: visible text', $this->testHandler->getRecords()[0]->message);
    }

    public function testAClientIssueInsideTheScopeKeepsItsNameOnly(): void
    {
        $clientIssueReport = new ClientIssueReport();
        $clientIssueReport->client = new ClientIssueContext();
        $clientIssueReport->client->runtime = ClientIssueContext::RUNTIME_BROWSER;
        $clientIssueEvent = new ClientIssueEvent();
        $clientIssueEvent->kind = ClientIssueEvent::KIND_ERROR;
        $clientIssueEvent->level = ClientIssueEvent::LEVEL_ERROR;
        $clientIssueEvent->name = 'TypeError';
        $clientIssueEvent->message = 'Cannot read ' . self::PRIVATE_MARKER;
        $clientIssueReport->events = new ClientIssueEvents();
        $clientIssueReport->events->add($clientIssueEvent);

        $scopeOpenBefore = $this->issuesLogService->enterPrivateContentScope();
        $this->issuesLogService->logClientIssue($clientIssueReport, IssuesLogService::LOG_MESSAGE_SECTION_WEB);
        $this->issuesLogService->restorePrivateContentScope($scopeOpenBefore);

        $record = $this->testHandler->getRecords()[0];
        $this->assertSame('TypeError', $record->message);
        $this->assertStringNotContainsString(self::PRIVATE_MARKER, json_encode($record->context));
    }

    public function testTheProcessValuesKeepOnlyIdsInsideTheScope(): void
    {
        $this->issuesLogService->setContextValue('tenantId', 'tenant-a');
        $this->issuesLogService->setContextValue('lastQuery', self::PRIVATE_MARKER);

        $scopeOpenBefore = $this->issuesLogService->enterPrivateContentScope();
        $this->issuesLogService->logThrowable(new RuntimeException('x'));
        $this->issuesLogService->restorePrivateContentScope($scopeOpenBefore);

        $record = $this->testHandler->getRecords()[0];
        $this->assertSame('tenant-a', $record->context['tenantId']);
        $this->assertArrayNotHasKey('lastQuery', $record->context);
    }

    public function testAThrowableLeavingPrivateWorkIsLoggedWithoutTextAfterTheScope(): void
    {
        $escapedThrowable = null;
        try {
            $this->issuesLogService->runInPrivateContentScope(function (): void {
                throw new RuntimeException('failed on ' . self::PRIVATE_MARKER);
            });
        } catch (RuntimeException $runtimeException) {
            $escapedThrowable = $runtimeException;
        }

        $this->assertFalse($this->issuesLogService->isPrivateContentScopeOpen());
        $this->assertTrue(IssuesLogService::isPrivateContentThrowable($escapedThrowable));
        $this->issuesLogService->logThrowable($escapedThrowable);
        $record = $this->testHandler->getRecords()[0];
        $this->assertStringNotContainsString(self::PRIVATE_MARKER, $record->message . json_encode($record->context));
        $this->assertStringNotContainsString(self::PRIVATE_MARKER, $this->issuesLogService->describeThrowableForRecord($escapedThrowable));
        $this->assertSame('plain', $this->issuesLogService->describeThrowableForRecord(new RuntimeException('plain')));
    }

    protected function buildThrowableAtOnePlace(string $message): RuntimeException
    {
        return new RuntimeException($message);
    }
}
