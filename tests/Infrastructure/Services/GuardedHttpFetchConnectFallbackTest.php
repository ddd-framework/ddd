<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Services;

use DDD\Infrastructure\Services\GuardedHttpFetchService;
use DDD\Infrastructure\Untrusted\GuardedHttpConnectFailedException;
use DDD\Infrastructure\Untrusted\GuardedHttpFetchResult;
use DDD\Tests\Infrastructure\Services\Fixtures\ScriptedGuardedHttpFetchService;
use DDD\Tests\Infrastructure\Services\Fixtures\StubDnsPublicUrlGuard;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The guarded fetcher tries the checked addresses of a host IPv4 first and moves to the next one only when the
 * connect failed before any answer came.
 */
class GuardedHttpFetchConnectFallbackTest extends TestCase
{
    protected const string FIRST_IPV4 = '93.184.215.14';
    protected const string SECOND_IPV4 = '1.1.1.1';
    protected const string THIRD_IPV4 = '8.8.8.8';
    protected const string FOURTH_IPV4 = '9.9.9.9';
    protected const string PUBLIC_IPV6 = '2606:4700:4700::1111';

    protected function setUp(): void
    {
        StubDnsPublicUrlGuard::$resolvedIps = [];
    }

    protected function tearDown(): void
    {
        StubDnsPublicUrlGuard::$resolvedIps = [];
    }

    public function testAddressesAreOrderedIpv4FirstAndStable(): void
    {
        $this->assertSame(
            [self::FIRST_IPV4, self::SECOND_IPV4, self::PUBLIC_IPV6, '2001:4860:4860::8888'],
            GuardedHttpFetchService::orderConnectCandidateIps([self::PUBLIC_IPV6, self::FIRST_IPV4, '2001:4860:4860::8888', self::SECOND_IPV4, self::FIRST_IPV4])
        );
    }

    public function testUnreachableFirstAddressFallsBackToTheNextOne(): void
    {
        StubDnsPublicUrlGuard::$resolvedIps = [self::PUBLIC_IPV6, self::FIRST_IPV4, self::SECOND_IPV4];
        $scriptedGuardedHttpFetchService = new ScriptedGuardedHttpFetchService([
            $this->createConnectFailureResponse(self::FIRST_IPV4, 'Connection refused'),
            new MockResponse('hello', ['http_code' => 200, 'response_headers' => ['Content-Type: text/plain']]),
        ]);

        $guardedHttpFetchResult = $scriptedGuardedHttpFetchService->fetch('https://example.com/page');

        $this->assertTrue($guardedHttpFetchResult->isSuccessful());
        $this->assertSame('hello', $guardedHttpFetchResult->body);
        $this->assertSame([self::FIRST_IPV4, self::SECOND_IPV4], $scriptedGuardedHttpFetchService->pinnedIps);
        $this->assertCount(1, $scriptedGuardedHttpFetchService->contextRecordingLogger->loggedLines);
        $this->assertStringStartsWith('info ', $scriptedGuardedHttpFetchService->contextRecordingLogger->loggedLines[0]);
        $this->assertSame(self::SECOND_IPV4, $scriptedGuardedHttpFetchService->contextRecordingLogger->loggedContexts[0]['connectedIp']);
    }

    public function testIpv6IsTriedAfterTheIpv4AddressesFailed(): void
    {
        StubDnsPublicUrlGuard::$resolvedIps = [self::PUBLIC_IPV6, self::FIRST_IPV4];
        $scriptedGuardedHttpFetchService = new ScriptedGuardedHttpFetchService([
            $this->createConnectFailureResponse(self::FIRST_IPV4, 'No route to host'),
            new MockResponse('v6', ['http_code' => 200]),
        ]);

        $guardedHttpFetchResult = $scriptedGuardedHttpFetchService->fetch('https://example.com/');

        $this->assertTrue($guardedHttpFetchResult->isSuccessful());
        $this->assertSame([self::FIRST_IPV4, self::PUBLIC_IPV6], $scriptedGuardedHttpFetchService->pinnedIps);
    }

    public function testAllAddressesUnreachableFailsWithTheCauseAndStopsAtTheAttemptCap(): void
    {
        StubDnsPublicUrlGuard::$resolvedIps = [self::FIRST_IPV4, self::SECOND_IPV4, self::THIRD_IPV4, self::FOURTH_IPV4];
        $scriptedGuardedHttpFetchService = new ScriptedGuardedHttpFetchService([
            $this->createConnectFailureResponse(self::FIRST_IPV4, 'Connection refused'),
            $this->createConnectFailureResponse(self::SECOND_IPV4, 'Network is unreachable'),
            $this->createConnectFailureResponse(self::THIRD_IPV4, 'Connection refused'),
            new MockResponse('never', ['http_code' => 200]),
        ]);

        $guardedHttpFetchResult = $scriptedGuardedHttpFetchService->fetch('https://example.com/');

        $this->assertFalse($guardedHttpFetchResult->isSuccessful());
        $this->assertSame(GuardedHttpFetchResult::REASON_FETCH_FAILED, $guardedHttpFetchResult->refusalReason);
        $this->assertNull($guardedHttpFetchResult->statusCode);
        $this->assertSame([self::FIRST_IPV4, self::SECOND_IPV4, self::THIRD_IPV4], $scriptedGuardedHttpFetchService->pinnedIps);
        $this->assertSame(GuardedHttpFetchService::MAX_CONNECT_ATTEMPTS, count($scriptedGuardedHttpFetchService->pinnedIps));

        $contextRecordingLogger = $scriptedGuardedHttpFetchService->contextRecordingLogger;
        $this->assertCount(1, $contextRecordingLogger->loggedLines);
        $this->assertStringStartsWith('warning ', $contextRecordingLogger->loggedLines[0]);
        $loggedContext = $contextRecordingLogger->loggedContexts[0];
        $this->assertSame(GuardedHttpConnectFailedException::PHASE_CONNECT, $loggedContext['phase']);
        $this->assertSame(GuardedHttpConnectFailedException::ADDRESS_FAMILY_IPV4, $loggedContext['addressFamily']);
        $this->assertSame(GuardedHttpConnectFailedException::CURL_ERROR_COULDNT_CONNECT, $loggedContext['curlErrorCode']);
        $this->assertCount(3, $loggedContext['attempts']);
    }

    public function testConnectTimeoutsOnEveryAddressAnswerTimeout(): void
    {
        StubDnsPublicUrlGuard::$resolvedIps = [self::FIRST_IPV4, self::PUBLIC_IPV6];
        $scriptedGuardedHttpFetchService = new ScriptedGuardedHttpFetchService([
            new MockResponse('', ['error' => 'Connection timed out after 5000 milliseconds for "https://example.com/".']),
            new MockResponse('', ['error' => sprintf('Failed to connect to example.com port 443 after 5000 ms: Timeout was reached for "%s".', 'https://example.com/')]),
        ]);

        $guardedHttpFetchResult = $scriptedGuardedHttpFetchService->fetch('https://example.com/');

        $this->assertSame(GuardedHttpFetchResult::REASON_TIMEOUT, $guardedHttpFetchResult->refusalReason);
        $this->assertSame([self::FIRST_IPV4, self::PUBLIC_IPV6], $scriptedGuardedHttpFetchService->pinnedIps);
        $loggedContext = $scriptedGuardedHttpFetchService->contextRecordingLogger->loggedContexts[0];
        $this->assertSame(GuardedHttpConnectFailedException::ADDRESS_FAMILY_IPV6, $loggedContext['addressFamily']);
        $this->assertSame(GuardedHttpConnectFailedException::CURL_ERROR_OPERATION_TIMEDOUT, $loggedContext['curlErrorCode']);
    }

    public function testPrivateAddressesAreNeverTried(): void
    {
        StubDnsPublicUrlGuard::$resolvedIps = [self::FIRST_IPV4, '10.0.0.5', '::1'];
        $scriptedGuardedHttpFetchService = new ScriptedGuardedHttpFetchService([
            new MockResponse('never', ['http_code' => 200]),
        ]);

        $guardedHttpFetchResult = $scriptedGuardedHttpFetchService->fetch('https://example.com/');

        $this->assertSame(GuardedHttpFetchResult::REASON_BLOCKED, $guardedHttpFetchResult->refusalReason);
        $this->assertSame([], $scriptedGuardedHttpFetchService->pinnedIps);
    }

    public function testRedirectTargetIsGuardedAgainBeforeAnyAddressIsTried(): void
    {
        StubDnsPublicUrlGuard::$resolvedIps = [self::FIRST_IPV4, self::SECOND_IPV4];
        $scriptedGuardedHttpFetchService = new ScriptedGuardedHttpFetchService([
            $this->createConnectFailureResponse(self::FIRST_IPV4, 'Connection refused'),
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: http://169.254.169.254/latest/meta-data/']]),
            new MockResponse('never', ['http_code' => 200]),
        ]);

        $guardedHttpFetchResult = $scriptedGuardedHttpFetchService->fetch('https://example.com/');

        $this->assertSame(GuardedHttpFetchResult::REASON_BLOCKED, $guardedHttpFetchResult->refusalReason);
        $this->assertSame([self::FIRST_IPV4, self::SECOND_IPV4], $scriptedGuardedHttpFetchService->pinnedIps);
    }

    public function testServerErrorIsNotRetriedOnAnotherAddress(): void
    {
        StubDnsPublicUrlGuard::$resolvedIps = [self::FIRST_IPV4, self::SECOND_IPV4];
        $scriptedGuardedHttpFetchService = new ScriptedGuardedHttpFetchService([
            new MockResponse('boom', ['http_code' => 500]),
            new MockResponse('never', ['http_code' => 200]),
        ]);

        $guardedHttpFetchResult = $scriptedGuardedHttpFetchService->fetch('https://example.com/');

        $this->assertSame(GuardedHttpFetchResult::REASON_HTTP_ERROR, $guardedHttpFetchResult->refusalReason);
        $this->assertSame(500, $guardedHttpFetchResult->statusCode);
        $this->assertSame([self::FIRST_IPV4], $scriptedGuardedHttpFetchService->pinnedIps);
        $this->assertSame([], $scriptedGuardedHttpFetchService->contextRecordingLogger->loggedLines);
    }

    public function testFailureThatIsNoConnectFailureIsNotRetried(): void
    {
        StubDnsPublicUrlGuard::$resolvedIps = [self::FIRST_IPV4, self::SECOND_IPV4];
        $scriptedGuardedHttpFetchService = new ScriptedGuardedHttpFetchService([
            new MockResponse('', ['error' => 'SSL certificate problem: self-signed certificate for "https://example.com/".']),
            new MockResponse('never', ['http_code' => 200]),
        ]);

        $guardedHttpFetchResult = $scriptedGuardedHttpFetchService->fetch('https://example.com/');

        $this->assertSame(GuardedHttpFetchResult::REASON_FETCH_FAILED, $guardedHttpFetchResult->refusalReason);
        $this->assertSame([self::FIRST_IPV4], $scriptedGuardedHttpFetchService->pinnedIps);
    }

    /**
     * @param string $ip
     * @param string $reason curl's text after the colon
     * @return MockResponse a connect that fails the way curl reports error 7
     */
    protected function createConnectFailureResponse(string $ip, string $reason): MockResponse
    {
        return new MockResponse('', ['error' => sprintf('Failed to connect to example.com port 443 (%s) after 3 ms: %s for "https://example.com/".', $ip, $reason)]);
    }
}
