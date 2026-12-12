<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Exceptions;

use Symfony\Component\HttpFoundation\Response;
use InvalidArgumentException;
use Throwable;

/**
 * Service unavailable: this service cannot answer right now (its database is unreachable, it is overloaded or in
 * maintenance); the request itself was valid and may succeed later. With a retry-after the response carries
 * `Retry-After: <seconds>`.
 */
class ServiceUnavailableException extends Exception implements ExceptionWithResponseHeadersInterface
{
    public const string HEADER_RETRY_AFTER = 'Retry-After';

    protected static int $defaultCode = Response::HTTP_SERVICE_UNAVAILABLE;

    /** @var int|null Seconds after which the client may retry; null = no `Retry-After` header. Not part of the body. */
    protected ?int $retryAfterSeconds = null;

    public function __construct(
        string $message,
        ?ExceptionDetails &$exceptionDetails = null,
        ?Throwable $previous = null,
        ?int $retryAfterSeconds = null
    ) {
        parent::__construct($message, $exceptionDetails, $previous);
        $this->setRetryAfterSeconds($retryAfterSeconds);
    }

    /**
     * @param int|null $retryAfterSeconds seconds (0 or more) after which the client may retry; null removes the header
     * @throws InvalidArgumentException a negative number of seconds
     */
    public function setRetryAfterSeconds(?int $retryAfterSeconds): static
    {
        if ($retryAfterSeconds !== null && $retryAfterSeconds < 0) {
            throw new InvalidArgumentException('Retry-After seconds must not be negative, got ' . $retryAfterSeconds);
        }
        $this->retryAfterSeconds = $retryAfterSeconds;
        return $this;
    }

    public function getRetryAfterSeconds(): ?int
    {
        return $this->retryAfterSeconds;
    }

    /**
     * @return string[] `Retry-After` when a retry-after is set
     */
    public function getResponseHeaders(): array
    {
        if ($this->retryAfterSeconds === null) {
            return [];
        }
        return [self::HEADER_RETRY_AFTER => (string)$this->retryAfterSeconds];
    }
}
