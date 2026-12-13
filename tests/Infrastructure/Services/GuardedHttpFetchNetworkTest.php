<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Services;

use DDD\Tests\Infrastructure\Services\Fixtures\LoopbackGuardedHttpFetchService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The guarded fetcher with the real HTTP clients against a local server: a proxy of the environment is never used,
 * and a batch runs its requests in parallel.
 */
class GuardedHttpFetchNetworkTest extends TestCase
{
    protected const string TEST_HOST = 'guarded-fetch.test';

    /** @var string[] Environment names a proxy is read from */
    protected const array PROXY_ENVIRONMENT_NAMES = ['http_proxy', 'HTTP_PROXY', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY', 'no_proxy', 'NO_PROXY'];

    protected static ?Process $serverProcess = null;

    protected static int $serverPort = 0;

    /** @var array<string, mixed> $_SERVER values of the proxy names before a test */
    protected array $proxyEnvironmentBefore = [];

    public static function setUpBeforeClass(): void
    {
        static::$serverPort = static::findFreeLocalPort();
        static::$serverProcess = new Process(
            [PHP_BINARY, '-S', '127.0.0.1:' . static::$serverPort, __DIR__ . '/Fixtures/GuardedFetchServer/router.php'],
            null,
            ['PHP_CLI_SERVER_WORKERS' => '4']
        );
        static::$serverProcess->start();
        // a fatal error or an abort skips tearDownAfterClass()
        register_shutdown_function(static fn() => static::stopServer());
        $waitUntil = microtime(true) + 5;
        while (microtime(true) < $waitUntil) {
            $connection = @fsockopen('127.0.0.1', static::$serverPort, $errorCode, $errorMessage, 0.1);
            if ($connection !== false) {
                fclose($connection);
                return;
            }
            usleep(50000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        static::stopServer();
    }

    /**
     * Stops the server with its workers: `php -S` with PHP_CLI_SERVER_WORKERS forks worker processes that outlive a
     * stopped parent, so the workers are ended first (while they are still its children), then the parent
     */
    protected static function stopServer(): void
    {
        $serverProcess = static::$serverProcess;
        static::$serverProcess = null;
        if ($serverProcess === null) {
            return;
        }
        $serverProcessId = $serverProcess->getPid();
        if ($serverProcessId !== null) {
            exec('pkill -TERM -P ' . $serverProcessId . ' 2>/dev/null');
        }
        $serverProcess->stop(1);
    }

    protected function setUp(): void
    {
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('needs ext-curl');
        }
        foreach (static::PROXY_ENVIRONMENT_NAMES as $proxyEnvironmentName) {
            $this->proxyEnvironmentBefore[$proxyEnvironmentName] = $_SERVER[$proxyEnvironmentName] ?? null;
            unset($_SERVER[$proxyEnvironmentName]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->proxyEnvironmentBefore as $proxyEnvironmentName => $valueBefore) {
            if ($valueBefore === null) {
                unset($_SERVER[$proxyEnvironmentName]);
            } else {
                $_SERVER[$proxyEnvironmentName] = $valueBefore;
            }
        }
    }

    public function testAProxyOfTheEnvironmentIsNeverUsed(): void
    {
        $deadProxyUrl = 'http://127.0.0.1:' . static::findFreeLocalPort();
        foreach (['http_proxy', 'HTTP_PROXY', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY'] as $proxyEnvironmentName) {
            $_SERVER[$proxyEnvironmentName] = $deadProxyUrl;
        }
        $url = 'http://' . static::TEST_HOST . ':' . static::$serverPort . '/page';

        foreach ([new CurlHttpClient(), new NativeHttpClient()] as $httpClient) {
            $this->assertProxyIsUsedByAPlainRequest($httpClient, $url);
        }
        foreach ([false, true] as $useNativeHttpClient) {
            $guardedHttpFetchResult = (new LoopbackGuardedHttpFetchService($useNativeHttpClient))->fetch($url, timeoutSeconds: 5.0);
            $this->assertTrue($guardedHttpFetchResult->isSuccessful(), 'native: ' . var_export($useNativeHttpClient, true) . ', ' . $guardedHttpFetchResult->refusalReason);
            $this->assertSame('direct:/page', $guardedHttpFetchResult->body);
            $this->assertSame('utf-8', $guardedHttpFetchResult->charset);
        }
    }

    public function testABatchRunsItsRequestsInParallel(): void
    {
        $slowUrls = [];
        for ($urlNumber = 1; $urlNumber <= 4; $urlNumber++) {
            $slowUrls[] = 'http://' . static::TEST_HOST . ':' . static::$serverPort . '/slow?n=' . $urlNumber;
        }
        $loopbackGuardedHttpFetchService = new LoopbackGuardedHttpFetchService();

        $startedAt = microtime(true);
        $guardedHttpFetchResults = $loopbackGuardedHttpFetchService->fetchMultiple($slowUrls, timeoutSeconds: 5.0, maxConcurrency: 4);
        $elapsedSeconds = microtime(true) - $startedAt;

        $this->assertSame(4, $guardedHttpFetchResults->getSuccessfulResults()->count());
        $this->assertSame($slowUrls, array_map(static fn($guardedHttpFetchResult): string => $guardedHttpFetchResult->requestedUrl, $guardedHttpFetchResults->getElements()));
        // four answers of 0.4 s each: one after another they take 1.6 s
        $this->assertLessThan(1.2, $elapsedSeconds);

        $startedAt = microtime(true);
        $guardedHttpFetchResults = $loopbackGuardedHttpFetchService->fetchMultiple(array_slice($slowUrls, 0, 2), timeoutSeconds: 5.0, maxConcurrency: 1);
        $this->assertSame(2, $guardedHttpFetchResults->getSuccessfulResults()->count());
        $this->assertGreaterThanOrEqual(0.8, microtime(true) - $startedAt, 'a concurrency of one runs them one after another');
    }

    public function testTheTotalBudgetOfABatchEndsSlowAnswers(): void
    {
        $slowUrl = 'http://' . static::TEST_HOST . ':' . static::$serverPort . '/slow';
        $guardedHttpFetchResults = (new LoopbackGuardedHttpFetchService())->fetchMultiple([$slowUrl], timeoutSeconds: 5.0, totalTimeoutSeconds: 0.3);

        $this->assertFalse($guardedHttpFetchResults->first()?->isSuccessful());
        $this->assertSame('TIMEOUT', $guardedHttpFetchResults->first()?->refusalReason);
    }

    protected function assertProxyIsUsedByAPlainRequest(HttpClientInterface $httpClient, string $url): void
    {
        try {
            $httpClient->request('GET', $url, ['resolve' => [static::TEST_HOST => '127.0.0.1'], 'timeout' => 2])->getContent();
            $this->fail(get_class($httpClient) . ' without no_proxy should have gone through the dead proxy');
        } catch (TransportExceptionInterface) {
            $this->addToAssertionCount(1);
        }
    }

    protected static function findFreeLocalPort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        if ($socket === false) {
            throw new \RuntimeException('no free local port: ' . $errorMessage);
        }
        $socketName = (string)stream_socket_get_name($socket, false);
        fclose($socket);
        return (int)substr($socketName, (int)strrpos($socketName, ':') + 1);
    }
}
