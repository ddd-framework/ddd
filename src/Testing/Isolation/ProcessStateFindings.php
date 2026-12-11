<?php

declare(strict_types=1);

namespace DDD\Testing\Isolation;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use Traversable;

/**
 * Findings of the process-state inventory, by identifier (a later finding of the same identifier is kept beside the
 * first only when its kind differs). A plain collection on purpose: the inventory runs without a booted kernel.
 *
 * @implements IteratorAggregate<int, ProcessStateFinding>
 */
class ProcessStateFindings implements IteratorAggregate, Countable
{
    /** @var ProcessStateFinding[] */
    protected array $processStateFindings = [];

    public function add(ProcessStateFinding $processStateFinding): void
    {
        $this->processStateFindings[$processStateFinding->kind . '|' . $processStateFinding->identifier] ??= $processStateFinding;
    }

    public function contains(string $identifier): bool
    {
        foreach ($this->processStateFindings as $processStateFinding) {
            if ($processStateFinding->identifier === $identifier) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return ProcessStateFinding[]
     */
    public function getElements(): array
    {
        return array_values($this->processStateFindings);
    }

    /**
     * @return ProcessStateFinding[] The findings of one kind
     */
    public function getElementsOfKind(string $kind): array
    {
        return array_values(array_filter(
            $this->processStateFindings,
            static fn (ProcessStateFinding $processStateFinding): bool => $processStateFinding->kind === $kind
        ));
    }

    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->getElements());
    }

    public function count(): int
    {
        return count($this->processStateFindings);
    }
}
