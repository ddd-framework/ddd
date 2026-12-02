<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Libs;

use DDD\Infrastructure\Libs\ClassFinder;
use PHPUnit\Framework\TestCase;

/**
 * A directory that does not exist holds no class: no PHP warning, an empty list (an application image without
 * `src/Domain`).
 */
class ClassFinderMissingDirectoryTest extends TestCase
{
    /** @var string[] the warnings raised while the directory was scanned */
    protected array $raisedWarnings = [];

    public function testAMissingDirectoryYieldsNoClassAndNoWarning(): void
    {
        $missingDirectory = sys_get_temp_dir() . '/ddd-class-finder-missing-' . bin2hex(random_bytes(6));
        set_error_handler($this->recordRaisedWarning(...));
        try {
            $classes = ClassFinder::getClassesInDirectory($missingDirectory, [], false);
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $classes);
        $this->assertSame([], $this->raisedWarnings);
    }

    protected function recordRaisedWarning(int $errorNumber, string $errorMessage): bool
    {
        $this->raisedWarnings[] = $errorMessage;
        return true;
    }
}
