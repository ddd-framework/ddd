<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Libs;

use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Traits\SingletonTrait;
use InvalidArgumentException;

/**
 * The configuration of an application: committed config files (settings) and the environment (secrets, platform).
 *
 * - {@see self::get()}: a value by its dot path from the config roots (application, then modules, then the framework);
 *   a file of a higher root replaces the file at the same path whole.
 * - Stage layer: `<root>/@stages/<APP_STAGE>/<same path>.php` is merged key by key (recursively) over the file that
 *   won at that path ({@see self::getStage()}, {@see self::mergeConfigValuesKeyByKey()}).
 * - {@see self::getSetting()}: a setting — the application's config (stage file, then base file), else the package's
 *   config default; never the environment. Tests set a value with {@see self::overrideSettingForTest()}.
 * - {@see self::getEnv()}: secrets and platform values (hosts, ports, URLs, APP_ENV, APP_STAGE) only.
 */
class Config
{
    use SingletonTrait;

    /** @var string The platform env variable naming the stage (prod, staging, dev, a workspace name, …) */
    public const string STAGE_ENV_NAME = 'APP_STAGE';

    /** @var string The folder of a config root that holds one folder per stage */
    public const string STAGES_DIRECTORY_NAME = '@stages';

    /** @var string A stage name is one safe path segment: letters, digits, `_` and `-`, at most 64 characters */
    public const string STAGE_NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/';

    /** @var string|null The stage of this process; null = no stage layer */
    protected static ?string $stage = null;

    /** @var bool Whether {@see self::$stage} was resolved (read from APP_STAGE or set) */
    protected static bool $isStageResolved = false;

    /** @var bool Whether an invalid APP_STAGE was reported in this process */
    protected static bool $isInvalidStageReported = false;

    /**
     * Search roots that are stage roots (`<root>/@stages/<stage>`): their files are merged over the file of a lower
     * root, they never replace it.
     * @var bool[] by directory
     */
    protected static array $stageRootDirectories = [];

    /**
     * Application values set by tests, by dot path, in the order they were set ({@see self::overrideSettingForTest()}).
     * @var array<string, mixed>
     */
    protected static array $settingOverridesForTest = [];

    /**
     * Process cache of {@see self::getApplicationValue()} / {@see self::getPackageValue()}: by tier key (tier, its
     * roots, the stage), then by dot path. A change of the roots or the stage is a new tier key.
     * @var array<string, array<string, mixed>>
     */
    protected static array $settingValuesByTierKey = [];

    /**
     * The config trees read for one tier (same keys as {@see self::$settingValuesByTierKey}); kept so a tier reads
     * each file once per process.
     * @var array<string, array>
     */
    protected static array $configTreesByTierKey = [];

    /** @var array<string, int[]> {@see self::$configNodeRootRanksByPath} of each tier */
    protected static array $configNodeRootRanksByTierKey = [];

    /** @var array<string, bool[]> {@see self::$configNodePathsWithoutOwnFile} of each tier */
    protected static array $configNodePathsWithoutOwnFileByTierKey = [];

    /**
     * Application-level config root folders. Always searched before module-level roots.
     * @var string[]
     */
    protected static array $appRootDirectories = [];

    /**
     * Module-level config root folders (DDD framework + modules). Searched after app roots.
     * @var string[]
     */
    protected static array $moduleRootDirectories = [];

    protected static array $configTree;

    /**
     * Root rank (index in the search order, 0 = highest) of each config file read, by its dot path.
     * @var int[]
     */
    protected static array $configNodeRootRanksByPath = [];

    /**
     * Dot paths of folders known to have no file of their own (in no root).
     * @var bool[]
     */
    protected static array $configNodePathsWithoutOwnFile = [];

    protected static ?array $env = null;

    /**
     * Add new config directory in which we can search for values.
     * Newer config directories within the same tier are searched first.
     * App-level directories are always searched before module-level directories.
     *
     * @param string $configRootDirectory
     * @param bool $isModule True for DDD framework / module configs (lower priority),
     *                       false for application configs (higher priority).
     * @return void
     */
    protected function addConfigRootDirectory(string $configRootDirectory, bool $isModule = false): void
    {
        // Silently ignore non-existent directories — not every package (e.g. DDD framework
        // itself, or a module without config) ships a config/app folder.
        if (!is_dir($configRootDirectory)) {
            return;
        }

        $target = $isModule ? 'moduleRootDirectories' : 'appRootDirectories';

        if (in_array($configRootDirectory, self::$$target, true)) {
            return;
        }

        // Add the new root directory at the beginning of its tier
        array_unshift(self::$$target, $configRootDirectory);
        // the root ranks of the files read so far changed
        self::$configNodeRootRanksByPath = [];
        self::$configNodePathsWithoutOwnFile = [];
    }

    /**
     * Public method to add config directory that also handles the Config instance creation
     *
     * @param string $configRootDirectory
     * @param bool $isModule True for DDD framework / module configs (lower priority),
     *                       false for application configs (higher priority).
     * @return void
     */
    public static function addConfigDirectory(string $configRootDirectory, bool $isModule = false): void
    {
        /** @var Config $configInstance */
        $configInstance = self::getInstance();
        $configInstance->addConfigRootDirectory($configRootDirectory, $isModule);
    }

    /**
     * The search roots in priority order: application roots, then module roots; each preceded by its stage root
     * (`<root>/@stages/<stage>`) when a stage is set and the root has one.
     *
     * @return string[]
     */
    protected static function getRootDirectories(): array
    {
        $stage = static::getStage();
        $searchRootDirectories = [];
        foreach ([...self::$appRootDirectories, ...self::$moduleRootDirectories] as $rootDirectory) {
            if ($stage !== null) {
                $stageRootDirectory = static::getStageRootDirectory($rootDirectory, $stage);
                if (is_dir($stageRootDirectory)) {
                    self::$stageRootDirectories[$stageRootDirectory] = true;
                    $searchRootDirectories[] = $stageRootDirectory;
                }
            }
            $searchRootDirectories[] = $rootDirectory;
        }
        return $searchRootDirectories;
    }

    /** `<root>/@stages/<stage>` */
    public static function getStageRootDirectory(string $rootDirectory, string $stage): string
    {
        return $rootDirectory . DIRECTORY_SEPARATOR . self::STAGES_DIRECTORY_NAME . DIRECTORY_SEPARATOR . $stage;
    }

    /**
     * Every config root directory in search order (application roots first, then module roots) — for code that lists
     * what the roots hold (e.g. every skill file of every module) instead of resolving one key through {@see get()}.
     * The stage roots are not listed (they only overlay files of these roots).
     *
     * @return string[]
     */
    public static function getConfigRootDirectories(): array
    {
        return [...self::$appRootDirectories, ...self::$moduleRootDirectories];
    }

    /**
     * Reads a config value by its dot path (`Area.file.key…`).
     *
     * Resolution, per root in priority order (application roots, then module roots):
     * - a path segment may name a file (`Translations.php`, `.md`, `.txt`) and a folder (`Translations/`) side by
     *   side, in one root or across roots. A key the file defines wins; a key it does not define is looked up in the
     *   folder of the same name, in this root and in every lower root. The file therefore never hides the folder.
     * - a file replaces the file at the same path in a lower root whole (an application file is an override of the
     *   module's file, not a patch of it).
     * - reading the node itself (`Common.Translations`) answers the file's value, plus the entries read from the
     *   folder so far; for a key both define, the one from the higher root wins, and within one root the file wins.
     *   Folders are never listed, so an entry of the folder appears only once something read it.
     *
     * @param string $searchString
     * @param bool $prioritizeDirectorySearch true: within one root the folder is looked at before the file
     * @return mixed
     */
    public static function get(string $searchString, bool $prioritizeDirectorySearch = false): mixed
    {
        /** @var Config $configInstance */
        $configInstance = self::getInstance();
        return static::applySettingOverridesForTest(
            $searchString,
            $configInstance->searchInConfig($searchString, $prioritizeDirectorySearch)
        );
    }

    /**
     * @param string $searchString
     * @param bool $prioritizeDirectorySearch
     * @return mixed
     */
    protected function searchInConfig(
        string $searchString,
        bool $prioritizeDirectorySearch
    ): mixed {
        if ($searchString === '') {
            return null;
        }
        $treeValue = $this->searchInConfigTree($searchString);
        $isNodeAssembledFromDeeperFilesOnly = $treeValue && $this->isConfigNodeAssembledFromDeeperFilesOnly($searchString);
        if ($treeValue && !$isNodeAssembledFromDeeperFilesOnly) {
            return $treeValue;
        }
        $searchKeys = self::explodeSearchString($searchString);
        $nodePathsAnsweredByAFile = [];
        $stageOverlayRootRanksByNodePath = [];
        foreach (self::getRootDirectories() as $rootRank => $configRoot) {
            if ($this->resolveInConfigDirectory(
                $configRoot,
                $rootRank,
                $searchKeys,
                [],
                $prioritizeDirectorySearch,
                $nodePathsAnsweredByAFile,
                isset(self::$stageRootDirectories[$configRoot]),
                $stageOverlayRootRanksByNodePath
            )) {
                return $this->searchInConfigTree($searchString);
            }
        }
        // stage files without a file at their path in any root: merged over nothing
        foreach ($stageOverlayRootRanksByNodePath as $nodePath => $stageOverlayRootRanksByFilePath) {
            $this->loadConfigFileIntoTree(
                null,
                self::explodeSearchString((string)$nodePath),
                max($stageOverlayRootRanksByFilePath),
                $stageOverlayRootRanksByFilePath
            );
        }
        if ($isNodeAssembledFromDeeperFilesOnly) {
            // a folder without a file of its own: what was read below it is all there is
            self::$configNodePathsWithoutOwnFile[$searchString] = true;
        }
        return $this->searchInConfigTree($searchString);
    }

    /**
     * Walks one root along the search keys; loads each file met on the way (file before folder, unless the folder is
     * prioritized) until one of them answers the search.
     *
     * @param string[] $searchKeys the keys still to walk
     * @param string[] $nodeKeys the keys walked so far (the path of $configDirectory below the root)
     * @param bool[] $nodePathsAnsweredByAFile dot paths a file of a higher root already stands for (by reference:
     *                                         filled across the roots of one search)
     * @param bool $isStageRoot the root is a stage root: its files are overlays, collected in
     *                          $stageOverlayRootRanksByNodePath and merged when the file at their path is loaded
     * @param array<string, int[]> $stageOverlayRootRanksByNodePath overlays found so far, by dot path: root rank by
     *                                                              file path, highest priority first (by reference)
     */
    protected function resolveInConfigDirectory(
        string $configDirectory,
        int $rootRank,
        array $searchKeys,
        array $nodeKeys,
        bool $prioritizeDirectorySearch,
        array &$nodePathsAnsweredByAFile,
        bool $isStageRoot = false,
        array &$stageOverlayRootRanksByNodePath = []
    ): bool {
        if (!$searchKeys) {
            return false;
        }
        $currentKey = array_shift($searchKeys);
        $nodeKeys[] = $currentKey;
        $nodePath = implode('.', $nodeKeys);
        $directoryItems = scandir($configDirectory);
        if (!$directoryItems) {
            return false;
        }
        $lowercaseDirectoryItems = array_map('strtolower', $directoryItems);
        $lowercaseCurrentKey = strtolower($currentKey);

        $configFilePath = null;
        foreach (['php', 'md', 'txt'] as $extension) {
            $itemIndex = array_search($lowercaseCurrentKey . '.' . $extension, $lowercaseDirectoryItems, true);
            if ($itemIndex !== false) {
                $candidatePath = $configDirectory . DIRECTORY_SEPARATOR . $directoryItems[$itemIndex];
                if (is_file($candidatePath)) {
                    $configFilePath = $candidatePath;
                    break;
                }
            }
        }
        $subdirectoryPath = null;
        $itemIndex = array_search($lowercaseCurrentKey, $lowercaseDirectoryItems, true);
        if ($itemIndex !== false) {
            $candidatePath = $configDirectory . DIRECTORY_SEPARATOR . $directoryItems[$itemIndex];
            if (is_dir($candidatePath)) {
                $subdirectoryPath = $candidatePath;
            }
        }
        // a file of a higher root at the same path replaces this one whole (a stage file of a lower root included)
        if ($configFilePath !== null && isset($nodePathsAnsweredByAFile[$nodePath])) {
            $configFilePath = null;
        }
        // a stage file neither answers nor replaces: it is merged over the file a lower root holds at its path
        if ($configFilePath !== null && $isStageRoot) {
            $stageOverlayRootRanksByNodePath[$nodePath][$configFilePath] = $rootRank;
            $configFilePath = null;
        }

        if ($prioritizeDirectorySearch && $subdirectoryPath !== null && $this->resolveInConfigDirectory(
            $subdirectoryPath,
            $rootRank,
            $searchKeys,
            $nodeKeys,
            $prioritizeDirectorySearch,
            $nodePathsAnsweredByAFile,
            $isStageRoot,
            $stageOverlayRootRanksByNodePath
        )) {
            return true;
        }
        if ($configFilePath !== null) {
            $nodePathsAnsweredByAFile[$nodePath] = true;
            $stageOverlayRootRanksByFilePath = $stageOverlayRootRanksByNodePath[$nodePath] ?? [];
            unset($stageOverlayRootRanksByNodePath[$nodePath]);
            $this->loadConfigFileIntoTree($configFilePath, $nodeKeys, $rootRank, $stageOverlayRootRanksByFilePath);
            $searchedValue = $this->searchInConfigTree($nodePath . ($searchKeys ? '.' . implode('.', $searchKeys) : ''));
            if ($searchedValue !== null) {
                return true;
            }
        }
        if (!$prioritizeDirectorySearch && $subdirectoryPath !== null) {
            return $this->resolveInConfigDirectory(
                $subdirectoryPath,
                $rootRank,
                $searchKeys,
                $nodeKeys,
                $prioritizeDirectorySearch,
                $nodePathsAnsweredByAFile,
                $isStageRoot,
                $stageOverlayRootRanksByNodePath
            );
        }
        return false;
    }

    /**
     * Puts a config file's value into the tree at its path. An array value is merged with the entries already read
     * below that path (from the folder of the same name): for a key both hold, the entry of the higher root wins, and
     * within one root the file wins. The stage files of the path are merged over the file's value first, the one of
     * the lowest root first ({@see self::mergeConfigValuesKeyByKey()}).
     *
     * @param string|null $configFilePath null: no file at this path, only stage files
     * @param string[] $nodeKeys
     * @param int[] $stageOverlayRootRanksByFilePath stage files of this path (root rank by file path), highest priority first
     */
    protected function loadConfigFileIntoTree(
        ?string $configFilePath,
        array $nodeKeys,
        int $rootRank,
        array $stageOverlayRootRanksByFilePath = []
    ): void {
        $nodePath = implode('.', $nodeKeys);
        if (!isset(self::$configTree)) {
            self::$configTree = [];
        }
        $currentTreeElement = &self::$configTree;
        foreach ($nodeKeys as $nodeKey) {
            // keep the files already read below this path (resetting it dropped every sibling, e.g. reading one
            // AI.Skills.* file dropped every other AI.* entry of the process); only a non-array value is replaced
            if (!isset($currentTreeElement[$nodeKey]) || !is_array($currentTreeElement[$nodeKey])) {
                $currentTreeElement[$nodeKey] = [];
            }
            $currentTreeElement = &$currentTreeElement[$nodeKey];
        }
        // already in the tree from this file (the tree may have been replaced since, e.g. by a test)
        if (isset(self::$configNodeRootRanksByPath[$nodePath]) && self::$configNodeRootRanksByPath[$nodePath] === $rootRank
            && $currentTreeElement !== []) {
            return;
        }
        $fileValue = $configFilePath !== null ? static::readConfigFile($configFilePath) : [];
        foreach (array_reverse($stageOverlayRootRanksByFilePath, true) as $stageOverlayFilePath => $stageOverlayRootRank) {
            $fileValue = static::mergeConfigValuesKeyByKey($fileValue, static::readConfigFile((string)$stageOverlayFilePath));
        }
        if (is_array($fileValue) && is_array($currentTreeElement) && $currentTreeElement !== []) {
            foreach ($currentTreeElement as $entryKey => $entryValue) {
                if (!array_key_exists($entryKey, $fileValue)
                    || $this->findHighestRootRankBelowConfigNode($nodePath . '.' . $entryKey) < $rootRank) {
                    $fileValue[$entryKey] = $entryValue;
                }
            }
        }
        $currentTreeElement = $fileValue;
        self::$configNodeRootRanksByPath[$nodePath] = $rootRank;
        unset(self::$configNodePathsWithoutOwnFile[$nodePath]);
    }

    /** The value of a config file: a PHP file's return value, the text of a `.md` / `.txt` file */
    protected static function readConfigFile(string $configFilePath): mixed
    {
        $fileExtension = strtolower(pathinfo($configFilePath, PATHINFO_EXTENSION));
        return ($fileExtension === 'md' || $fileExtension === 'txt')
            ? file_get_contents($configFilePath)
            : require $configFilePath;
    }

    /**
     * Merges a stage value over a base value KEY BY KEY: where both are arrays and the overlay is a map (not a list),
     * each key of the overlay is merged recursively over the base's key; anything else (a scalar, a list, an empty
     * array) replaces the base value. A list is replaced whole, so `[]` in a stage file empties a list.
     */
    public static function mergeConfigValuesKeyByKey(mixed $baseValue, mixed $overlayValue): mixed
    {
        if (!is_array($baseValue) || !is_array($overlayValue) || array_is_list($overlayValue)) {
            return $overlayValue;
        }
        foreach ($overlayValue as $overlayKey => $overlayEntry) {
            $baseValue[$overlayKey] = array_key_exists($overlayKey, $baseValue)
                ? static::mergeConfigValuesKeyByKey($baseValue[$overlayKey], $overlayEntry)
                : $overlayEntry;
        }
        return $baseValue;
    }

    /** The best (lowest) root rank of the files read at or below a node; PHP_INT_MAX when none */
    protected function findHighestRootRankBelowConfigNode(string $nodePath): int
    {
        $highestRootRank = PHP_INT_MAX;
        foreach (self::$configNodeRootRanksByPath as $loadedNodePath => $rootRank) {
            if (($loadedNodePath === $nodePath || str_starts_with($loadedNodePath, $nodePath . '.')) && $rootRank < $highestRootRank) {
                $highestRootRank = $rootRank;
            }
        }
        return $highestRootRank;
    }

    /**
     * True when the tree holds the node only because files below it were read (its folder), while a file of the node
     * itself or of a node above it was never read: the cached value may lack the node's own file.
     */
    protected function isConfigNodeAssembledFromDeeperFilesOnly(string $nodePath): bool
    {
        if (isset(self::$configNodePathsWithoutOwnFile[$nodePath])) {
            return false;
        }
        $hasDeeperFile = false;
        foreach (self::$configNodeRootRanksByPath as $loadedNodePath => $rootRank) {
            if ($loadedNodePath === $nodePath || str_starts_with($nodePath, $loadedNodePath . '.')) {
                return false;
            }
            if (str_starts_with($loadedNodePath, $nodePath . '.')) {
                $hasDeeperFile = true;
            }
        }
        return $hasDeeperFile;
    }

    /**
     * @param string $searchString
     * @return mixed
     */
    public function searchInConfigTree(string $searchString): mixed
    {
        if (!isset(self::$configTree)) {
            return null;
        }
        $explodedSearchString = self::explodeSearchString($searchString);
        $currentIndex = &self::$configTree;
        foreach ($explodedSearchString as $currentSubindex) {
            if (isset($currentIndex[$currentSubindex])) {
                $currentIndex = &$currentIndex[$currentSubindex];
            } else {
                return null;
            }
        }
        return $currentIndex;
    }

    public static function explodeSearchString(string $searchString): array
    {
        return explode('.', $searchString);
    }

    public static function setEnv(array $env): void
    {
        self::$env = $env;
    }

    /**
     * The stage of this process: the platform env variable `APP_STAGE` (from the process environment or `.env`), read
     * once per process. Null when unset, empty or not a safe path segment ({@see self::STAGE_NAME_PATTERN}); an
     * invalid name is reported once (error log) and switches the stage layer off instead of failing.
     */
    public static function getStage(): ?string
    {
        if (self::$isStageResolved) {
            return self::$stage;
        }
        $stage = static::readStageFromEnvironment();
        if ($stage !== null && !static::isValidStageName($stage)) {
            static::reportInvalidStageName($stage);
            $stage = null;
        }
        self::$stage = $stage;
        self::$isStageResolved = true;
        return self::$stage;
    }

    /**
     * Sets the stage of this process (tests, a bootstrap that knows its stage); null = no stage layer. The config
     * read so far is dropped, so the next read sees the stage files.
     *
     * @throws InvalidArgumentException When the name is not a safe path segment
     */
    public static function setStage(?string $stage): void
    {
        if ($stage !== null && !static::isValidStageName($stage)) {
            throw new InvalidArgumentException(
                'Invalid stage name "' . $stage . '": letters, digits, "_" and "-", at most 64 characters.'
            );
        }
        self::$stage = $stage;
        self::$isStageResolved = true;
        static::forgetConfigReadSoFar();
    }

    /** Reads `APP_STAGE` again on the next {@see self::getStage()} and drops the config read so far */
    public static function resetStage(): void
    {
        self::$stage = null;
        self::$isStageResolved = false;
        self::$isInvalidStageReported = false;
        static::forgetConfigReadSoFar();
    }

    /** True for one safe path segment: letters, digits, `_` and `-`, starting with a letter or digit, at most 64 characters */
    public static function isValidStageName(string $stageName): bool
    {
        return preg_match(self::STAGE_NAME_PATTERN, $stageName) === 1;
    }

    /** `APP_STAGE` from `.env` (Config) or the process environment; null when unset or empty */
    protected static function readStageFromEnvironment(): ?string
    {
        $stage = static::getEnv(self::STAGE_ENV_NAME);
        if ($stage === null || $stage === '' || $stage === false) {
            $stage = $_SERVER[self::STAGE_ENV_NAME] ?? getenv(self::STAGE_ENV_NAME);
        }
        if ($stage === null || $stage === false || $stage === '' || is_bool($stage)) {
            return null;
        }
        return trim((string)$stage) !== '' ? trim((string)$stage) : null;
    }

    /** Reports an invalid `APP_STAGE` once per process; the stage layer stays off */
    protected static function reportInvalidStageName(string $stageName): void
    {
        if (self::$isInvalidStageReported) {
            return;
        }
        self::$isInvalidStageReported = true;
        error_log(
            'mgamadeus/ddd: ' . self::STAGE_ENV_NAME . ' "' . substr($stageName, 0, 80) . '" is no valid stage name '
            . '(letters, digits, "_" and "-", at most 64 characters); the config stage layer is off.'
        );
    }

    /** Drops the config tree read so far (all roots and every tier); the next read loads the files again */
    protected static function forgetConfigReadSoFar(): void
    {
        self::$configTree = [];
        self::$configNodeRootRanksByPath = [];
        self::$configNodePathsWithoutOwnFile = [];
        self::$stageRootDirectories = [];
        self::$settingValuesByTierKey = [];
        self::$configTreesByTierKey = [];
        self::$configNodeRootRanksByTierKey = [];
        self::$configNodePathsWithoutOwnFileByTierKey = [];
    }

    /**
     * A SETTING (anything that is neither a secret nor a platform value): resolution order
     *
     * 1. a value a test set ({@see self::overrideSettingForTest()});
     * 2. the application's config: its stage file (`config/app/@stages/<APP_STAGE>/…`), then its base file;
     * 3. the package's config default (modules, then the framework; their stage files included).
     *
     * Per key: an application file that leaves the key out gets the package default (unlike {@see self::get()}, where
     * the application's file replaces the package's file whole). A value of null counts as not set, so a null in a
     * stage file takes the committed application value away. A setting is never read from the environment; secrets
     * and platform values (hosts, ports, URLs, APP_ENV, APP_STAGE) are {@see self::getEnv()}.
     *
     * @param string $configPath dot path of the setting, e.g. `Common.HttpClient.timeoutSeconds`
     * @return mixed
     */
    public static function getSetting(string $configPath): mixed
    {
        return static::getApplicationValue($configPath) ?? static::getPackageValue($configPath);
    }

    /**
     * The value the application's config roots alone give a dot path (their stage files included, a value a test set
     * on top); null = not set
     */
    public static function getApplicationValue(string $configPath): mixed
    {
        return static::applySettingOverridesForTest($configPath, static::searchInRootTier(true, $configPath));
    }

    /** The value the module and framework config roots alone give a dot path (their stage files included); null = not set */
    public static function getPackageValue(string $configPath): mixed
    {
        return static::searchInRootTier(false, $configPath);
    }

    /**
     * TESTS ONLY: sets an application value by dot path, above the stage and base files of the application.
     * {@see self::get()}, {@see self::getSetting()} and {@see self::getApplicationValue()} return it for the path,
     * the keys below it, and as part of an ancestor's value. A null takes the application value away
     * ({@see self::getSetting()} then answers the package default). Set again, the latest value wins; undone by
     * {@see self::resetSettingOverridesForTest()} (call it in `tearDown()`).
     *
     * @throws InvalidArgumentException When the path is empty
     */
    public static function overrideSettingForTest(string $configPath, mixed $value): void
    {
        if ($configPath === '') {
            throw new InvalidArgumentException('A setting override needs a dot path.');
        }
        // re-set at the end: overrides apply in the order they were set
        unset(self::$settingOverridesForTest[$configPath]);
        self::$settingOverridesForTest[$configPath] = $value;
    }

    /** TESTS ONLY: removes every value set by {@see self::overrideSettingForTest()} */
    public static function resetSettingOverridesForTest(): void
    {
        self::$settingOverridesForTest = [];
    }

    /**
     * The value of a dot path with the test overrides applied, in the order they were set: an override of the path
     * itself replaces it, one of an ancestor gives the part of its value below it, one of a descendant is set into it.
     */
    protected static function applySettingOverridesForTest(string $configPath, mixed $value): mixed
    {
        foreach (self::$settingOverridesForTest as $overridePath => $overrideValue) {
            $overridePath = (string)$overridePath;
            if ($overridePath === $configPath) {
                $value = $overrideValue;
            } elseif (str_starts_with($configPath, $overridePath . '.')) {
                $value = $overrideValue;
                foreach (self::explodeSearchString(substr($configPath, strlen($overridePath) + 1)) as $pathKey) {
                    $value = is_array($value) ? ($value[$pathKey] ?? null) : null;
                }
            } elseif (str_starts_with($overridePath, $configPath . '.')) {
                $value = static::setValueAtPathKeys(
                    is_array($value) ? $value : [],
                    self::explodeSearchString(substr($overridePath, strlen($configPath) + 1)),
                    $overrideValue
                );
            }
        }
        return $value;
    }

    /**
     * $values with $value set at the nested keys $pathKeys (missing or scalar levels become arrays)
     *
     * @param string[] $pathKeys
     */
    protected static function setValueAtPathKeys(array $values, array $pathKeys, mixed $value): array
    {
        $pathKey = array_shift($pathKeys);
        $values[$pathKey] = $pathKeys === []
            ? $value
            : static::setValueAtPathKeys(is_array($values[$pathKey] ?? null) ? $values[$pathKey] : [], $pathKeys, $value);
        return $values;
    }

    /**
     * A dot path resolved over one tier of roots only: the application roots, or the module and framework roots
     * (each with its stage roots). Cached per process by tier key (tier, its roots, the stage): a new root or another
     * stage is a new key.
     */
    protected static function searchInRootTier(bool $isApplicationTier, string $configPath): mixed
    {
        $tierRootDirectories = $isApplicationTier ? self::$appRootDirectories : self::$moduleRootDirectories;
        $tierKey = ($isApplicationTier ? 'application' : 'packages') . "\n" . (static::getStage() ?? '') . "\n"
            . implode("\n", $tierRootDirectories);
        if (isset(self::$settingValuesByTierKey[$tierKey])
            && array_key_exists($configPath, self::$settingValuesByTierKey[$tierKey])) {
            return self::$settingValuesByTierKey[$tierKey][$configPath];
        }
        if ($tierRootDirectories === [] || $configPath === '') {
            return self::$settingValuesByTierKey[$tierKey][$configPath] = null;
        }

        $applicationRootDirectoriesBefore = self::$appRootDirectories;
        $moduleRootDirectoriesBefore = self::$moduleRootDirectories;
        $configTreeBefore = self::$configTree ?? [];
        $configNodeRootRanksByPathBefore = self::$configNodeRootRanksByPath;
        $configNodePathsWithoutOwnFileBefore = self::$configNodePathsWithoutOwnFile;

        self::$appRootDirectories = $isApplicationTier ? $tierRootDirectories : [];
        self::$moduleRootDirectories = $isApplicationTier ? [] : $tierRootDirectories;
        self::$configTree = self::$configTreesByTierKey[$tierKey] ?? [];
        self::$configNodeRootRanksByPath = self::$configNodeRootRanksByTierKey[$tierKey] ?? [];
        self::$configNodePathsWithoutOwnFile = self::$configNodePathsWithoutOwnFileByTierKey[$tierKey] ?? [];
        try {
            /** @var Config $configInstance */
            $configInstance = self::getInstance();
            $value = $configInstance->searchInConfig($configPath, false);
        } finally {
            self::$configTreesByTierKey[$tierKey] = self::$configTree;
            self::$configNodeRootRanksByTierKey[$tierKey] = self::$configNodeRootRanksByPath;
            self::$configNodePathsWithoutOwnFileByTierKey[$tierKey] = self::$configNodePathsWithoutOwnFile;
            self::$appRootDirectories = $applicationRootDirectoriesBefore;
            self::$moduleRootDirectories = $moduleRootDirectoriesBefore;
            self::$configTree = $configTreeBefore;
            self::$configNodeRootRanksByPath = $configNodeRootRanksByPathBefore;
            self::$configNodePathsWithoutOwnFile = $configNodePathsWithoutOwnFileBefore;
        }
        return self::$settingValuesByTierKey[$tierKey][$configPath] = $value;
    }

    /** @var string[] How an unresolved reference to a secret manager starts (`op://<vault>/<item>/<field>`) */
    public const array UNRESOLVED_SECRET_REFERENCE_PREFIXES = ['op://'];

    /** Whether a value is still a reference to a secret manager, not the secret (the process did not resolve it) */
    public static function isUnresolvedSecretReference(mixed $value): bool
    {
        if (!is_string($value)) {
            return false;
        }
        $trimmedValue = ltrim($value);
        foreach (static::UNRESOLVED_SECRET_REFERENCE_PREFIXES as $referencePrefix) {
            if (str_starts_with($trimmedValue, $referencePrefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * An environment variable that holds key material (a signing key, a salt, a password), as {@see self::getEnv()};
     * a value that is still a secret-manager reference (`op://…`, a process started without `op run` or before its
     * environment was refreshed) throws: the reference text is public and must never key, sign or encrypt anything.
     *
     * @param string $varname
     * @return bool|int|float|string|null
     * @throws InternalErrorException When the variable holds an unresolved secret reference
     */
    public static function getSecretEnv(string $varname): bool|int|float|string|null
    {
        $value = static::getEnv($varname);
        if (static::isUnresolvedSecretReference($value)) {
            throw new InternalErrorException(sprintf(
                '%s holds an unresolved secret reference, not the secret: resolve it for this process (op run) or set the value',
                $varname
            ));
        }
        return $value;
    }

    /**
     * Returns Environment Variable
     * @param string $varname
     * @return string|false
     */
    public static function getEnv(string $varname): bool|int|float|string|null
    {
        if (isset(self::$env[$varname])) {
            $value = self::$env[$varname] ?? null;
        }
        else {
            $value = $_ENV[$varname] ?? null;
        }
        // Check and return boolean values
        if ($value !== null) {
            if (strtolower($value) === 'true') {
                return true;
            } elseif (strtolower($value) === 'false') {
                return false;
            }

            // Check and return numeric values
            if (is_numeric($value)) {
                // Floats have a decimal point
                if (strpos($value, '.') !== false) {
                    return (float)$value;
                } else {
                    return (int)$value;
                }
            }
        }

        // Return the original string or null if not set
        return $value;
    }
}
