<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Common\Services;

use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Repo\DB\Database\DatabaseModel;
use DDD\Domain\Base\Repo\DatabaseRepoEntity;
use DDD\Domain\Common\Entities\Crons\Cron;
use DDD\Domain\Common\Entities\Issues\Issue;
use DDD\Domain\Common\Entities\Roles\Role;
use DDD\Domain\Common\Services\ChangeHistoryUpdatedTimeBackfillService;
use DDD\Domain\Common\Services\EntityModelGeneratorService;
use DDD\Infrastructure\Libs\Config;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/** Which tables the backfill of the ChangeHistory `updated` column covers (the writes: integration suite) */
class ChangeHistoryUpdatedTimeBackfillServiceTest extends TestCase
{
    protected array $configTreeBefore = [];

    protected string $errorLogBefore = '';

    protected function setUp(): void
    {
        $configTreeProperty = new ReflectionProperty(Config::class, 'configTree');
        $this->configTreeBefore = $configTreeProperty->isInitialized() ? $configTreeProperty->getValue() : [];
        $this->errorLogBefore = (string)ini_get('error_log');
        ini_set('error_log', '/dev/null');
        if (!isset(LazyLoadRepo::$defaultRepoType)) {
            LazyLoadRepo::setDafaultRepoType(LazyLoadRepo::DB);
        }
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(Config::class, 'configTree'))->setValue(null, $this->configTreeBefore);
        ini_set('error_log', $this->errorLogBefore);
        EntityModelGeneratorService::invalidateCache();
        DatabaseRepoEntity::forgetTableExclusionChecks();
    }

    public function testTheTablesOfEntitiesWithChangeHistoryAreCovered(): void
    {
        $sqlTableNames = (new ChangeHistoryUpdatedTimeBackfillService())->getSqlTableNamesWithChangeHistory();

        self::assertContains(DatabaseModel::fromEntityClass(Cron::class)->sqlTableName, $sqlTableNames);
        self::assertContains(DatabaseModel::fromEntityClass(Issue::class)->sqlTableName, $sqlTableNames);
        self::assertNotContains(DatabaseModel::fromEntityClass(Role::class)->sqlTableName, $sqlTableNames);
        $sortedSqlTableNames = $sqlTableNames;
        sort($sortedSqlTableNames);
        self::assertSame($sortedSqlTableNames, $sqlTableNames);
    }

    public function testARestrictionAndTheExcludedTablesNarrowTheList(): void
    {
        $cronSqlTableName = DatabaseModel::fromEntityClass(Cron::class)->sqlTableName;
        $issueSqlTableName = DatabaseModel::fromEntityClass(Issue::class)->sqlTableName;
        $changeHistoryUpdatedTimeBackfillService = new ChangeHistoryUpdatedTimeBackfillService();

        self::assertSame(
            [$cronSqlTableName],
            $changeHistoryUpdatedTimeBackfillService->getSqlTableNamesWithChangeHistory([$cronSqlTableName, 'NoSuchTable'])
        );

        $configTree = $this->configTreeBefore;
        $configTree['Base']['Repo']['database'] = ['excludedTables' => [Cron::class]];
        (new ReflectionProperty(Config::class, 'configTree'))->setValue(null, $configTree);
        EntityModelGeneratorService::invalidateCache();
        DatabaseRepoEntity::forgetTableExclusionChecks();

        $sqlTableNames = $changeHistoryUpdatedTimeBackfillService->getSqlTableNamesWithChangeHistory();
        self::assertNotContains($cronSqlTableName, $sqlTableNames);
        self::assertContains($issueSqlTableName, $sqlTableNames);
    }
}
