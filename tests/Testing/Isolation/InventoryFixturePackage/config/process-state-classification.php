<?php

declare(strict_types=1);

/**
 * Classification of the inventory fixture package: an entry of a service the inventory cannot build.
 */
return [
    'tenantNeutral' => [
        'DDD\Tests\Testing\Isolation\ReflectorFixtures\ThrowingOnConstructionService->$rowsByTenantName' => 'fixture: a service that cannot be built in the test',
    ],
];
