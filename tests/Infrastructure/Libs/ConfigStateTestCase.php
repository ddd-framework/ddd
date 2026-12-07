<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Libs;

use DDD\Infrastructure\Libs\Config;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Base of the Config tests that build their own config roots: keeps the static state of Config (roots, tree, stage,
 * caches, reported env names) and the environment variables a test touches, and puts them back afterwards. Files are
 * written below a fresh temporary directory.
 */
abstract class ConfigStateTestCase extends TestCase
{
    protected const array CONFIG_STATE_PROPERTIES = [
        'appRootDirectories', 'moduleRootDirectories', 'configTree', 'configNodeRootRanksByPath',
        'configNodePathsWithoutOwnFile', 'stage', 'isStageResolved', 'isInvalidStageReported', 'stageRootDirectories',
        'reportedLegacyEnvNames', 'settingValuesByTierKey', 'configTreesByTierKey', 'configNodeRootRanksByTierKey',
        'configNodePathsWithoutOwnFileByTierKey', 'env',
    ];

    /** @var array<string, mixed> the static state before the test */
    protected array $configStateBefore = [];

    /** @var array<string, mixed> the $_ENV entries a test set, as they were before */
    protected array $environmentBefore = [];

    protected string $temporaryDirectory;

    protected function setUp(): void
    {
        foreach (self::CONFIG_STATE_PROPERTIES as $propertyName) {
            $property = new ReflectionProperty(Config::class, $propertyName);
            $this->configStateBefore[$propertyName] = $property->isInitialized() ? $property->getValue() : null;
        }
        foreach (['appRootDirectories', 'moduleRootDirectories', 'configTree', 'configNodeRootRanksByPath',
            'configNodePathsWithoutOwnFile', 'stageRootDirectories', 'reportedLegacyEnvNames',
            'settingValuesByTierKey', 'configTreesByTierKey', 'configNodeRootRanksByTierKey',
            'configNodePathsWithoutOwnFileByTierKey'] as $propertyName) {
            (new ReflectionProperty(Config::class, $propertyName))->setValue(null, []);
        }
        (new ReflectionProperty(Config::class, 'env'))->setValue(null, null);
        Config::setStage(null);
        $this->temporaryDirectory = sys_get_temp_dir() . '/ddd-config-test-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->temporaryDirectory, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->configStateBefore as $propertyName => $value) {
            $property = new ReflectionProperty(Config::class, $propertyName);
            if ($value !== null || $property->getType()?->allowsNull()) {
                $property->setValue(null, $value);
            } else {
                $property->setValue(null, []);
            }
        }
        foreach ($this->environmentBefore as $environmentName => $value) {
            if ($value === null) {
                unset($_ENV[$environmentName]);
            } else {
                $_ENV[$environmentName] = $value;
            }
        }
        $this->removeDirectory($this->temporaryDirectory);
    }

    /** Sets an env variable for this test (put back in tearDown) */
    protected function setEnvironmentVariable(string $environmentName, ?string $value): void
    {
        if (!array_key_exists($environmentName, $this->environmentBefore)) {
            $this->environmentBefore[$environmentName] = $_ENV[$environmentName] ?? null;
        }
        if ($value === null) {
            unset($_ENV[$environmentName]);
        } else {
            $_ENV[$environmentName] = $value;
        }
    }

    /** Writes a PHP config file returning $value at $relativePath below the temporary directory; returns the path */
    protected function writeConfigFile(string $relativePath, mixed $value): string
    {
        $filePath = $this->temporaryDirectory . '/' . $relativePath;
        if (!is_dir(dirname($filePath))) {
            mkdir(dirname($filePath), 0777, true);
        }
        file_put_contents($filePath, "<?php\nreturn " . var_export($value, true) . ";\n");
        return $filePath;
    }

    /** Creates a config root below the temporary directory and registers it */
    protected function addConfigRoot(string $relativePath, bool $isModule): string
    {
        $rootDirectory = $this->temporaryDirectory . '/' . $relativePath;
        if (!is_dir($rootDirectory)) {
            mkdir($rootDirectory, 0777, true);
        }
        Config::addConfigDirectory($rootDirectory, $isModule);
        return $rootDirectory;
    }

    /** @return string[] The deprecation messages raised while $callable ran */
    protected function collectDeprecationsRaisedBy(callable $callable): array
    {
        $deprecations = [];
        set_error_handler(static function (int $type, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;
            return true;
        }, E_USER_DEPRECATED);
        try {
            $callable();
        } finally {
            restore_error_handler();
        }
        return $deprecations;
    }

    protected function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (array_diff(scandir($directory) ?: [], ['.', '..']) as $entry) {
            $entryPath = $directory . '/' . $entry;
            is_dir($entryPath) ? $this->removeDirectory($entryPath) : unlink($entryPath);
        }
        rmdir($directory);
    }
}
