<?php

declare(strict_types=1);

namespace DDD\Testing\Isolation;

use DDD\DDDBundle;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\DependencyInjection\Container;

/**
 * The process-state inventory of a package or an application: every place a long-lived process keeps state between
 * jobs is classified for processes that switch the active database scope (multi-tenant workers): reset on a scope
 * change, keyed by scope, tenant-neutral (with the reason) or forbidden in a multi-tenant process. New state cannot be
 * added unnoticed.
 *
 * Sources, all classified in the same files ({@see ProcessStateClassification}):
 * - a token scan of every PHP file below {@see self::getScanDirectories()} — loaded or not — for static properties and
 *   function-local `static` variables ({@see ProcessStateScanner});
 * - reflection over the static properties of every loaded class below {@see self::getReflectedNamespacePrefixes()};
 * - with {@see self::getContainerForInventory()}, the properties of every container service below those prefixes;
 * - with {@see self::getServiceClassNamesForInventory()}, the properties of those service classes, read without a
 *   container (a suite without a kernel; Core's own suite lists every class of its `Services` namespaces);
 * - a `'DEFAULT'` scope literal anywhere but `EntityManagerFactory` fails unless classified (`<file>:<line>`).
 *
 *     class ProcessStateInventoryTest extends ProcessStateInventoryTestCase
 *     {
 *         protected function getPackageRootDirectory(): string
 *         {
 *             return dirname(__DIR__);
 *         }
 *     }
 *
 * The package's own file is `config/process-state-classification.php`; Core's shipped file is always read as well, so a
 * package classifies only its own state.
 */
abstract class ProcessStateInventoryTestCase extends TestCase
{
    /** @var string The classification file below a package root */
    public const string CLASSIFICATION_FILE = 'config/process-state-classification.php';

    /** @var string The file that may name the scope DEFAULT as a literal: where the constant is defined */
    public const string DEFAULT_SCOPE_DEFINING_FILE_SUFFIX = 'Domain/Base/Repo/DB/Doctrine/EntityManagerFactory.php';

    /**
     * @var string[] `<id>: <exception>: <message>` of every container service the last inventory could not build
     *      ({@see ProcessStateReflector::getSkippedServiceDescriptions()})
     */
    protected array $skippedServiceDescriptions = [];

    /** @var string[] Ids of the services the last inventory could not build */
    protected array $skippedServiceIds = [];

    /** @var string[] Ids of the services that left an error handler installed while the last inventory built them */
    protected array $serviceIdsLeavingAnErrorHandler = [];

    /**
     * @return string absolute root of the package or application (holds `src/` and `config/`)
     */
    abstract protected function getPackageRootDirectory(): string;

    /**
     * @return string[] absolute directories of the token scan: the package's `src/` and Core's `src/`
     */
    protected function getScanDirectories(): array
    {
        return array_values(array_unique([
            rtrim($this->getPackageRootDirectory(), '/') . '/src',
            static::getCoreRootDirectory() . '/src',
        ]));
    }

    /**
     * @return string[] classification files: the package's and Core's
     */
    protected function getClassificationFilePaths(): array
    {
        return array_values(array_unique([
            static::getCoreRootDirectory() . '/' . self::CLASSIFICATION_FILE,
            rtrim($this->getPackageRootDirectory(), '/') . '/' . self::CLASSIFICATION_FILE,
        ]));
    }

    /**
     * @return string[] namespace prefixes of the reflected classes and services
     */
    protected function getReflectedNamespacePrefixes(): array
    {
        return ['DDD\\', 'App\\'];
    }

    /**
     * @return string[] namespace prefixes left out of the reflection (test classes)
     */
    protected function getExcludedNamespacePrefixes(): array
    {
        return ['DDD\\Tests\\', 'App\\Tests\\'];
    }

    /**
     * The booted container whose services are inventoried (a subclass that boots its kernel returns its container);
     * null = no service inventory.
     */
    protected function getContainerForInventory(): ?Container
    {
        return null;
    }

    /**
     * Service classes whose properties are inventoried without a container (their classes are read, never built);
     * empty = none. A suite with {@see self::getContainerForInventory()} needs none.
     *
     * @return string[] class names
     */
    protected function getServiceClassNamesForInventory(): array
    {
        return [];
    }

    /**
     * The classes of every PHP file below a `Services` directory of a source tree (PSR-4: the path below the source
     * directory is the namespace below the root namespace); for {@see self::getServiceClassNamesForInventory()}.
     *
     * @param string $sourceDirectory absolute PSR-4 root, e.g. the package's `src`
     * @param string $rootNamespace its namespace, e.g. `DDD\`
     * @return string[] class names (not checked for existence)
     */
    protected static function findClassNamesBelowServicesDirectories(string $sourceDirectory, string $rootNamespace): array
    {
        $sourceDirectory = rtrim($sourceDirectory, '/');
        $classNames = [];
        $fileIterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($sourceDirectory, \FilesystemIterator::SKIP_DOTS));
        foreach ($fileIterator as $fileInfo) {
            $relativePath = substr($fileInfo->getPathname(), strlen($sourceDirectory) + 1);
            if (!str_ends_with($relativePath, '.php') || !preg_match('#(^|/)Services/#', $relativePath)) {
                continue;
            }
            $classNames[] = rtrim($rootNamespace, '\\') . '\\' . str_replace('/', '\\', substr($relativePath, 0, -4));
        }
        sort($classNames);
        return $classNames;
    }

    public function testEveryStaticPropertyAndFunctionStaticIsClassified(): void
    {
        $processStateClassification = $this->loadClassification();
        $unclassifiedDescriptions = [];
        foreach ($this->collectFindings()->getElements() as $processStateFinding) {
            if ($processStateFinding->kind === ProcessStateFinding::KIND_DEFAULT_SCOPE_REFERENCE) {
                continue;
            }
            if ($processStateClassification->findCategory($processStateFinding->identifier) === null) {
                $unclassifiedDescriptions[] = $processStateFinding->describe();
            }
        }
        $this->reportSkippedServices();
        $this->assertSame(
            [],
            $unclassifiedDescriptions,
            "Process state without a classification. Add each to " . self::CLASSIFICATION_FILE . " as one of "
            . implode(', ', ProcessStateClassification::CATEGORIES) . ", with its reason."
            . $this->describeSkippedServicesForMessage()
        );
    }

    public function testNoDefaultScopeLiteralOutsideTheScopeApi(): void
    {
        $processStateClassification = $this->loadClassification();
        $literalDescriptions = [];
        foreach ($this->scanFiles()->getElementsOfKind(ProcessStateFinding::KIND_DEFAULT_SCOPE_REFERENCE) as $processStateFinding) {
            if (str_ends_with($processStateFinding->filePath, self::DEFAULT_SCOPE_DEFINING_FILE_SUFFIX)) {
                continue;
            }
            if ($processStateClassification->findCategory($processStateFinding->identifier) === null) {
                $literalDescriptions[] = $processStateFinding->describe();
            }
        }
        $this->assertSame(
            [],
            $literalDescriptions,
            "The scope DEFAULT spelled as a literal: name no scope (the active one) or EntityManagerFactory::SCOPE_DEFAULT."
        );
    }

    public function testEveryClassificationEntryOfThisPackageStillMatches(): void
    {
        $ownClassificationFilePath = rtrim($this->getPackageRootDirectory(), '/') . '/' . self::CLASSIFICATION_FILE;
        if (!is_file($ownClassificationFilePath)) {
            $this->addToAssertionCount(1);
            return;
        }
        $ownClassification = ProcessStateClassification::fromFiles([$ownClassificationFilePath]);
        $processStateFindings = $this->collectFindings();
        $matchedEntryIdentifiers = [];
        foreach ($processStateFindings->getElements() as $processStateFinding) {
            $matchingEntryIdentifier = $ownClassification->findMatchingEntryIdentifier($processStateFinding->identifier);
            if ($matchingEntryIdentifier !== null) {
                $matchedEntryIdentifiers[$matchingEntryIdentifier] = true;
            }
        }
        $staleEntryIdentifiers = array_values(array_filter(
            $ownClassification->getEntryIdentifiers(),
            static fn (string $entryIdentifier): bool => !isset($matchedEntryIdentifiers[$entryIdentifier])
        ));
        // a service-property entry can match only when services are inventoried
        if ($this->getContainerForInventory() === null && $this->getServiceClassNamesForInventory() === []) {
            $staleEntryIdentifiers = array_values(array_filter(
                $staleEntryIdentifiers,
                static fn (string $entryIdentifier): bool => !str_contains($entryIdentifier, '->$')
            ));
        }
        // an entry of a service the inventory could not build is not stale: its properties were not read
        $classNamesOfSkippedServices = $this->findClassNamesOfSkippedServices();
        $staleEntryIdentifiers = array_values(array_filter(
            $staleEntryIdentifiers,
            static fn (string $entryIdentifier): bool => !str_contains($entryIdentifier, '->$')
                || !isset($classNamesOfSkippedServices[strstr($entryIdentifier, '->$', true)])
        ));
        $staleMessage = $this->skippedServiceDescriptions === []
            ? 'Classification entries without matching state: remove them.'
            : 'Classification entries without matching state: remove them, unless they belong to a service the inventory '
                . 'could not build.' . $this->describeSkippedServicesForMessage();
        $this->assertSame([], $staleEntryIdentifiers, $staleMessage);
    }

    /**
     * Writes the services the inventory could not build, and those that left an error handler installed, to the test
     * output (stderr): never silent
     */
    protected function reportSkippedServices(): void
    {
        if ($this->serviceIdsLeavingAnErrorHandler !== []) {
            fwrite(STDERR, PHP_EOL . static::class . ': ' . count($this->serviceIdsLeavingAnErrorHandler)
                . ' service(s) left an error handler of their own installed while built for the process-state inventory '
                . '(removed again):' . PHP_EOL . '  ' . implode(PHP_EOL . '  ', $this->serviceIdsLeavingAnErrorHandler) . PHP_EOL);
        }
        if ($this->skippedServiceDescriptions === []) {
            return;
        }
        fwrite(STDERR, PHP_EOL . static::class . ': ' . count($this->skippedServiceDescriptions)
            . ' service(s) could not be built for the process-state inventory, their properties are not checked:'
            . PHP_EOL . '  ' . implode(PHP_EOL . '  ', $this->skippedServiceDescriptions) . PHP_EOL);
    }

    protected function describeSkippedServicesForMessage(): string
    {
        if ($this->skippedServiceDescriptions === []) {
            return '';
        }
        return PHP_EOL . 'Services the inventory could not build (their properties are not checked):' . PHP_EOL . '  '
            . implode(PHP_EOL . '  ', $this->skippedServiceDescriptions);
    }

    /**
     * The classes of the skipped services whose id is a class name, with their parents and traits (entries name the
     * declaring class)
     *
     * @return bool[] true by class name
     */
    protected function findClassNamesOfSkippedServices(): array
    {
        $classNames = [];
        foreach ($this->skippedServiceIds as $skippedServiceId) {
            if (!class_exists($skippedServiceId)) {
                continue;
            }
            foreach ([$skippedServiceId, ...array_values(class_parents($skippedServiceId))] as $className) {
                $classNames[$className] = true;
                foreach (class_uses($className) as $traitName) {
                    $classNames[$traitName] = true;
                }
            }
        }
        return $classNames;
    }

    /** Every finding of the scan and the reflection */
    protected function collectFindings(): ProcessStateFindings
    {
        $processStateFindings = new ProcessStateFindings();
        $processStateReflector = new ProcessStateReflector();
        $findingSets = [
            $this->scanFiles(),
            $processStateReflector->reflectLoadedStaticProperties($this->getReflectedNamespacePrefixes(), $this->getExcludedNamespacePrefixes()),
        ];
        $serviceClassNames = $this->getServiceClassNamesForInventory();
        if ($serviceClassNames !== []) {
            $findingSets[] = $processStateReflector->reflectServiceClassProperties(
                $serviceClassNames,
                $this->getReflectedNamespacePrefixes(),
                $this->getExcludedNamespacePrefixes()
            );
        }
        $container = $this->getContainerForInventory();
        if ($container !== null) {
            $findingSets[] = $processStateReflector->reflectServiceProperties(
                $container,
                $this->getReflectedNamespacePrefixes(),
                $this->getExcludedNamespacePrefixes()
            );
        }
        $this->skippedServiceIds = $processStateReflector->getSkippedServiceIds();
        $this->skippedServiceDescriptions = $processStateReflector->getSkippedServiceDescriptions();
        $this->serviceIdsLeavingAnErrorHandler = $processStateReflector->getServiceIdsLeavingAnErrorHandler();
        foreach ($findingSets as $findingSet) {
            foreach ($findingSet->getElements() as $processStateFinding) {
                $processStateFindings->add($processStateFinding);
            }
        }
        return $processStateFindings;
    }

    protected function scanFiles(): ProcessStateFindings
    {
        return (new ProcessStateScanner())->scanDirectories($this->getScanDirectories(), $this->getPackageRootDirectory());
    }

    protected function loadClassification(): ProcessStateClassification
    {
        return ProcessStateClassification::fromFiles(array_values(array_filter(
            $this->getClassificationFilePaths(),
            // a package without state of its own needs no file
            fn (string $classificationFilePath): bool => is_file($classificationFilePath)
                || $classificationFilePath === static::getCoreRootDirectory() . '/' . self::CLASSIFICATION_FILE
        )));
    }

    /** The root of the installed Core package (holds its `src/` and its classification file) */
    public static function getCoreRootDirectory(): string
    {
        return dirname((string)(new ReflectionClass(DDDBundle::class))->getFileName(), 2);
    }
}
