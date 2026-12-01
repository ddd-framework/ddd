<?php

declare(strict_types=1);

namespace DDD\Testing\Modules;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every concrete DB repository of a package ships the Doctrine model its `BASE_ORM_MODEL` names. An application that
 * installs the package without running its post-update scripts (an image built with `--no-scripts`) never generates
 * the models, so a model missing from the package is a class that does not exist at runtime. One subclass in every
 * package suite:
 *
 *   class ShippedDoctrineModelsTest extends \DDD\Testing\Modules\ShippedDoctrineModelsTestCase
 *   {
 *       protected function getPackageRootDirectory(): string { return dirname(__DIR__); }
 *   }
 *
 * The repositories are read as source files (no repository class is loaded): a file `DB*.php` below `src/` that is
 * not abstract and declares `BASE_ORM_MODEL = <Model>::class`. The model is resolved through the file's namespace and
 * `use` statements (grouped imports are not read) and must exist for the suite's autoloader (`class_exists()`).
 */
abstract class ShippedDoctrineModelsTestCase extends TestCase
{
    /**
     * @return string The package root (holds `src/`)
     */
    abstract protected function getPackageRootDirectory(): string;

    public function testEveryDatabaseRepositoryShipsItsModel(): void
    {
        $sourceDirectory = rtrim($this->getPackageRootDirectory(), '/') . '/src';
        $repositoriesWithoutModel = [];
        foreach ($this->findRepositoryFiles($sourceDirectory) as $repositoryFile) {
            $modelClass = $this->findNamedModelClass((string)file_get_contents($repositoryFile));
            if ($modelClass !== null && !class_exists($modelClass)) {
                $repositoriesWithoutModel[] = substr($repositoryFile, strlen($sourceDirectory) + 1) . ' → ' . $modelClass;
            }
        }
        self::assertSame(
            [],
            $repositoriesWithoutModel,
            "Generate the model with the package's empty table prefix (app:generate-doctrine-models-for-entities) and commit it:\n"
            . implode("\n", $repositoriesWithoutModel)
        );
    }

    /**
     * @return string[] The `DB*.php` files below the source directory that are no model
     */
    protected function findRepositoryFiles(string $sourceDirectory): array
    {
        $repositoryFiles = [];
        if (!is_dir($sourceDirectory)) {
            return $repositoryFiles;
        }
        $directoryIterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sourceDirectory, FilesystemIterator::SKIP_DOTS));
        /** @var SplFileInfo $sourceFile */
        foreach ($directoryIterator as $sourceFile) {
            $fileName = $sourceFile->getFilename();
            if (str_starts_with($fileName, 'DB') && str_ends_with($fileName, '.php') && !str_ends_with($fileName, 'Model.php')) {
                $repositoryFiles[] = $sourceFile->getPathname();
            }
        }
        sort($repositoryFiles);
        return $repositoryFiles;
    }

    /**
     * The fully qualified model class a concrete repository names in `BASE_ORM_MODEL`; null for an abstract class or a
     * file without the constant.
     */
    protected function findNamedModelClass(string $sourceCode): ?string
    {
        if (preg_match('/^\s*abstract\s+class\s/m', $sourceCode) === 1) {
            return null;
        }
        if (preg_match('/const\s+(?:string\s+)?BASE_ORM_MODEL\s*=\s*\\\\?([\w\\\\]+)::class/', $sourceCode, $constantMatch) !== 1) {
            return null;
        }
        $namedClass = $constantMatch[1];
        if (preg_match('/=\s*\\\\/', $constantMatch[0]) === 1) {
            return ltrim($namedClass, '\\');
        }
        if (str_contains($namedClass, '\\')) {
            [$firstSegment, $restOfName] = explode('\\', $namedClass, 2);
            $resolvedFirstSegment = $this->resolveImportedName($sourceCode, $firstSegment);
            return $resolvedFirstSegment . '\\' . $restOfName;
        }
        return $this->resolveImportedName($sourceCode, $namedClass);
    }

    /** A short name through the file's `use` statements, else below the file's namespace. */
    protected function resolveImportedName(string $sourceCode, string $namedClass): string
    {
        if (preg_match('/^use\s+([\w\\\\]+\\\\' . preg_quote($namedClass, '/') . ');/m', $sourceCode, $useMatch) === 1) {
            return $useMatch[1];
        }
        if (preg_match('/^use\s+([\w\\\\]+)\s+as\s+' . preg_quote($namedClass, '/') . ';/m', $sourceCode, $aliasMatch) === 1) {
            return $aliasMatch[1];
        }
        if (preg_match('/^namespace\s+([\w\\\\]+);/m', $sourceCode, $namespaceMatch) === 1) {
            return $namespaceMatch[1] . '\\' . $namedClass;
        }
        return $namedClass;
    }
}
