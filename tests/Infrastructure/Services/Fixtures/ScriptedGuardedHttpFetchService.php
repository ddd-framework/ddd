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

    /** @var int[] The number of the HTTP client each request ran on (1 = the first client created), in order */
    public array $requestHttpClientNumbers = [];

    public int $createdHttpClientCount = 0;

    /** @var string[] The URL of each request, in order */
    public array $requestedUrls = [];

    /** @var string[] The `timeout` option of each request (seconds), in order */
    public array $requestTimeouts = [];

    /** @var string[] The `no_proxy` option of each request, in order */
    public array $requestNoProxyValues = [];

    /** @var string[][] The header lines of each request (`name: value`, lower-case names), in order */
    public array $requestHeaderLines = [];

    /** How long each name resolution takes (a slow resolver), also the second one that classifies a refused host */
    public float $resolveDelaySeconds = 0.0;

    /** Name resolutions so far (the guard's and the classification's) */
    public int $resolveCount = 0;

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
        $this->resolveCount++;
        if ($this->resolveDelaySeconds > 0) {
            usleep((int)($this->resolveDelaySeconds * 1000000));
        }
        return StubDnsPublicUrlGuard::resolvePublicIps($url);
    }

    protected function classifyHost(string $url): string
    {
        $this->resolveCount++;
        if ($this->resolveDelaySeconds > 0) {
            usleep((int)($this->resolveDelaySeconds * 1000000));
        }
        return StubDnsPublicUrlGuard::$resolvedIps === [] ? PublicUrlGuard::HOST_UNRESOLVABLE : PublicUrlGuard::HOST_PRIVATE;
    }

    protected function createHttpClient(): HttpClientInterface
    {
        $httpClientNumber = ++$this->createdHttpClientCount;
        return new MockHttpClient(function (string $method, string $url, array $options) use ($httpClientNumber): MockResponse {
            $this->requestHttpClientNumbers[] = $httpClientNumber;
            $this->requestedUrls[] = $url;
            $this->pinnedIps[] = (string)reset($options['resolve']);
            $this->requestTimeouts[] = (string)$options['timeout'];
            $this->requestNoProxyValues[] = (string)($options['no_proxy'] ?? '');
            $this->requestHeaderLines[] = array_map(
                static fn(string $headerLine): string => strtolower(explode(':', $headerLine, 2)[0]) . ':' . (explode(':', $headerLine, 2)[1] ?? ''),
                array_values($options['headers'] ?? [])
            );
            return array_shift($this->scriptedResponses) ?? new MockResponse('', ['error' => 'No scripted response left']);
        });
    }

    protected function getFetchLogger(): ?LoggerInterface
    {
        return $this->contextRecordingLogger;
    }
}
