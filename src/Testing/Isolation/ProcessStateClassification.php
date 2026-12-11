<?php

declare(strict_types=1);

namespace DDD\Testing\Isolation;

use InvalidArgumentException;

/**
 * Plain object on purpose (no framework base class): the inventory runs in test suites without a booted kernel.
 *
 * The classification of process state for processes that switch the active database scope
 * ({@see \DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory::setActiveScope()}). Read from one or more PHP files
 * that return the categories as keys, each a map of identifier => reason:
 *
 *     return [
 *         'resetOnScopeChange' => ['DDD\…\DoctrineEntityRegistry::$entityRegistry' => 'cleared by …'],
 *         'keyedByScope' => ['DDD\…\EntityManagerFactory::$instances' => 'one entity manager per scope key'],
 *         'tenantNeutral' => ['DDD\…\ReflectionClass::$*' => 'reflection of code, the same for every scope'],
 *         'forbiddenInMultiTenant' => ['DDD\…\WorkerMonitoringService->$*' => 'refused by …'],
 *     ];
 *
 * Identifiers: `Class::$property` (static), `Class::method()::$variable` (function-local static), `Class->$property`
 * (property of a container service), `<file>:<line>` (a `'DEFAULT'` scope literal); `Class::$*`, `Class::*()::$*` and
 * `Class->$*` cover every one of the class. Every entry needs a reason; for `tenantNeutral` it says why the state cannot
 * carry one scope's data into another, for `forbiddenInMultiTenant` which guard refuses it.
 */
class ProcessStateClassification
{
    /** @var string Cleared whenever the active scope key changes */
    public const string CATEGORY_RESET_ON_SCOPE_CHANGE = 'resetOnScopeChange';

    /** @var string Held per scope key (the key is part of the index), so scopes never meet */
    public const string CATEGORY_KEYED_BY_SCOPE = 'keyedByScope';

    /** @var string Holds nothing of any scope's data (code, configuration, per-call transients) */
    public const string CATEGORY_TENANT_NEUTRAL = 'tenantNeutral';

    /** @var string Must not exist in a process that serves several scopes; a guard refuses it there */
    public const string CATEGORY_FORBIDDEN_IN_MULTI_TENANT = 'forbiddenInMultiTenant';

    /** @var string[] */
    public const array CATEGORIES = [
        self::CATEGORY_RESET_ON_SCOPE_CHANGE,
        self::CATEGORY_KEYED_BY_SCOPE,
        self::CATEGORY_TENANT_NEUTRAL,
        self::CATEGORY_FORBIDDEN_IN_MULTI_TENANT,
    ];

    /** @var string[] Category by identifier (wildcards included as written) */
    protected array $categoriesByIdentifier = [];

    /** @var string[] Reason by identifier */
    protected array $reasonsByIdentifier = [];

    /** @var string[] File that classified the identifier, for messages */
    protected array $filePathsByIdentifier = [];

    /**
     * Reads the files in order; a later file may not classify an identifier an earlier one did differently.
     *
     * @param string[] $classificationFilePaths
     * @throws InvalidArgumentException an unknown category, an entry without a reason, a contradicting entry
     */
    public static function fromFiles(array $classificationFilePaths): static
    {
        $processStateClassification = new static();
        foreach (array_unique($classificationFilePaths) as $classificationFilePath) {
            if (!is_file($classificationFilePath)) {
                throw new InvalidArgumentException('Process-state classification file missing: ' . $classificationFilePath);
            }
            $entriesByCategory = require $classificationFilePath;
            if (!is_array($entriesByCategory)) {
                throw new InvalidArgumentException('Process-state classification file returns no array: ' . $classificationFilePath);
            }
            foreach ($entriesByCategory as $category => $reasonsByIdentifier) {
                if (!in_array($category, self::CATEGORIES, true) || !is_array($reasonsByIdentifier)) {
                    throw new InvalidArgumentException(sprintf(
                        'Unknown process-state category "%s" in %s (known: %s)',
                        $category,
                        $classificationFilePath,
                        implode(', ', self::CATEGORIES)
                    ));
                }
                foreach ($reasonsByIdentifier as $identifier => $reason) {
                    $processStateClassification->classify((string)$identifier, $category, (string)$reason, $classificationFilePath);
                }
            }
        }
        return $processStateClassification;
    }

    /**
     * @throws InvalidArgumentException
     */
    public function classify(string $identifier, string $category, string $reason, string $filePath = ''): void
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException(sprintf('Process-state entry "%s" in %s has no reason', $identifier, $filePath));
        }
        $existingCategory = $this->categoriesByIdentifier[$identifier] ?? null;
        if ($existingCategory !== null && $existingCategory !== $category) {
            throw new InvalidArgumentException(sprintf(
                'Process-state entry "%s" is %s in %s and %s in %s',
                $identifier,
                $existingCategory,
                $this->filePathsByIdentifier[$identifier],
                $category,
                $filePath
            ));
        }
        $this->categoriesByIdentifier[$identifier] = $category;
        $this->reasonsByIdentifier[$identifier] = $reason;
        $this->filePathsByIdentifier[$identifier] ??= $filePath;
    }

    /**
     * The category of an identifier: its own entry, else the wildcard entry of its class; null = unclassified.
     */
    public function findCategory(string $identifier): ?string
    {
        $matchingIdentifier = $this->findMatchingEntryIdentifier($identifier);
        return $matchingIdentifier !== null ? $this->categoriesByIdentifier[$matchingIdentifier] : null;
    }

    /** The entry (own or wildcard) that classifies an identifier; null = unclassified */
    public function findMatchingEntryIdentifier(string $identifier): ?string
    {
        if (isset($this->categoriesByIdentifier[$identifier])) {
            return $identifier;
        }
        $wildcardIdentifier = static::buildWildcardIdentifier($identifier);
        return $wildcardIdentifier !== null && isset($this->categoriesByIdentifier[$wildcardIdentifier]) ? $wildcardIdentifier : null;
    }

    public function getReason(string $entryIdentifier): ?string
    {
        return $this->reasonsByIdentifier[$entryIdentifier] ?? null;
    }

    /**
     * @return string[] Every entry identifier as written (wildcards included)
     */
    public function getEntryIdentifiers(): array
    {
        return array_keys($this->categoriesByIdentifier);
    }

    /**
     * @return string[] The entries of one category
     */
    public function getEntryIdentifiersOfCategory(string $category): array
    {
        return array_keys(array_filter(
            $this->categoriesByIdentifier,
            static fn (string $entryCategory): bool => $entryCategory === $category
        ));
    }

    /**
     * The wildcard entry that would cover an identifier: `Class::$*`, `Class::*()::$*`, `Class->$*`; null for a
     * scope-literal identifier.
     */
    public static function buildWildcardIdentifier(string $identifier): ?string
    {
        if (preg_match('/^(.+?)::[^:$]+\(\)::\$.+$/', $identifier, $matches) === 1) {
            return $matches[1] . '::*()::$*';
        }
        if (preg_match('/^(.+?)::\$.+$/', $identifier, $matches) === 1) {
            return $matches[1] . '::$*';
        }
        if (preg_match('/^(.+?)->\$.+$/', $identifier, $matches) === 1) {
            return $matches[1] . '->$*';
        }
        return null;
    }
}
