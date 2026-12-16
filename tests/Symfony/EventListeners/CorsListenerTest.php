<?php

declare(strict_types=1);

namespace DDD\Tests\Symfony\EventListeners;

use DDD\Infrastructure\Libs\Config;
use DDD\Symfony\EventListeners\CorsListener;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * CORS: an allowlisted origin is reflected with credentials, any other origin gets no CORS header (preflight
 * included); without an allowlist every origin is reflected and the process warns once; `null` and `file://` are never
 * reflected; a cross-origin browser client reads `Retry-After` besides the download headers.
 */
class CorsListenerTest extends TestCase
{
    protected const string API_URL = 'https://api.example.test/api/client/things';

    protected function setUp(): void
    {
        CorsListener::resetLegacyReflectionWarningForTest();
        Config::overrideSettingForTest(CorsListener::SETTING_ALLOWED_ORIGINS, [
            'https://app.example.test',
            'http://localhost:5173/',
            'https://*.tenants.example.test',
        ]);
        Config::overrideSettingForTest(CorsListener::SETTING_ALLOW_CREDENTIALS, true);
    }

    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
        CorsListener::resetLegacyReflectionWarningForTest();
    }

    protected function buildResponseEventForOrigin(?string $origin, ?Response $response = null): ResponseEvent
    {
        return new ResponseEvent(
            $this->createMock(HttpKernelInterface::class),
            Request::create(self::API_URL, server: $origin === null ? [] : ['HTTP_ORIGIN' => $origin]),
            HttpKernelInterface::MAIN_REQUEST,
            $response ?? new Response('{}')
        );
    }

    protected function buildPreflightEventForOrigin(?string $origin): RequestEvent
    {
        $server = ['HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,content-type'];
        if ($origin !== null) {
            $server['HTTP_ORIGIN'] = $origin;
        }
        return new RequestEvent(
            $this->createMock(HttpKernelInterface::class),
            Request::create(self::API_URL, 'OPTIONS', server: $server),
            HttpKernelInterface::MAIN_REQUEST
        );
    }

    protected function answerResponseForOrigin(?string $origin, ?CorsListener $corsListener = null): Response
    {
        $responseEvent = $this->buildResponseEventForOrigin($origin);
        ($corsListener ?? new CorsListener())->onKernelResponse($responseEvent);
        return $responseEvent->getResponse();
    }

    public function testAnAllowlistedOriginIsReflectedWithCredentials(): void
    {
        $response = $this->answerResponseForOrigin('https://app.example.test');

        $this->assertSame('https://app.example.test', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('true', $response->headers->get('Access-Control-Allow-Credentials'));
        $this->assertContains('Origin', $response->getVary());
    }

    public function testAnEntryWithATrailingSlashAndAPortMatches(): void
    {
        $response = $this->answerResponseForOrigin('http://localhost:5173');

        $this->assertSame('http://localhost:5173', $response->headers->get('Access-Control-Allow-Origin'));
    }

    public function testAnOriginNotOnTheAllowlistGetsNoCorsHeader(): void
    {
        $response = $this->answerResponseForOrigin('https://attacker.example.org');

        $this->assertFalse($response->headers->has('Access-Control-Allow-Origin'));
        $this->assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
        $this->assertFalse($response->headers->has('Access-Control-Allow-Headers'));
        $this->assertContains('Origin', $response->getVary());
    }

    public function testACorsHeaderSetEarlierIsRemovedForARefusedOrigin(): void
    {
        $responseEvent = $this->buildResponseEventForOrigin(
            'https://attacker.example.org',
            new Response('{}', 200, ['Access-Control-Allow-Origin' => 'https://attacker.example.org'])
        );
        (new CorsListener())->onKernelResponse($responseEvent);

        $this->assertFalse($responseEvent->getResponse()->headers->has('Access-Control-Allow-Origin'));
    }

    public function testAWildcardEntryMatchesSubdomainsOnly(): void
    {
        $allowedOrigins = (new CorsListener())->getAllowedOrigins();

        $this->assertTrue(CorsListener::isOriginAllowed('https://a.tenants.example.test', $allowedOrigins));
        $this->assertTrue(CorsListener::isOriginAllowed('https://a.b.tenants.example.test', $allowedOrigins));
        $this->assertFalse(CorsListener::isOriginAllowed('https://tenants.example.test', $allowedOrigins));
        $this->assertFalse(CorsListener::isOriginAllowed('http://a.tenants.example.test', $allowedOrigins));
        $this->assertFalse(CorsListener::isOriginAllowed('https://a.tenants.example.test:8443', $allowedOrigins));
        $this->assertFalse(CorsListener::isOriginAllowed('https://eviltenants.example.test', $allowedOrigins));
        $this->assertFalse(CorsListener::isOriginAllowed('https://a.tenants.example.test.attacker.org', $allowedOrigins));
        $this->assertFalse(CorsListener::isOriginAllowed('https://a/b.tenants.example.test', $allowedOrigins));

        $response = $this->answerResponseForOrigin('https://Shop.Tenants.Example.Test');
        $this->assertSame('https://Shop.Tenants.Example.Test', $response->headers->get('Access-Control-Allow-Origin'));
    }

    public function testThePreflightOfAnAllowlistedOriginIsAnswered(): void
    {
        $requestEvent = $this->buildPreflightEventForOrigin('https://app.example.test');
        (new CorsListener())->onKernelRequest($requestEvent);

        $response = $requestEvent->getResponse();
        $this->assertNotNull($response);
        $this->assertSame('https://app.example.test', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('true', $response->headers->get('Access-Control-Allow-Credentials'));
        $this->assertSame('authorization,content-type', $response->headers->get('Access-Control-Allow-Headers'));
        $this->assertSame(CorsListener::ALLOWED_METHODS, $response->headers->get('Access-Control-Allow-Methods'));
        $this->assertContains('Origin', $response->getVary());

        // the response event runs over the preflight answer too: Origin stays listed once
        $responseEvent = new ResponseEvent($this->createMock(HttpKernelInterface::class), $requestEvent->getRequest(), HttpKernelInterface::MAIN_REQUEST, $response);
        (new CorsListener())->onKernelResponse($responseEvent);
        $this->assertSame(['Origin'], $responseEvent->getResponse()->getVary());
    }

    public function testThePreflightOfAnotherOriginGetsNoCorsHeader(): void
    {
        $requestEvent = $this->buildPreflightEventForOrigin('https://attacker.example.org');
        (new CorsListener())->onKernelRequest($requestEvent);

        $response = $requestEvent->getResponse();
        $this->assertNotNull($response);
        foreach (CorsListener::CORS_RESPONSE_HEADER_NAMES as $corsResponseHeaderName) {
            $this->assertFalse($response->headers->has($corsResponseHeaderName), $corsResponseHeaderName);
        }
        $this->assertContains('Origin', $response->getVary());
    }

    public function testCredentialsCanBeSwitchedOff(): void
    {
        Config::overrideSettingForTest(CorsListener::SETTING_ALLOW_CREDENTIALS, false);

        $response = $this->answerResponseForOrigin('https://app.example.test');

        $this->assertSame('https://app.example.test', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
    }

    public function testTheNullAndFileOriginsAreRefusedWithAnAllowlist(): void
    {
        Config::overrideSettingForTest(CorsListener::SETTING_ALLOWED_ORIGINS, ['null', 'file://', 'https://app.example.test']);

        $this->assertFalse($this->answerResponseForOrigin('null')->headers->has('Access-Control-Allow-Origin'));
        $this->assertFalse($this->answerResponseForOrigin('file://')->headers->has('Access-Control-Allow-Origin'));
    }

    public function testWithoutAnAllowlistEveryOriginIsReflectedAndTheProcessWarnsOnce(): void
    {
        Config::overrideSettingForTest(CorsListener::SETTING_ALLOWED_ORIGINS, []);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(CorsListener::LEGACY_REFLECTION_WARNING);
        $corsListener = new CorsListener($logger);

        $firstResponse = $this->answerResponseForOrigin('https://any.example.org', $corsListener);
        $secondResponse = $this->answerResponseForOrigin('https://other.example.org', $corsListener);

        $this->assertSame('https://any.example.org', $firstResponse->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('true', $firstResponse->headers->get('Access-Control-Allow-Credentials'));
        $this->assertSame('https://other.example.org', $secondResponse->headers->get('Access-Control-Allow-Origin'));
        $this->assertContains('Origin', $secondResponse->getVary());
        $this->assertTrue(CorsListener::REFLECT_EVERY_ORIGIN_WHEN_ALLOWLIST_UNSET);
    }

    public function testWithoutAnAllowlistTheNullAndFileOriginsAreRefused(): void
    {
        Config::overrideSettingForTest(CorsListener::SETTING_ALLOWED_ORIGINS, []);
        $corsListener = new CorsListener($this->createMock(LoggerInterface::class));

        $this->assertFalse($this->answerResponseForOrigin('null', $corsListener)->headers->has('Access-Control-Allow-Origin'));
        $this->assertFalse($this->answerResponseForOrigin('NULL', $corsListener)->headers->has('Access-Control-Allow-Credentials'));
        $this->assertFalse($this->answerResponseForOrigin('file:///home/user/page.html', $corsListener)->headers->has('Access-Control-Allow-Origin'));
    }

    public function testTheResponseExposesRetryAfter(): void
    {
        $responseEvent = $this->buildResponseEventForOrigin('https://app.example.test', new Response('', 503, ['Retry-After' => '30']));
        (new CorsListener())->onKernelResponse($responseEvent);

        $exposedHeaderNames = explode(',', (string)$responseEvent->getResponse()->headers->get('Access-Control-Expose-Headers'));
        $this->assertContains('Retry-After', $exposedHeaderNames);
        $this->assertContains('Content-Disposition', $exposedHeaderNames);
    }

    public function testThePreflightExposesRetryAfter(): void
    {
        $requestEvent = $this->buildPreflightEventForOrigin('https://app.example.test');
        (new CorsListener())->onKernelRequest($requestEvent);

        $this->assertStringContainsString('Retry-After', (string)$requestEvent->getResponse()?->headers->get('Access-Control-Expose-Headers'));
    }

    public function testAWildcardSetByTheRouteIsKeptForEveryOriginWithoutCredentials(): void
    {
        foreach (['null', 'https://attacker.example.org', 'https://app.example.test'] as $origin) {
            $responseEvent = $this->buildResponseEventForOrigin(
                $origin,
                new Response('font', 200, ['Access-Control-Allow-Origin' => CorsListener::WILDCARD_ORIGIN, 'Access-Control-Allow-Credentials' => 'true'])
            );
            (new CorsListener())->onKernelResponse($responseEvent);
            $response = $responseEvent->getResponse();

            $this->assertSame('*', $response->headers->get('Access-Control-Allow-Origin'), $origin);
            $this->assertFalse($response->headers->has('Access-Control-Allow-Credentials'), $origin);
            $this->assertContains('Origin', $response->getVary(), $origin);
        }
    }

    public function testAWildcardSetByTheRouteIsKeptWithoutAnAllowlist(): void
    {
        Config::overrideSettingForTest(CorsListener::SETTING_ALLOWED_ORIGINS, []);
        $responseEvent = $this->buildResponseEventForOrigin(
            'null',
            new Response('font', 200, ['Access-Control-Allow-Origin' => CorsListener::WILDCARD_ORIGIN])
        );
        (new CorsListener())->onKernelResponse($responseEvent);

        $this->assertSame('*', $responseEvent->getResponse()->headers->get('Access-Control-Allow-Origin'));
        $this->assertFalse($responseEvent->getResponse()->headers->has('Access-Control-Allow-Credentials'));
    }
}
