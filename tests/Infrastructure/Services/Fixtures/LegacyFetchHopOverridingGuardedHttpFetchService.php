<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Services\Fixtures;

use DDD\Infrastructure\Untrusted\GuardedHttpFetchResult;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Overrides `fetchHop()` with the signature of 3.64.0, as an application subclass written then does; it must still
 * load and be called.
 */
class LegacyFetchHopOverridingGuardedHttpFetchService extends ScriptedGuardedHttpFetchService
{
    public int $fetchHopCallCount = 0;

    protected function fetchHop(
        HttpClientInterface $httpClient,
        GuardedHttpFetchResult $guardedHttpFetchResult,
        string $url,
        string $publicIp,
        int $maxBytes,
        float $timeoutSeconds,
        array $allowedContentTypes,
        array $requestHeaders
    ): ?string {
        $this->fetchHopCallCount++;
        return parent::fetchHop($httpClient, $guardedHttpFetchResult, $url, $publicIp, $maxBytes, $timeoutSeconds, $allowedContentTypes, $requestHeaders);
    }
}
