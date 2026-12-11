<?php

declare(strict_types=1);

namespace DDD\Tests\Testing\Isolation\Fixtures;

/**
 * Fixture of the process-state scan: never loaded by any test (the scan reads it as tokens). It holds every form of
 * process state the scan must report, and forms it must not report.
 */
abstract class NeverLoadedStateHolder
{
    protected static array $cachedRowsById = [], $secondProperty;

    public static ?self $instance = null;

    /** a constant and an instance property are no process state */
    public const string SCOPE = 'DEFAULT';

    protected array $instanceRows = [];

    abstract public static function create(): static;

    public function findRow(int $rowId): array
    {
        static $rowsByIdOfMethod = [], $hitCount = 0;
        $hitCount++;
        $loader = function () use ($rowId): array {
            static $closureMemo = null;
            return $closureMemo ??= [$rowId];
        };
        $instance = new static();
        static::$cachedRowsById[$rowId] ??= $loader();
        return $rowsByIdOfMethod[$rowId] ??= static::$cachedRowsById[$rowId];
    }

    public static function build(): static
    {
        return new class () extends NeverLoadedStateHolder {
            protected static int $anonymousCounter = 0;

            public static function create(): static
            {
                return new static();
            }
        };
    }
}

function neverLoadedFunction(): int
{
    static $callCount = 0;
    return ++$callCount;
}
