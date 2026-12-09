<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Services\Fixtures;

use DDD\Infrastructure\Http\PublicUrlGuard;
use DDD\Infrastructure\Services\GuardedHttpFetchService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * A fetcher without network: names resolve through {@see StubDnsPublicUrlGuard}, every request is answered by the
 * next scripted response, and the address each request was pinned to is recorded.
 */
class ScriptedGuardedHttpFetchService extends GuardedHttpFetchService
{
    /** @var string[] The address each request was pinned to, in order */
    public array $pinnedIps = [];

    public ContextRecordingLogger $contextRecordingLogger;

    /**
     * @param MockResponse[] $scriptedResponses answered in order, one per request
     */
    public function __construct(protected array $scriptedResponses)
    {
        $this->contextRecordingLogger = new ContextRecordingLogger();
    }

    protected function resolvePublicIps(string $url): ?array
    {
        return StubDnsPublicUrlGuard::resolvePublicIps($url);
    }

    protected function classifyHost(string $url): string
    {
        return StubDnsPublicUrlGuard::$resolvedIps === [] ? PublicUrlGuard::HOST_UNRESOLVABLE : PublicUrlGuard::HOST_PRIVATE;
    }

    protected function createHttpClient(): HttpClientInterface
    {
        return new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->pinnedIps[] = (string)reset($options['resolve']);
            return array_shift($this->scriptedResponses) ?? new MockResponse('', ['error' => 'No scripted response left']);
        });
    }

    protected function getFetchLogger(): ?LoggerInterface
    {
        return $this->contextRecordingLogger;
    }
}
