<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Repo\DB\Doctrine\Fixtures;

use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\DatabaseScopeConnectionProviderInterface;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\DatabaseScopeConnectionValues;

/** Answers the connection values it was given, by "scope" or "scope@generation" */
class FixedScopeConnectionProvider implements DatabaseScopeConnectionProviderInterface
{
    /** @var string[] Scope keys asked for, in order */
    public array $askedScopeKeys = [];

    /**
     * @param DatabaseScopeConnectionValues[] $connectionValuesByScopeKey
     */
    public function __construct(protected array $connectionValuesByScopeKey = [])
    {
    }

    public function getConnectionValues(string $scope, ?string $generation = null): ?DatabaseScopeConnectionValues
    {
        $scopeKey = $generation === null ? $scope : $scope . '@' . $generation;
        $this->askedScopeKeys[] = $scopeKey;
        return $this->connectionValuesByScopeKey[$scopeKey] ?? null;
    }
}
