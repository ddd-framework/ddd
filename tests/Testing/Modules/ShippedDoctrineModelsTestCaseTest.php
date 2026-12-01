<?php

declare(strict_types=1);

namespace DDD\Tests\Testing\Modules;

use DDD\Testing\Modules\ShippedDoctrineModelsTestCase;
use PHPUnit\Framework\TestCase;

/** How the shipped-models check reads a repository's source */
class ShippedDoctrineModelsTestCaseTest extends TestCase
{
    protected function buildChecker(): ShippedDoctrineModelsTestCase
    {
        return new class ('probe') extends ShippedDoctrineModelsTestCase {
            protected function getPackageRootDirectory(): string
            {
                return __DIR__;
            }

            public function findNamedModelClassOf(string $sourceCode): ?string
            {
                return $this->findNamedModelClass($sourceCode);
            }
        };
    }

    public function testTheModelIsResolvedThroughTheNamespaceAndTheUseStatements(): void
    {
        $checker = $this->buildChecker();
        $sameNamespace = "<?php\nnamespace Vendor\\Repo\\DB\\Logs;\nclass DBLog extends DBEntity\n{\n    public const string BASE_ORM_MODEL = DBLogModel::class;\n}\n";
        self::assertSame('Vendor\\Repo\\DB\\Logs\\DBLogModel', $checker->findNamedModelClassOf($sameNamespace));
        $imported = "<?php\nnamespace Vendor\\Repo\\DB\\Logs;\nuse Other\\Models\\DBLogModel;\nclass DBLog extends DBEntity\n{\n    public const string BASE_ORM_MODEL = DBLogModel::class;\n}\n";
        self::assertSame('Other\\Models\\DBLogModel', $checker->findNamedModelClassOf($imported));
        $qualified = "<?php\nnamespace Vendor\\Repo;\nclass DBLog extends DBEntity\n{\n    public const BASE_ORM_MODEL = \\Other\\DBLogModel::class;\n}\n";
        self::assertSame('Other\\DBLogModel', $checker->findNamedModelClassOf($qualified));
        $partlyQualified = "<?php\nnamespace Vendor\\Repo;\nuse Other\\Models;\nclass DBLog extends DBEntity\n{\n    public const string BASE_ORM_MODEL = Models\\DBLogModel::class;\n}\n";
        self::assertSame('Other\\Models\\DBLogModel', $checker->findNamedModelClassOf($partlyQualified));
        $belowTheNamespace = "<?php\nnamespace Vendor\\Repo;\nclass DBLog extends DBEntity\n{\n    public const string BASE_ORM_MODEL = Logs\\DBLogModel::class;\n}\n";
        self::assertSame('Vendor\\Repo\\Logs\\DBLogModel', $checker->findNamedModelClassOf($belowTheNamespace));
    }

    public function testAnAbstractRepositoryOrOneWithoutTheConstantNamesNoModel(): void
    {
        $checker = $this->buildChecker();
        self::assertNull($checker->findNamedModelClassOf("<?php\nnamespace V;\nabstract class DBBase extends DBEntity\n{\n    public const string BASE_ORM_MODEL = DBBaseModel::class;\n}\n"));
        self::assertNull($checker->findNamedModelClassOf("<?php\nnamespace V;\nclass DBLogs extends DBEntitySet\n{\n}\n"));
    }
}
