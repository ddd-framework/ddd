<?php

declare(strict_types=1);

namespace DDD\Tools\Knowledge;

use ArrayIterator;
use IteratorAggregate;
use Traversable;

/**
 * The classes a PHP source declares, by short name.
 *
 * @implements IteratorAggregate<string, KnowledgePhpClass>
 */
class KnowledgePhpClasses implements IteratorAggregate
{
    /** @var KnowledgePhpClass[] */
    protected array $classesByName = [];

    public function addClass(KnowledgePhpClass $knowledgePhpClass): void
    {
        $this->classesByName[$knowledgePhpClass->name] ??= $knowledgePhpClass;
    }

    public function findClassByName(string $className): ?KnowledgePhpClass
    {
        return $this->classesByName[$className] ?? null;
    }

    public function count(): int
    {
        return count($this->classesByName);
    }

    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->classesByName);
    }
}
