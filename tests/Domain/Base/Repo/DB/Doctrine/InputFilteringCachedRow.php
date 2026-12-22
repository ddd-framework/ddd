<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Doctrine;

use DDD\Domain\Base\Entities\Entity;
use DDD\Infrastructure\Traits\Serializer\SerializerRegistry;

/**
 * An entity whose override of setPropertiesFromObject() drops a property clients may not set — the recommended form:
 * it filters input only and leaves a restore of a stored object (the extended entity cache) alone.
 */
class InputFilteringCachedRow extends Entity
{
    public string $name = '';

    /** @var string|null Set by the server only; a client payload must not change it */
    public ?string $lockedNote = null;

    public function setPropertiesFromObject(
        object &$object,
        $throwErrors = true,
        bool $rootCall = true,
        bool $sanitizeInput = false
    ): void {
        if (SerializerRegistry::isRestoringStoredObject()) {
            parent::setPropertiesFromObject($object, $throwErrors, $rootCall, $sanitizeInput);
            return;
        }
        // $object is passed by reference: filter a copy, never the caller's payload
        $filteredObject = clone $object;
        unset($filteredObject->lockedNote);
        parent::setPropertiesFromObject($filteredObject, $throwErrors, $rootCall, $sanitizeInput);
    }
}
