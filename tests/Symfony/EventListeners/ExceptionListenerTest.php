<?php

declare(strict_types=1);

namespace DDD\Tests\Symfony\EventListeners;

use DDD\Infrastructure\Exceptions\BadGatewayException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Exceptions\ServiceUnavailableException;
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Symfony\EventListeners\ExceptionListener;
use DDD\Tests\Symfony\EventListeners\Fixtures\OwnServiceUnavailableException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Throwable;

/**
 * A DDD exception becomes its JSON body with its code as status; an exception that carries response headers adds them
 * (a 503 with `Retry-After`), the body stays the same. An answer of 500 or above names the issues-log line of the
 * error as `incidentId`.
 */
class ExceptionListenerTest extends TestCase
{
    public function testServiceUnavailableWithRetryAfterAnswers503WithTheHeader(): void
    {
        $response = $this->answer(new ServiceUnavailableException('Database unavailable', retryAfterSeconds: 30));

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('30', $response->headers->get('Retry-After'));
        self::assertSame('{"error":"Database unavailable"}', $response->getContent());
    }

    public function testServiceUnavailableWithoutRetryAfterSendsNoHeader(): void
    {
        $response = $this->answer(new ServiceUnavailableException('Database unavailable'));

        self::assertSame(503, $response->getStatusCode());
        self::assertFalse($response->headers->has('Retry-After'));
        self::assertSame('{"error":"Database unavailable"}', $response->getContent());
    }

    public function testTheBodyIsTheSameAsOfAnExceptionWithoutHeaders(): void
    {
        $serviceUnavailableResponse = $this->answer((new ServiceUnavailableException('upstream'))->setRetryAfterSeconds(5));
        $badGatewayResponse = $this->answer(new BadGatewayException('upstream'));

        self::assertSame($badGatewayResponse->getContent(), $serviceUnavailableResponse->getContent());
        self::assertSame(502, $badGatewayResponse->getStatusCode());
        self::assertFalse($badGatewayResponse->headers->has('Retry-After'));
    }

    public function testAPackagesOwn503ExceptionKeepsItsStatusAndBody(): void
    {
        $response = $this->answer(new OwnServiceUnavailableException('Database unavailable'));

        self::assertSame(503, $response->getStatusCode());
        self::assertFalse($response->headers->has('Retry-After'));
        self::assertSame('{"reasonCode":"DATABASE_UNAVAILABLE","error":"Database unavailable"}', $response->getContent());
    }

    public function testA5xxAnswerCarriesTheEventIdOfItsIssuesLogLineAsIncidentId(): void
    {
        $badGatewayException = new BadGatewayException('upstream failed');
        IssuesLogService::markLogged($badGatewayException);
        $this->setLoggedEventId($badGatewayException, '0f8fad5b-d9cb-469f-a165-70867728950e');

        $response = $this->answer($badGatewayException);

        self::assertSame(502, $response->getStatusCode());
        self::assertSame('{"error":"upstream failed","incidentId":"0f8fad5b-d9cb-469f-a165-70867728950e"}', $response->getContent());
    }

    public function testA5xxAnswerOfAnErrorThatWasNotLoggedHasNoIncidentId(): void
    {
        $response = $this->answer(new BadGatewayException('upstream failed'));

        self::assertSame('{"error":"upstream failed"}', $response->getContent());
    }

    public function testA4xxAnswerNeverCarriesAnIncidentId(): void
    {
        $notFoundException = new NotFoundException('missing');
        IssuesLogService::markLogged($notFoundException);
        $this->setLoggedEventId($notFoundException, '0f8fad5b-d9cb-469f-a165-70867728950e');

        self::assertSame('{"error":"missing"}', $this->answer($notFoundException)->getContent());
    }

    /** Stands for {@see IssuesLogService::logThrowable()}, which records the event id of the line it wrote */
    protected function setLoggedEventId(Throwable $throwable, string $eventId): void
    {
        $loggedThrowablesProperty = new ReflectionProperty(IssuesLogService::class, 'loggedThrowables');
        $loggedThrowables = $loggedThrowablesProperty->getValue();
        $loggedThrowables[$throwable] = $eventId;
    }

    public function testANegativeRetryAfterIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ServiceUnavailableException('Database unavailable', retryAfterSeconds: -1);
    }

    protected function answer(Throwable $throwable): Response
    {
        $exceptionEvent = new ExceptionEvent(
            $this->createMock(HttpKernelInterface::class),
            Request::create('https://www.example.test/api/client/things'),
            HttpKernelInterface::MAIN_REQUEST,
            $throwable,
        );
        (new ExceptionListener())->onKernelException($exceptionEvent);
        $response = $exceptionEvent->getResponse();
        self::assertNotNull($response);
        return $response;
    }
}
