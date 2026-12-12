<?php

declare(strict_types=1);

namespace DDD\Tests\Integration\Issues;

use DDD\Domain\Common\Entities\Charts\TimeInterval;
use DDD\Domain\Common\Entities\Issues\Issue;
use DDD\Domain\Common\Entities\Issues\IssueGroup;
use DDD\Domain\Common\Entities\Issues\IssueGroupsFilter;
use DDD\Domain\Common\Entities\Issues\IssuesJobState;
use DDD\Domain\Common\Services\IssueGroupsService;
use DDD\Domain\Common\Services\IssuesJobStatesService;
use DDD\Domain\Common\Services\IssuesRegistryJobService;
use DDD\Domain\Common\Services\IssuesTrendService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Logging\IssuesQueryEnvironments;
use DDD\Infrastructure\Logging\IssuesRegistrySettings;
use DDD\Infrastructure\Services\DDDService;
use DDD\Symfony\Commands\Common\Issues\IssuesHealth;
use DDD\Symfony\Commands\Common\Issues\IssuesList;
use DDD\Symfony\Commands\Common\Issues\IssuesResolve;
use DDD\Symfony\Commands\Common\Issues\IssuesSearch;
use DDD\Symfony\Commands\Common\Issues\IssuesShow;
use DDD\Symfony\Commands\Common\Issues\IssuesTrend;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Several environments in one registry (prod, testing, a dev workspace): the key environment + hash, state, seed mode
 * and alerts per environment, a failing environment does not stop the others, the adoption of rows from before
 * environments, the status counts, and the commands' `--environment` / `--workspace`.
 */
class IssuesRegistryEnvironmentsTest extends IssuesRegistryTestCase
{
    /** @var array<string, FakeIssuesQueryBackend> Test fixture: environment → its backend */
    protected array $fakeIssuesQueryBackends = [];

    protected RecordingIssuesAlertWebhookSender $recordingIssuesAlertWebhookSender;

    protected int $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = time();
        $this->fakeIssuesQueryBackends = ['prod' => new FakeIssuesQueryBackend(), 'testing' => new FakeIssuesQueryBackend(), 'dev2' => new FakeIssuesQueryBackend()];
    }

    protected function tearDown(): void
    {
        DDDService::instance()->getService(IssuesRegistryJobService::class)->setSettings(null);
        parent::tearDown();
    }

    protected function createJobService(?string $environmentsJson = null, int $seedHours = 0): IssuesRegistryJobService
    {
        $issuesRegistrySettings = new IssuesRegistrySettings(
            queryBackend: IssuesRegistrySettings::BACKEND_LOKI,
            querySelector: '{job="single"}',
            alertWebhook: 'http://webhook.invalid/hook',
            alertLinkTemplate: 'https://admin.example/issues/{environment}/{group_hash}',
            seedHours: $seedHours,
            queryEnvironments: IssuesQueryEnvironments::fromJson($environmentsJson
                ?? '{"prod": "{workspace=\"prod\"}", "testing": "{workspace=\"testing\"}", "dev2": "{workspace=\"dev2\"}"}'),
            defaultEnvironment: 'prod',
        );
        $this->recordingIssuesAlertWebhookSender = new RecordingIssuesAlertWebhookSender($issuesRegistrySettings);
        // the commands resolve the job service from the container: the same instance
        /** @var IssuesRegistryJobService $issuesRegistryJobService */
        $issuesRegistryJobService = DDDService::instance()->getService(IssuesRegistryJobService::class);
        $issuesRegistryJobService->setSettings($issuesRegistrySettings);
        $issuesRegistryJobService->setAlertWebhookSender($this->recordingIssuesAlertWebhookSender);
        foreach ($issuesRegistrySettings->getQueryEnvironments()->getNames() as $environment) {
            $issuesRegistryJobService->setQueryBackendForEnvironment($environment, $this->fakeIssuesQueryBackends[$environment]);
        }
        return $issuesRegistryJobService;
    }

    protected function getIssueGroupsService(): IssueGroupsService
    {
        static::entityManager()->clear();
        /** @var IssueGroupsService $issueGroupsService */
        $issueGroupsService = IssueGroup::getService();
        return $issueGroupsService;
    }

    /** Runs the callable without rights restrictions */
    protected function withoutRights(callable $callable): mixed
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            return $callable();
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }

    public function testOneHashIsOneGroupPerEnvironment(): void
    {
        $issuesRegistryJobService = $this->createJobService();
        $this->fakeIssuesQueryBackends['prod']->addEvent($this->now - 600, 'group-a', workspace: 'prod', occurrences: 3);
        $this->fakeIssuesQueryBackends['testing']->addEvent($this->now - 600, 'group-a', workspace: 'testing');
        $this->fakeIssuesQueryBackends['dev2']->addEvent($this->now - 600, 'group-b', workspace: 'dev2');

        $issuesRegistryJobResult = $issuesRegistryJobService->run(DateTime::fromTimestamp($this->now));

        self::assertSame(['prod', 'testing', 'dev2'], $issuesRegistryJobResult->environments);
        self::assertSame(3, $issuesRegistryJobResult->groupsCreated);
        self::assertSame(3, $issuesRegistryJobResult->issuesCreated);
        self::assertCount(3, $this->recordingIssuesAlertWebhookSender->sentTexts);
        self::assertStringContainsString(':new: New error [testing]', implode("\n", $this->recordingIssuesAlertWebhookSender->sentTexts));
        self::assertStringContainsString('https://admin.example/issues/prod/group-a', implode("\n", $this->recordingIssuesAlertWebhookSender->sentTexts));
        $this->withoutRights(function (): void {
            $issueGroupsService = $this->getIssueGroupsService();
            $prodGroup = $issueGroupsService->findByGroupHash('group-a', 'prod');
            self::assertSame(3, $prodGroup->eventCount);
            self::assertSame('prod', $prodGroup->workspace);
            self::assertSame(1, $issueGroupsService->findByGroupHash('group-a', 'testing')->eventCount);
            self::assertNull($issueGroupsService->findByGroupHash('group-b', 'prod'));
            self::assertSame(2, $issueGroupsService->findGroupsByGroupHash('group-a')->count());

            // status per environment: resolving prod leaves testing open
            $issueGroupsService->resolve($prodGroup);
            $issueGroupStatusCounts = $this->getIssueGroupsService()->countGroupsByEnvironmentAndStatus();
            self::assertSame(1, $issueGroupStatusCounts->getCount('prod', IssueGroup::STATUS_RESOLVED));
            self::assertSame(0, $issueGroupStatusCounts->getCount('prod', IssueGroup::STATUS_OPEN));
            self::assertSame(1, $issueGroupStatusCounts->getCount('testing', IssueGroup::STATUS_OPEN));
            self::assertSame(2, $issueGroupStatusCounts->getCount(null, IssueGroup::STATUS_OPEN));
            self::assertSame(['dev2', 'prod', 'testing'], $issueGroupStatusCounts->getEnvironments());
            /** @var IssuesJobStatesService $issuesJobStatesService */
            $issuesJobStatesService = IssuesJobState::getService();
            foreach (['prod', 'testing', 'dev2'] as $environment) {
                self::assertNotNull($issuesJobStatesService->getState($environment)->lastSuccessfulRunAt, $environment);
            }
        });
    }

    public function testTheGroupListFiltersPagesAndCountsOnTheDatabase(): void
    {
        $issuesRegistryJobService = $this->createJobService();
        $this->fakeIssuesQueryBackends['prod']->addEvent($this->now - 600, 'group-a', occurrences: 3, message: 'Payment_100% declined', workspace: 'prod');
        $this->fakeIssuesQueryBackends['prod']->addEvent($this->now - 300, 'group-c', occurrences: 1, message: 'Mailer timeout', workspace: 'prod');
        $this->fakeIssuesQueryBackends['testing']->addEvent($this->now - 600, 'group-a', workspace: 'testing');
        $this->fakeIssuesQueryBackends['dev2']->addEvent($this->now - 600, 'group-b', workspace: 'dev2');
        $issuesRegistryJobService->run(DateTime::fromTimestamp($this->now));

        $this->withoutRights(function (): void {
            $issueGroupsService = $this->getIssueGroupsService();
            $groupHashesOf = static fn ($issueGroups): array => array_map(
                static fn (IssueGroup $issueGroup): string => $issueGroup->environment . '/' . $issueGroup->groupHash,
                $issueGroups->getElements()
            );

            $prodAndTesting = new IssueGroupsFilter(environments: ['prod', 'testing'], order: IssueGroupsFilter::ORDER_MOST_EVENTS_FIRST);
            self::assertSame('prod/group-a', $groupHashesOf($issueGroupsService->listGroups($prodAndTesting))[0]);
            self::assertSame(3, $issueGroupsService->countGroups($prodAndTesting));

            $secondPage = new IssueGroupsFilter(limit: 1, environments: ['prod', 'testing'], offset: 1, order: IssueGroupsFilter::ORDER_MOST_EVENTS_FIRST);
            self::assertCount(1, $issueGroupsService->listGroups($secondPage));
            self::assertSame(3, $issueGroupsService->countGroups($secondPage), 'the count ignores paging');

            // LIKE wildcards in the search are literal; the search is case-insensitive
            self::assertSame(['prod/group-a'], $groupHashesOf($issueGroupsService->listGroups(new IssueGroupsFilter(environments: ['prod'], search: 'PAYMENT_100%'))));
            self::assertSame([], $groupHashesOf($issueGroupsService->listGroups(new IssueGroupsFilter(environments: ['prod'], search: 'Payment_1000'))));
            self::assertSame(1, $issueGroupsService->countGroups(new IssueGroupsFilter(environments: ['prod'], search: 'mailer')));

            self::assertSame(0, $issueGroupsService->countGroups(new IssueGroupsFilter(environments: [])));
            self::assertSame(4, $issueGroupsService->countGroups(new IssueGroupsFilter()));
            self::assertSame(0, $issueGroupsService->countGroups(new IssueGroupsFilter(lastSeenSince: DateTime::fromTimestamp($this->now + 3600))));
        });
    }

    public function testSeedModeAndFailuresArePerEnvironment(): void
    {
        $issuesRegistryJobService = $this->createJobService('{"prod": "{workspace=\"prod\"}", "testing": "{workspace=\"testing\"}"}', seedHours: 24);
        $this->fakeIssuesQueryBackends['prod']->addEvent($this->now - 600, 'group-a');
        $issuesRegistryJobService->run(DateTime::fromTimestamp($this->now));
        // a day later: prod is out of seed mode; dev2 joins now and starts its own seed period; testing is down
        $issuesRegistryJobService = $this->createJobService(seedHours: 24);
        $issuesRegistryJobService->setQueryBackendForEnvironment('testing', new FailingIssuesQueryBackend());
        $later = $this->now + 25 * 3600;
        $this->fakeIssuesQueryBackends['prod']->addEvent($later - 300, 'group-new-in-prod');
        $this->fakeIssuesQueryBackends['dev2']->addEvent($later - 300, 'group-new-in-dev2');

        try {
            $issuesRegistryJobService->run(DateTime::fromTimestamp($later));
            self::fail('the failing environment is reported');
        } catch (\RuntimeException $runtimeException) {
            self::assertSame('backend down', $runtimeException->getMessage());
        }

        self::assertCount(1, $this->recordingIssuesAlertWebhookSender->sentTexts);
        self::assertStringContainsString('[prod]', $this->recordingIssuesAlertWebhookSender->sentTexts[0]);
        $this->withoutRights(function (): void {
            self::assertNotNull($this->getIssueGroupsService()->findByGroupHash('group-new-in-dev2', 'dev2'));
            /** @var IssuesJobStatesService $issuesJobStatesService */
            $issuesJobStatesService = IssuesJobState::getService();
            self::assertSame('backend down', $issuesJobStatesService->getState('testing')->lastError);
            self::assertNull($issuesJobStatesService->getState('prod')->lastError);
        });
        $issuesRegistryHealth = $issuesRegistryJobService->getHealth(DateTime::fromTimestamp($later + 60));
        self::assertSame(3, $issuesRegistryHealth->environments->count());
        self::assertTrue($issuesRegistryHealth->jobStalled);
        self::assertStringStartsWith('testing: backend down', (string)$issuesRegistryHealth->lastError);
    }

    public function testOneEnvironmentAdoptsTheRowsFromBeforeEnvironments(): void
    {
        // rows of 3.3: no environment, the job state "default"
        $this->withoutRights(function (): void {
            $issueGroup = new IssueGroup();
            $issueGroup->groupHash = 'group-old';
            $issueGroup->registeredAt = DateTime::fromTimestamp($this->now - 7200);
            $issueGroup->firstSeenAt = $issueGroup->registeredAt;
            $issueGroup->lastSeenAt = $issueGroup->registeredAt;
            $issueGroup = $issueGroup->insert(0);
            $issue = new Issue();
            $issue->issueHash = 'group-old-route:test';
            $issue->issueGroupId = $issueGroup->id;
            $issue->insert(0);
            $issuesJobState = new IssuesJobState();
            $issuesJobState->name = IssuesJobState::DEFAULT_NAME;
            $issuesJobState->activatedAt = DateTime::fromTimestamp($this->now - 30 * 86400);
            $issuesJobState->insert(0);
        });
        $issuesRegistryJobService = $this->createJobService('{"prod": "{workspace=\"prod\"}"}', seedHours: 24);
        $this->fakeIssuesQueryBackends['prod']->addEvent($this->now - 600, 'group-old', issueHash: 'group-old-route:test');

        $issuesRegistryJobResult = $issuesRegistryJobService->run(DateTime::fromTimestamp($this->now));

        // not new (adopted), no new seed period (the old state's activation counts)
        self::assertSame(0, $issuesRegistryJobResult->groupsCreated);
        self::assertSame(0, $issuesRegistryJobResult->issuesCreated);
        self::assertFalse($issuesRegistryJobResult->seedMode);
        $this->withoutRights(function (): void {
            self::assertSame(1, $this->getIssueGroupsService()->findByGroupHash('group-old', 'prod')->eventCount);
            /** @var IssuesJobStatesService $issuesJobStatesService */
            $issuesJobStatesService = IssuesJobState::getService();
            self::assertNull($issuesJobStatesService->getState(IssuesJobState::DEFAULT_NAME)->id);
        });
    }

    public function testCommandsWithEnvironmentAndWorkspace(): void
    {
        $issuesRegistryJobService = $this->createJobService();
        $this->fakeIssuesQueryBackends['prod']->addEvent($this->now - 600, 'group-a', workspace: 'prod');
        $this->fakeIssuesQueryBackends['testing']->addEvent($this->now - 500, 'group-a', workspace: 'testing');
        $this->fakeIssuesQueryBackends['dev2']->addEvent($this->now - 400, 'group-b', workspace: 'dev2');
        $issuesRegistryJobService->run(DateTime::fromTimestamp($this->now));

        $listCommandTester = new CommandTester(new IssuesList());
        self::assertSame(Command::SUCCESS, $listCommandTester->execute(['--environment' => 'dev2', '--format' => 'json']));
        $listPayload = json_decode($listCommandTester->getDisplay(), true);
        self::assertSame(1, $listPayload['count']);
        self::assertSame('dev2', $listPayload['groups'][0]['environment']);
        self::assertSame('dev2', $listPayload['groups'][0]['workspace']);
        self::assertSame('https://admin.example/issues/dev2/group-b', $listPayload['groups'][0]['link']);
        self::assertContains(['environment' => 'testing', 'status' => 'OPEN', 'count' => 1], $listPayload['statusCounts']);

        // a hash in two environments needs --environment
        self::assertSame(Command::INVALID, (new CommandTester(new IssuesShow()))->execute(['groupHash' => 'group-a']));
        $showCommandTester = new CommandTester(new IssuesShow());
        self::assertSame(Command::SUCCESS, $showCommandTester->execute(['groupHash' => 'group-a', '--environment' => 'testing', '--format' => 'json']));
        $showPayload = json_decode($showCommandTester->getDisplay(), true);
        self::assertSame('testing', $showPayload['environment']);
        self::assertSame('testing', $showPayload['workspace']);
        self::assertCount(1, $showPayload['events']);

        $resolveCommandTester = new CommandTester(new IssuesResolve());
        self::assertSame(Command::SUCCESS, $resolveCommandTester->execute(['groupHash' => 'group-a', '--environment' => 'prod', '--format' => 'json']));
        self::assertSame(['groupHash' => 'group-a', 'environment' => 'prod', 'workspace' => 'prod', 'status' => 'RESOLVED'], json_decode($resolveCommandTester->getDisplay(), true));

        $searchCommandTester = new CommandTester(new IssuesSearch());
        self::assertSame(Command::SUCCESS, $searchCommandTester->execute(['--since' => '1h', '--format' => 'json']));
        $searchPayload = json_decode($searchCommandTester->getDisplay(), true);
        self::assertSame(['prod', 'testing', 'dev2'], $searchPayload['environments']);
        self::assertSame(3, $searchPayload['count']);
        self::assertSame('dev2', $searchPayload['events'][0]['issues.environment']);
        $workspaceCommandTester = new CommandTester(new IssuesSearch());
        self::assertSame(Command::SUCCESS, $workspaceCommandTester->execute(['--since' => '1h', '--workspace' => 'testing', '--format' => 'json']));
        $workspacePayload = json_decode($workspaceCommandTester->getDisplay(), true);
        self::assertSame(1, $workspacePayload['count']);
        self::assertSame('testing', $workspacePayload['events'][0]['issues.workspace']);

        $healthCommandTester = new CommandTester(new IssuesHealth());
        $healthCommandTester->execute(['--format' => 'json']);
        self::assertStringContainsString('"environment": "dev2"', $healthCommandTester->getDisplay());
    }

    public function testAGroupSampledFromAnOldLineTakesTheWorkspaceFromANewerOne(): void
    {
        $issuesRegistryJobService = $this->createJobService('{"dev2": "{workspace=\\"dev2\\"}"}');
        // a line from before service.workspace, then a new one
        $this->fakeIssuesQueryBackends['dev2']->addEvent($this->now - 900, 'group-a');
        $this->fakeIssuesQueryBackends['dev2']->addEvent($this->now - 300, 'group-a', workspace: 'dev2');

        $issuesRegistryJobService->run(DateTime::fromTimestamp($this->now));

        $this->withoutRights(function (): void {
            self::assertSame('dev2', $this->getIssueGroupsService()->findByGroupHash('group-a', 'dev2')->workspace);
        });
    }

    public function testTrendPerEnvironmentSummedAndPerGroup(): void
    {
        $this->createJobService();
        $hourStart = intdiv($this->now, 3600) * 3600 - 3600;
        $this->fakeIssuesQueryBackends['prod']->addEvent($hourStart + 60, 'group-a', occurrences: 4);
        $this->fakeIssuesQueryBackends['prod']->addEvent($hourStart + 700, 'group-b', occurrences: 1);
        $this->fakeIssuesQueryBackends['prod']->addEvent($hourStart + 720, 'group-a', level: 'warning');
        $this->fakeIssuesQueryBackends['testing']->addEvent($hourStart + 90, 'group-a', occurrences: 2);
        /** @var IssuesTrendService $issuesTrendService */
        $issuesTrendService = DDDService::instance()->getService(IssuesTrendService::class);
        $issuesTrendService->setCacheEnabled(false);
        $interval = new TimeInterval(DateTime::fromTimestamp($hourStart), DateTime::fromTimestamp($hourStart + 1199));

        $prodTrend = $issuesTrendService->getTrend('prod', null, $interval, 600);
        $allTrend = $issuesTrendService->getTrend(null, null, $interval, 600);
        $groupTrend = $issuesTrendService->getTrend('prod', 'group-a', $interval, 600);

        self::assertSame([$hourStart => 4.0, $hourStart + 600 => 1.0], $prodTrend->getValuesByTimestamp());
        self::assertSame(600, $prodTrend->stepSeconds);
        self::assertSame('prod', $prodTrend->name);
        self::assertSame([$hourStart => 6.0, $hourStart + 600 => 1.0], $allTrend->getValuesByTimestamp());
        self::assertSame('all', $allTrend->name);
        self::assertSame([$hourStart => 4.0, $hourStart + 600 => 0.0], $groupTrend->getValuesByTimestamp());
        self::assertSame('group-a', $groupTrend->name);

        $trendCommandTester = new CommandTester(new IssuesTrend());
        self::assertSame(Command::SUCCESS, $trendCommandTester->execute(['--environment' => 'prod', '--since' => '2h', '--step' => '1h', '--format' => 'json']));
        $payload = json_decode($trendCommandTester->getDisplay(), true);
        self::assertSame(['environment', 'groupHash', 'name', 'interval', 'stepSeconds', 'total', 'values', 'failedEnvironments'], array_keys($payload));
        self::assertSame(['startDate', 'endDate'], array_keys($payload['interval']));
        self::assertSame(3600, $payload['stepSeconds']);
        self::assertSame(5, $payload['total']);
        self::assertSame(['x', 'y'], array_keys($payload['values'][0]));
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:00:00Z$/', $payload['values'][0]['x']);
        self::assertSame(Command::INVALID, (new CommandTester(new IssuesTrend()))->execute(['--step' => 'often']));
        $issuesTrendService->setCacheEnabled(true);
    }

    public function testAWorkspaceSearchReadsOnlyTheEnvironmentsThatCanHoldIt(): void
    {
        $issuesRegistryJobService = $this->createJobService();
        self::assertSame(['dev2'], $issuesRegistryJobService->getEnvironmentNamesForWorkspace('dev2'));
        self::assertSame([], $issuesRegistryJobService->getEnvironmentNamesForWorkspace('xyz'), 'every selector pins another workspace');
        self::assertSame(['prod', 'testing', 'dev2'], $issuesRegistryJobService->getEnvironmentNamesForWorkspace(null));
        $this->fakeIssuesQueryBackends['dev'] = new FakeIssuesQueryBackend();
        $unpinnedJobService = $this->createJobService('{"prod": "{workspace=\"prod\"}", "dev": "{cluster=\"k8s-dev\"}"}');
        self::assertSame(['dev'], $unpinnedJobService->getEnvironmentNamesForWorkspace('ame'), 'the unpinned dev selector can hold it');

        // prod times out — a workspace search for dev2 never asks it
        $this->createJobService();
        $issuesRegistryJobService->setQueryBackendForEnvironment('prod', new FailingIssuesQueryBackend());
        $this->fakeIssuesQueryBackends['dev2']->addEvent(time() - 60, 'group-dev2', workspace: 'dev2');
        $commandTester = new CommandTester(new IssuesSearch());

        self::assertSame(Command::SUCCESS, $commandTester->execute(['--workspace' => 'dev2', '--since' => '1h', '--format' => 'json']));
        $payload = json_decode($commandTester->getDisplay(), true);
        self::assertSame(['dev2'], $payload['environments']);
        self::assertSame(1, $payload['count']);
        self::assertSame([], $payload['failedEnvironments']);
    }

    public function testAFailingEnvironmentIsReportedAndTheOthersStillAnswer(): void
    {
        $issuesRegistryJobService = $this->createJobService();
        $issuesRegistryJobService->setQueryBackendForEnvironment('prod', new FailingIssuesQueryBackend());
        $this->fakeIssuesQueryBackends['testing']->addEvent(time() - 60, 'group-testing');
        $this->fakeIssuesQueryBackends['dev2']->addEvent(time() - 120, 'group-dev2');

        $searchCommandTester = new CommandTester(new IssuesSearch());
        self::assertSame(Command::SUCCESS, $searchCommandTester->execute(['--since' => '1h', '--format' => 'json'], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('environment prod failed', $searchCommandTester->getErrorOutput());
        $searchPayload = json_decode($searchCommandTester->getDisplay(), true);
        self::assertSame(2, $searchPayload['count']);
        self::assertSame([['environment' => 'prod', 'error' => 'backend down']], $searchPayload['failedEnvironments']);

        /** @var IssuesTrendService $issuesTrendService */
        $issuesTrendService = DDDService::instance()->getService(IssuesTrendService::class);
        $issuesTrendService->setCacheEnabled(false);
        $trendCommandTester = new CommandTester(new IssuesTrend());
        self::assertSame(Command::SUCCESS, $trendCommandTester->execute(['--since' => '1h', '--format' => 'json'], ['capture_stderr_separately' => true]));
        $trendPayload = json_decode($trendCommandTester->getDisplay(), true);
        self::assertSame(2, $trendPayload['total']);
        self::assertSame('prod', $trendPayload['failedEnvironments'][0]['environment']);

        // every searched environment failed: the command fails
        $failingCommandTester = new CommandTester(new IssuesSearch());
        self::assertSame(Command::FAILURE, $failingCommandTester->execute(['--environment' => 'prod', '--format' => 'json'], ['capture_stderr_separately' => true]));
        self::assertSame('prod', json_decode($failingCommandTester->getDisplay(), true)['failedEnvironments'][0]['environment']);
    }
}
