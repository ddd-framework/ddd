<?php

declare(strict_types=1);

namespace DDD\Testing\Isolation;

/**
 * Plain object on purpose (no framework base class): the inventory runs in test suites without a booted kernel.
 *
 * One place where process state lives or a scope is named, found by {@see ProcessStateScanner} or by reflection:
 * - a static property (`Class::$property`),
 * - a function-local `static` variable (`Class::method()::$variable`; a closure counts for its enclosing method),
 * - a property of a container service (`Class->$property`),
 * - a string literal naming the database scope `DEFAULT`.
 */
class ProcessStateFinding
{
    public const string KIND_STATIC_PROPERTY = 'STATIC_PROPERTY';
    public const string KIND_FUNCTION_STATIC_VARIABLE = 'FUNCTION_STATIC_VARIABLE';
    public const string KIND_SERVICE_PROPERTY = 'SERVICE_PROPERTY';
    public const string KIND_DEFAULT_SCOPE_REFERENCE = 'DEFAULT_SCOPE_REFERENCE';

    public function __construct(
        /** @var string The classification key (see the class docblock); for a scope reference `<file>:<line>` */
        public string $identifier,
        /** @var string One of the KIND_ constants */
        public string $kind,
        /** @var string File the finding is in (as scanned; empty for a finding of reflection without a file) */
        public string $filePath = '',
        /** @var int Line of the finding (0 when unknown) */
        public int $line = 0
    ) {
    }

    /** `Class::$property (src/Foo.php:12)` */
    public function describe(): string
    {
        return $this->identifier . ($this->filePath !== '' ? ' (' . $this->filePath . ':' . $this->line . ')' : '');
    }
}
