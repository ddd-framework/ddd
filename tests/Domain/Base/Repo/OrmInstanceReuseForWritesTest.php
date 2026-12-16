<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo;

use DDD\Tests\Domain\Base\Repo\Fixtures\OrmInstanceReuseProbeRepo;
use DDD\Tests\Integration\Fixtures\Entities\CounterRows\CounterRow;
use DDD\Tests\Integration\Fixtures\Repo\DB\CounterRows\DBCounterRowModel;
use PHPUnit\Framework\TestCase;

/**
 * A repository reuses the model of its last find() for a write only for the entity that find() returned (same object,
 * same id, same model class). Every other entity is mapped onto a fresh model: up to 4.7.2 a new entity written after
 * a find() of another row was upserted with that row's id and replaced it.
 */
class OrmInstanceReuseForWritesTest extends TestCase
{
    protected function loadedModel(int $id): DBCounterRowModel
    {
        $loadedModel = new DBCounterRowModel();
        $loadedModel->id = $id;
        $loadedModel->label = 'loaded row';
        return $loadedModel;
    }

    protected function counterRowWithId(?int $id): CounterRow
    {
        $counterRow = new CounterRow();
        $counterRow->id = $id;
        return $counterRow;
    }

    public function testTheLoadedEntityReusesItsModel(): void
    {
        $repo = new OrmInstanceReuseProbeRepo();
        $loadedModel = $this->loadedModel(5);
        $loadedEntity = $this->counterRowWithId(5);
        $repo->setOrmInstanceAsLoadedFor($loadedModel, $loadedEntity);

        $this->assertTrue($repo->isOrmInstanceReusableForEntityOfProbe($loadedEntity));
        $this->assertSame($loadedModel, $repo->prepareOrmInstanceForWritingEntityOfProbe($loadedEntity));
    }

    public function testANewEntityGetsAFreshModelWithoutTheLoadedId(): void
    {
        $repo = new OrmInstanceReuseProbeRepo();
        $loadedModel = $this->loadedModel(5);
        $repo->setOrmInstanceAsLoadedFor($loadedModel, $this->counterRowWithId(5));
        $newEntity = $this->counterRowWithId(null);

        $this->assertFalse($repo->isOrmInstanceReusableForEntityOfProbe($newEntity));
        $preparedModel = $repo->prepareOrmInstanceForWritingEntityOfProbe($newEntity);
        $this->assertNotSame($loadedModel, $preparedModel);
        $this->assertInstanceOf(DBCounterRowModel::class, $preparedModel);
        $this->assertNull($preparedModel->id ?? null);
    }

    public function testTheLoadedEntityWhoseIdWasClearedGetsAFreshModel(): void
    {
        $repo = new OrmInstanceReuseProbeRepo();
        $loadedEntity = $this->counterRowWithId(5);
        $repo->setOrmInstanceAsLoadedFor($this->loadedModel(5), $loadedEntity);
        $loadedEntity->id = null;

        $this->assertFalse($repo->isOrmInstanceReusableForEntityOfProbe($loadedEntity));
    }

    public function testAnEntityWithAnotherIdGetsAFreshModel(): void
    {
        $repo = new OrmInstanceReuseProbeRepo();
        $loadedModel = $this->loadedModel(5);
        $loadedEntity = $this->counterRowWithId(5);
        $repo->setOrmInstanceAsLoadedFor($loadedModel, $loadedEntity);

        $this->assertFalse($repo->isOrmInstanceReusableForEntityOfProbe($this->counterRowWithId(6)));
        $loadedEntity->id = 6;
        $this->assertFalse($repo->isOrmInstanceReusableForEntityOfProbe($loadedEntity));
    }

    public function testAnotherObjectWithTheLoadedIdGetsAFreshModel(): void
    {
        $repo = new OrmInstanceReuseProbeRepo();
        $loadedModel = $this->loadedModel(5);
        $repo->setOrmInstanceAsLoadedFor($loadedModel, $this->counterRowWithId(5));
        $otherObjectWithTheSameId = $this->counterRowWithId(5);

        $this->assertFalse($repo->isOrmInstanceReusableForEntityOfProbe($otherObjectWithTheSameId));
        $this->assertNotSame($loadedModel, $repo->prepareOrmInstanceForWritingEntityOfProbe($otherObjectWithTheSameId));
    }

    public function testAModelWithoutAKnownEntityIsNeverReused(): void
    {
        $repo = new OrmInstanceReuseProbeRepo();
        $repo->setOrmInstanceAsLoadedFor($this->loadedModel(5), null);

        $this->assertFalse($repo->isOrmInstanceReusableForEntityOfProbe($this->counterRowWithId(5)));
    }

    public function testAWrittenEntityKeepsItsModelForTheNextWrite(): void
    {
        $repo = new OrmInstanceReuseProbeRepo();
        $entity = $this->counterRowWithId(null);
        $preparedModel = $repo->prepareOrmInstanceForWritingEntityOfProbe($entity);
        // the write assigned the id to entity and model
        $entity->id = 9;
        $preparedModel->id = 9;

        $this->assertTrue($repo->isOrmInstanceReusableForEntityOfProbe($entity));
        $this->assertFalse($repo->isOrmInstanceReusableForEntityOfProbe($this->counterRowWithId(null)));
    }
}
