<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted\Fixtures;

use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Infrastructure\Untrusted\IsolatedSandboxSettings;

/**
 * An override of the bubblewrap arguments that appends descriptor binds and a umask whose values look like options
 * would (`--unshare-net`, `--unshare-all` as bind targets), and optionally an `--args` option.
 */
class ExtraArgumentsIsolatedProcess extends IsolatedProcess
{
    public static bool $withArgsOption = false;

    /** @return string[] */
    public static function buildBubblewrapArguments(
        string $workingDirectory,
        IsolatedSandboxSettings $isolatedSandboxSettings,
        bool $withSeccompProgram
    ): array {
        return array_merge(
            parent::buildBubblewrapArguments($workingDirectory, $isolatedSandboxSettings, $withSeccompProgram),
            ['--ro-bind-fd', '7', '--unshare-net', '--bind-fd', '8', '--unshare-all', '--umask', '0077'],
            static::$withArgsOption ? ['--args', '9'] : []
        );
    }
}
