<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB;

use DDD\Domain\Base\Repo\DatabaseRepoEntity;
use DDD\Domain\Base\Repo\DB\DBEntitySet;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A repository that overrides one of the static hooks of the base repositories gets its override called: the base
 * classes call them through static::, not self:: (before 3.63.2, a subclass override was silently ignored).
 */
class DBEntitySetLateStaticQueryOptionsTest extends TestCase
{
    public function testFindAndCountCallTheQueryOptionsMethodsThroughLateStaticBinding(): void
    {
        $sourceCode = $this->getSourceCodeOfClass(DBEntitySet::class);

        $this->assertDoesNotMatchRegularExpression('/self::applyQueryOptions(ForCount)?\(/', $sourceCode);
        $this->assertStringContainsString('static::applyQueryOptions($queryBuilder)', $sourceCode);
        $this->assertStringContainsString('static::applyQueryOptionsForCount($queryBuilder)', $sourceCode);
    }

    public function testSetRepositoryCallsItsModelAndLazyloadHooksThroughLateStaticBinding(): void
    {
        $sourceCode = $this->getSourceCodeOfClass(DBEntitySet::class);

        $this->assertDoesNotMatchRegularExpression(
            '/self::(getBaseModel|getBaseModelAlias|getQueryBuilderForLazyload|resolveInverseForeignKeyColumnFromOrmModel)\(/',
            $sourceCode
        );
    }

    public function testUpdateAndDeleteCallTheRolesCheckAndQueryBuilderThroughLateStaticBinding(): void
    {
        $sourceCode = $this->getSourceCodeOfClass(DatabaseRepoEntity::class);

        $this->assertDoesNotMatchRegularExpression('/self::(canUpdateOrDeleteBasedOnRoles|createQueryBuilder)\(/', $sourceCode);
        $this->assertSame(2, substr_count($sourceCode, 'static::canUpdateOrDeleteBasedOnRoles()'));
    }

    protected function getSourceCodeOfClass(string $className): string
    {
        return (string)file_get_contents((string)(new ReflectionClass($className))->getFileName());
    }
}
