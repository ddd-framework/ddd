<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Services;

use DDD\Infrastructure\Services\GuardedHttpFetchService;
use DDD\Infrastructure\Untrusted\GuardedHttpFetchResult;
use DDD\Infrastructure\Untrusted\UntrustedContentHeaders;
use DDD\Tests\Infrastructure\Services\Fixtures\ScriptedGuardedHttpFetchService;
use DDD\Tests\Infrastructure\Services\Fixtures\StubDnsPublicUrlGuard;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The options of the guarded fetcher on scripted answers: no proxy, the charset, the total time budget, meta refresh
 * and the batch.
 */
class GuardedHttpFetchOptionsTest extends TestCase
{
    protected const string PUBLIC_IPV4 = '93.184.215.14';

    protected function setUp(): void
    {
        StubDnsPublicUrlGuard::$resolvedIps = [self::PUBLIC_IPV4];
    }

    protected function tearDown(): void
    {
        StubDnsPublicUrlGuard::$resolvedIps = [];
    }

    public function testEveryRequestRefusesAnyProxy(): void
    {
        $scriptedGuardedHttpFetchService = new ScriptedGuardedHttpFetchService([
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: /next']]),
            new MockResponse('ok', ['http_code' => 200]),
        ]);

        $this->assertTrue($scriptedGuardedHttpFetchService->fetch('https://example.com/')->isSuccessful());
        $this->assertSame(['*', '*'], $scriptedGuardedHttpFetchService->requestNoProxyValues);
    }

    public function testCredentialsOfTheCallerNeverReachAnotherOrigin(): void
    {
        $scriptedGuardedHttpFetchService = new ScriptedGuardedHttpFetchService([
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: /same-origin']]),
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: https://other.example.org/x']]),
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: https://example.com/back']]),
            new MockResponse('ok', ['http_code' => 200]),
        ]);

        $guardedHttpFetchResult = $scriptedGuardedHttpFetchService->fetch(
            'https://example.com/start',
            requestHeaders: [
                'Authorization' => 'Bearer t', 'COOKIE' => 'c=1', 'Proxy-Authorization' => 'p', 'X-Api-Key' => 's',
                'Accept-Language' => 'de', 'x-trace-id: k', 'User-Agent' => 'ua',
            ],
            // a listed credential name stays dropped; an unlisted API key needs no listing to be dropped
            crossOriginRequestHeaderNames: ['X-Trace-Id', 'authorization']
        );

        $this->assertTrue($guardedHttpFetchResult->isSuccessful());
        $observedHeaderNames = ['authorization', 'cookie', 'proxy-authorization', 'x-api-key', 'accept-language', 'x-trace-id', 'user-agent'];
        $headerNamesByRequest = array_map(
            static function (array $headerLines) use ($observedHeaderNames): array {
                $headerNames = array_values(array_intersect(
                    array_map(static fn(string $headerLine): string => explode(':', $headerLine, 2)[0], $headerLines),
                    $observedHeaderNames
                ));
                sort($headerNames);
                return $headerNames;
            },
            $scriptedGuardedHttpFetchService->requestHeaderLines
        );
        $allHeaderNames = $observedHeaderNames;
        sort($allHeaderNames);
        // the same origin keeps every header; from the first hop to another origin on only the harmless ones
        $this->assertSame([$allHeaderNames, $allHeaderNames], array_slice($headerNamesByRequest, 0, 2));
        $harmlessHeaderNames = ['accept-language', 'user-agent', 'x-trace-id'];
        $this->assertSame([$harmlessHeaderNames, $harmlessHeaderNames], array_slice($headerNamesByRequest, 2));
        $this->assertTrue(GuardedHttpFetchService::isSameOrigin('https://Example.com./a', 'https://example.com:443/b'));
        $this->assertFalse(GuardedHttpFetchService::isSameOrigin('https://example.com/', 'http://example.com/'));
        $this->assertFalse(GuardedHttpFetchService::isSameOrigin('https://example.com/', 'https://example.com:8443/'));
    }

    public function testTheCharsetOfTheContentTypeIsKept(): void
    {
        $scriptedGuardedHttpFetchService = new ScriptedGuardedHttpFetchService([
            new MockResponse('<p>Gr&uuml;&szlig;e</p>', ['http_code' => 200, 'response_headers' => ['Content-Type: Text/HTML; Charset="ISO-8859-1"']]),
            new MockResponse('plain', ['http_code' => 200, 'response_headers' => ['Content-Type: text/plain']]),
        ]);

        $guardedHttpFetchResult = $scriptedGuardedHttpFetchService->fetch('https://example.com/');
        $this->assertSame('text/html', $guardedHttpFetchResult->contentType);
        $this->assertSame('iso-8859-1', $guardedHttpFetchResult->charset);
        $this->assertNull($scriptedGuardedHttpFetchService->fetch('https://example.com/plain')->charset);
    }

    public function testCharsetParameterIsReadStrictly(): void
    {
        $this->assertSame('utf-8', UntrustedContentHeaders::findCharsetOfContentType('text/html;charset=UTF-8'));
        $this->assertSame('windows-1252', UntrustedContentHeaders::findCharsetOfContentType('text/html; foo=bar; charset = windows-1252'));
        $this->assertNull(UntrustedContentHeaders::findCharsetOfContentType('text/html'));
        $this->assertNull(UntrustedContentHeaders::findCharsetOfContentType(null));
        $this->assertNull(UntrustedContentHeaders::findCharsetOfContentType('text/html; charset=<script>'));
        $this->assertNull(UntrustedContentHeaders::findCharsetOfContentType('text/html; charset=' . str_repeat('a', 41)));
    }

    public function testNoTotalBudgetLeftAnswersTimeoutWithoutARequest(): void
    {
        $scriptedGuardedHttpFetchService = new ScriptedGuardedHttpFetchService([new MockResponse('never', ['http_code' => 200])]);

        $guardedHttpFetchResult = $scriptedGuardedHttpFetchService->fetch('https://example.com/', totalTimeoutSeconds: 0.0);

        $this->assertSame(GuardedHttpFetchResult::REASON_TIMEOUT, $guardedHttpFetchResult->refusalReason);
        $this->assertSame([], $scriptedGuardedHttpFetchService->pinnedIps);
    }

    public function testTheTotalBudgetSpansEveryHop(): void
    {
        $scriptedGuardedHttpFetchService = new ScriptedGuardedHttpFetchService([
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: /second']]),
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: /third']]),
            new MockResponse('never', ['http_code' => 200]),
        ]);
        $scriptedGuardedHttpFetchService->resolveDelaySeconds = 0.2;

        $guardedHttpFetchResult = $scriptedGuardedHttpFetchService->fetch('https://example.com/', timeoutSeconds: 10.0, totalTimeoutSeconds: 0.7);

        $this->assertSame(GuardedHttpFetchResult::REASON_TIMEOUT, $guardedHttpFetchResult->refusalReason);
        $this->assertCount(2, $scriptedGuardedHttpFetchService->pinnedIps, 'the third hop has no budget left');
        foreach ($scriptedGuardedHttpFetchService->requestTimeouts as $requestTimeout) {
            $this->assertLessThan(0.7, (float)$requestTimeout, 'a hop gets at most what is left of the total');
        }
    }

    public function testASlowResolverOverrunsTheBudgetByOneResolutionAtMost(): void
    {
        // an unresolvable name: its reason would cost a second slow resolution after the deadline
        StubDnsPublicUrlGuard::$resolvedIps = [];
        $scriptedGuardedHttpFetchService = new ScriptedGuardedHttpFetchService([]);
        $scriptedGuardedHttpFetchService->resolveDelaySeconds = 0.4;

        $startedAt = microtime(true);
        $guardedHttpFetchResult = $scriptedGuardedHttpFetchService->fetch('https://example.com/', totalTimeoutSeconds: 0.3);

        $this->assertSame(GuardedHttpFetchResult::REASON_TIMEOUT, $guardedHttpFetchResult->refusalReason);
        $this->assertSame(1, $scriptedGuardedHttpFetchService->resolveCount, 'no second resolution past the deadline');
        $this->assertLessThan(0.3 + 0.4 + 0.2, microtime(true) - $startedAt);
    }

    public function testASlowResolverInABatchStartsNoResolutionPastTheBudget(): void
    {
        $scriptedGuardedHttpFetchService = new ScriptedGuardedHttpFetchService([]);
        $scriptedGuardedHttpFetchService->resolveDelaySeconds = 0.4;

        $startedAt = microtime(true);
        $guardedHttpFetchResults = $scriptedGuardedHttpFetchService->fetchMultiple(
            ['https://example.com/1', 'https://example.org/2', 'https://example.net/3'],
            totalTimeoutSeconds: 0.3
        );

        foreach ($guardedHttpFetchResults->getElements() as $guardedHttpFetchResult) {
            $this->assertSame(GuardedHttpFetchResult::REASON_TIMEOUT, $guardedHttpFetchResult->refusalReason);
        }
        $this->assertSame(1, $scriptedGuardedHttpFetchService->resolveCount, 'only the resolution started within the budget ran');
        $this->assertLessThan(0.3 + 0.4 + 0.2, microtime(true) - $startedAt);
        $this->assertSame([], $scriptedGuardedHttpFetchService->pinnedIps);
    }

    public function testAMetaRefreshIsFollowedOnlyOnRequestAndCountsAsRedirect(): void
    {
        $refreshPage = '<html><head><meta http-equiv="Refresh" content="0; URL=\'/next?a=1\'"></head><body>moved</body></html>';
        $scriptedGuardedHttpFetchService = new ScriptedGuardedHttpFetchService([
            new MockResponse($refreshPage, ['http_code' => 200, 'response_headers' => ['Content-Type: text/html']]),
            new MockResponse($refreshPage, ['http_code' => 200, 'response_headers' => ['Content-Type: text/html']]),
            new MockResponse('final', ['http_code' => 200, 'response_headers' => ['Content-Type: text/plain; charset=utf-8']]),
        ]);

        $notFollowedResult = $scriptedGuardedHttpFetchService->fetch('https://example.com/start');
        $this->assertTrue($notFollowedResult->isSuccessful());
        $this->assertSame($refreshPage, $notFollowedResult->body);
        $this->assertSame(0, $notFollowedResult->metaRefreshCount);

        $followedResult = $scriptedGuardedHttpFetchService->fetch('https://example.com/start', followMetaRefresh: true);
        $this->assertTrue($followedResult->isSuccessful());
        $this->assertSame('final', $followedResult->body);
        $this->assertSame('https://example.com/next?a=1', $followedResult->finalUrl);
        $this->assertSame(1, $followedResult->redirectCount);
        $this->assertSame(1, $followedResult->metaRefreshCount);
        $this->assertSame('utf-8', $followedResult->charset);
    }

    public function testAMetaRefreshIsGuardedLikeARedirect(): void
    {
        $scriptedGuardedHttpFetchService = new ScriptedGuardedHttpFetchService([
            $this->createRefreshPageResponse('0;url=http://10.0.0.5/admin'),
            $this->createRefreshPageResponse('0;url=/again'),
        ]);

        $privateTargetResult = $scriptedGuardedHttpFetchService->fetch('https://example.com/', followMetaRefresh: true);
        $this->assertSame(GuardedHttpFetchResult::REASON_BLOCKED, $privateTargetResult->refusalReason);
        $this->assertSame('', $privateTargetResult->body, 'nothing of the refresh page is left in a refused result');
        $this->assertCount(1, $scriptedGuardedHttpFetchService->pinnedIps, 'the private address is never requested');

        $overLimitResult = $scriptedGuardedHttpFetchService->fetch('https://example.com/', maxRedirects: 0, followMetaRefresh: true);
        $this->assertSame(GuardedHttpFetchResult::REASON_TOO_MANY_REDIRECTS, $overLimitResult->refusalReason);
    }

    public function testMetaRefreshesThatAreNoNavigationStayThePage(): void
    {
        foreach ([
            '<meta http-equiv="refresh" content="0;url=javascript:alert(1)">',
            '<meta http-equiv="refresh" content="0;url=data:text/html,x">',
            '<meta http-equiv="refresh" content="30;url=/later">',
            '<meta http-equiv="refresh" content="60">',
            '<noscript><meta http-equiv="refresh" content="0;url=/no-js"></noscript>',
            '<meta http-equiv="refresh" content="0;url=https://example.com/">',
            '<meta name="refresh" content="0;url=/next">',
        ] as $headMarkup) {
            $scriptedGuardedHttpFetchService = new ScriptedGuardedHttpFetchService([
                new MockResponse('<html><head>' . $headMarkup . '</head><body>page</body></html>', ['http_code' => 200, 'response_headers' => ['Content-Type: text/html']]),
            ]);
            $guardedHttpFetchResult = $scriptedGuardedHttpFetchService->fetch('https://example.com/', followMetaRefresh: true);
            $this->assertTrue($guardedHttpFetchResult->isSuccessful(), $headMarkup);
            $this->assertSame(0, $guardedHttpFetchResult->metaRefreshCount, $headMarkup);
            $this->assertCount(1, $scriptedGuardedHttpFetchService->pinnedIps, $headMarkup);
        }
    }

    public function testMetaRefreshContentIsParsed(): void
    {
        $this->assertSame('/next', GuardedHttpFetchService::parseMetaRefreshTarget('0;url=/next'));
        $this->assertSame('https://example.org/a b', GuardedHttpFetchService::parseMetaRefreshTarget(' 5 ; URL = "https://example.org/a b" '));
        $this->assertSame('/x', GuardedHttpFetchService::parseMetaRefreshTarget("1.5, '/x'"));
        $this->assertNull(GuardedHttpFetchService::parseMetaRefreshTarget('0'));
        $this->assertNull(GuardedHttpFetchService::parseMetaRefreshTarget('6;url=/later'));
        $this->assertNull(GuardedHttpFetchService::parseMetaRefreshTarget("0;url=/a\nb"));
        $this->assertNull(GuardedHttpFetchService::parseMetaRefreshTarget('soon;url=/x'));
    }

    public function testRelativeRedirectsAndRefreshesResolveAsRfc3986Says(): void
    {
        $scriptedGuardedHttpFetchService = new ScriptedGuardedHttpFetchService([
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: ?page=2']]),
            $this->createRefreshPageResponse('0;url=../other/./x?b=1'),
            new MockResponse('', ['http_code' => 301, 'response_headers' => ['Location: //cdn.example.org/final']]),
            new MockResponse('final', ['http_code' => 200]),
        ]);

        $guardedHttpFetchResult = $scriptedGuardedHttpFetchService->fetch('https://example.com/docs/landing?page=1', followMetaRefresh: true);

        $this->assertTrue($guardedHttpFetchResult->isSuccessful());
        $this->assertSame('https://cdn.example.org/final', $guardedHttpFetchResult->finalUrl);
        $this->assertSame(
            ['https://example.com/docs/landing?page=1', 'https://example.com/docs/landing?page=2', 'https://example.com/other/x?b=1', 'https://cdn.example.org/final'],
            $scriptedGuardedHttpFetchService->requestedUrls
        );
    }

    public function testAQueryOnlyMetaRefreshKeepsThePath(): void
    {
        $scriptedGuardedHttpFetchService = new ScriptedGuardedHttpFetchService([
            $this->createRefreshPageResponse('0;url=?page=2'),
            new MockResponse('second page', ['http_code' => 200]),
        ]);

        $guardedHttpFetchResult = $scriptedGuardedHttpFetchService->fetch('https://example.com/landing?page=1', followMetaRefresh: true);

        $this->assertSame('https://example.com/landing?page=2', $guardedHttpFetchResult->finalUrl);
        $this->assertSame('second page', $guardedHttpFetchResult->body);
    }

    public function testAMetaRefreshTargetIsReadInThePagesCharset(): void
    {
        $refreshPage = static fn(string $charsetDeclaration): string => mb_convert_encoding(
            $charsetDeclaration . '<meta http-equiv="refresh" content="0;url=/страница?q=да"><p>Привет</p>',
            'Windows-1251',
            'UTF-8'
        );
        $answers = [
            'declared by the server' => new MockResponse($refreshPage(''), ['http_code' => 200, 'response_headers' => ['Content-Type: text/html; charset=windows-1251']]),
            'declared by the page' => new MockResponse($refreshPage('<meta charset="windows-1251">'), ['http_code' => 200, 'response_headers' => ['Content-Type: text/html']]),
        ];
        foreach ($answers as $answerName => $refreshPageResponse) {
            $scriptedGuardedHttpFetchService = new ScriptedGuardedHttpFetchService([
                $refreshPageResponse,
                new MockResponse('target', ['http_code' => 200, 'response_headers' => ['Content-Type: text/plain']]),
            ]);

            $guardedHttpFetchResult = $scriptedGuardedHttpFetchService->fetch('https://example.com/start', followMetaRefresh: true);

            $this->assertSame('target', $guardedHttpFetchResult->body, $answerName);
            $this->assertSame(
                'https://example.com/' . rawurlencode('страница') . '?q=' . rawurlencode('да'),
                $guardedHttpFetchResult->finalUrl,
                $answerName
            );
        }
    }

    public function testARefreshToAFragmentOfThePageIsNoNavigation(): void
    {
        $scriptedGuardedHttpFetchService = new ScriptedGuardedHttpFetchService([$this->createRefreshPageResponse('0;url=#top')]);

        $guardedHttpFetchResult = $scriptedGuardedHttpFetchService->fetch('https://example.com/landing', followMetaRefresh: true);

        $this->assertTrue($guardedHttpFetchResult->isSuccessful());
        $this->assertSame(0, $guardedHttpFetchResult->metaRefreshCount);
        $this->assertCount(1, $scriptedGuardedHttpFetchService->pinnedIps);
    }

    public function testABatchAnswersOneResultPerUrlInOrderWithTheSameGuards(): void
    {
        $scriptedGuardedHttpFetchService = new ScriptedGuardedHttpFetchService([
            new MockResponse(['first ', '', 'part'], ['http_code' => 200, 'response_headers' => ['Content-Type: text/plain']]),
            new MockResponse('second', ['http_code' => 200]),
            new MockResponse('second again', ['http_code' => 200]),
        ]);

        $guardedHttpFetchResults = $scriptedGuardedHttpFetchService->fetchMultiple(
            ['https://example.com/1', 'http://127.0.0.1/admin', 'https://example.com/2', 'https://example.com/2'],
            maxConcurrency: 2
        );

        $this->assertSame(4, $guardedHttpFetchResults->count());
        $resultsInOrder = $guardedHttpFetchResults->getElements();
        $this->assertSame(
            ['https://example.com/1', 'http://127.0.0.1/admin', 'https://example.com/2', 'https://example.com/2'],
            array_map(static fn(GuardedHttpFetchResult $guardedHttpFetchResult): string => $guardedHttpFetchResult->requestedUrl, $resultsInOrder)
        );
        $this->assertSame('first part', $resultsInOrder[0]->body);
        $this->assertSame(GuardedHttpFetchResult::REASON_BLOCKED, $resultsInOrder[1]->refusalReason);
        $this->assertTrue($resultsInOrder[2]->isSuccessful());
        $this->assertTrue($resultsInOrder[3]->isSuccessful());
        $this->assertNotSame($resultsInOrder[2], $resultsInOrder[3]);
        $this->assertSame(3, $guardedHttpFetchResults->getSuccessfulResults()->count());
        $this->assertSame(GuardedHttpFetchResult::REASON_BLOCKED, $guardedHttpFetchResults->findByRequestedUrl('http://127.0.0.1/admin')?->refusalReason);
        $this->assertNull($guardedHttpFetchResults->findByRequestedUrl('https://example.com/unknown'));
    }

    public function testABatchWithoutBudgetLeftAnswersTimeoutForEveryUrl(): void
    {
        $scriptedGuardedHttpFetchService = new ScriptedGuardedHttpFetchService([]);

        $guardedHttpFetchResults = $scriptedGuardedHttpFetchService->fetchMultiple(['https://example.com/1', 'https://example.com/2'], totalTimeoutSeconds: 0.0);

        foreach ($guardedHttpFetchResults->getElements() as $guardedHttpFetchResult) {
            $this->assertSame(GuardedHttpFetchResult::REASON_TIMEOUT, $guardedHttpFetchResult->refusalReason);
        }
        $this->assertSame([], $scriptedGuardedHttpFetchService->pinnedIps);
        $this->assertSame(0, $scriptedGuardedHttpFetchService->fetchMultiple([])->count());
    }

    protected function createRefreshPageResponse(string $metaRefreshContent): MockResponse
    {
        return new MockResponse(
            '<html><head><meta http-equiv="refresh" content="' . $metaRefreshContent . '"></head><body>refresh</body></html>',
            ['http_code' => 200, 'response_headers' => ['Content-Type: text/html']]
        );
    }
}
