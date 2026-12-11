<?php

declare(strict_types=1);

namespace DDD\Testing\Isolation;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Token scan (`token_get_all`, no class is loaded) of PHP source files for process state:
 * - every `static` property declaration of a class, trait or enum (`Class::$property`),
 * - every function-local `static $variable` (`Class::method()::$variable`; inside a closure it counts for the enclosing
 *   method, inside a top-level function `functionName()::$variable`),
 * - every string literal naming the database scope `DEFAULT` (identifier `<file>:<line>`): code that picks a scope
 *   names none (the active scope) or a constant of {@see EntityManagerFactory}.
 *
 * Reflection sees only loaded classes and no function-local statics; this scan sees every file, loaded or not.
 */
class ProcessStateScanner
{
    /** @var string The scope literal the default-scope scan looks for */
    public const string DEFAULT_SCOPE_LITERAL = EntityManagerFactory::SCOPE_DEFAULT;

    /**
     * Scans every `.php` file below the directories.
     *
     * @param string[] $sourceDirectories absolute directories
     * @param string $rootDirectory file paths in the findings are relative to it ('' = absolute)
     */
    public function scanDirectories(array $sourceDirectories, string $rootDirectory = ''): ProcessStateFindings
    {
        $processStateFindings = new ProcessStateFindings();
        foreach ($sourceDirectories as $sourceDirectory) {
            if (!is_dir($sourceDirectory)) {
                continue;
            }
            $filePaths = [];
            $fileIterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sourceDirectory, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($fileIterator as $fileInfo) {
                if ($fileInfo->isFile() && $fileInfo->getExtension() === 'php') {
                    $filePaths[] = $fileInfo->getPathname();
                }
            }
            sort($filePaths);
            foreach ($filePaths as $filePath) {
                $this->scanFile($filePath, $processStateFindings, $rootDirectory);
            }
        }
        return $processStateFindings;
    }

    /**
     * Adds the findings of one file.
     */
    public function scanFile(string $filePath, ProcessStateFindings $processStateFindings, string $rootDirectory = ''): void
    {
        $sourceCode = (string)file_get_contents($filePath);
        $reportedFilePath = $rootDirectory !== '' && str_starts_with($filePath, rtrim($rootDirectory, '/') . '/')
            ? substr($filePath, strlen(rtrim($rootDirectory, '/')) + 1)
            : $filePath;
        $tokens = token_get_all($sourceCode);
        $tokenCount = count($tokens);

        $namespace = '';
        /** @var array<int, array{type: string, name: string}> $scopeStack brace contexts: class, function or block */
        $scopeStack = [];
        $pendingScope = null;
        $anonymousClassCount = 0;

        for ($tokenIndex = 0; $tokenIndex < $tokenCount; $tokenIndex++) {
            $token = $tokens[$tokenIndex];
            $tokenId = is_array($token) ? $token[0] : null;
            $tokenText = is_array($token) ? $token[1] : $token;
            $line = is_array($token) ? $token[2] : $this->findLineBefore($tokens, $tokenIndex);

            if ($tokenId === T_NAMESPACE) {
                $nextIndex = $this->findNextSignificantIndex($tokens, $tokenIndex + 1);
                if ($nextIndex !== null && is_array($tokens[$nextIndex])
                    && in_array($tokens[$nextIndex][0], [T_STRING, T_NAME_QUALIFIED], true)) {
                    $namespace = $tokens[$nextIndex][1];
                }
                continue;
            }

            if (in_array($tokenId, [T_CLASS, T_TRAIT, T_INTERFACE, T_ENUM], true)) {
                $previousIndex = $this->findPreviousSignificantIndex($tokens, $tokenIndex - 1);
                if ($previousIndex !== null && is_array($tokens[$previousIndex]) && $tokens[$previousIndex][0] === T_DOUBLE_COLON) {
                    continue; // Foo::class
                }
                $nextIndex = $this->findNextSignificantIndex($tokens, $tokenIndex + 1);
                if ($tokenId === T_CLASS && $previousIndex !== null && is_array($tokens[$previousIndex]) && $tokens[$previousIndex][0] === T_NEW) {
                    $anonymousClassCount++;
                    $pendingScope = ['type' => 'class', 'name' => $this->qualify($namespace, 'class@anonymous' . $anonymousClassCount)];
                    continue;
                }
                if ($nextIndex !== null && is_array($tokens[$nextIndex]) && $tokens[$nextIndex][0] === T_STRING) {
                    $pendingScope = ['type' => 'class', 'name' => $this->qualify($namespace, $tokens[$nextIndex][1])];
                }
                continue;
            }

            if ($tokenId === T_FUNCTION) {
                $nextIndex = $this->findNextSignificantIndex($tokens, $tokenIndex + 1);
                if ($nextIndex !== null && $tokens[$nextIndex] === '&') {
                    $nextIndex = $this->findNextSignificantIndex($tokens, $nextIndex + 1);
                }
                $functionName = $nextIndex !== null && is_array($tokens[$nextIndex]) && $tokens[$nextIndex][0] === T_STRING
                    ? $tokens[$nextIndex][1]
                    : null;
                $pendingScope = ['type' => 'function', 'name' => $functionName ?? '{closure}'];
                continue;
            }

            if ($tokenText === ';' && $pendingScope !== null && $pendingScope['type'] === 'function') {
                $pendingScope = null; // abstract or interface method
                continue;
            }

            if ($tokenText === '{' || $tokenId === T_CURLY_OPEN || $tokenId === T_DOLLAR_OPEN_CURLY_BRACES) {
                if ($tokenText === '{' && $pendingScope !== null) {
                    $scopeStack[] = $pendingScope;
                    $pendingScope = null;
                } else {
                    $scopeStack[] = ['type' => 'block', 'name' => ''];
                }
                continue;
            }
            if ($tokenText === '}') {
                array_pop($scopeStack);
                continue;
            }

            // the scope DEFAULT spelled as a literal
            if ($tokenId === T_CONSTANT_ENCAPSED_STRING && trim($tokenText, '\'"') === self::DEFAULT_SCOPE_LITERAL) {
                $processStateFindings->add(new ProcessStateFinding(
                    $reportedFilePath . ':' . $line,
                    ProcessStateFinding::KIND_DEFAULT_SCOPE_REFERENCE,
                    $reportedFilePath,
                    $line
                ));
                continue;
            }
            if ($tokenId !== T_STATIC) {
                continue;
            }
            if ($pendingScope !== null && $pendingScope['type'] === 'function') {
                continue; // a signature: `: static` return type, `static::X` parameter default
            }
            $innermostScope = $scopeStack === [] ? null : $scopeStack[array_key_last($scopeStack)];
            if ($innermostScope !== null && $innermostScope['type'] === 'class') {
                // a member declaration: a property when the statement reaches a variable before `function` / `fn`
                foreach ($this->findStaticPropertyNamesOfStatement($tokens, $tokenIndex) as $propertyName => $propertyLine) {
                    $processStateFindings->add(new ProcessStateFinding(
                        $innermostScope['name'] . '::$' . $propertyName,
                        ProcessStateFinding::KIND_STATIC_PROPERTY,
                        $reportedFilePath,
                        $propertyLine
                    ));
                }
                continue;
            }
            $nextIndex = $this->findNextSignificantIndex($tokens, $tokenIndex + 1);
            if ($nextIndex === null || !is_array($tokens[$nextIndex]) || $tokens[$nextIndex][0] !== T_VARIABLE) {
                continue; // static::, static function, new static, : static
            }
            $functionOwner = $this->describeFunctionOwner($scopeStack, $reportedFilePath);
            foreach ($this->findStaticVariableNamesOfStatement($tokens, $nextIndex) as $variableName => $variableLine) {
                $processStateFindings->add(new ProcessStateFinding(
                    $functionOwner . '::$' . $variableName,
                    ProcessStateFinding::KIND_FUNCTION_STATIC_VARIABLE,
                    $reportedFilePath,
                    $variableLine
                ));
            }
        }
    }

    /**
     * The properties a member statement starting at (or containing) a `static` modifier declares: the variables at
     * paren and bracket depth 0 that follow the modifiers / type or a comma, up to the `;`. Empty for a method.
     *
     * @param array<int, mixed> $tokens
     * @return int[] line by property name (without `$`)
     */
    protected function findStaticPropertyNamesOfStatement(array $tokens, int $staticTokenIndex): array
    {
        $propertyLinesByName = [];
        $nestingDepth = 0;
        $expectingName = true;
        $tokenCount = count($tokens);
        for ($tokenIndex = $staticTokenIndex + 1; $tokenIndex < $tokenCount; $tokenIndex++) {
            $token = $tokens[$tokenIndex];
            $tokenId = is_array($token) ? $token[0] : null;
            $tokenText = is_array($token) ? $token[1] : $token;
            if ($nestingDepth === 0 && ($tokenId === T_FUNCTION || $tokenId === T_FN)) {
                return [];
            }
            if ($nestingDepth === 0 && $tokenText === '{') {
                return []; // not a property statement (a property declaration has no block)
            }
            if ($tokenText === '(' || $tokenText === '[' || $tokenText === '{') {
                $nestingDepth++;
            } elseif ($tokenText === ')' || $tokenText === ']' || $tokenText === '}') {
                $nestingDepth--;
                if ($nestingDepth < 0) {
                    return [];
                }
            } elseif ($nestingDepth === 0 && $tokenText === ';') {
                break;
            } elseif ($nestingDepth === 0 && $tokenText === ',') {
                $expectingName = true;
            } elseif ($nestingDepth === 0 && $tokenText === '=') {
                $expectingName = false;
            } elseif ($nestingDepth === 0 && $expectingName && $tokenId === T_VARIABLE) {
                $propertyLinesByName[substr($tokenText, 1)] = $token[2];
                $expectingName = false;
            }
        }
        return $propertyLinesByName;
    }

    /**
     * The variables of a `static $a = …, $b;` statement: the first variable and each one right after a comma at depth 0.
     *
     * @param array<int, mixed> $tokens
     * @return int[] line by variable name (without `$`)
     */
    protected function findStaticVariableNamesOfStatement(array $tokens, int $firstVariableIndex): array
    {
        $variableLinesByName = [substr($tokens[$firstVariableIndex][1], 1) => $tokens[$firstVariableIndex][2]];
        $nestingDepth = 0;
        $tokenCount = count($tokens);
        for ($tokenIndex = $firstVariableIndex + 1; $tokenIndex < $tokenCount; $tokenIndex++) {
            $tokenText = is_array($tokens[$tokenIndex]) ? $tokens[$tokenIndex][1] : $tokens[$tokenIndex];
            if ($tokenText === '(' || $tokenText === '[' || $tokenText === '{') {
                $nestingDepth++;
            } elseif ($tokenText === ')' || $tokenText === ']' || $tokenText === '}') {
                $nestingDepth--;
            } elseif ($nestingDepth === 0 && $tokenText === ';') {
                break;
            } elseif ($nestingDepth === 0 && $tokenText === ',') {
                $nextIndex = $this->findNextSignificantIndex($tokens, $tokenIndex + 1);
                if ($nextIndex !== null && is_array($tokens[$nextIndex]) && $tokens[$nextIndex][0] === T_VARIABLE) {
                    $variableLinesByName[substr($tokens[$nextIndex][1], 1)] = $tokens[$nextIndex][2];
                }
            }
        }
        return $variableLinesByName;
    }

    /**
     * `Class::method()` of the innermost named function (closures count for their enclosing method), else
     * `functionName()`, else `<file>::{closure}()`.
     *
     * @param array<int, array{type: string, name: string}> $scopeStack
     */
    protected function describeFunctionOwner(array $scopeStack, string $reportedFilePath): string
    {
        $functionName = null;
        $className = null;
        for ($scopeIndex = count($scopeStack) - 1; $scopeIndex >= 0; $scopeIndex--) {
            $scope = $scopeStack[$scopeIndex];
            if ($scope['type'] === 'function' && $scope['name'] !== '{closure}' && $functionName === null) {
                $functionName = $scope['name'];
            }
            if ($scope['type'] === 'class') {
                $className = $scope['name'];
                break;
            }
        }
        if ($className !== null) {
            return $className . '::' . ($functionName ?? '{closure}') . '()';
        }
        return $functionName !== null ? $functionName . '()' : $reportedFilePath . '::{closure}()';
    }

    protected function qualify(string $namespace, string $name): string
    {
        return $namespace === '' ? $name : $namespace . '\\' . $name;
    }

    /** @param array<int, mixed> $tokens */
    protected function findNextSignificantIndex(array $tokens, int $startIndex): ?int
    {
        $tokenCount = count($tokens);
        for ($tokenIndex = $startIndex; $tokenIndex < $tokenCount; $tokenIndex++) {
            if (is_array($tokens[$tokenIndex]) && in_array($tokens[$tokenIndex][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            return $tokenIndex;
        }
        return null;
    }

    /** @param array<int, mixed> $tokens */
    protected function findPreviousSignificantIndex(array $tokens, int $startIndex): ?int
    {
        for ($tokenIndex = $startIndex; $tokenIndex >= 0; $tokenIndex--) {
            if (is_array($tokens[$tokenIndex]) && in_array($tokens[$tokenIndex][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            return $tokenIndex;
        }
        return null;
    }

    /** @param array<int, mixed> $tokens */
    protected function findLineBefore(array $tokens, int $tokenIndex): int
    {
        for ($previousIndex = $tokenIndex - 1; $previousIndex >= 0; $previousIndex--) {
            if (is_array($tokens[$previousIndex])) {
                return $tokens[$previousIndex][2] + substr_count($tokens[$previousIndex][1], "\n");
            }
        }
        return 1;
    }
}
