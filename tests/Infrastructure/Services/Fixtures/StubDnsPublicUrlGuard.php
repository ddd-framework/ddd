<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Services\Fixtures;

use DDD\Infrastructure\Http\PublicUrlGuard;

/** The real guard over a DNS answer the test sets for every name (a literal IP host answers itself): every address is checked as in production */
class StubDnsPublicUrlGuard extends PublicUrlGuard
{
    /** @var string[] The A / AAAA answer for every host name, in resolver order */
    public static array $resolvedIps = [];

    protected static function resolveHostToIps(string $host): array
    {
        $literalIp = trim($host, '[]');
        if (filter_var($literalIp, FILTER_VALIDATE_IP) !== false) {
            return [$literalIp];
        }
        return static::$resolvedIps;
    }
}
