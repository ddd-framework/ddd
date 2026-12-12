<?php

declare(strict_types=1);

namespace DDD\Tests\Symfony\EventListeners;

use DDD\Symfony\EventListeners\CorsListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * A cross-origin browser client reads `Retry-After` (a 429 or 503) besides the download headers.
 */
class CorsListenerTest extends TestCase
{
    public function testTheResponseExposesRetryAfter(): void
    {
        $responseEvent = new ResponseEvent(
            $this->createMock(HttpKernelInterface::class),
            Request::create('https://api.example.test/api/client/things', server: ['HTTP_ORIGIN' => 'https://app.example.test']),
            HttpKernelInterface::MAIN_REQUEST,
            new Response('', 503, ['Retry-After' => '30'])
        );
        (new CorsListener())->onKernelResponse($responseEvent);

        $exposedHeaderNames = explode(',', (string)$responseEvent->getResponse()->headers->get('Access-Control-Expose-Headers'));
        $this->assertContains('Retry-After', $exposedHeaderNames);
        $this->assertContains('Content-Disposition', $exposedHeaderNames);
    }

    public function testThePreflightExposesRetryAfter(): void
    {
        $requestEvent = new RequestEvent(
            $this->createMock(HttpKernelInterface::class),
            Request::create('https://api.example.test/api/client/things', 'OPTIONS'),
            HttpKernelInterface::MAIN_REQUEST
        );
        (new CorsListener())->onKernelRequest($requestEvent);

        $this->assertStringContainsString('Retry-After', (string)$requestEvent->getResponse()?->headers->get('Access-Control-Expose-Headers'));
    }
}
