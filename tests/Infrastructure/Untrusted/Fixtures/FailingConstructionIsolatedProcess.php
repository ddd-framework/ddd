<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted\Fixtures;

use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Infrastructure\Untrusted\IsolatedSandboxProcess;
use DDD\Infrastructure\Untrusted\IsolatedSandboxSettings;

/**
 * A probe whose sandbox cannot be built although its tools are installed (as when the info file or a descriptor
 * cannot be created), and the cache key of a sandbox identity.
 */
class FailingConstructionIsolatedProcess extends IsolatedProcess
{
    /** @param string[] $arguments */
    protected static function buildSandboxedProcess(
        string $bubblewrapBinary,
        string $resolvedBinary,
        array $arguments,
        string $workingDirectory,
        IsolatedSandboxSettings $isolatedSandboxSettings,
        int $timeoutSeconds,
        ?int $addressSpaceBytes,
        string $networkNamespaceMode
    ): IsolatedSandboxProcess {
        throw new InternalErrorException('The sandbox info file cannot be created exclusively (it exists already or the directory is not writable)');
    }

    public static function probeOutcomeOf(string $networkNamespaceMode): string
    {
        return static::probeSandboxOutcome($networkNamespaceMode, null, null);
    }

    public static function sandboxIdentityKeyOf(?int $sandboxUserId, ?int $sandboxGroupId): ?string
    {
        return static::buildSandboxIdentityKey($sandboxUserId, $sandboxGroupId);
    }
}
