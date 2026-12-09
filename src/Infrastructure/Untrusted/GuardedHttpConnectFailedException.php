<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Untrusted;

use RuntimeException;
use Throwable;

/**
 * One connect attempt of {@see \DDD\Infrastructure\Services\GuardedHttpFetchService} failed before any answer came:
 * connection refused, network or host unreachable, or the connect timed out on the pinned address. The fetcher then
 * tries the next checked address of the same host; this exception never leaves the fetcher (the caller sees
 * {@see GuardedHttpFetchResult::$refusalReason}), it carries the cause into the log.
 */
class GuardedHttpConnectFailedException extends RuntimeException
{
    public const string PHASE_CONNECT = 'connect';
    public const string ADDRESS_FAMILY_IPV4 = 'IPv4';
    public const string ADDRESS_FAMILY_IPV6 = 'IPv6';

    /** curl's CURLE_COULDNT_CONNECT: refused, network or host unreachable */
    public const int CURL_ERROR_COULDNT_CONNECT = 7;

    /** curl's CURLE_OPERATION_TIMEDOUT, here: the connect timed out */
    public const int CURL_ERROR_OPERATION_TIMEDOUT = 28;

    /**
     * @param string $pinnedIp the checked address the attempt was pinned to
     * @param bool $isConnectTimeout the connect timed out (else it was refused or unreachable)
     * @param string $transportErrorMessage the HTTP client's message
     * @param Throwable|null $previous
     */
    public function __construct(
        public readonly string $pinnedIp,
        public readonly bool $isConnectTimeout,
        public readonly string $transportErrorMessage,
        ?Throwable $previous = null
    ) {
        parent::__construct(
            sprintf(
                'Connect to %s (%s) failed, curl error %d: %s',
                $pinnedIp,
                $this->getAddressFamily(),
                $this->getCurlErrorCode(),
                $transportErrorMessage
            ),
            0,
            $previous
        );
    }

    /**
     * @return string ADDRESS_FAMILY_IPV4 or ADDRESS_FAMILY_IPV6
     */
    public function getAddressFamily(): string
    {
        return static::findAddressFamilyOfIp($this->pinnedIp);
    }

    /**
     * @return int the curl error code of the failure (CURL_ERROR_*), derived from the kind of failure
     */
    public function getCurlErrorCode(): int
    {
        return $this->isConnectTimeout ? static::CURL_ERROR_OPERATION_TIMEDOUT : static::CURL_ERROR_COULDNT_CONNECT;
    }

    /**
     * @return string always PHASE_CONNECT: a failure after the connect is never this exception
     */
    public function getPhase(): string
    {
        return static::PHASE_CONNECT;
    }

    /**
     * @param string $ip
     * @return string ADDRESS_FAMILY_IPV6 for an IPv6 address, else ADDRESS_FAMILY_IPV4
     */
    public static function findAddressFamilyOfIp(string $ip): string
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? static::ADDRESS_FAMILY_IPV6 : static::ADDRESS_FAMILY_IPV4;
    }
}
