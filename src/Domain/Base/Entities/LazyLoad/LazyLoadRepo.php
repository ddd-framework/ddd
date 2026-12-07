<?php

declare(strict_types=1);

namespace DDD\Domain\Base\Entities\LazyLoad;

use Attribute;
use DDD\Domain\Base\Entities\Attributes\BaseAttributeTrait;
use DDD\Infrastructure\Libs\Config;

#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
class LazyLoadRepo
{
    use BaseAttributeTrait;

    /** @var string ARGUS API */
    public const string ARGUS = 'ARGUS';

    /** @var string Legacy Database Repos */
    public const string  LEGACY_DB = 'LEGACY_DB';

    /** @var string Default DB Repo (based on Entity structure) */
    public const string DB = 'DB';

    /** @var string Default Virtual Repo Class */
    public const string VIRTUAL = 'VIRTUAL';

    /** @var string A method from the Entity Class itself */
    public const string CLASS_METHOD = 'CLASS_METHOD';

    /**
     * @var string A repository behind a remote service (an HTTP API of another deployment): the entity is no table of
     * this application — no Doctrine model, no column for a value object loaded through it, no foreign key to it (a
     * relation keeps only its id column)
     */
    public const string REMOTE = 'REMOTE';

    /** @var string[] Repositories that refer to database */
    public const array DATABASE_REPOS = [self::DB, self::LEGACY_DB];

    /**
     * @var string[] Repository types whose value objects are loaded, never stored in a column of the holder's table
     * (the holder's write skips them)
     */
    public const array NON_PERSISTED_VALUE_OBJECT_REPOS = [self::VIRTUAL, self::REMOTE];

    /** @var string Default repo type */
    public static string $defaultRepoType;

    public ?string $repoType;

    public ?string $repoClass;

    public bool $forceDBEntityModelCreation = false;

    public bool $isDefault = false;

    public function __construct(
        ?string $repoType = null,
        string $repoClass = '',
        bool $forceDBEntityModelCreation = false,
        bool $isDefault = false
    ) {
        if (!$repoType) {
            $repoType = self::getDafaultRepoType();
        }
        $this->repoType = $repoType;
        $this->repoClass = $repoClass;
        $this->isDefault = $isDefault;
        $this->forceDBEntityModelCreation = $forceDBEntityModelCreation;
    }

    /**
     * @return string Returns default repo type
     */
    public static function getDafaultRepoType(): string
    {
        if (isset(self::$defaultRepoType)) {
            return self::$defaultRepoType;
        }
        self::$defaultRepoType = (string)(Config::getSetting('Base.LazyLoad.defaultRepoType', 'LAZYLOAD_DEFAULT_REPO_TYPE') ?? self::DB);
        return self::$defaultRepoType;
    }

    /**
     * @return string Sets default repo type
     */
    public static function setDafaultRepoType(string $defaultRepo): void
    {
        self::$defaultRepoType = $defaultRepo;
    }
}