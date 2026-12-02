<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Libs;

use DDD\Infrastructure\Libs\Datafilter;
use PHPUnit\Framework\TestCase;

/**
 * The purifier's definition cache lies in a writable directory, never below vendor/ (read-only in an image, where
 * every purify() call warned "not writable").
 */
class DatafilterPurifierCacheTest extends TestCase
{
    /** @var string[] the warnings raised while HTML was sanitized */
    protected array $raisedWarnings = [];

    public function testTheDefinitionCacheLiesInAWritableDirectoryOutsideVendor(): void
    {
        $serializerPath = Datafilter::findWritablePurifierSerializerPath();
        $this->assertNotNull($serializerPath);
        $this->assertDirectoryIsWritable($serializerPath);
        $this->assertStringNotContainsString('/vendor/', $serializerPath);

        $purifierConfig = Datafilter::initializePurifier()->config;
        $this->assertSame($serializerPath, $purifierConfig->get('Cache.SerializerPath'));
    }

    public function testSanitizingRaisesNoWarning(): void
    {
        set_error_handler($this->recordRaisedWarning(...));
        try {
            $sanitizedHtml = Datafilter::sanitizeHtml('<p>Hello <b>world</b><script>alert(1)</script></p>');
        } finally {
            restore_error_handler();
        }
        $this->assertStringNotContainsString('<script', $sanitizedHtml);
        $this->assertSame([], $this->raisedWarnings);
    }

    protected function recordRaisedWarning(int $errorNumber, string $errorMessage): bool
    {
        $this->raisedWarnings[] = $errorMessage;
        return true;
    }
}
