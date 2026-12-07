<?php

declare(strict_types=1);

namespace DDD\Tools\Knowledge;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The names the code of a package and its installed dependencies declares, for the consistency check: PHP class-like
 * names (file names of PSR-4 classes, declarations in the package), exported TypeScript names (the package's own
 * sources and the declarations of installed `@mgamadeus/*` packages), and `app:` console command names.
 */
class KnowledgeCodeIndex
{
    public const array SOURCE_FILE_EXTENSIONS = ['php', 'ts', 'tsx', 'mts', 'mjs', 'js', 'cjs', 'jsx'];

    public const string TYPESCRIPT_EXPORT_PATTERN = '/export\s+(?:declare\s+)?(?:default\s+)?(?:abstract\s+)?(?:async\s+)?(?:function\*?|const|let|var|class|interface|type|enum)\s+([A-Za-z_$][A-Za-z0-9_$]*)/';

    public const string TYPESCRIPT_EXPORT_LIST_PATTERN = '/export\s+(?:type\s+)?\{([^}]*)\}/';

    /** Folders below the package root never indexed */
    public const array EXCLUDED_DIRECTORY_NAMES = ['.git', 'var', 'coverage', '.cache', 'dist', '.next'];

    /** @var string[][] The files that declare each name, by name */
    protected array $filesByName = [];

    /** @var bool[] The `app:` console command names, by name */
    protected array $consoleCommandNames = [];

    /** @var bool[] The namespaces declared by PHP files of the package and of `vendor/mgamadeus/`, by namespace */
    protected array $namespaces = [];

    /** @var string[] File contents read for a member lookup, by path */
    protected array $fileContentsByPath = [];

    public static function fromPackageRoot(string $packageRoot): static
    {
        $knowledgeCodeIndex = new static();
        $packageRoot = rtrim($packageRoot, '/');
        $directoryIterator = new RecursiveIteratorIterator(new KnowledgeDirectoryFilter(
            new RecursiveDirectoryIterator($packageRoot, FilesystemIterator::SKIP_DOTS),
            self::EXCLUDED_DIRECTORY_NAMES
        ));
        /** @var SplFileInfo $fileInfo */
        foreach ($directoryIterator as $fileInfo) {
            if (!$fileInfo->isFile()) {
                continue;
            }
            $pathname = $fileInfo->getPathname();
            $extension = strtolower($fileInfo->getExtension());
            $isInNodeModules = str_contains($pathname, '/node_modules/');
            if ($isInNodeModules && !str_contains($pathname, '/node_modules/@mgamadeus/')) {
                continue;
            }
            if ($isInNodeModules && str_contains(substr($pathname, (int)strpos($pathname, '/node_modules/@mgamadeus/') + 25), '/node_modules/')) {
                continue;
            }
            $isOwnOrFrameworkFile = !str_contains($pathname, '/vendor/') || str_contains($pathname, '/vendor/mgamadeus/');
            $isOwnFile = !str_contains($pathname, '/vendor/') && !$isInNodeModules;
            if ($extension === 'php') {
                $knowledgeCodeIndex->addName($fileInfo->getBasename('.php'), $pathname);
                if ($isOwnOrFrameworkFile) {
                    $knowledgeCodeIndex->addPhpFacts($pathname, $isOwnFile);
                }
            } elseif (in_array($extension, self::SOURCE_FILE_EXTENSIONS, true) || str_ends_with($pathname, '.d.ts')) {
                $knowledgeCodeIndex->addName((string)preg_replace('/\.(d\.)?[a-z]+$/', '', $fileInfo->getFilename()), $pathname);
                if (!$isInNodeModules || str_ends_with($pathname, '.d.ts')) {
                    $knowledgeCodeIndex->addTypeScriptExportsOfFile($pathname, $isOwnFile);
                }
            }
        }
        return $knowledgeCodeIndex;
    }

    public function addName(string $name, string $pathname): void
    {
        $this->filesByName[$name][] = $pathname;
    }

    public function hasName(string $name): bool
    {
        return isset($this->filesByName[$name]) || class_exists($name, false) || interface_exists($name, false)
            || trait_exists($name, false) || enum_exists($name, false);
    }

    /** @return string[] The files whose base name or declarations give the name (absolute paths) */
    public function findFilesOfName(string $name): array
    {
        return $this->filesByName[$name] ?? [];
    }

    public function hasNamespace(string $namespace): bool
    {
        return isset($this->namespaces[rtrim($namespace, '\\')]);
    }

    public function hasConsoleCommand(string $commandName): bool
    {
        return isset($this->consoleCommandNames[$commandName]);
    }

    /**
     * Whether a file of the name declares the member: a method (`name()`), a property (`$name`) or a constant or case
     * (`NAME`). True for a built-in PHP class (no file to read).
     */
    public function hasMemberOfName(string $name, string $member): bool
    {
        if (!isset($this->filesByName[$name])) {
            return $this->hasName($name);
        }
        $memberPattern = match (true) {
            str_ends_with($member, '()') => '/function\s+&?' . preg_quote(substr($member, 0, -2), '/') . '\s*\(|\b' . preg_quote(substr($member, 0, -2), '/') . '\s*[(:=]/',
            str_starts_with($member, '$') => '/\$' . preg_quote(substr($member, 1), '/') . '\b|\b' . preg_quote(substr($member, 1), '/') . '\s*[?:]/',
            preg_match('/^[a-z]/', $member) === 1 => '/function\s+&?' . preg_quote($member, '/') . '\s*\(|\$' . preg_quote($member, '/') . '\b|\b' . preg_quote($member, '/') . '\s*[(:=?]/',
            default => '/\b(const|case)\s+(?:[A-Za-z_|?]+\s+)?' . preg_quote($member, '/') . '\b|\b' . preg_quote($member, '/') . '\s*[:=]/',
        };
        return $this->hasMemberOfNameOrParents($name, $memberPattern, 0);
    }

    /**
     * Whether a file of the name, of a class it extends or of a trait it uses declares the member; true when a parent
     * cannot be followed (a class outside the index), so only a member that surely does not exist is reported.
     */
    protected function hasMemberOfNameOrParents(string $name, string $memberPattern, int $depth): bool
    {
        if (!isset($this->filesByName[$name])) {
            return true;
        }
        if ($depth > 8) {
            return true;
        }
        foreach ($this->filesByName[$name] as $pathname) {
            $fileContent = $this->readFileContent($pathname);
            if (preg_match($memberPattern, $fileContent) === 1) {
                return true;
            }
            preg_match_all('/\b(?:extends|implements)\s+([A-Za-z0-9_\\\\, ]+?)\s*\{|^\s*use\s+([A-Za-z0-9_\\\\, ]+);/m', $fileContent, $parentMatches, PREG_SET_ORDER);
            foreach ($parentMatches as $parentMatch) {
                $isTraitUse = ($parentMatch[2] ?? '') !== '';
                if ($isTraitUse && !str_contains(substr($fileContent, 0, (int)strpos($fileContent, $parentMatch[0])), '{')) {
                    continue;
                }
                foreach (explode(',', $isTraitUse ? $parentMatch[2] : str_replace(' implements ', ',', $parentMatch[1])) as $parentName) {
                    $parentShortName = trim((string)preg_replace('/^.*\\\\/', '', trim($parentName)));
                    if ($parentShortName !== '' && $parentShortName !== $name && $this->hasMemberOfNameOrParents($parentShortName, $memberPattern, $depth + 1)) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * The namespace, the `app:` console command names and, for the package's own files, the PascalCase string
     * literals (wire names such as a widget's `WIDGET_TYPE`) of a PHP file.
     */
    protected function addPhpFacts(string $pathname, bool $isOwnFile): void
    {
        $fileContent = (string)@file_get_contents($pathname);
        if (preg_match('/^namespace\s+([A-Za-z0-9_\\\\]+);/m', $fileContent, $namespaceMatch) === 1) {
            $namespaceParts = explode('\\', $namespaceMatch[1]);
            while ($namespaceParts !== []) {
                $this->namespaces[implode('\\', $namespaceParts)] = true;
                array_pop($namespaceParts);
            }
        }
        if (str_contains($fileContent, 'app:')) {
            preg_match_all('/[\'"](app:[a-z0-9][a-z0-9:._-]*)[\'"]/i', $fileContent, $commandMatches);
            foreach ($commandMatches[1] as $commandName) {
                $this->consoleCommandNames[(string)$commandName] = true;
            }
        }
        if ($isOwnFile) {
            $this->addStringLiteralNames($fileContent, $pathname);
        }
    }

    /** The PascalCase string literals of a source file (wire names, type names in strings) */
    protected function addStringLiteralNames(string $fileContent, string $pathname): void
    {
        preg_match_all('/[\'"`]([A-Z][a-z0-9]+[A-Z][A-Za-z0-9]*)[\'"`]/', $fileContent, $literalMatches);
        foreach (array_unique($literalMatches[1]) as $literalName) {
            $this->addName((string)$literalName, $pathname);
        }
    }

    protected function addTypeScriptExportsOfFile(string $pathname, bool $isOwnFile): void
    {
        $fileContent = (string)@file_get_contents($pathname);
        if ($isOwnFile) {
            $this->addStringLiteralNames($fileContent, $pathname);
            preg_match_all('/^\s*(?:type|interface|function|const|class|enum)\s+([A-Z][A-Za-z0-9_]*)/m', $fileContent, $localMatches);
            foreach ($localMatches[1] as $localName) {
                $this->addName((string)$localName, $pathname);
            }
        }
        preg_match_all(self::TYPESCRIPT_EXPORT_PATTERN, $fileContent, $matches);
        foreach ($matches[1] as $exportedName) {
            $this->addName((string)$exportedName, $pathname);
        }
        preg_match_all(self::TYPESCRIPT_EXPORT_LIST_PATTERN, $fileContent, $listMatches);
        foreach ($listMatches[1] as $exportList) {
            foreach (explode(',', (string)$exportList) as $exportEntry) {
                $exportParts = preg_split('/\s+as\s+/', trim((string)preg_replace('/^type\s+/', '', trim($exportEntry))));
                $exportedName = trim((string)end($exportParts));
                if ($exportedName !== '') {
                    $this->addName($exportedName, $pathname);
                }
            }
        }
    }

    protected function readFileContent(string $pathname): string
    {
        if (!isset($this->fileContentsByPath[$pathname])) {
            $this->fileContentsByPath[$pathname] = (string)@file_get_contents($pathname);
        }
        return $this->fileContentsByPath[$pathname];
    }
}
