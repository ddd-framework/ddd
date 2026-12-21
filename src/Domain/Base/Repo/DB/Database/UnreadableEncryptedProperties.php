<?php

declare(strict_types=1);

namespace DDD\Domain\Base\Repo\DB\Database;

use WeakMap;

/**
 * The encrypted properties a load left unset because no available password opened their scope, or the stored value
 * failed authentication (only with the setting `Common.Encryption.leaveUnreadableColumnsUnset`). Kept per entity
 * object, never serialized: the record goes with the object.
 *
 * {@see \DDD\Domain\Base\Repo\DB\DBEntity::mapToRepository()} refuses a write that would cover such a property while
 * it is still unset (the column would be written empty). Setting the property again makes it writable.
 */
class UnreadableEncryptedProperties
{
    /** @var WeakMap<object, string[]>|null Per entity: property name => why it could not be read */
    protected static ?WeakMap $reasonsByPropertyNameOfEntities = null;

    /** @var string No available password holds the column's scope */
    public const string REASON_NO_SCOPE_PASSWORD = 'NO_SCOPE_PASSWORD';

    /** @var string The stored value could not be decrypted (an authenticated value: altered or another key) */
    public const string REASON_NOT_DECRYPTABLE = 'NOT_DECRYPTABLE';

    /**
     * Records that a property of an entity could not be read
     * @param object $entity
     * @param string $propertyName
     * @param string $reason One of the REASON_* constants
     * @return void
     */
    public static function recordUnreadableProperty(object $entity, string $propertyName, string $reason): void
    {
        static::$reasonsByPropertyNameOfEntities ??= new WeakMap();
        $reasonsByPropertyName = static::$reasonsByPropertyNameOfEntities[$entity] ?? [];
        $reasonsByPropertyName[$propertyName] = $reason;
        static::$reasonsByPropertyNameOfEntities[$entity] = $reasonsByPropertyName;
    }

    /**
     * The properties of an entity a load could not read
     * @param object $entity
     * @return string[]
     */
    public static function getUnreadablePropertyNames(object $entity): array
    {
        if (static::$reasonsByPropertyNameOfEntities === null || !isset(static::$reasonsByPropertyNameOfEntities[$entity])) {
            return [];
        }
        return array_map('strval', array_keys(static::$reasonsByPropertyNameOfEntities[$entity]));
    }

    /**
     * Whether a load could not read a property of an entity
     * @param object $entity
     * @param string $propertyName
     * @return bool
     */
    public static function isPropertyUnreadable(object $entity, string $propertyName): bool
    {
        return static::findUnreadableReason($entity, $propertyName) !== null;
    }

    /**
     * Why a load could not read a property of an entity
     * @param object $entity
     * @param string $propertyName
     * @return string|null One of the REASON_* constants, null when the property was read
     */
    public static function findUnreadableReason(object $entity, string $propertyName): ?string
    {
        if (static::$reasonsByPropertyNameOfEntities === null || !isset(static::$reasonsByPropertyNameOfEntities[$entity])) {
            return null;
        }
        return static::$reasonsByPropertyNameOfEntities[$entity][$propertyName] ?? null;
    }

    /**
     * Forgets the record of one property (it was set again)
     * @param object $entity
     * @param string $propertyName
     * @return void
     */
    public static function forgetUnreadableProperty(object $entity, string $propertyName): void
    {
        if (static::$reasonsByPropertyNameOfEntities === null || !isset(static::$reasonsByPropertyNameOfEntities[$entity])) {
            return;
        }
        $reasonsByPropertyName = static::$reasonsByPropertyNameOfEntities[$entity];
        unset($reasonsByPropertyName[$propertyName]);
        if ($reasonsByPropertyName === []) {
            unset(static::$reasonsByPropertyNameOfEntities[$entity]);
            return;
        }
        static::$reasonsByPropertyNameOfEntities[$entity] = $reasonsByPropertyName;
    }
}
