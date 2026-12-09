<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Services;

use DDD\Infrastructure\Http\PublicUrlGuard;
use DDD\Infrastructure\Untrusted\GuardedHttpConnectFailedException;
use DDD\Infrastructure\Untrusted\GuardedHttpFetchResult;
use DDD\Infrastructure\Untrusted\UntrustedContentHeaders;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Throwable;

/**
 * Fetches a URL that came from outside (a link in a message, a URL a client registered, a page a model chose):
 * - every hop is checked by {@see PublicUrlGuard} (http/https, every resolved address public) and the connect is
 *   pinned to the checked address, so DNS rebinding cannot swap in an internal one;
 * - the checked addresses are tried IPv4 first, at most MAX_CONNECT_ATTEMPTS of them: when the connect to one fails
 *   (refused, unreachable, connect timeout) and no answer came, the next one is tried within the hop's time budget;
 *   once an address connects, nothing is retried;
 * - redirects are followed by hand, each target guarded and pinned again;
 * - a byte cap, a time cap, an optional Content-Type allow-list (checked before the body is read).
 *
 * Our own APIs with configured hosts keep using their own clients; a URL from outside goes through here.
 */
class GuardedHttpFetchService extends Service
{
    public const int DEFAULT_MAX_BYTES = 5242880;
    public const float DEFAULT_TIMEOUT_SECONDS = 10.0;
    public const int DEFAULT_MAX_REDIRECTS = 3;
    public const string DEFAULT_USER_AGENT = 'Mozilla/5.0 (compatible; DDDGuardedFetch/1.0)';

    /** Checked addresses of one hop tried at most (the first that connects is used) */
    public const int MAX_CONNECT_ATTEMPTS = 3;

    /** A further address is tried only while at least this much of the hop's time budget is left */
    public const float MIN_CONNECT_ATTEMPT_SECONDS = 0.25;

    /** Transport messages of a failed connect (curl errors 7 and 28 in the connect phase, their PHP stream twins) */
    public const string CONNECT_FAILURE_MESSAGE_PATTERN = '/failed to connect|couldn\'t connect|could not connect|connection refused|network is unreachable|no route to host|host is unreachable|connection timed out/i';

    /** Of those, the ones that are a connect timeout */
    public const string CONNECT_TIMEOUT_MESSAGE_PATTERN = '/timed out|timeout was reached/i';

    /** How long the connect of the current attempt may take (set around each {@see self::fetchHop()}; null: its timeout) */
    protected ?float $hopConnectTimeoutSeconds = null;

    /** Total time of the current attempt's request (set around each {@see self::fetchHop()}; null: its timeout) */
    protected ?float $hopMaxDurationSeconds = null;

    /**
     * GET of a URL from outside.
     *
     * @param string $url
     * @param int $maxBytes body cap; a longer body is cut and marked truncated
     * @param float $timeoutSeconds idle and total time per hop
     * @param int $maxRedirects
     * @param string[] $allowedContentTypes base types (`text/html`, `image/png`); empty = any
     * @param string[] $requestHeaders header name => value (no Host, no Cookie, no Authorization of ours)
     * @return GuardedHttpFetchResult
     */
    public function fetch(
        string $url,
        int $maxBytes = self::DEFAULT_MAX_BYTES,
        float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        int $maxRedirects = self::DEFAULT_MAX_REDIRECTS,
        array $allowedContentTypes = [],
        array $requestHeaders = []
    ): GuardedHttpFetchResult {
        $guardedHttpFetchResult = new GuardedHttpFetchResult();
        $guardedHttpFetchResult->requestedUrl = $url;
        $currentUrl = $url;
        $httpClient = $this->createHttpClient();
        for ($hop = 0; $hop <= $maxRedirects; $hop++) {
            $guardedHttpFetchResult->finalUrl = $currentUrl;
            $guardedHttpFetchResult->redirectCount = $hop;
            $connectCandidateIps = $this->findGuardedConnectCandidateIps($guardedHttpFetchResult, $currentUrl);
            if ($connectCandidateIps === null) {
                return $guardedHttpFetchResult;
            }
            $redirectTarget = $this->fetchHopTryingConnectCandidates($httpClient, $guardedHttpFetchResult, $currentUrl, $connectCandidateIps, $maxBytes, $timeoutSeconds, $allowedContentTypes, $requestHeaders);
            if ($redirectTarget === null) {
                return $guardedHttpFetchResult;
            }
            $currentUrl = $redirectTarget;
        }
        $guardedHttpFetchResult->refusalReason = GuardedHttpFetchResult::REASON_TOO_MANY_REDIRECTS;
        return $guardedHttpFetchResult;
    }

    /**
     * One hop over the checked addresses in order: each attempt pinned to one address; the next address only after a
     * connect failure (no answer received), at most MAX_CONNECT_ATTEMPTS, all within `$timeoutSeconds` for the hop.
     *
     * @param HttpClientInterface $httpClient
     * @param GuardedHttpFetchResult $guardedHttpFetchResult filled in place
     * @param string $url
     * @param string[] $connectCandidateIps checked public addresses, in the order to try
     * @param int $maxBytes
     * @param float $timeoutSeconds time budget of the hop
     * @param string[] $allowedContentTypes
     * @param string[] $requestHeaders
     * @return string|null the next hop's URL for a redirect, else null (result final)
     */
    protected function fetchHopTryingConnectCandidates(
        HttpClientInterface $httpClient,
        GuardedHttpFetchResult $guardedHttpFetchResult,
        string $url,
        array $connectCandidateIps,
        int $maxBytes,
        float $timeoutSeconds,
        array $allowedContentTypes,
        array $requestHeaders
    ): ?string {
        $hopDeadline = microtime(true) + $timeoutSeconds;
        $attemptIps = array_values(array_slice($connectCandidateIps, 0, max(1, static::MAX_CONNECT_ATTEMPTS)));
        /** @var GuardedHttpConnectFailedException[] $connectFailures */
        $connectFailures = [];
        foreach ($attemptIps as $attemptIndex => $attemptIp) {
            $remainingSeconds = $hopDeadline - microtime(true);
            if ($attemptIndex > 0 && $remainingSeconds < static::MIN_CONNECT_ATTEMPT_SECONDS) {
                break;
            }
            $remainingSeconds = max($remainingSeconds, static::MIN_CONNECT_ATTEMPT_SECONDS);
            $attemptsLeft = count($attemptIps) - $attemptIndex;
            // a dead address must leave time for the next ones: its connect gets a share of the budget
            $connectTimeoutSeconds = $attemptsLeft > 1 ? max(static::MIN_CONNECT_ATTEMPT_SECONDS, $remainingSeconds / $attemptsLeft) : $remainingSeconds;
            $this->hopConnectTimeoutSeconds = $connectTimeoutSeconds;
            $this->hopMaxDurationSeconds = $remainingSeconds;
            try {
                $redirectTarget = $this->fetchHop(
                    $httpClient,
                    $guardedHttpFetchResult,
                    $url,
                    $attemptIp,
                    $maxBytes,
                    min($timeoutSeconds, $remainingSeconds),
                    $allowedContentTypes,
                    $requestHeaders
                );
                if ($connectFailures !== []) {
                    $this->logConnectFailures($url, $connectFailures, $attemptIp);
                }
                return $redirectTarget;
            } catch (GuardedHttpConnectFailedException $guardedHttpConnectFailedException) {
                $connectFailures[] = $guardedHttpConnectFailedException;
            } finally {
                $this->hopConnectTimeoutSeconds = null;
                $this->hopMaxDurationSeconds = null;
            }
        }
        $lastConnectFailure = $connectFailures[count($connectFailures) - 1];
        $guardedHttpFetchResult->refusalReason = $lastConnectFailure->isConnectTimeout
            ? GuardedHttpFetchResult::REASON_TIMEOUT
            : GuardedHttpFetchResult::REASON_FETCH_FAILED;
        $this->logConnectFailures($url, $connectFailures, null);
        return null;
    }

    /**
     * One hop: request pinned to the checked address, redirects off. The connect timeout and the total time of the
     * attempt come from {@see self::$hopConnectTimeoutSeconds} and {@see self::$hopMaxDurationSeconds} (null:
     * `$timeoutSeconds`), so the signature is the one of 3.64.0 and an override of it keeps working.
     *
     * @param HttpClientInterface $httpClient
     * @param GuardedHttpFetchResult $guardedHttpFetchResult filled in place
     * @param string $url
     * @param string $publicIp
     * @param int $maxBytes
     * @param float $timeoutSeconds
     * @param string[] $allowedContentTypes
     * @param string[] $requestHeaders
     * @return string|null the next hop's URL for a redirect, else null (result final)
     * @throws GuardedHttpConnectFailedException the connect failed before any answer came (the caller may try the
     *                                           next checked address)
     */
    protected function fetchHop(
        HttpClientInterface $httpClient,
        GuardedHttpFetchResult $guardedHttpFetchResult,
        string $url,
        string $publicIp,
        int $maxBytes,
        float $timeoutSeconds,
        array $allowedContentTypes,
        array $requestHeaders
    ): ?string {
        $connectTimeoutSeconds = $this->hopConnectTimeoutSeconds;
        $maxDurationSeconds = $this->hopMaxDurationSeconds;
        $headers = array_merge(['User-Agent' => static::DEFAULT_USER_AGENT], $requestHeaders);
        try {
            $response = $httpClient->request('GET', $url, [
                'max_redirects' => 0,
                'resolve' => [(string)parse_url($url, PHP_URL_HOST) => $publicIp],
                'timeout' => $timeoutSeconds,
                'max_duration' => $maxDurationSeconds ?? $timeoutSeconds,
                'headers' => $headers,
            ]);
            $this->waitForResponseHeaders($httpClient, $response, $url, $publicIp, $timeoutSeconds, $connectTimeoutSeconds ?? $timeoutSeconds);
            $statusCode = $response->getStatusCode();
            $guardedHttpFetchResult->statusCode = $statusCode;
            $responseHeaders = $response->getHeaders(false);
            if ($statusCode >= 300 && $statusCode < 400) {
                $response->cancel();
                return $this->resolveRedirectTarget($guardedHttpFetchResult, $url, (string)($responseHeaders['location'][0] ?? ''));
            }
            $guardedHttpFetchResult->contentType = UntrustedContentHeaders::normalizeContentType((string)($responseHeaders['content-type'][0] ?? ''));
            if ($statusCode < 200 || $statusCode >= 300) {
                $response->cancel();
                $guardedHttpFetchResult->refusalReason = GuardedHttpFetchResult::REASON_HTTP_ERROR;
                return null;
            }
            if ($allowedContentTypes !== [] && !in_array($guardedHttpFetchResult->contentType, $allowedContentTypes, true)) {
                $response->cancel();
                $guardedHttpFetchResult->refusalReason = GuardedHttpFetchResult::REASON_UNSUPPORTED_TYPE;
                return null;
            }
            $this->readBody($httpClient, $response, $guardedHttpFetchResult, $maxBytes);
        } catch (TimeoutExceptionInterface) {
            $guardedHttpFetchResult->refusalReason = GuardedHttpFetchResult::REASON_TIMEOUT;
        } catch (TransportExceptionInterface $transportException) {
            $guardedHttpFetchResult->refusalReason = preg_match('/time(d)? ?out|duration/i', $transportException->getMessage()) === 1
                ? GuardedHttpFetchResult::REASON_TIMEOUT
                : GuardedHttpFetchResult::REASON_FETCH_FAILED;
        }
        return null;
    }

    /**
     * Waits until the answer's headers arrived. A failure before that which is a failed connect (refused, unreachable,
     * or not connected within `$connectTimeoutSeconds`) becomes a {@see GuardedHttpConnectFailedException}; every
     * other failure, and any failure once the connection stands, is rethrown as it is.
     *
     * @param HttpClientInterface $httpClient
     * @param ResponseInterface $response
     * @param string $url
     * @param string $publicIp the pinned address
     * @param float $timeoutSeconds how long to wait for the headers in all
     * @param float $connectTimeoutSeconds how long the connect may take
     * @return void
     * @throws GuardedHttpConnectFailedException
     * @throws TransportExceptionInterface
     */
    protected function waitForResponseHeaders(
        HttpClientInterface $httpClient,
        ResponseInterface $response,
        string $url,
        string $publicIp,
        float $timeoutSeconds,
        float $connectTimeoutSeconds
    ): void {
        $waitStartedAt = microtime(true);
        while (true) {
            $waitedSeconds = microtime(true) - $waitStartedAt;
            $isConnected = $this->findWhetherResponseIsConnected($response);
            $waitLimitSeconds = $isConnected === false ? min($connectTimeoutSeconds, $timeoutSeconds) : $timeoutSeconds;
            if ($waitedSeconds >= $waitLimitSeconds) {
                $response->cancel();
                if ($isConnected === false) {
                    throw new GuardedHttpConnectFailedException($publicIp, true, sprintf('Connection timed out after %d milliseconds', (int)round($waitedSeconds * 1000)));
                }
                throw new TimeoutException(sprintf('Idle timeout reached for "%s".', $url));
            }
            try {
                foreach ($httpClient->stream($response, max(0.01, $waitLimitSeconds - $waitedSeconds)) as $chunk) {
                    if ($chunk->isTimeout()) {
                        continue 2;
                    }
                    $chunk->isFirst();
                    return;
                }
                return;
            } catch (TimeoutExceptionInterface $timeoutException) {
                throw $timeoutException;
            } catch (TransportExceptionInterface $transportException) {
                $transportErrorMessage = $transportException->getMessage();
                if ($isConnected !== true && preg_match(static::CONNECT_FAILURE_MESSAGE_PATTERN, $transportErrorMessage) === 1) {
                    throw new GuardedHttpConnectFailedException(
                        $publicIp,
                        preg_match(static::CONNECT_TIMEOUT_MESSAGE_PATTERN, $transportErrorMessage) === 1,
                        $transportErrorMessage,
                        $transportException
                    );
                }
                throw $transportException;
            }
        }
    }

    /**
     * Whether the request's connection stands: true once the TCP connect completed or the request was sent (a reused
     * connection), false while it is still connecting, null when the HTTP client does not tell (then no connect
     * timeout of its own applies).
     *
     * @param ResponseInterface $response
     * @return bool|null
     */
    protected function findWhetherResponseIsConnected(ResponseInterface $response): ?bool
    {
        $connectTime = $response->getInfo('connect_time');
        $requestSize = $response->getInfo('request_size');
        if (!is_int($connectTime) && !is_float($connectTime)) {
            return null;
        }
        return $connectTime > 0 || (is_int($requestSize) && $requestSize > 0);
    }

    /**
     * Logs the failed connects of one hop: a warning when no address connected, info when a later one did.
     *
     * @param string $url
     * @param GuardedHttpConnectFailedException[] $connectFailures
     * @param string|null $connectedIp the address that connected in the end, null when none did
     * @return void
     */
    protected function logConnectFailures(string $url, array $connectFailures, ?string $connectedIp): void
    {
        $lastConnectFailure = $connectFailures[count($connectFailures) - 1];
        $attemptDescriptions = [];
        foreach ($connectFailures as $connectFailure) {
            $attemptDescriptions[] = static::redactUrlsInLogText($connectFailure->getMessage());
        }
        $context = [
            'url' => static::redactUrlForLog($url),
            'phase' => $lastConnectFailure->getPhase(),
            'addressFamily' => $lastConnectFailure->getAddressFamily(),
            'curlErrorCode' => $lastConnectFailure->getCurlErrorCode(),
            'attempts' => $attemptDescriptions,
        ];
        $logger = $this->getFetchLogger();
        if ($connectedIp !== null) {
            $context['connectedIp'] = $connectedIp;
            $context['connectedAddressFamily'] = GuardedHttpConnectFailedException::findAddressFamilyOfIp($connectedIp);
            $logger?->info('Guarded fetch connected after failed connects to other checked addresses', $context);
            return;
        }
        $logger?->warning('Guarded fetch could not connect to any checked address', $context);
    }

    /**
     * A URL as the log may show it: scheme, host, port and path; user info, query and fragment (signed links, tokens)
     * are dropped.
     *
     * @param string $url
     * @return string
     */
    public static function redactUrlForLog(string $url): string
    {
        $urlParts = parse_url($url);
        if ($urlParts === false || !isset($urlParts['host'])) {
            return '[URL]';
        }
        $host = str_contains($urlParts['host'], ':') && !str_starts_with($urlParts['host'], '[') ? '[' . $urlParts['host'] . ']' : $urlParts['host'];
        return ($urlParts['scheme'] ?? 'http') . '://' . $host . (isset($urlParts['port']) ? ':' . $urlParts['port'] : '')
            . ($urlParts['path'] ?? '') . (isset($urlParts['query']) || isset($urlParts['fragment']) ? '?[REDACTED]' : '');
    }

    /**
     * A transport message as the log may show it: every http(s) URL in it through {@see self::redactUrlForLog()}
     * (curl's messages end with the request URL).
     *
     * @param string $text
     * @return string
     */
    public static function redactUrlsInLogText(string $text): string
    {
        return (string)preg_replace_callback(
            '#https?://[^\s"\'<>]+#i',
            static fn(array $matches): string => static::redactUrlForLog($matches[0]),
            $text
        );
    }

    /**
     * @return LoggerInterface|null the application logger; null without a container, e.g. in a unit test
     */
    protected function getFetchLogger(): ?LoggerInterface
    {
        try {
            return DDDService::instance()->getLogger();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Reads the body up to the cap.
     *
     * @param HttpClientInterface $httpClient
     * @param ResponseInterface $response
     * @param GuardedHttpFetchResult $guardedHttpFetchResult
     * @param int $maxBytes
     * @return void
     * @throws TransportExceptionInterface
     */
    protected function readBody(HttpClientInterface $httpClient, ResponseInterface $response, GuardedHttpFetchResult $guardedHttpFetchResult, int $maxBytes): void
    {
        $body = '';
        foreach ($httpClient->stream($response) as $chunk) {
            if ($chunk->isTimeout()) {
                throw new TimeoutException('Idle timeout reached while reading the body.');
            }
            $body .= $chunk->getContent();
            if (strlen($body) > $maxBytes) {
                $body = substr($body, 0, $maxBytes);
                $guardedHttpFetchResult->isTruncated = true;
                $response->cancel();
                break;
            }
        }
        $guardedHttpFetchResult->body = $body;
    }

    /**
     * @param GuardedHttpFetchResult $guardedHttpFetchResult
     * @param string $baseUrl
     * @param string $location
     * @return string|null absolute http(s) target, null (with the reason set) when none
     */
    protected function resolveRedirectTarget(GuardedHttpFetchResult $guardedHttpFetchResult, string $baseUrl, string $location): ?string
    {
        $location = trim($location);
        if ($location === '') {
            $guardedHttpFetchResult->refusalReason = GuardedHttpFetchResult::REASON_FETCH_FAILED;
            return null;
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location) === 1) {
            return $location;
        }
        $baseParts = parse_url($baseUrl);
        $origin = ($baseParts['scheme'] ?? 'https') . '://' . ($baseParts['host'] ?? '') . (isset($baseParts['port']) ? ':' . $baseParts['port'] : '');
        if (str_starts_with($location, '//')) {
            return ($baseParts['scheme'] ?? 'https') . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $basePath = $baseParts['path'] ?? '/';
        $baseDirectory = substr($basePath, 0, (int)strrpos($basePath, '/') + 1);
        return $origin . ($baseDirectory !== '' ? $baseDirectory : '/') . $location;
    }

    /**
     * The guard of one hop: the first checked public address to connect to, or null with the reason set.
     *
     * @param GuardedHttpFetchResult $guardedHttpFetchResult
     * @param string $url
     * @return string|null
     */
    protected function findGuardedPublicIp(GuardedHttpFetchResult $guardedHttpFetchResult, string $url): ?string
    {
        return $this->findGuardedConnectCandidateIps($guardedHttpFetchResult, $url)[0] ?? null;
    }

    /**
     * The guard of one hop: every checked public address in the order to try (IPv4 first, resolver order within a
     * family), or null with the reason set. Only addresses that passed the guard are ever returned.
     *
     * @param GuardedHttpFetchResult $guardedHttpFetchResult
     * @param string $url
     * @return string[]|null non-empty
     */
    protected function findGuardedConnectCandidateIps(GuardedHttpFetchResult $guardedHttpFetchResult, string $url): ?array
    {
        $scheme = strtolower((string)(parse_url($url, PHP_URL_SCHEME) ?? ''));
        if (filter_var($url, FILTER_VALIDATE_URL) === false || !in_array($scheme, ['http', 'https'], true)) {
            $guardedHttpFetchResult->refusalReason = GuardedHttpFetchResult::REASON_BLOCKED;
            return null;
        }
        $publicIps = $this->resolvePublicIps($url);
        if ($publicIps === null) {
            $guardedHttpFetchResult->refusalReason = $this->classifyHost($url) === PublicUrlGuard::HOST_UNRESOLVABLE
                ? GuardedHttpFetchResult::REASON_UNRESOLVABLE
                : GuardedHttpFetchResult::REASON_BLOCKED;
            return null;
        }
        $connectCandidateIps = static::orderConnectCandidateIps($publicIps);
        if ($connectCandidateIps === []) {
            $guardedHttpFetchResult->refusalReason = GuardedHttpFetchResult::REASON_BLOCKED;
            return null;
        }
        return $connectCandidateIps;
    }

    /**
     * Orders checked addresses for the connect: IPv4 before IPv6, stable within a family, duplicates dropped.
     *
     * @param string[] $publicIps
     * @return string[]
     */
    public static function orderConnectCandidateIps(array $publicIps): array
    {
        $ipv4Addresses = [];
        $ipv6Addresses = [];
        foreach (array_values(array_unique($publicIps)) as $publicIp) {
            if (filter_var($publicIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $ipv4Addresses[] = $publicIp;
            } elseif (filter_var($publicIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                $ipv6Addresses[] = $publicIp;
            }
        }
        return array_merge($ipv4Addresses, $ipv6Addresses);
    }

    /**
     * Seam for tests.
     * @param string $url
     * @return string[]|null
     */
    protected function resolvePublicIps(string $url): ?array
    {
        return PublicUrlGuard::resolvePublicIps($url);
    }

    /**
     * Seam for tests.
     * @param string $url
     * @return string
     */
    protected function classifyHost(string $url): string
    {
        return PublicUrlGuard::classifyHost($url);
    }

    /**
     * Seam for tests (a MockHttpClient).
     * @return HttpClientInterface
     */
    protected function createHttpClient(): HttpClientInterface
    {
        return HttpClient::create();
    }
}
