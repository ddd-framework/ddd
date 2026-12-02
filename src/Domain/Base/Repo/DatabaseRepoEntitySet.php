<?php

declare(strict_types=1);

namespace DDD\Domain\Base\Repo;

use DDD\Domain\Base\Entities\DefaultObject;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineEntityRegistry;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineModel;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineQueryBuilder;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Infrastructure\Traits\ReflectorTrait;
use Doctrine\DBAL\Exception;
use Doctrine\ORM\EntityManagerInterface;
use Throwable;

abstract class DatabaseRepoEntitySet
{
    use ReflectorTrait;

    public const BASE_REPO_CLASS = null;
    public const BASE_ENTITY_SET_CLASS = null;

    /**
     * @return string Returns base model class name
     */
    public static function getBaseModel(): string
    {
        $baseRepoClass = static::BASE_REPO_CLASS;
        return $baseRepoClass::BASE_ORM_MODEL;
    }

    /**
     * @return string Returns base model table alias
     */
    public static function getBaseModelAlias(): string
    {
        /** @var DoctrineModel $baseModelClass */
        $baseModelClass = static::getBaseModel();
        return $baseModelClass::MODEL_ALIAS;
    }

    /**
     * This function can be overwritten
     * sometimes processing after mapping is needed, as e.g. we load something from cache, e.g. ProjectSetting
     * and we need to add something there, e.g. Rights DirectorySettings from Account, this should not be cached, as it could be
     * that another account accesses the same project with a different set of rights...
     * @param Entity|EntitySet|null $entity
     * @return Entity|EntitySet|null
     */
    public function postProcessAfterMapping(
        DefaultObject|null &$entity
    ): DefaultObject|null {
        return $entity;
    }

    /**
     * Returns EntitySet containing all Elemewnts corresponding to QueryBuilder ø(if present)
     * @param DoctrineQueryBuilder|null $queryBuilder
     * @param bool $useEntityRegistrCache
     * @param array $initiatorClasses
     * @return EntitySet|null
     */
    abstract public function find(
        ?DoctrineQueryBuilder $queryBuilder = null,
        bool $useEntityRegistrCache = true,
        array $initiatorClasses = []
    ): ?EntitySet;

    /**
     * High performance Batch update method:
     * It does not return ids of updated Entities, it does not adapt translations if required, it is not updating recurively,
     * best used in data import scenarios. Any number of rows: the statements are split below the 65 535 bound
     * parameters a statement may carry ({@see \DDD\Domain\Base\Repo\DB\Dialect\Write\UpsertBuilder::MAX_BOUND_PARAMETERS_PER_STATEMENT})
     * and run in one transaction (a savepoint inside the caller's).
     *
     * @param EntitySet $entitySet
     * @param bool $useInsertIgnore
     * @return void
     * @throws Exception
     */
    public function batchUpdate(EntitySet &$entitySet, bool $useInsertIgnore = false): void
    {
        /** @var DatabaseRepoEntity $baseRepoClass */
        $baseRepoClass = static::BASE_REPO_CLASS;
        $baseRepoClass::assertTableIsWritable();
        $doctrineModels = [];
        foreach ($entitySet->getElements() as $entity) {
            /** @var DatabaseRepoEntity $dbEntity */
            $dbEntity = new (static::BASE_REPO_CLASS)();
            if ($dbEntity->mapToRepository($entity)) {
                $doctrineModels[] = $dbEntity->getOrmInstance();
            }
        }
        $entityManager = EntityManagerFactory::getInstance();
        $entityManager->upsertMultiple($doctrineModels, $useInsertIgnore);
        // the registry forgets the written rows it knows and the cached sets of their repository (new rows have no id
        // here: the sets alone tell a later find of the set)
        $entityRegistry = DoctrineEntityRegistry::getInstance();
        foreach ($entitySet->getElements() as $entity) {
            if (isset($entity->id) && $entity->id) {
                $entityRegistry->forgetEntity($baseRepoClass, $entity->id);
            }
        }
        $entityRegistry->forgetSetsOfRepoClass($baseRepoClass);
        // ... and Doctrine's identity map: the batch upsert is SQL, a model of a row managed since an earlier load
        // would be mapped again with its old values on the next find
        foreach ($doctrineModels as $doctrineModel) {
            if (isset($doctrineModel->id) && $doctrineModel->id) {
                $this->detachManagedOrmInstanceOfRow($entityManager, $doctrineModel::class, $doctrineModel->id);
            }
        }
    }

    /**
     * Drops the unit of work's managed instance of ONE row after a write that bypassed it (the batch upsert is SQL);
     * no-op when the row is not managed. The identity map is keyed by the root class of the hierarchy (single table
     * inheritance), so the class metadata resolves it first. Fail-soft: the write already happened.
     *
     * @param EntityManagerInterface $entityManager
     * @param string $ormModelClass The concrete Doctrine model class of the written row
     * @param int|string $id
     * @return void
     */
    protected function detachManagedOrmInstanceOfRow(
        EntityManagerInterface $entityManager,
        string $ormModelClass,
        int|string $id
    ): void {
        try {
            $rootOrmModelClass = $entityManager->getClassMetadata($ormModelClass)->rootEntityName ?: $ormModelClass;
            $managedOrmInstance = $entityManager->getUnitOfWork()->tryGetById(['id' => $id], $rootOrmModelClass);
            if (is_object($managedOrmInstance)) {
                $entityManager->detach($managedOrmInstance);
            }
        } catch (Throwable) {
            // fail-soft: a metadata lookup that cannot resolve the class must never break the write that happened
        }
    }
}