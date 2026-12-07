<?php

declare(strict_types=1);

namespace DDD\Tools\Knowledge;

use FilesystemIterator;
use ReflectionClass;
use JsonException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Which public symbols are new since a ref, and which of them the knowledge names nowhere.
 *
 * New symbols: classes, interfaces, traits and enums declared in files added below `src/` and `tools/` (a console command's class
 * counts by its command name); console command names
 * (`#[AsCommand(name: '…')]` / `#[AsCommand('…')]`) of `src/` that the ref did not have; names of a `public-api.json`
 * (npm packages: `{"<subpath>": {"values": [], "types": []}}`) and subpaths of a `package.json` `exports` that the ref
 * did not have; public members new since the ref on classes the ref had ({@see collectNewPublicMembers()}). A symbol
 * is covered when a knowledge file names it as a word; a member as `Class::method()` (or `Class::method`),
 * `Class::$property`, `Class::CONSTANT`.
 */
class KnowledgeCoverage
{
    public const string PHP_DECLARATION_PATTERN = '/^\s*(?:(?:abstract|final|readonly)\s+)*(?:class|interface|trait|enum)\s+([A-Za-z_][A-Za-z0-9_]*)/m';

    public const string CONSOLE_COMMAND_PATTERN = '/#\[AsCommand\(\s*(?:name:\s*)?[\'"]([a-z0-9][a-z0-9:._-]*)[\'"]/i';

    /** Folders never entered when the package's files are listed */
    public const array EXCLUDED_DIRECTORY_NAMES = ['vendor', 'node_modules', '.git', 'dist', 'var', 'coverage', '.cache'];

    public KnowledgeSymbols $newSymbols;

    public KnowledgeSymbols $coveredSymbols;

    public KnowledgeSymbols $excludedSymbols;

    public KnowledgeSymbols $uncoveredSymbols;

    public KnowledgeSymbols $usedExceptionPatterns;

    /** The new public members of classes the ref had (`Class::method()`, `Class::$property`, `Class::CONSTANT`) */
    public KnowledgeSymbols $newMemberSymbols;

    /** The code index used to tell inherited members; built on first need, reused by the consistency check */
    public ?KnowledgeCodeIndex $knowledgeCodeIndex = null;

    /** @var KnowledgePhpClasses[] Classes read from a file for the inheritance lookup, by path (a cache) */
    protected array $phpClassesByPathname = [];

    public function __construct(public string $sinceRef)
    {
        $this->newSymbols = new KnowledgeSymbols();
        $this->coveredSymbols = new KnowledgeSymbols();
        $this->excludedSymbols = new KnowledgeSymbols();
        $this->uncoveredSymbols = new KnowledgeSymbols();
        $this->usedExceptionPatterns = new KnowledgeSymbols();
        $this->newMemberSymbols = new KnowledgeSymbols();
    }

    public static function fromPackage(
        string $packageRoot,
        string $sinceRef,
        KnowledgeSettings $knowledgeSettings,
        KnowledgeText $knowledgeText,
        ?KnowledgeCodeIndex $knowledgeCodeIndex = null
    ): static {
        $knowledgeCoverage = new static($sinceRef);
        $knowledgeCoverage->knowledgeCodeIndex = $knowledgeCodeIndex;
        $knowledgeGit = new KnowledgeGit($packageRoot);
        $knowledgeCoverage->collectNewPhpDeclarations($packageRoot, $knowledgeGit);
        $knowledgeCoverage->collectNewConsoleCommands($packageRoot, $knowledgeGit);
        $knowledgeCoverage->collectNewNpmExports($packageRoot, $knowledgeGit);
        $knowledgeCoverage->collectNewPublicMembers($packageRoot, $knowledgeGit);
        foreach ($knowledgeCoverage->newSymbols->getSymbols() as $symbol) {
            $origin = (string)$knowledgeCoverage->newSymbols->findOriginOfSymbol($symbol);
            $isMember = $knowledgeCoverage->newMemberSymbols->hasSymbol($symbol);
            // a member is left out by its own pattern or by its class's (a class left out takes its members with it)
            $exceptionPattern = $knowledgeSettings->coverageExceptions->findPatternOfSymbol($symbol)
                ?? ($isMember ? $knowledgeSettings->coverageExceptions->findPatternOfSymbol((string)strstr($symbol, '::', true)) : null);
            // a method is named with or without its parentheses (`Class::method()`, `Class::method($x)`)
            $mentioningFile = $knowledgeText->findFileMentioningSymbol($isMember && str_ends_with($symbol, '()') ? substr($symbol, 0, -2) : $symbol);
            if ($mentioningFile !== null) {
                $knowledgeCoverage->coveredSymbols->addSymbol($symbol, $mentioningFile);
            } elseif ($exceptionPattern !== null) {
                $knowledgeCoverage->excludedSymbols->addSymbol($symbol, $exceptionPattern);
                $knowledgeCoverage->usedExceptionPatterns->addSymbol($exceptionPattern);
            } else {
                $knowledgeCoverage->uncoveredSymbols->addSymbol($symbol, $origin);
            }
        }
        return $knowledgeCoverage;
    }

    public function isComplete(): bool
    {
        return $this->uncoveredSymbols->count() === 0;
    }

    protected function collectNewPhpDeclarations(string $packageRoot, KnowledgeGit $knowledgeGit): void
    {
        foreach (array_merge($knowledgeGit->findFilesAddedSince($this->sinceRef, 'src'), $knowledgeGit->findFilesAddedSince($this->sinceRef, 'tools')) as $addedFile) {
            if (!str_ends_with($addedFile, '.php') || !is_file($packageRoot . '/' . $addedFile)) {
                continue;
            }
            $fileContent = (string)file_get_contents($packageRoot . '/' . $addedFile);
            if (preg_match(self::CONSOLE_COMMAND_PATTERN, $fileContent) === 1) {
                // a console command is known by its name ({@see collectNewConsoleCommands()}), not by its class
                continue;
            }
            preg_match_all(self::PHP_DECLARATION_PATTERN, $fileContent, $matches);
            foreach ($matches[1] as $declaredName) {
                $this->newSymbols->addSymbol((string)$declaredName, $addedFile);
            }
        }
    }

    /**
     * Public methods, properties (promoted constructor properties included), constants and enum cases that a class,
     * interface, trait or enum of `src/` or `tools/` declares now and did not declare at the ref. Only files the ref
     * had (changed or renamed) are read, each class compared with the class of the same name in the file at the ref:
     * a new file brings a new class (counted as a class), a renamed class has no counterpart, neither floods the
     * members. A member a parent (extended class, interface, used trait) declares is inherited, not new. Console
     * command classes are left out as in {@see collectNewPhpDeclarations()}.
     */
    protected function collectNewPublicMembers(string $packageRoot, KnowledgeGit $knowledgeGit): void
    {
        foreach (['src', 'tools'] as $directory) {
            $changedFiles = $knowledgeGit->findFilesChangedSince($this->sinceRef, $directory);
            foreach ($changedFiles->getSymbols() as $changedFile) {
                if (!str_ends_with($changedFile, '.php') || !is_file($packageRoot . '/' . $changedFile)) {
                    continue;
                }
                $fileContent = (string)file_get_contents($packageRoot . '/' . $changedFile);
                if (preg_match(self::CONSOLE_COMMAND_PATTERN, $fileContent) === 1) {
                    continue;
                }
                $classesAtRef = KnowledgePhpReader::readClassesOfSource(
                    (string)$knowledgeGit->findFileContentAt($this->sinceRef, (string)$changedFiles->findOriginOfSymbol($changedFile))
                );
                foreach (KnowledgePhpReader::readClassesOfSource($fileContent) as $currentClass) {
                    $classAtRef = $classesAtRef->findClassByName($currentClass->name);
                    if ($classAtRef === null) {
                        continue;
                    }
                    $publicMemberKeysAtRef = $classAtRef->getPublicMemberKeys();
                    foreach ($currentClass->getPublicMemberKeys() as $memberKey) {
                        if (in_array($memberKey, $publicMemberKeysAtRef, true)
                            || $this->isMemberDeclaredByParents($packageRoot, $currentClass->parentNames, $memberKey, [$currentClass->name => true])) {
                            continue;
                        }
                        $memberSymbol = $currentClass->buildMemberSymbol($memberKey);
                        $this->newSymbols->addSymbol($memberSymbol, $changedFile);
                        $this->newMemberSymbols->addSymbol($memberSymbol, $changedFile);
                    }
                }
            }
        }
    }

    /**
     * Whether a parent (by short name, through the code index of the package and its `vendor/`) or one of its own
     * parents declares the member; a built-in PHP class or interface is asked by reflection.
     *
     * @param string[] $parentNames
     * @param bool[] $visitedClassNames
     */
    protected function isMemberDeclaredByParents(string $packageRoot, array $parentNames, string $memberKey, array $visitedClassNames): bool
    {
        if ($parentNames === []) {
            return false;
        }
        $this->knowledgeCodeIndex ??= KnowledgeCodeIndex::fromPackageRoot($packageRoot);
        foreach ($parentNames as $parentName) {
            if (isset($visitedClassNames[$parentName])) {
                continue;
            }
            $visitedClassNames[$parentName] = true;
            $parentFiles = $this->knowledgeCodeIndex->findFilesOfName($parentName);
            if ($parentFiles === [] && static::isMemberDeclaredByBuiltInClass($parentName, $memberKey)) {
                return true;
            }
            foreach ($parentFiles as $parentFile) {
                if (!str_ends_with($parentFile, '.php')) {
                    continue;
                }
                $this->phpClassesByPathname[$parentFile] ??= KnowledgePhpReader::readClassesOfSource((string)@file_get_contents($parentFile));
                $parentClass = $this->phpClassesByPathname[$parentFile]->findClassByName($parentName);
                if ($parentClass === null) {
                    continue;
                }
                if ($parentClass->declaresMember($memberKey)
                    || $this->isMemberDeclaredByParents($packageRoot, $parentClass->parentNames, $memberKey, $visitedClassNames)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Whether a built-in class or interface of PHP (`JsonSerializable`, `IteratorAggregate`) declares the member */
    protected static function isMemberDeclaredByBuiltInClass(string $className, string $memberKey): bool
    {
        if (!class_exists($className, false) && !interface_exists($className, false)) {
            return false;
        }
        $reflectionClass = new ReflectionClass($className);
        if (!$reflectionClass->isInternal()) {
            return false;
        }
        return match (true) {
            str_ends_with($memberKey, '()') => $reflectionClass->hasMethod(substr($memberKey, 0, -2)),
            str_starts_with($memberKey, '$') => $reflectionClass->hasProperty(substr($memberKey, 1)),
            default => $reflectionClass->hasConstant($memberKey),
        };
    }

    protected function collectNewConsoleCommands(string $packageRoot, KnowledgeGit $knowledgeGit): void
    {
        $commandNamesAtRef = new KnowledgeSymbols();
        foreach ($knowledgeGit->findFilesAt($this->sinceRef, 'src') as $fileAtRef) {
            if (str_ends_with($fileAtRef, 'Command.php')) {
                preg_match_all(self::CONSOLE_COMMAND_PATTERN, (string)$knowledgeGit->findFileContentAt($this->sinceRef, $fileAtRef), $matches);
                foreach ($matches[1] as $commandName) {
                    $commandNamesAtRef->addSymbol((string)$commandName);
                }
            }
        }
        foreach (static::findFilesBelow($packageRoot, 'src', 'Command.php') as $commandFile) {
            preg_match_all(self::CONSOLE_COMMAND_PATTERN, (string)file_get_contents($packageRoot . '/' . $commandFile), $matches);
            foreach ($matches[1] as $commandName) {
                if (!$commandNamesAtRef->hasSymbol((string)$commandName)) {
                    $this->newSymbols->addSymbol((string)$commandName, $commandFile);
                }
            }
        }
    }

    protected function collectNewNpmExports(string $packageRoot, KnowledgeGit $knowledgeGit): void
    {
        $publicApiFiles = static::findFilesBelow($packageRoot, '', 'public-api.json');
        $publicApiDirectories = array_map('dirname', $publicApiFiles);
        foreach (static::findFilesBelow($packageRoot, '', 'package.json') as $packageJsonFile) {
            $npmPackageDirectory = dirname($packageJsonFile);
            if (in_array($npmPackageDirectory, $publicApiDirectories, true)) {
                continue;
            }
            // no public-api.json: the names exported by the index files of the package's sources
            $sourceDirectory = ($npmPackageDirectory === '.' ? '' : $npmPackageDirectory . '/') . 'src';
            foreach (['index.ts', 'index.tsx'] as $indexFileName) {
                foreach (static::findFilesBelow($packageRoot, $sourceDirectory, $indexFileName) as $indexFile) {
                    if (basename($indexFile) !== $indexFileName) {
                        continue;
                    }
                    $namesAtRef = static::readTypeScriptExportNames((string)$knowledgeGit->findFileContentAt($this->sinceRef, $indexFile));
                    foreach (static::readTypeScriptExportNames((string)file_get_contents($packageRoot . '/' . $indexFile))->getSymbols() as $exportedName) {
                        if (!$namesAtRef->hasSymbol($exportedName)) {
                            $this->newSymbols->addSymbol($exportedName, $indexFile);
                        }
                    }
                }
            }
        }
        foreach ($publicApiFiles as $publicApiFile) {
            $namesAtRef = static::readPublicApiNames((string)$knowledgeGit->findFileContentAt($this->sinceRef, $publicApiFile));
            foreach (static::readPublicApiNames((string)file_get_contents($packageRoot . '/' . $publicApiFile))->getSymbols() as $exportedName) {
                if (!$namesAtRef->hasSymbol($exportedName)) {
                    $this->newSymbols->addSymbol($exportedName, $publicApiFile);
                }
            }
        }
        foreach (static::findFilesBelow($packageRoot, '', 'package.json') as $packageJsonFile) {
            $subpathsAtRef = static::readExportSubpaths((string)$knowledgeGit->findFileContentAt($this->sinceRef, $packageJsonFile));
            foreach (static::readExportSubpaths((string)file_get_contents($packageRoot . '/' . $packageJsonFile))->getSymbols() as $subpath) {
                if (!$subpathsAtRef->hasSymbol($subpath)) {
                    $this->newSymbols->addSymbol($subpath, $packageJsonFile);
                }
            }
        }
    }

    /** The exported names of a `public-api.json` (values and types of every subpath) */
    public static function readPublicApiNames(string $publicApiJson): KnowledgeSymbols
    {
        $exportedNames = new KnowledgeSymbols();
        try {
            $publicApi = $publicApiJson !== '' ? json_decode($publicApiJson, true, 16, JSON_THROW_ON_ERROR) : [];
        } catch (JsonException) {
            return $exportedNames;
        }
        foreach ((array)$publicApi as $subpathEntry) {
            foreach (['values', 'types'] as $kind) {
                foreach ((array)($subpathEntry[$kind] ?? []) as $exportedName) {
                    $exportedNames->addSymbol((string)$exportedName);
                }
            }
        }
        return $exportedNames;
    }

    /** The names an index file exports (`export { A, B as C } from …`, `export const D`, `export type E`) */
    public static function readTypeScriptExportNames(string $typeScriptSource): KnowledgeSymbols
    {
        $exportedNames = new KnowledgeSymbols();
        preg_match_all(KnowledgeCodeIndex::TYPESCRIPT_EXPORT_PATTERN, $typeScriptSource, $declarationMatches);
        foreach ($declarationMatches[1] as $exportedName) {
            $exportedNames->addSymbol((string)$exportedName);
        }
        preg_match_all(KnowledgeCodeIndex::TYPESCRIPT_EXPORT_LIST_PATTERN, $typeScriptSource, $listMatches);
        foreach ($listMatches[1] as $exportList) {
            foreach (explode(',', (string)$exportList) as $exportEntry) {
                $exportParts = preg_split('/\s+as\s+/', trim((string)preg_replace('/^type\s+/', '', trim($exportEntry))));
                $exportedName = trim((string)end($exportParts));
                if (preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*$/', $exportedName) === 1 && $exportedName !== 'default') {
                    $exportedNames->addSymbol($exportedName);
                }
            }
        }
        return $exportedNames;
    }

    /** The subpaths of a `package.json` `exports` (`./admin`); none for `.` and for files (a subpath with an extension) */
    public static function readExportSubpaths(string $packageJson): KnowledgeSymbols
    {
        $subpaths = new KnowledgeSymbols();
        try {
            $packageData = $packageJson !== '' ? json_decode($packageJson, true, 32, JSON_THROW_ON_ERROR) : [];
        } catch (JsonException) {
            return $subpaths;
        }
        $exports = $packageData['exports'] ?? null;
        if (!is_array($exports)) {
            return $subpaths;
        }
        foreach (array_keys($exports) as $subpath) {
            $subpath = (string)$subpath;
            if (str_starts_with($subpath, './') && $subpath !== './' && pathinfo($subpath, PATHINFO_EXTENSION) === '' && !str_contains($subpath, '*')) {
                $subpaths->addSymbol($subpath);
            }
        }
        return $subpaths;
    }

    /** @return string[] Files below a directory of the package (relative paths) whose name ends with `$suffix` */
    public static function findFilesBelow(string $packageRoot, string $directory, string $suffix): array
    {
        $startDirectory = rtrim($packageRoot . '/' . $directory, '/');
        if (!is_dir($startDirectory)) {
            return [];
        }
        $foundFiles = [];
        $directoryIterator = new RecursiveIteratorIterator(
            new KnowledgeDirectoryFilter(new RecursiveDirectoryIterator($startDirectory, FilesystemIterator::SKIP_DOTS), self::EXCLUDED_DIRECTORY_NAMES)
        );
        /** @var SplFileInfo $fileInfo */
        foreach ($directoryIterator as $fileInfo) {
            if ($fileInfo->isFile() && str_ends_with($fileInfo->getFilename(), $suffix)) {
                $foundFiles[] = ltrim(substr($fileInfo->getPathname(), strlen($packageRoot)), '/');
            }
        }
        sort($foundFiles, SORT_STRING);
        return $foundFiles;
    }
}
