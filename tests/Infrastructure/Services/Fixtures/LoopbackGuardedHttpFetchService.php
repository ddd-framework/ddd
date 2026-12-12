<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Services\Fixtures;

use DDD\Infrastructure\Http\PublicUrlGuard;
use DDD\Infrastructure\Services\GuardedHttpFetchService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The real fetcher with the real HTTP client, whose guard lets every name resolve to the loopback address: the tests
 * talk to a local server under a made-up host name. Test only — production never passes a loopback address.
 */
class LoopbackGuardedHttpFetchService extends GuardedHttpFetchService
{
    public function __construct(protected bool $useNativeHttpClient = false)
    {
    }

    protected function resolvePublicIps(string $url): ?array
    {
        return ['127.0.0.1'];
    }

    protected function classifyHost(string $url): string
    {
        return PublicUrlGuard::HOST_PUBLIC;
    }

    protected function createHttpClient(): HttpClientInterface
    {
        return $this->useNativeHttpClient ? new NativeHttpClient() : new CurlHttpClient();
    }

    protected function getFetchLogger(): ?LoggerInterface
    {
        return null;
    }
}
