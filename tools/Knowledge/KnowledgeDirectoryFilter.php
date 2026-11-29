<?php

declare(strict_types=1);

namespace DDD\Tools\Knowledge;

use RecursiveFilterIterator;
use RecursiveIterator;

/**
 * Leaves out the folders a check never enters (`vendor`, `node_modules`, …) at any depth.
 */
class KnowledgeDirectoryFilter extends RecursiveFilterIterator
{
    /** @param string[] $excludedDirectoryNames */
    public function __construct(RecursiveIterator $iterator, protected array $excludedDirectoryNames)
    {
        parent::__construct($iterator);
    }

    public function accept(): bool
    {
        $current = $this->current();
        return !($current->isDir() && in_array($current->getFilename(), $this->excludedDirectoryNames, true));
    }

    public function getChildren(): static
    {
        return new static($this->getInnerIterator()->getChildren(), $this->excludedDirectoryNames);
    }
}
