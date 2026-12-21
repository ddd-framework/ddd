<?php

declare(strict_types=1);

namespace DDD\Domain\Base\Repo\DB;

use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistory;
use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistoryTrait;
use DDD\Domain\Base\Entities\DefaultObject;
use DDD\Domain\Base\Entities\StaticRegistry;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoad;
use DDD\Domain\Base\Repo\DB\Database\DatabaseModel;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\Traits\EntityTrait;
use DDD\Domain\Base\Entities\Traits\ValueObjectTrait;
use DDD\Domain\Base\Entities\Translatable\Translatable;
use DDD\Domain\Base\Entities\Translatable\TranslatableTrait;
use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\Base\Repo\DatabaseRepoEntity;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Domain\Base\Repo\DB\Database\DatabaseVirtualColumn;
use DDD\Domain\Base\Repo\DB\Database\UnreadableEncryptedProperties;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineEntityRegistry;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineModel;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Common\Entities\Encryption\EncryptionScopes;
use DDD\Domain\Common\Services\EncryptionScopesService;
use DDD\Infrastructure\Base\DateTime\Date;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Exceptions\UnauthorizedException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Libs\Encrypt;
use DDD\Infrastructure\Reflection\ReflectionClass;
use DDD\Infrastructure\Traits\Serializer\SerializerRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\InvalidArgumentException;
use ReflectionAttribute;
use ReflectionException;
use ReflectionNamedType;
use ReflectionUnionType;
use Throwable;

class DBEntity extends DatabaseRepoEntity
{
    /** @var string Setting: an encrypted column no available password opens is left unset (recorded) instead of throwing */
    public const string SETTING_LEAVE_UNREADABLE_ENCRYPTED_COLUMNS_UNSET = 'Common.Encryption.leaveUnreadableColumnsUnset';

    /** @var string Setting: new encrypted column values are written with AES-256-GCM (false: AES-256-CBC) */
    public const string SETTING_AUTHENTICATED_ENCRYPTED_COLUMN_VALUES = 'Common.Encryption.authenticatedColumnValues';

    /**
     * @var array Used to avoid recursion on mapToEntity and mapPropertyToEntity
     * e.g. Post > PostMediaItems > Post
     * It stores in an associative array or already mapped Entities by the spl_object_id
     * that was the basis for the mapping to the Entity
     * <objectIdOfOrmInstance> => mapped Entity
     */
    protected static $ormInstanceToEntityAllocation = [];

    /**
     * lazy loads dependent entity by propertyName + Id
     * @param DefaultObject $initiatingEntity
     * @param LazyLoad $lazyloadAttributeInstance
     * @return DefaultObject|null
     * @throws BadRequestException
     * @throws InternalErrorException
     * @throws InvalidArgumentException
     * @throws ReflectionException
     */
    public function lazyload(
        DefaultObject &$initiatingEntity,
        LazyLoad &$lazyloadAttributeInstance
    ): ?DefaultObject {
        $propertyContainingId = $lazyloadAttributeInstance->getPropertyContainingId();
        if ($propertyContainingId) {
            $selfID = $initiatingEntity->$propertyContainingId;
            if (!$selfID) {
                return null;
            }
            return $this->find($selfID, $lazyloadAttributeInstance->useCache);
        } else {
            $queryBuilder = DBEntitySet::getQueryBuilderForLazyload(static::class, $initiatingEntity, $lazyloadAttributeInstance);
            if (!$queryBuilder) {
                return null;
            }
            return $this->find($queryBuilder, $lazyloadAttributeInstance->useCache);
        }
    }

    /**
     * @param array $initiatorClasses
     * @return Entity|EntitySet|null
     * @throws ReflectionException
     */
    public function mapToEntity(
        bool $useEntityRegistryCache = true,
        array $initiatorClasses = []
    ): ?DefaultObject {
        // A stored date-time carries no offset, so hydrating it while an input zone is open would re-read it as
        // wall-clock time in THAT zone: the instant shifts by the offset, and a value inside a spring-forward gap
        // throws out of hydration. The zone belongs around model-supplied arguments only, never around a repository
        // read — fail loudly instead of returning a silently shifted entity.
        if (SerializerRegistry::$inputTimezone !== null) {
            throw new InternalErrorException(
                'Entity hydration while SerializerRegistry::$inputTimezone is set (' .
                SerializerRegistry::$inputTimezone->getName() .
                '): stored date-times would be re-read as local wall-clock time. Load entities outside the ' .
                'withInputTimezone() region.'
            );
        }
        // on the highest level, we first clear ormInstanceToEntityAllocation
        if (empty($initiatorClasses)) {
            self::$ormInstanceToEntityAllocation = [];
        }

        /** @var ChangeHistoryTrait $entityClass */
        $entityClass = $this->ormInstance::ENTITY_CLASS;
        /** @var EntityTrait $entityInstance */
        $entityInstance = new $entityClass();

        /** @var ChangeHistory $changeHistoryAttributeInstance */
        if (method_exists($entityClass, 'getChangeHistoryAttribute')) {
            $changeHistoryAttributeInstance = $entityClass::getChangeHistoryAttribute(true);
            $createdColumn = $changeHistoryAttributeInstance->getCreatedColumn();
            $modifiedColumn = $changeHistoryAttributeInstance->getModifiedColumn();
            $createdTime = null;
            if (isset($this->ormInstance->$createdColumn) && $this->ormInstance->$createdColumn) {
                if ($changeHistoryAttributeInstance->getCreatedColumnStyle() == ChangeHistory::TIMESTAMP) {
                    $createdTime = DateTime::fromTimestamp($this->ormInstance->$createdColumn);
                } elseif ($changeHistoryAttributeInstance->getCreatedColumnStyle() == ChangeHistory::DATETIME_ATOM) {
                    $createdTime = DateTime::fromString($this->ormInstance->$createdColumn);
                } elseif ($changeHistoryAttributeInstance->getCreatedColumnStyle() == ChangeHistory::DATETIME_SIMPLE) {
                    $createdTime = DateTime::fromTimestamp(
                        $this->ormInstance->$createdColumn->getTimestamp(),
                        DateTime::SIMPLE
                    );
                }
            }
            $modifiedTime = null;
            if (isset($this->ormInstance->$modifiedColumn) && $this->ormInstance->$modifiedColumn) {
                if ($changeHistoryAttributeInstance->getModifiedColumnStyle() == ChangeHistory::TIMESTAMP) {
                    $modifiedTime = DateTime::fromTimestamp($this->ormInstance->$modifiedColumn);
                } elseif ($changeHistoryAttributeInstance->getModifiedColumnStyle() == ChangeHistory::DATETIME_ATOM) {
                    $modifiedTime = DateTime::fromString($this->ormInstance->$modifiedColumn);
                } elseif ($changeHistoryAttributeInstance->getModifiedColumnStyle() == ChangeHistory::DATETIME_SIMPLE) {
                    $modifiedTime = DateTime::fromTimestamp(
                        $this->ormInstance->$modifiedColumn->getTimestamp(),
                        DateTime::SIMPLE
                    );
                }
            }
            /** @var ChangeHistoryTrait $entityInstance */
            $entityInstance->changeHistory = $changeHistoryAttributeInstance->clone();
            if ($createdTime) {
                $entityInstance->changeHistory->createdTime = $createdTime;
            }
            if ($modifiedTime) {
                $entityInstance->changeHistory->modifiedTime = $modifiedTime;
            }
        }

        // apply translation content if applicable
        if ($translationAttributeInstance = static::getTranslationAttributeInstance()) {
            $translationAttributeInstance->applyTranslationToDoctrineModelInstance($this->ormInstance);
        }
        // we set the ormInstanceToEntityAllocation
        self::$ormInstanceToEntityAllocation[spl_object_id($this->ormInstance)] = $entityInstance;

        // map all fields from ormInstance to Entity
        /** @var DefaultObject $entityInstance */
        foreach ($this->ormInstance as $propertyName => $propertyValue) {
            $this->mapPropertyToEntity($entityInstance, $propertyName, $initiatorClasses, $useEntityRegistryCache);
        }
        return $entityInstance;
    }

    /**
     * Maps single property from repository to Entity
     * @param DefaultObject $entity
     * @param string $propertyName
     * @param array $initiatorClasses
     * @return void
     * @throws BadRequestException
     * @throws InternalErrorException
     * @throws InvalidArgumentException
     * @throws ReflectionException
     */
    public function mapPropertyToEntity(
        DefaultObject &$entity,
        string $propertyName,
        array $initiatorClasses = [],
        bool $useEntityRegistryCache = true
    ) {
        if (!isset($this->ormInstance->$propertyName)) {
            return;
        }
        $entityPropertyName = $propertyName;

        $entityReflectionClass = ReflectionClass::instance($entity::class);

        // If property is virtual column, and no regular column property exists, we use regular name
        // Examples:
        // #[DatabaseVirtualColumn(as: '(IFNULL(battleTeamId, 0))')]
        // public ?int $battleTeamId; => virtualBattleTeamId will not overwrite battleTeamId
        //
        // #[DatabaseColumn(ignoreProperty: true)]
        // #[DatabaseVirtualColumn(as: "(CAST(JSON_UNQUOTE(JSON_EXTRACT(mediaItemContent, '$.height')) AS SIGNED))")]
        // public ?int $height; => height will be set based on virtualHeight
        if (isset($this->ormInstance::$virtualColumns[$propertyName]['referenceColumnStored']) && !$this->ormInstance::$virtualColumns[$propertyName]['referenceColumnStored']) {
            $entityPropertyName = DatabaseVirtualColumn::getColumnNameForVirtualColumn($propertyName);
        }
        if (!$entityReflectionClass->hasProperty($entityPropertyName)) {
            return;
        }

        // First we check if the Entity is already loaded, this is done to safe resources
        if (
            is_object($this->ormInstance->$propertyName) && isset(
                self::$ormInstanceToEntityAllocation[spl_object_id(
                    $this->ormInstance->$propertyName
                )]
            )
        ) {
            // there is already an Entity that has been mapped from the same ORM instance
            $propertyEntity = self::$ormInstanceToEntityAllocation[spl_object_id($this->ormInstance->$propertyName)];
            $entity->$entityPropertyName = $propertyEntity;
            $addAsParent = $entityReflectionClass->isLazyLoadedPropertyToBeAddedAsParent($entityPropertyName);
            if ($addAsParent) {
                $entity->setParent($propertyEntity);
                $propertyEntity->addChildren($entity);
            } else {
                $entity->addChildren($propertyEntity);
                $propertyEntity->setParent($entity);
            }
            return;
        }

        $entityReflectionProperty = $entityReflectionClass->getProperty($entityPropertyName);

        $ormModelReflectionClass = ReflectionClass::instance($this->ormInstance::class);
        $ormModelReflectionProperty = $ormModelReflectionClass->getProperty($propertyName);

        /** @var ReflectionNamedType $possibleEntityTypes */
        $possibleEntityTypes = [];
        if ($entityReflectionProperty->getType() instanceof ReflectionUnionType) {
            foreach ($entityReflectionProperty->getType()->getTypes() as $type) {
                if ($type->getName() != 'null') {
                    $possibleEntityTypes[] = $type;
                }
            }
        } elseif ($entityReflectionProperty->getType() instanceof ReflectionNamedType) {
            $possibleEntityTypes[] = $entityReflectionProperty->getType();
        }

        // Handling Encryption setup and errors
        /** @var DatabaseColumn $databaseColumnAttribute */
        $databaseColumnAttribute = $entityReflectionClass->getAttributeInstanceForProperty(
            $entityPropertyName,
            DatabaseColumn::class
        );

        $isEncryptedValueDecrypted = false;
        $decryptedStoredValue = null;
        // Resolve the scope ONLY when there is actually a stored value to DECRYPT: a NULL column needs no
        // password, and resolving anyway couples every row of the entity to the encryption infrastructure —
        // live incident 2026-08-12: saving a plain owner mobile (AccountChannelAddress, whose ONLY encrypted
        // column voiceProviderRegistrations was NULL) died on the EncryptionScopes table lookup.
        if ($databaseColumnAttribute && $databaseColumnAttribute->encrypted && ($this->ormInstance->$propertyName ?? null) !== null) {
            $decryptedStoredValue = $this->decryptStoredValueOfEncryptedProperty(
                $entity,
                $entityPropertyName,
                (string)$this->ormInstance->$propertyName,
                $databaseColumnAttribute->enryptionScope
            );
            if ($decryptedStoredValue === null) {
                // unreadable and recorded (setting Common.Encryption.leaveUnreadableColumnsUnset): the property stays unset
                return;
            }
            $isEncryptedValueDecrypted = true;
        }

        foreach ($possibleEntityTypes as $possibleEntityType) {
            $possibleEntityTypeName = $possibleEntityType->getName();
            // Handling of simple types in case of encryption
            if ($isEncryptedValueDecrypted) {
                // Compare the TYPE NAME, never the ReflectionNamedType object: the object's __toString() keeps
                // the nullability marker ("?string"), so a loose object comparison against 'string' silently
                // missed every NULLABLE encrypted property — the raw ciphertext then fell through to the
                // generic assignment and was served as the value.
                $decryptedString = $decryptedStoredValue;
                if ($possibleEntityTypeName == ReflectionClass::STRING) {
                    $entity->$entityPropertyName = (string)$decryptedString;
                    continue;
                } elseif ($possibleEntityTypeName == ReflectionClass::INTEGER) {
                    $entity->$entityPropertyName = (int)$decryptedString;
                    continue;
                } elseif ($possibleEntityTypeName == ReflectionClass::FLOAT) {
                    $entity->$entityPropertyName = (float)$decryptedString;
                    continue;
                } elseif ($possibleEntityTypeName == ReflectionClass::BOOL) {
                    $entity->$entityPropertyName = (bool)$decryptedString;
                    continue;
                } elseif ($possibleEntityTypeName == DateTime::class) {
                    $entity->$entityPropertyName = DateTime::fromString($decryptedString);
                    continue;
                } elseif ($possibleEntityTypeName == Date::class) {
                    $entity->$entityPropertyName = Date::fromString($decryptedString);
                    continue;
                }
            }

            // handling cases with translation
            $translatableProperty = $entityReflectionClass->getAttributeInstanceForProperty(
                $entityPropertyName,
                Translatable::class
            );
            if ($translatableProperty) {
                /** @var TranslatableTrait $entity */
                $entity->setTranslationsForProperty($entityPropertyName, $this->ormInstance->$propertyName);
                // the stored translations are loaded, not set for a save
                $entity->getTranslationInfos()->forgetStoreKeysSetForProperty($entityPropertyName);
                return;
            }

            // trivial case, types are equal
            if ($possibleEntityTypeName == $ormModelReflectionProperty->getType()->getName()) {
                $entity->$entityPropertyName = $this->ormInstance->$propertyName;
                return;
            }
            if (
                $possibleEntityTypeName == DateTime::class && $ormModelReflectionProperty->getType()->getName() == \DateTime::class
            ) {
                $entity->$entityPropertyName = DateTime::fromTimestamp($this->ormInstance->$propertyName->getTimestamp());
            }
            if (
                $possibleEntityTypeName == Date::class && $ormModelReflectionProperty->getType()->getName() == \DateTime::class
            ) {
                $entity->$entityPropertyName = Date::fromTimestamp($this->ormInstance->$propertyName->getTimestamp());
            }
            // one to many relations implicitly loaded
            if (is_a($possibleEntityTypeName, EntitySet::class, true)) {
                if ($this->isRelationFetchedByCurrentLoad($propertyName)) {
                    /** @var EntitySet $entitySetClass */
                    $entitySetClass = $possibleEntityTypeName;
                    /** @var DBEntitySet $dbEntitySetClass */
                    $dbEntitySetClass = $entitySetClass::getRepoClass(LazyLoadRepo::DB);
                    if ($dbEntitySetClass && !isset($initiatorClasses[(string)$dbEntitySetClass])) {
                        /** @var EntitySet $entitySet */
                        $entitySet = new $entitySetClass();
                        $entity->addChildren($entitySet);
                        /** @var DBEntity $dbEntityClass */
                        $dbEntityClass = $dbEntitySetClass::BASE_REPO_CLASS;
                        $dbEntity = new $dbEntityClass();
                        $initiatorClasses[$entity::class] = true;
                        $relationPathOfEnclosingMapping = self::$relationPathOfCurrentMapping;
                        self::$relationPathOfCurrentMapping = static::getRelationPathInCurrentMapping($propertyName);
                        try {
                            /** @var DoctrineModel $dependentOrmInstance */
                            foreach ($this->ormInstance->$propertyName as $dependentOrmInstance) {
                                $dependentEntity = $dbEntity->find(
                                    $dependentOrmInstance->id,
                                    $useEntityRegistryCache,
                                    $dependentOrmInstance,
                                    false,
                                    $initiatorClasses
                                );
                                $entitySet->add($dependentEntity);
                                $entitySet->addChildren($dependentEntity);
                            }
                        } finally {
                            self::$relationPathOfCurrentMapping = $relationPathOfEnclosingMapping;
                        }
                        $entity->$entityPropertyName = $entitySet;
                        $entity->addChildren($entitySet);
                        $entitySet->setParent($entity);
                    }
                }
            } elseif (
                DefaultObject::isValueObject($possibleEntityTypeName)
            ) {
                // handle object type migrations
                /** @noinspection PhpIllegalStringOffsetInspection -- dynamic property access, is_array() guards the string offset */
                if (
                    is_array($this->ormInstance->$propertyName) && isset($this->ormInstance->$propertyName['objectType']) && isset(
                        ReflectionClass::getObjectTypeMigrations()[$this->ormInstance->$propertyName['objectType']]
                    )
                ) {
                    $this->ormInstance->$propertyName['objectType'] = ReflectionClass::getObjectTypeMigrations(
                    )[$this->ormInstance->$propertyName['objectType']];
                } elseif (
                    is_object($this->ormInstance->$propertyName) && isset($this->ormInstance->$propertyName->objectType) && isset(
                        ReflectionClass::getObjectTypeMigrations()[$this->ormInstance->$propertyName->objectType]
                    )
                ) {
                    $this->ormInstance->$propertyName->objectType = ReflectionClass::getObjectTypeMigrations()[$this->ormInstance->$propertyName->objectType];
                }
                // exact match needed, for UnionTypes so the right type gets instantiated
                if (
                    count($possibleEntityTypes) == 1 || ((is_array(
                                $this->ormInstance->$propertyName
                            ) && ($this->ormInstance->$propertyName['objectType'] ?? null) == $possibleEntityTypeName) || (is_object(
                                $this->ormInstance->$propertyName
                            ) && ($this->ormInstance->$propertyName->objectType ?? null) == $possibleEntityTypeName))
                ) {
                    $valueObjectClassName = static::resolveValueObjectClassOfStoredValue(
                        $possibleEntityTypeName,
                        $this->ormInstance->$propertyName
                    );
                    /** @var ValueObject $valueObject */
                    $valueObject = new $valueObjectClassName();
                    // Handling ValueObjects in case of encryption
                    $propertyValue = $this->ormInstance->$propertyName;
                    if ($isEncryptedValueDecrypted) {
                        $propertyValue = $decryptedStoredValue;
                    }
                    $valueObject->mapFromRepository($propertyValue);
                    $entity->$entityPropertyName = $valueObject;
                    $entity->addChildren($entity->$entityPropertyName);
                    $valueObject->setParent($entity);
                }
            }
            // a dependent model the query of this load fetch-joined is mapped as well
            if (
                DefaultObject::isEntity($possibleEntityTypeName) && $this->isRelationFetchedByCurrentLoad($propertyName)
            ) {
                /** @var Entity $entityType */
                $entityType = static::resolveEntityClassOfLoadedRelation(
                    $entityReflectionClass,
                    $entityPropertyName,
                    $possibleEntityTypeName
                );
                $repoClassName = $entityType::getRepoClass(LazyLoadRepo::DB);
                /** @var DoctrineModel $ormModelInstance */
                $ormModelInstance = $this->ormInstance->$propertyName;
                if ($repoClassName && !isset($initiatorClasses[(string)$entityType])) {
                    /** @var DBEntity $repo */
                    $repo = new $repoClassName();
                    $initiatorClasses[$entity::class] = true;
                    $relationPathOfEnclosingMapping = self::$relationPathOfCurrentMapping;
                    self::$relationPathOfCurrentMapping = static::getRelationPathInCurrentMapping($propertyName);
                    try {
                        /** @var Entity $propertyEntity */
                        $propertyEntity = $repo->find(
                            $ormModelInstance->id,
                            $useEntityRegistryCache,
                            $ormModelInstance,
                            false,
                            $initiatorClasses
                        );
                    } finally {
                        self::$relationPathOfCurrentMapping = $relationPathOfEnclosingMapping;
                    }
                    $entity->$entityPropertyName = $propertyEntity;
                    // check if entity needs to be added as child or as parent
                    $addAsParent = $entityReflectionClass->isLazyLoadedPropertyToBeAddedAsParent($entityPropertyName);
                    if ($addAsParent) {
                        $entity->setParent($propertyEntity);
                        $propertyEntity->addChildren($entity);
                    } else {
                        $entity->addChildren($propertyEntity);
                        $propertyEntity->setParent($entity);
                    }
                }
            }
        }
    }

    /**
     * The entity class whose repo maps the already loaded row of a relation property: the `entityClassName` of the
     * property's `#[LazyLoad]` when it names a subclass of the declared type — a subclass that redeclares a relation
     * with the parent's (invariant) type and a more specific class — else the declared type. The same rule as the lazy
     * load and the foreign key ({@see DatabaseModel::resolveForeignEntityClassName()}), so a row loaded with the parent
     * entity is mapped by the same repo a later lazy load would use.
     *
     * @param ReflectionClass $entityReflectionClass The reflection of the entity that holds the relation
     * @param string $entityPropertyName The relation property
     * @param string $declaredClassName The declared (entity) type of the property
     * @return string The entity class to map the loaded row with
     * @throws ReflectionException
     */
    public static function resolveEntityClassOfLoadedRelation(
        ReflectionClass $entityReflectionClass,
        string $entityPropertyName,
        string $declaredClassName
    ): string {
        /** @var LazyLoad|null $propertyLazyLoadAttribute */
        $propertyLazyLoadAttribute = $entityReflectionClass->getAttributeInstanceForProperty(
            $entityPropertyName,
            LazyLoad::class,
            ReflectionAttribute::IS_INSTANCEOF
        );
        return DatabaseModel::resolveForeignEntityClassName($declaredClassName, $propertyLazyLoadAttribute?->entityClassName);
    }

    /**
     * The class a value object stored in a column is built as. The class the stored value names in `objectType` when
     * that is a genuine subclass of the declared type (the rule the serializer applies to a nested value object), else
     * the declared type — and of that class the application's class
     * ({@see DefaultObject::getApplicationClassNameOfValueObject()}): a module's `?RunSettings $runSettings` on an
     * entity the application subclasses is read back as the application's run settings, with the fields the
     * application declared and stored. Before, the declared class was built whatever the row named, and those fields
     * were dropped on every load.
     *
     * The stored `objectType` is read from a decoded value only (array or object, the two forms the migration of
     * object types above reads as well); a value that is still a string — an encrypted column — is built as the
     * application's class of the declared type.
     *
     * @param string $declaredClassName The declared (value object) type of the property
     * @param mixed $storedValue The column's value as the ORM instance holds it
     * @return string The value object class to instantiate
     */
    public static function resolveValueObjectClassOfStoredValue(string $declaredClassName, mixed $storedValue): string
    {
        $storedObjectType = null;
        if (is_array($storedValue)) {
            $storedObjectType = $storedValue['objectType'] ?? null;
        } elseif (is_object($storedValue)) {
            $storedObjectType = $storedValue->objectType ?? null;
        }
        $classNameToInstantiate = $declaredClassName;
        if (
            is_string($storedObjectType)
            && $storedObjectType !== $declaredClassName
            && class_exists($storedObjectType)
            && is_a($storedObjectType, $declaredClassName, true)
        ) {
            $classNameToInstantiate = $storedObjectType;
        }
        return StaticRegistry::$applicationClassNamesOfValueObjects[$classNameToInstantiate]
            ?? DefaultObject::getApplicationClassNameOfValueObject($classNameToInstantiate);
    }

    /**
     * Maps the Entity to the Repository orm instance
     * @param Entity $entity
     * @return bool
     * @throws ReflectionException
     */
    public function mapToRepository(DefaultObject &$entity, ?array $restrictToPropertyNames = null): bool
    {
        if (!DefaultObject::isEntity($entity)) {
            return false;
        }
        // Strict-partial allow-set: when $restrictToPropertyNames is given, map ONLY the id + those properties (the id
        // is always mapped — it is the row key). Used by {@see updatePartialIgnoringRights}; reuses all the per-property
        // special-type / translation handling below, scoped to the named columns. Null = map every set property (full).
        $restrictedProperties = $restrictToPropertyNames === null ? null : array_fill_keys([...$restrictToPropertyNames, 'id'], true);

        // The model of the last find() is reused only for the entity it was loaded for (same object, id and model
        // class); every other entity starts from a fresh model, so it is never written into a row loaded for another
        $this->throwForUnreadableEncryptedPropertiesOfWrite($entity, $restrictedProperties);
        $this->prepareOrmInstanceForWritingEntity($entity);
        $this->mapCreatedAndUpdatedTime($entity);
        // map all fields from Entity to ormInstance to
        $mappedProperties = [];
        foreach ($entity as $propertyName => $propertyValue) {
            if ($restrictedProperties !== null && !isset($restrictedProperties[$propertyName])) {
                continue;
            }
            $this->mapPropertyToRepository($entity, $propertyName);
            $mappedProperties[$propertyName] = true;
        }

        // Also map properties that exist only in translationsStore but are not set on the entity
        if (method_exists($entity, 'getTranslationInfos') && isset($entity->translationInfos)) {
            $translationsStore = $entity->translationInfos->translationsStore ?? [];
            $entityReflectionClass = ReflectionClass::instance($entity::class);
            foreach ($translationsStore as $propertyName => $translations) {
                if ($restrictedProperties !== null && !isset($restrictedProperties[$propertyName])) {
                    continue;
                }
                if (isset($mappedProperties[$propertyName])) {
                    continue;
                }
                if (!$entityReflectionClass->hasProperty($propertyName)) {
                    continue;
                }
                $this->mapPropertyToRepository($entity, $propertyName);
            }
        }
        return true;
    }

    /**
     * High-performance PARTIAL update for high-concurrency scenarios: writes STRICTLY the named properties' columns of
     * an EXISTING row, leaving every other column untouched. Use it for competing single-column writes (run-state
     * claim/heartbeat, an async-computed summary / embedding / verdict) where the full {@see DatabaseRepoEntity::update()}
     * would clobber a column a concurrent writer just set — and where update()'s read-after-write reload
     * (`EntityManager::clear()` + `find()`) would detach the caller's live entity (breaking its lazy-load relations)
     * and pollute the entity registry.
     *
     * Strictly targeted by construction: {@see mapToRepository()} maps ONLY id + $propertyNames (reusing its
     * special-type / translation / change-history handling), and {@see DoctrineEntityManager::updateColumnsById()}
     * writes exactly those columns with `UPDATE … WHERE id = ?` — independent of the generated model's inline column
     * defaults, and never inserting: a row deleted in the meantime stays deleted. No rights are applied; this is a
     * system write of a row the caller already loaded under rights.
     *
     * @param string ...$propertyNames Entity property names whose columns are the ONLY ones written.
     * @return int|null The row id, or null when the entity has no id or its row does not exist (nothing written).
     * @throws ReflectionException
     */
    public function updatePartialIgnoringRights(DefaultObject &$entity, string ...$propertyNames): ?int
    {
        if (!DefaultObject::isEntity($entity) || !isset($entity->id) || !$entity->id) {
            return null;
        }
        if (!is_a($entity::class, (string)$this::BASE_ENTITY_CLASS, true)) {
            return null;
        }
        static::assertTableIsWritable();
        $this->ormInstance = new (static::getBaseModelNameForEntityInstance($entity))();
        $this->mapToRepository($entity, $propertyNames);
        $entityManager = EntityManagerFactory::getInstance();
        $rowId = $entityManager->updateColumnsById(
            $this->ormInstance,
            $this->getFieldNamesOfPartialWrite($propertyNames)
        );
        // The raw upsert bypasses the UnitOfWork: a model of this row that an EARLIER query hydrated stays MANAGED
        // with its pre-write field values, and every later hydration of the same row in this process (a set query, a
        // find(), even one with HINT_REFRESH) hands the stale managed instance back — so a status written a moment
        // ago reads as the old status until the process ends. Detaching that ONE instance makes the next hydration
        // read the DB. The caller's live entity is untouched, which is the whole point of the partial write (the
        // full update() path solves this with an EntityManager::clear() that the partial write must not do).
        $this->detachManagedOrmInstanceOfRow($entityManager, $this->ormInstance::class, $entity->id);
        // Every registry copy of the row (under any find query) and the cached sets of this repository are forgotten:
        // a later find($id) of the process read the copy from before the write, and a full save of that copy wrote
        // the old column values back. The caller's live entity is untouched.
        if ($rowId !== null) {
            DoctrineEntityRegistry::getInstance()->forgetEntity(static::class, $entity->id);
        }
        return $rowId;
    }

    /**
     * The model fields a partial write writes: the named properties plus the ChangeHistory `updated` column (when the
     * entity has ChangeHistory and the model maps the column) — a partial write is a write, its time is the row's
     * modification time. `created` is never added: a partial write never touches the creation time.
     *
     * @param string[] $propertyNames The properties named by the caller
     * @return string[]
     */
    protected function getFieldNamesOfPartialWrite(array $propertyNames): array
    {
        /** @var ChangeHistoryTrait $entityClass */
        $entityClass = $this->ormInstance::ENTITY_CLASS;
        if (!method_exists($entityClass, 'getChangeHistoryAttribute')) {
            return $propertyNames;
        }
        $modifiedColumn = $entityClass::getChangeHistoryAttribute(true)?->getModifiedColumn();
        if (
            !$modifiedColumn
            || in_array($modifiedColumn, $propertyNames, true)
            || !property_exists($this->ormInstance, $modifiedColumn)
            || !isset($this->ormInstance->$modifiedColumn)
        ) {
            return $propertyNames;
        }
        return [...$propertyNames, $modifiedColumn];
    }

    public function mapCreatedAndUpdatedTime(DefaultObject &$entity): void
    {
        /** @var ChangeHistoryTrait $entityClass */
        $entityClass = $this->ormInstance::ENTITY_CLASS;
        /** @var ChangeHistory $changeHistoryAttributeInstance */
        if (method_exists($entityClass, 'getChangeHistoryAttribute')) {
            $changeHistoryAttributeInstance = $entityClass::getChangeHistoryAttribute(true);
            $createdColumn = $changeHistoryAttributeInstance->getCreatedColumn();
            $modifiedColumn = $changeHistoryAttributeInstance->getModifiedColumn();
            /** @var ChangeHistoryTrait $entity */
            $createdTime = null;
            if (!isset($entity->id) || (!isset($entity->changeHistory->createdTime)) || $entity->changeHistory->overwriteCreatedAndModifiedTime) {
                /** @var DateTime $enityCreatedTime */
                if (isset($entity->changeHistory->createdTime) && $entity->changeHistory->overwriteCreatedAndModifiedTime) {
                    $enityCreatedTime = $entity->changeHistory->createdTime;
                } else {
                    $enityCreatedTime = new DateTime();
                }
                if ($changeHistoryAttributeInstance->getCreatedColumnStyle() == ChangeHistory::TIMESTAMP) {
                    $createdTime = $enityCreatedTime->getTimestamp();
                } elseif ($changeHistoryAttributeInstance->getCreatedColumnStyle() == ChangeHistory::DATETIME_ATOM) {
                    $createdTime = $enityCreatedTime->format(DateTime::ATOM);
                } elseif ($changeHistoryAttributeInstance->getCreatedColumnStyle() == ChangeHistory::DATETIME_SIMPLE) {
                    $createdTime = $enityCreatedTime;
                }
            }
            $modifiedTime = null;

            /** @var DateTime $entityModifiedTime */
            if (isset($entity->changeHistory->modifiedTime) && $entity->changeHistory->overwriteCreatedAndModifiedTime) {
                $entityModifiedTime = $entity->changeHistory->modifiedTime;
            } else {
                $entityModifiedTime = new DateTime();
            }
            if ($changeHistoryAttributeInstance->getModifiedColumnStyle() == ChangeHistory::TIMESTAMP) {
                $modifiedTime = $entityModifiedTime->getTimestamp();
            } elseif ($changeHistoryAttributeInstance->getModifiedColumnStyle() == ChangeHistory::DATETIME_ATOM) {
                $modifiedTime = $entityModifiedTime->format(DateTime::ATOM);
            } elseif ($changeHistoryAttributeInstance->getModifiedColumnStyle() == ChangeHistory::DATETIME_SIMPLE) {
                $modifiedTime = $entityModifiedTime;
            }
            // The time is written for a new row; the write keeps the stored `created` of an existing row
            // (UpdatePolicy::KEEP_CREATED). Only the internal overwrite flag replaces it: the column is then written
            // like any other one.
            $overwriteCreatedTime = isset($entity->changeHistory->createdTime) && $entity->changeHistory->overwriteCreatedAndModifiedTime;
            if ($createdTime && property_exists($this->ormInstance, $createdColumn)) {
                if ($overwriteCreatedTime) {
                    $this->ormInstance->$createdColumn = $createdTime;
                    if (!in_array($createdColumn, $this->ormInstance->columnsToReplaceInsteadOfMerge, true)) {
                        $this->ormInstance->columnsToReplaceInsteadOfMerge[] = $createdColumn;
                    }
                } elseif (!($this->ormInstance->$createdColumn ?? null)) {
                    $this->ormInstance->$createdColumn = $createdTime;
                }
            }
            // `updated` is the time of the write, on every write: insert (a new row, with or without an id), update,
            // batch upsert, partial write. The generated tables carry no `ON UPDATE CURRENT_TIMESTAMP` and no trigger,
            // so a row inserted without it kept `updated` NULL until its first full update (on PostgreSQL for good,
            // where no legacy column definition fills it). Only the internal overwrite flag writes a given time.
            if ($modifiedTime && $modifiedColumn && property_exists($this->ormInstance, $modifiedColumn)) {
                $this->ormInstance->$modifiedColumn = $modifiedTime;
            }
        }
    }

    /**
     * Puts the persisted ChangeHistory times on the entity after its write, so the saved entity a caller returns
     * (e.g. as an update response) shows what the database holds, not what the payload carried: `modifiedTime` is
     * the time just written, `createdTime` the stored one. A new row's `created` is the time just written; for an
     * entity with an id it is read back (one SELECT of `created` — the write keeps a stored `created`, see
     * {@see \DDD\Domain\Base\Repo\DB\Dialect\Write\UpdatePolicy::KEEP_CREATED}). Only the default
     * `DATETIME_SIMPLE` column style is handled; other styles leave the entity as it is.
     *
     * @param DefaultObject $entity The entity just written
     * @param bool $readStoredCreatedTime True when the row may have existed before the write (the entity had an id)
     */
    public function applyPersistedChangeHistory(DefaultObject &$entity, bool $readStoredCreatedTime): void
    {
        /** @var ChangeHistoryTrait $entityClass */
        $entityClass = $this->ormInstance::ENTITY_CLASS;
        if (!method_exists($entityClass, 'getChangeHistoryAttribute') || !method_exists($entity, 'getChangeHistory')) {
            return;
        }
        $changeHistoryAttributeInstance = $entityClass::getChangeHistoryAttribute(true);
        $createdColumn = $changeHistoryAttributeInstance->getCreatedColumn();
        $modifiedColumn = $changeHistoryAttributeInstance->getModifiedColumn();
        $changeHistory = $entity->getChangeHistory();
        if (
            $changeHistoryAttributeInstance->getModifiedColumnStyle() === ChangeHistory::DATETIME_SIMPLE
            && ($this->ormInstance->$modifiedColumn ?? null) instanceof \DateTimeInterface
        ) {
            $changeHistory->modifiedTime = DateTime::fromTimestamp($this->ormInstance->$modifiedColumn->getTimestamp());
        }
        if ($changeHistoryAttributeInstance->getCreatedColumnStyle() !== ChangeHistory::DATETIME_SIMPLE) {
            return;
        }
        $writtenCreatedTime = $this->ormInstance->$createdColumn ?? null;
        if ($readStoredCreatedTime && isset($this->ormInstance->id) && $this->ormInstance->id) {
            $connection = EntityManagerFactory::getInstance()->getConnection();
            $storedCreatedTime = $connection->fetchOne(
                'SELECT ' . $connection->quoteIdentifier($createdColumn) . ' FROM '
                . $connection->quoteIdentifier($this->ormInstance->getTableName()) . ' WHERE '
                . $connection->quoteIdentifier('id') . ' = ?',
                [$this->ormInstance->id]
            );
            if (is_string($storedCreatedTime) && $storedCreatedTime !== '') {
                $storedDateTime = $connection->convertToPHPValue($storedCreatedTime, 'datetime');
                if ($storedDateTime instanceof \DateTimeInterface) {
                    $changeHistory->createdTime = DateTime::fromTimestamp($storedDateTime->getTimestamp());
                    return;
                }
            }
        }
        if ($writtenCreatedTime instanceof \DateTimeInterface) {
            $changeHistory->createdTime = DateTime::fromTimestamp($writtenCreatedTime->getTimestamp());
        }
    }

    /**
     * The scope password this process opens an encrypted column's scope with: the first available password that
     * holds the scope ({@see EncryptionScopesService::findScopePasswordOfAvailableHolders()}: the request's password,
     * then the scope's environment password).
     *
     * @param string $scopeName
     * @return string|null null when no available password holds the scope
     * @throws BadRequestException
     * @throws InternalErrorException
     * @throws InvalidArgumentException
     * @throws ReflectionException
     */
    protected function findScopePasswordOfEncryptedColumn(string $scopeName): ?string
    {
        return EncryptionScopes::getService()->findScopePasswordOfAvailableHolders($scopeName);
    }

    /**
     * Throws the refusal for an encrypted column whose scope no available password opens
     * @param string $scopeName
     * @return void
     * @throws UnauthorizedException
     */
    protected function throwForMissingScopePassword(string $scopeName): void
    {
        if (EncryptionScopes::getService()->getAvailablePasswordsForScope($scopeName) === []) {
            throw new UnauthorizedException(
                'Encryption cannot be performed without an encryption password set in Encrypt class'
            );
        }
        throw new UnauthorizedException('No EncryptionScopePassword available for given encryptionPassword');
    }

    /**
     * The decrypted stored value of an encrypted property. A value no available password opens, or an authenticated
     * value that fails its check, throws; with the setting `Common.Encryption.leaveUnreadableColumnsUnset` it is
     * recorded in {@see UnreadableEncryptedProperties} instead and null is returned (the property stays unset).
     * An unauthenticated (CBC) value that does not decrypt reads as an empty string, as before.
     *
     * @param DefaultObject $entity
     * @param string $entityPropertyName
     * @param string $storedValue
     * @param string $scopeName
     * @return string|null null when unreadable and recorded
     * @throws BadRequestException
     * @throws InternalErrorException
     * @throws InvalidArgumentException
     * @throws ReflectionException
     * @throws UnauthorizedException
     */
    protected function decryptStoredValueOfEncryptedProperty(
        DefaultObject $entity,
        string $entityPropertyName,
        string $storedValue,
        string $scopeName
    ): ?string {
        $leaveUnreadableColumnsUnset = (bool)Config::getSetting(self::SETTING_LEAVE_UNREADABLE_ENCRYPTED_COLUMNS_UNSET);
        $scopePassword = $this->findScopePasswordOfEncryptedColumn($scopeName);
        if ($scopePassword === null) {
            if ($leaveUnreadableColumnsUnset) {
                UnreadableEncryptedProperties::recordUnreadableProperty(
                    $entity,
                    $entityPropertyName,
                    UnreadableEncryptedProperties::REASON_NO_SCOPE_PASSWORD
                );
                // a default of the property (e.g. `= null`) would read as "no value" and be written back as such
                unset($entity->$entityPropertyName);
                return null;
            }
            $this->throwForMissingScopePassword($scopeName);
        }
        $decryptedValue = Encrypt::decrypt($storedValue, $scopePassword);
        if ($decryptedValue === false && Encrypt::isAuthenticatedValue($storedValue)) {
            if ($leaveUnreadableColumnsUnset) {
                UnreadableEncryptedProperties::recordUnreadableProperty(
                    $entity,
                    $entityPropertyName,
                    UnreadableEncryptedProperties::REASON_NOT_DECRYPTABLE
                );
                // a default of the property (e.g. `= null`) would read as "no value" and be written back as such
                unset($entity->$entityPropertyName);
                return null;
            }
            throw new InternalErrorException('An encrypted column value failed its authentication check');
        }
        return (string)$decryptedValue;
    }

    /**
     * The value to store for an encrypted property: AES-256-GCM ({@see Encrypt::encryptAuthenticated()}) unless the
     * setting `Common.Encryption.authenticatedColumnValues` is false (then AES-256-CBC as before)
     *
     * @param string $value
     * @param string $scopeName
     * @return string
     * @throws BadRequestException
     * @throws InternalErrorException
     * @throws InvalidArgumentException
     * @throws ReflectionException
     * @throws UnauthorizedException
     */
    protected function encryptValueOfEncryptedProperty(string $value, string $scopeName): string
    {
        $scopePassword = $this->findScopePasswordOfEncryptedColumn($scopeName);
        if ($scopePassword === null) {
            $this->throwForMissingScopePassword($scopeName);
        }
        if (Config::getSetting(self::SETTING_AUTHENTICATED_ENCRYPTED_COLUMN_VALUES) === false) {
            return (string)Encrypt::encrypt($value, $scopePassword);
        }
        return Encrypt::encryptAuthenticated($value, $scopePassword);
    }

    /**
     * Refuses a write that would cover an encrypted property a load left unset because it could not read it
     * ({@see UnreadableEncryptedProperties}): the column would be written empty. A property set again since is written.
     *
     * @param DefaultObject $entity
     * @param array|null $restrictedProperties property name => true of a partial write, null for a full write
     * @return void
     * @throws UnauthorizedException
     */
    protected function throwForUnreadableEncryptedPropertiesOfWrite(DefaultObject $entity, ?array $restrictedProperties): void
    {
        foreach (UnreadableEncryptedProperties::getUnreadablePropertyNames($entity) as $propertyName) {
            if (ReflectionClass::isPropertyInitialized($entity, $propertyName)) {
                UnreadableEncryptedProperties::forgetUnreadableProperty($entity, $propertyName);
                continue;
            }
            if ($restrictedProperties !== null && !isset($restrictedProperties[$propertyName])) {
                continue;
            }
            // the property is named by UnreadableEncryptedProperties::getUnreadablePropertyNames($entity)
            throw new UnauthorizedException('An entity whose encrypted property could not be read cannot be written');
        }
    }

    /**
     * Maps single property from Entity to repository
     * @param Entity $entity
     * @param string $propertyName
     * @return void
     * @throws ReflectionException
     */
    public function mapPropertyToRepository(DefaultObject &$entity, string $propertyName): void
    {
        $ormModelReflectionClass = ReflectionClass::instance($this->ormInstance::class);
        if (!$ormModelReflectionClass->hasProperty($propertyName)) {
            return;
        }
        $entityReflectionClass = ReflectionClass::instance($this->ormInstance::ENTITY_CLASS);
        $entityReflectionProperty = $entityReflectionClass->getProperty($propertyName);

        // we write the property if it is set, means it has a value or it is null
        // in case of null, we take care to check if the target value supports null
        $setProperty = false;
        if (ReflectionClass::isPropertyInitialized($entity, $propertyName)) {
            if ($entity->$propertyName === null) // id shall not be written as null ecen if we allow null on Entity->id
            {
                $setProperty = $entityReflectionProperty->allowsNull() && $propertyName != 'id';
            } else {
                $setProperty = true;
            }
        }
        // Also allow mapping if the property is not initialized but has translations in the store
        if (!$setProperty && method_exists($entity, 'getTranslationInfos') && isset($entity->translationInfos)) {
            $translationsStore = $entity->translationInfos->translationsStore ?? [];
            if (isset($translationsStore[$propertyName]) && !empty($translationsStore[$propertyName])) {
                $setProperty = true;
            }
        }
        if (!$setProperty) {
            return;
        }

        $ormModelReflectionProperty = $ormModelReflectionClass->getProperty($propertyName);

        // if attribute has lazyload on it, we do not map it to repository, it is then e.g. en EntitySet of dependent Entities
        $hasDBOrVirtualLazyloadRepo = false;
        $propertyInitialized = ReflectionClass::isPropertyInitialized($entity, $propertyName);
        $propertyValue = $propertyInitialized ? $entity->$propertyName : null;
        // by the value being an object: a string that names a ValueObject class (a stored class name) is a string
        $propertyValueIsValueObject = is_object($propertyValue) && DefaultObject::isValueObject($propertyValue);

        if (
            $propertyValueIsValueObject && ($lazyloadAttributes = $entityReflectionProperty->getAttributes(
                LazyLoad::class,
                ReflectionAttribute::IS_INSTANCEOF
            ))
        ) {
            foreach ($lazyloadAttributes as $lazyloadAttribute) {
                /** @var LazyLoad $instance */
                $instance = $lazyloadAttribute->newInstance();
                if (
                    in_array(
                        $instance->repoType,
                        LazyLoadRepo::DATABASE_REPOS
                    ) || in_array($instance->repoType, LazyLoadRepo::NON_PERSISTED_VALUE_OBJECT_REPOS, true)
                ) {
                    $hasDBOrVirtualLazyloadRepo = true;
                }
            }
        }

        $ormType = $ormModelReflectionProperty->getType();

        $mappedValue = null;
        $mappedValueSet = false;

        // Handle translatable properties first.
        // Important: the entity property itself can be NULL/empty while translations are stored in TranslationInfos.
        // In that case we still must persist the translations instead of writing NULL.
        $translatableProperty = $entityReflectionClass->getAttributeInstanceForProperty(
            $propertyName,
            Translatable::class
        );
        if ($translatableProperty) {
            /** @var TranslatableTrait $entity */
            $translationInfos = $entity->getTranslationInfos();
            $mappedValue = $translationInfos->getTranslationsForProperty($propertyName, true);
            if ($mappedValue !== null) {
                $mappedValueSet = true;
            }
            // If replaceExistingTranslations is set, signal to DoctrineEntityManager to skip JSON_MERGE_PATCH for this column
            if ($translationInfos->replaceExistingTranslations) {
                $this->ormInstance->columnsToReplaceInsteadOfMerge[] = $propertyName;
            }
        }

        // handle null case (only if not already mapped via Translatable)
        if (!$mappedValueSet && $propertyInitialized && $entity->$propertyName === null) {
            $mappedValueSet = true;
        } elseif (!$mappedValueSet && $propertyInitialized) {
            if ($propertyValueIsValueObject && !$hasDBOrVirtualLazyloadRepo) {
                /** @var ValueObjectTrait $valueObject */
                $valueObject = $propertyValue;
                $mappedValue = $valueObject->mapToRepository();
                $mappedValueSet = true;
            } elseif ($ormType->isBuiltin()) {
                $value = $propertyValue;
                if ($ormType->getName() == ReflectionClass::STRING) {
                    $mappedValue = (string)$value;
                    $mappedValueSet = true;
                } elseif ($ormType->getName() == ReflectionClass::INTEGER) {
                    $mappedValue = (int)$value;
                    $mappedValueSet = true;
                } elseif ($ormType->getName() == ReflectionClass::FLOAT) {
                    $mappedValue = (float)$value;
                    $mappedValueSet = true;
                } elseif ($ormType->getName() == ReflectionClass::BOOL) {
                    $mappedValue = (bool)$value;
                    $mappedValueSet = true;
                }
            } elseif ($propertyValue instanceof \DateTime) {
                $mappedValue = $propertyValue;
                $mappedValueSet = true;
            }

        }

        // Encryption can also apply to translatable properties (mapped value may be an array)
        // so we apply it once after mapping.
        if ($mappedValueSet) {
            /** @var DatabaseColumn $databaseColumnAttribute */
            $databaseColumnAttribute = $entityReflectionClass->getAttributeInstanceForProperty(
                $propertyName,
                DatabaseColumn::class
            );
            // NULL is stored as NULL — nothing to encrypt, no scope resolution (mirror of the read-path guard:
            // a row whose encrypted column is empty must not touch the encryption infrastructure at all).
            if ($databaseColumnAttribute && $databaseColumnAttribute->encrypted && $mappedValue !== null) {
                if (is_array($mappedValue)) {
                    $mappedValue = json_encode($mappedValue, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                }
                $mappedValue = $this->encryptValueOfEncryptedProperty(
                    (string)$mappedValue,
                    $databaseColumnAttribute->enryptionScope
                );
            }
        }
        if ($mappedValueSet) {
            $this->ormInstance->$propertyName = $mappedValue;
        }
    }
}
