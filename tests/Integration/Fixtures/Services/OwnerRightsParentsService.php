<?php

declare(strict_types=1);

namespace DDD\Tests\Integration\Fixtures\Services;

use DDD\Domain\Base\Services\EntitiesService;
use DDD\Tests\Integration\Fixtures\Entities\OwnerRightsRows\OwnerRightsParent;

/**
 * @method OwnerRightsParent|null find(string|int|null $entityId, bool $useEntityRegistrCache = true)
 */
class OwnerRightsParentsService extends EntitiesService
{
    public const string DEFAULT_ENTITY_CLASS = OwnerRightsParent::class;
}
