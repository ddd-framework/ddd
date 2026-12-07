<?php

declare(strict_types=1);

namespace DDD\Tools\Knowledge;

use PhpToken;

/**
 * Reads the classes, interfaces, traits and enums of a PHP source with the tokenizer (no class is loaded): their
 * parents and the members each body declares — methods, properties (promoted constructor properties included),
 * constants and enum cases — with their visibility. Anonymous classes and magic methods (`__…`) are left out.
 */
class KnowledgePhpReader
{
    public static function readClassesOfSource(string $phpSource): KnowledgePhpClasses
    {
        $knowledgePhpClasses = new KnowledgePhpClasses();
        $tokens = static::findSignificantTokens($phpSource);
        $tokenCount = count($tokens);
        $braceDepth = 0;
        $currentClass = null;
        $classBodyDepth = 0;
        $modifierIds = [];
        for ($tokenIndex = 0; $tokenIndex < $tokenCount; $tokenIndex++) {
            $token = $tokens[$tokenIndex];
            if ($token->text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $braceDepth++;
                if ($braceDepth === $classBodyDepth) {
                    $modifierIds = [];
                }
                continue;
            }
            if ($token->text === '}') {
                $braceDepth--;
                if ($currentClass !== null && $braceDepth < $classBodyDepth) {
                    $currentClass = null;
                    $classBodyDepth = 0;
                }
                $modifierIds = [];
                continue;
            }
            if ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM]) && static::isNamedDeclaration($tokens, $tokenIndex)) {
                if ($currentClass !== null) {
                    continue;
                }
                $currentClass = new KnowledgePhpClass($tokens[$tokenIndex + 1]->text);
                $knowledgePhpClasses->addClass($currentClass);
                $tokenIndex = static::readClassHeader($tokens, $tokenIndex + 2, $currentClass);
                $braceDepth++;
                $classBodyDepth = $braceDepth;
                $modifierIds = [];
                continue;
            }
            if ($currentClass === null || $braceDepth !== $classBodyDepth) {
                continue;
            }
            if ($token->text === ';') {
                $modifierIds = [];
            } elseif (static::isModifier($token)) {
                $modifierIds[] = $token->id;
            } elseif ($token->is(T_USE)) {
                $tokenIndex = static::readTraitUse($tokens, $tokenIndex + 1, $currentClass);
            } elseif ($token->is(T_CASE)) {
                $caseName = $tokens[$tokenIndex + 1]->text ?? '';
                if (static::isIdentifier($caseName)) {
                    $currentClass->addMember($caseName, true);
                }
            } elseif ($token->is(T_CONST)) {
                $tokenIndex = static::readConstants($tokens, $tokenIndex + 1, $currentClass, static::isPublicByModifiers($modifierIds));
                $modifierIds = [];
            } elseif ($token->is(T_FUNCTION)) {
                $tokenIndex = static::readMethod($tokens, $tokenIndex + 1, $currentClass, static::isPublicByModifiers($modifierIds));
                $modifierIds = [];
            } elseif ($token->is(T_VARIABLE) && $modifierIds !== []) {
                $currentClass->addMember($token->text, static::isPublicByModifiers($modifierIds));
            }
        }
        return $knowledgePhpClasses;
    }

    /** @return PhpToken[] The tokens without whitespace, comments and attributes (`#[…]`) */
    protected static function findSignificantTokens(string $phpSource): array
    {
        $significantTokens = [];
        $attributeBracketDepth = 0;
        foreach (PhpToken::tokenize($phpSource) as $token) {
            if ($token->isIgnorable()) {
                continue;
            }
            if ($attributeBracketDepth > 0) {
                if ($token->text === '[' || $token->is(T_ATTRIBUTE)) {
                    $attributeBracketDepth++;
                } elseif ($token->text === ']') {
                    $attributeBracketDepth--;
                }
                continue;
            }
            if ($token->is(T_ATTRIBUTE)) {
                $attributeBracketDepth = 1;
                continue;
            }
            $significantTokens[] = $token;
        }
        return $significantTokens;
    }

    /** @param PhpToken[] $tokens A declaration with a name: not `new class`, not `Foo::class`, not `enum` as a name */
    protected static function isNamedDeclaration(array $tokens, int $tokenIndex): bool
    {
        $previousToken = $tokens[$tokenIndex - 1] ?? null;
        if ($previousToken !== null && $previousToken->is([T_NEW, T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
            return false;
        }
        $nameToken = $tokens[$tokenIndex + 1] ?? null;
        return $nameToken !== null && $nameToken->is(T_STRING);
    }

    /**
     * Reads `extends` and `implements` up to the opening brace of the body.
     *
     * @param PhpToken[] $tokens
     * @return int The index of the opening brace
     */
    protected static function readClassHeader(array $tokens, int $tokenIndex, KnowledgePhpClass $knowledgePhpClass): int
    {
        $isReadingParents = false;
        for (; $tokenIndex < count($tokens) && $tokens[$tokenIndex]->text !== '{'; $tokenIndex++) {
            $token = $tokens[$tokenIndex];
            if ($token->is([T_EXTENDS, T_IMPLEMENTS])) {
                $isReadingParents = true;
            } elseif ($token->text === ':') {
                $isReadingParents = false;
            } elseif ($isReadingParents && $token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $knowledgePhpClass->addParentName($token->text);
            }
        }
        return $tokenIndex;
    }

    /**
     * Reads the trait names of a `use` in a class body; a conflict block (`{ … insteadof … }`) is left to the caller.
     *
     * @param PhpToken[] $tokens
     * @return int The index of the last token read
     */
    protected static function readTraitUse(array $tokens, int $tokenIndex, KnowledgePhpClass $knowledgePhpClass): int
    {
        for (; $tokenIndex < count($tokens); $tokenIndex++) {
            $token = $tokens[$tokenIndex];
            if ($token->text === ';' || $token->text === '{') {
                return $tokenIndex - 1;
            }
            if ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $knowledgePhpClass->addParentName($token->text);
            }
        }
        return $tokenIndex;
    }

    /**
     * Reads `const [type] A = …, B = …;`: every name directly before an `=` outside brackets.
     *
     * @param PhpToken[] $tokens
     * @return int The index of the closing semicolon
     */
    protected static function readConstants(array $tokens, int $tokenIndex, KnowledgePhpClass $knowledgePhpClass, bool $isPublic): int
    {
        $bracketDepth = 0;
        for (; $tokenIndex < count($tokens); $tokenIndex++) {
            $text = $tokens[$tokenIndex]->text;
            if (in_array($text, ['(', '[', '{'], true)) {
                $bracketDepth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                $bracketDepth--;
            } elseif ($bracketDepth === 0 && $text === ';') {
                return $tokenIndex;
            } elseif ($bracketDepth === 0 && $text === '=' && static::isIdentifier($tokens[$tokenIndex - 1]->text)) {
                $knowledgePhpClass->addMember($tokens[$tokenIndex - 1]->text, $isPublic);
            }
        }
        return $tokenIndex;
    }

    /**
     * Reads a method's name and, for the constructor, its promoted properties; stops after the parameter list (the
     * body's braces are counted by the caller).
     *
     * @param PhpToken[] $tokens
     * @return int The index of the closing parenthesis of the parameter list
     */
    protected static function readMethod(array $tokens, int $tokenIndex, KnowledgePhpClass $knowledgePhpClass, bool $isPublic): int
    {
        if (($tokens[$tokenIndex]->text ?? '') === '&') {
            $tokenIndex++;
        }
        $methodName = $tokens[$tokenIndex]->text ?? '';
        if (static::isIdentifier($methodName) && !str_starts_with($methodName, '__')) {
            $knowledgePhpClass->addMember($methodName . '()', $isPublic);
        }
        $isConstructor = strcasecmp($methodName, '__construct') === 0;
        $parenthesisDepth = 0;
        $parameterModifierIds = [];
        for ($tokenIndex++; $tokenIndex < count($tokens); $tokenIndex++) {
            $token = $tokens[$tokenIndex];
            if ($token->text === '(') {
                $parenthesisDepth++;
            } elseif ($token->text === ')') {
                $parenthesisDepth--;
                if ($parenthesisDepth === 0) {
                    return $tokenIndex;
                }
            } elseif ($parenthesisDepth === 1 && $token->text === ',') {
                $parameterModifierIds = [];
            } elseif ($isConstructor && $parenthesisDepth === 1 && static::isModifier($token)) {
                $parameterModifierIds[] = $token->id;
            } elseif ($isConstructor && $parenthesisDepth === 1 && $token->is(T_VARIABLE) && $parameterModifierIds !== []) {
                $knowledgePhpClass->addMember($token->text, static::isPublicByModifiers($parameterModifierIds));
            }
        }
        return $tokenIndex;
    }

    protected static function isModifier(PhpToken $token): bool
    {
        if ($token->is([T_PUBLIC, T_PROTECTED, T_PRIVATE, T_VAR, T_STATIC, T_READONLY, T_ABSTRACT, T_FINAL])) {
            return true;
        }
        // asymmetric visibility (PHP 8.4): `private(set)` restricts the write, not the read
        return str_ends_with(strtolower($token->text), '(set)');
    }

    /** @param int[] $modifierIds Public unless `protected` or `private` (an interface member, `var`, `readonly` alone) */
    protected static function isPublicByModifiers(array $modifierIds): bool
    {
        return !in_array(T_PROTECTED, $modifierIds, true) && !in_array(T_PRIVATE, $modifierIds, true);
    }

    protected static function isIdentifier(string $text): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $text) === 1;
    }
}
