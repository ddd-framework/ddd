<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB;

use DDD\Domain\Base\Repo\DB\DBEntitySet;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A set repository that overrides applyQueryOptions() or applyQueryOptionsForCount() gets its override called:
 * find() and the count go through static::, not self:: (before 3.63.2, a subclass override was silently ignored).
 */
class DBEntitySetLateStaticQueryOptionsTest extends TestCase
{
    public function testFindAndCountCallTheQueryOptionsMethodsThroughLateStaticBinding(): void
    {
        $sourceCode = (string)file_get_contents((string)(new ReflectionClass(DBEntitySet::class))->getFileName());

        $this->assertDoesNotMatchRegularExpression('/self::applyQueryOptions(ForCount)?\(/', $sourceCode);
        $this->assertStringContainsString('static::applyQueryOptions($queryBuilder)', $sourceCode);
        $this->assertStringContainsString('static::applyQueryOptionsForCount($queryBuilder)', $sourceCode);
    }
}
