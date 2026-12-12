<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Services;

use DDD\Infrastructure\Http\PublicUrlGuard;
use DDD\Infrastructure\Http\UrlReferenceResolver;
use DDD\Infrastructure\Untrusted\GuardedHttpConnectFailedException;
use DDD\Infrastructure\Untrusted\GuardedHttpFetchResult;
use DDD\Infrastructure\Untrusted\GuardedHttpFetchResults;
use DDD\Infrastructure\Untrusted\HtmlMarkdownConverter;
use DDD\Infrastructure\Untrusted\SafeXml;
use DDD\Infrastructure\Untrusted\UntrustedContentException;
use DDD\Infrastructure\Untrusted\UntrustedContentHeaders;
use DOMElement;
use DOMXPath;
use Fiber;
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
 * - redirects are followed by hand, each target guarded and pinned again; an HTML meta refresh only on request, as a
 *   redirect (guarded, pinned, counted against the redirect limit);
 * - never through a proxy of the environment (`HTTP_PROXY`, `HTTPS_PROXY`, `ALL_PROXY`): a proxy would connect by name
 *   and bypass the pinned address;
 * - a byte cap, a time cap per hop and optionally for the whole fetch, an optional Content-Type allow-list (checked
 *   before the body is read);
 * - several URLs at once with {@see self::fetchMultiple()} (same guards, bounded concurrency);
 * - one HTTP client per pinned attempt: a connection, DNS override or pool of one address is never reused for another;
 * - from the first redirect or meta refresh to another origin on, only harmless headers of the caller are sent
 *   (`Accept`, `Accept-Language`, `Accept-Encoding`, `User-Agent` and the names the caller lists): a credential under
 *   any name (`Authorization`, `Cookie`, an `X-Api-Key`) never reaches another origin.
 *
 * Our own APIs with configured hosts keep using their own clients; a URL from outside goes through here.
 */
class GuardedHttpFetchService extends Service
{
    public const int DEFAULT_MAX_BYTES = 5242880;
    public const float DEFAULT_TIMEOUT_SECONDS = 10.0;
    public const int DEFAULT_MAX_REDIRECTS = 3;
    public const string DEFAULT_USER_AGENT = 'Mozilla/5.0 (compatible; DDDGuardedFetch/1.0)';

    /** Requests of {@see self::fetchMultiple()} in flight at once by default */
    public const int DEFAULT_MAX_CONCURRENCY = 4;

    /** Upper bound of the concurrency of {@see self::fetchMultiple()} */
    public const int MAX_CONCURRENCY = 16;

    /** How long one fetch of a batch waits for its own answer before it lets the others of the batch go on */
    public const float BATCH_STREAM_SLICE_SECONDS = 0.05;

    /** `no_proxy` of every request: no host is reached through a proxy, whatever the environment says */
    public const string NO_PROXY_FOR_ANY_HOST = '*';

    /** A meta refresh is followed only when its delay is at most this many seconds */
    public const int META_REFRESH_MAX_DELAY_SECONDS = 5;

    /** Bytes of an HTML body searched for a meta refresh (it belongs into the head) */
    public const int META_REFRESH_SCAN_BYTES = 65536;

    /** Content types whose body may carry a meta refresh */
    public const array META_REFRESH_CONTENT_TYPES = ['text/html', 'application/xhtml+xml'];

    /** Key of a request's `user_data` that carries its idle timeout (read by {@see self::readBody()}) */
    public const string USER_DATA_IDLE_TIMEOUT_SECONDS = 'guardedFetchIdleTimeoutSeconds';

    /**
     * @var string[] Request headers (lower case) still sent from the first redirect or meta refresh to another origin
     *               (scheme, host, port) on; every other header of the caller is dropped there, besides the harmless
     *               names the caller lists in `$crossOriginRequestHeaderNames`
     */
    public const array CROSS_ORIGIN_KEPT_REQUEST_HEADERS = ['accept', 'accept-language', 'accept-encoding', 'user-agent'];

    /**
     * @var string[] Request headers (lower case) never sent to another origin, even when the caller lists them in
     *               `$crossOriginRequestHeaderNames`
     */
    public const array CROSS_ORIGIN_NEVER_KEPT_REQUEST_HEADERS = ['authorization', 'cookie', 'proxy-authorization'];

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
     * Deadline of the fetch whose hop is being guarded (set around {@see self::findGuardedConnectCandidateIps()},
     * which runs without suspending; null: none): a refused name is not resolved a second time for its reason once
     * the deadline passed.
     */
    protected ?float $guardDeadlineAt = null;

    /** @var bool[] The fibers of a running {@see self::fetchMultiple()}, by object id: only they are suspended */
    protected array $batchFetchFiberIds = [];

    /**
     * GET of a URL from outside.
     *
     * @param string $url
     * @param int $maxBytes body cap; a longer body is cut and marked truncated
     * @param float $timeoutSeconds idle and total time per hop
     * @param int $maxRedirects
     * @param string[] $allowedContentTypes base types (`text/html`, `image/png`); empty = any
     * @param string[] $requestHeaders header name => value (no Host, no Cookie, no Authorization of ours)
     * @param float|null $totalTimeoutSeconds time budget of the whole fetch, every hop included (each hop gets at most
     *                                        what is left of it); null = `$timeoutSeconds` per hop only. Name
     *                                        resolution (DNS) runs synchronously in this process and cannot be
     *                                        interrupted: a resolution starts only while budget is left, and the
     *                                        fetch may end up to one resolution later than the budget says
     * @param bool $followMetaRefresh follow an HTML `<meta http-equiv="refresh" content="0;url=…">` (delay up to
     *                                META_REFRESH_MAX_DELAY_SECONDS) like a redirect: guarded again, counted against
     *                                `$maxRedirects`
     * @param string[] $crossOriginRequestHeaderNames further names of `$requestHeaders` (any case) that, like
     *                                               CROSS_ORIGIN_KEPT_REQUEST_HEADERS, are still sent after a redirect
     *                                               or meta refresh to another origin (harmless ones only; every other
     *                                               header, an API key under any name included, is dropped there)
     * @return GuardedHttpFetchResult
     */
    public function fetch(
        string $url,
        int $maxBytes = self::DEFAULT_MAX_BYTES,
        float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        int $maxRedirects = self::DEFAULT_MAX_REDIRECTS,
        array $allowedContentTypes = [],
        array $requestHeaders = [],
        ?float $totalTimeoutSeconds = null,
        bool $followMetaRefresh = false,
        array $crossOriginRequestHeaderNames = []
    ): GuardedHttpFetchResult {
        $deadlineAt = $totalTimeoutSeconds === null ? null : microtime(true) + max(0.0, $totalTimeoutSeconds);
        return $this->fetchFollowingHops(
            $url,
            $maxBytes,
            $timeoutSeconds,
            $maxRedirects,
            $allowedContentTypes,
            $requestHeaders,
            $deadlineAt,
            $followMetaRefresh,
            $crossOriginRequestHeaderNames
        );
    }

    /**
     * GET of several URLs from outside at once, each exactly as {@see self::fetch()} (every guard per hop and per
     * address, the same caps), at most `$maxConcurrency` in flight. Never throws for a foreign URL.
     *
     * @param string[] $urls
     * @param int $maxBytes body cap per URL
     * @param float $timeoutSeconds idle and total time per hop
     * @param int $maxRedirects per URL, meta refreshes included
     * @param string[] $allowedContentTypes
     * @param string[] $requestHeaders header name => value, for every request
     * @param float|null $totalTimeoutSeconds time budget of the whole batch: a URL not done by then answers
     *                                        REASON_TIMEOUT; null = per hop only
     * @param bool $followMetaRefresh
     * @param int $maxConcurrency URLs in flight at once (1 … MAX_CONCURRENCY)
     * @param string[] $crossOriginRequestHeaderNames as for {@see self::fetch()}
     * @return GuardedHttpFetchResults one result per URL, in the order of `$urls`
     */
    public function fetchMultiple(
        array $urls,
        int $maxBytes = self::DEFAULT_MAX_BYTES,
        float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        int $maxRedirects = self::DEFAULT_MAX_REDIRECTS,
        array $allowedContentTypes = [],
        array $requestHeaders = [],
        ?float $totalTimeoutSeconds = null,
        bool $followMetaRefresh = false,
        int $maxConcurrency = self::DEFAULT_MAX_CONCURRENCY,
        array $crossOriginRequestHeaderNames = []
    ): GuardedHttpFetchResults {
        $deadlineAt = $totalTimeoutSeconds === null ? null : microtime(true) + max(0.0, $totalTimeoutSeconds);
        $maxConcurrency = max(1, min(static::MAX_CONCURRENCY, $maxConcurrency));
        /** @var GuardedHttpFetchResult[] $guardedHttpFetchResultsByIndex */
        $guardedHttpFetchResultsByIndex = [];
        /** @var string[] $pendingUrlsByIndex */
        $pendingUrlsByIndex = array_values(array_map('strval', $urls));
        /** @var Fiber[] $runningFibersByIndex */
        $runningFibersByIndex = [];
        try {
            while ($pendingUrlsByIndex !== [] || $runningFibersByIndex !== []) {
                while ($pendingUrlsByIndex !== [] && count($runningFibersByIndex) < $maxConcurrency) {
                    $urlIndex = array_key_first($pendingUrlsByIndex);
                    $pendingUrl = $pendingUrlsByIndex[$urlIndex];
                    unset($pendingUrlsByIndex[$urlIndex]);
                    $fetchFiber = new Fiber(fn(): GuardedHttpFetchResult => $this->fetchFollowingHops(
                        $pendingUrl,
                        $maxBytes,
                        $timeoutSeconds,
                        $maxRedirects,
                        $allowedContentTypes,
                        $requestHeaders,
                        $deadlineAt,
                        $followMetaRefresh,
                        $crossOriginRequestHeaderNames
                    ));
                    $this->batchFetchFiberIds[spl_object_id($fetchFiber)] = true;
                    $fetchFiber->start();
                    $runningFibersByIndex[$urlIndex] = $fetchFiber;
                }
                foreach ($runningFibersByIndex as $urlIndex => $fetchFiber) {
                    if (!$fetchFiber->isTerminated()) {
                        $fetchFiber->resume();
                    }
                    if ($fetchFiber->isTerminated()) {
                        $guardedHttpFetchResultsByIndex[$urlIndex] = $fetchFiber->getReturn();
                        unset($this->batchFetchFiberIds[spl_object_id($fetchFiber)], $runningFibersByIndex[$urlIndex]);
                    }
                }
            }
        } finally {
            foreach ($runningFibersByIndex as $fetchFiber) {
                unset($this->batchFetchFiberIds[spl_object_id($fetchFiber)]);
            }
        }
        ksort($guardedHttpFetchResultsByIndex);
        $guardedHttpFetchResults = new GuardedHttpFetchResults();
        foreach ($guardedHttpFetchResultsByIndex as $guardedHttpFetchResult) {
            $guardedHttpFetchResults->add($guardedHttpFetchResult);
        }
        return $guardedHttpFetchResults;
    }

    /**
     * The hops of one fetch. Every hop gets a new HTTP client, and every further connect attempt of a hop another one
     * ({@see self::fetchHopTryingConnectCandidates()}): a client never serves two pinned addresses, so no connection,
     * DNS override or connection pool of one pin is reused for another (curl reuses a connection by host name, not by
     * the `resolve` address; the native and amp clients keep one DNS override map per client).
     *
     * @param string $url
     * @param int $maxBytes
     * @param float $timeoutSeconds time budget per hop
     * @param int $maxRedirects
     * @param string[] $allowedContentTypes
     * @param string[] $requestHeaders
     * @param float|null $deadlineAt `microtime(true)` by which the fetch ends; null = none
     * @param bool $followMetaRefresh
     * @param string[] $crossOriginRequestHeaderNames kept with CROSS_ORIGIN_KEPT_REQUEST_HEADERS from the first hop
     *                                             to another origin
     * @return GuardedHttpFetchResult
     */
    protected function fetchFollowingHops(
        string $url,
        int $maxBytes,
        float $timeoutSeconds,
        int $maxRedirects,
        array $allowedContentTypes,
        array $requestHeaders,
        ?float $deadlineAt,
        bool $followMetaRefresh,
        array $crossOriginRequestHeaderNames = []
    ): GuardedHttpFetchResult {
        $guardedHttpFetchResult = new GuardedHttpFetchResult();
        $guardedHttpFetchResult->requestedUrl = $url;
        $currentUrl = $url;
        for ($hop = 0; $hop <= $maxRedirects; $hop++) {
            $guardedHttpFetchResult->finalUrl = $currentUrl;
            $guardedHttpFetchResult->redirectCount = $hop;
            if ($deadlineAt !== null && $deadlineAt - microtime(true) < static::MIN_CONNECT_ATTEMPT_SECONDS) {
                $guardedHttpFetchResult->refusalReason = GuardedHttpFetchResult::REASON_TIMEOUT;
                return $guardedHttpFetchResult;
            }
            // name resolution is synchronous and cannot be interrupted: the deadline is checked before and after it
            $this->guardDeadlineAt = $deadlineAt;
            try {
                $connectCandidateIps = $this->findGuardedConnectCandidateIps($guardedHttpFetchResult, $currentUrl);
            } finally {
                $this->guardDeadlineAt = null;
            }
            if ($connectCandidateIps === null) {
                return $guardedHttpFetchResult;
            }
            $hopTimeoutSeconds = $timeoutSeconds;
            if ($deadlineAt !== null) {
                $remainingSeconds = $deadlineAt - microtime(true);
                if ($remainingSeconds < static::MIN_CONNECT_ATTEMPT_SECONDS) {
                    $guardedHttpFetchResult->refusalReason = GuardedHttpFetchResult::REASON_TIMEOUT;
                    return $guardedHttpFetchResult;
                }
                $hopTimeoutSeconds = min($timeoutSeconds, $remainingSeconds);
            }
            $redirectTarget = $this->fetchHopTryingConnectCandidates($this->createHttpClient(), $guardedHttpFetchResult, $currentUrl, $connectCandidateIps, $maxBytes, $hopTimeoutSeconds, $allowedContentTypes, $requestHeaders);
            if ($redirectTarget === null && $followMetaRefresh && $guardedHttpFetchResult->isSuccessful()) {
                $redirectTarget = $this->findMetaRefreshTarget($guardedHttpFetchResult, $currentUrl);
                if ($redirectTarget !== null) {
                    $guardedHttpFetchResult->clearAnswerOfLastHop();
                    $guardedHttpFetchResult->metaRefreshCount++;
                }
            }
            if ($redirectTarget === null) {
                return $guardedHttpFetchResult;
            }
            if (!static::isSameOrigin($currentUrl, $redirectTarget)) {
                // credentials meant for one origin never reach another, nor any hop after it: only harmless headers go on
                $requestHeaders = static::keepCrossOriginRequestHeaders($requestHeaders, $crossOriginRequestHeaderNames);
            }
            $currentUrl = $redirectTarget;
        }
        $guardedHttpFetchResult->refusalReason = GuardedHttpFetchResult::REASON_TOO_MANY_REDIRECTS;
        return $guardedHttpFetchResult;
    }

    /**
     * Whether two http(s) URLs share their origin: scheme, host (case ignored, a trailing dot ignored) and port (the
     * scheme's default when none is given).
     *
     * @param string $firstUrl
     * @param string $secondUrl
     * @return bool
     */
    public static function isSameOrigin(string $firstUrl, string $secondUrl): bool
    {
        $originParts = [];
        foreach ([$firstUrl, $secondUrl] as $url) {
            $urlParts = parse_url($url);
            if (!is_array($urlParts) || !isset($urlParts['scheme'], $urlParts['host'])) {
                return false;
            }
            $scheme = strtolower($urlParts['scheme']);
            $originParts[] = $scheme . '://' . rtrim(strtolower($urlParts['host']), '.') . ':'
                . ($urlParts['port'] ?? ($scheme === 'https' ? 443 : 80));
        }
        return $originParts[0] === $originParts[1];
    }

    /**
     * The request headers sent to another origin: only CROSS_ORIGIN_KEPT_REQUEST_HEADERS and the names the caller lists
     * (any case), never CROSS_ORIGIN_NEVER_KEPT_REQUEST_HEADERS.
     *
     * @param string[] $requestHeaders header name => value
     * @param string[] $crossOriginRequestHeaderNames
     * @return string[]
     */
    protected static function keepCrossOriginRequestHeaders(array $requestHeaders, array $crossOriginRequestHeaderNames): array
    {
        $keptHeaderNames = array_diff(
            [...static::CROSS_ORIGIN_KEPT_REQUEST_HEADERS, ...array_map(static fn(string $headerName): string => strtolower(trim($headerName)), $crossOriginRequestHeaderNames)],
            static::CROSS_ORIGIN_NEVER_KEPT_REQUEST_HEADERS
        );
        $keptRequestHeaders = [];
        foreach ($requestHeaders as $headerName => $headerValue) {
            // a header given as a line (`Name: value`) under a numeric key is named by its line
            $comparedHeaderName = is_int($headerName) ? explode(':', (string)$headerValue, 2)[0] : $headerName;
            if (in_array(strtolower(trim($comparedHeaderName)), $keptHeaderNames, true)) {
                $keptRequestHeaders[$headerName] = $headerValue;
            }
        }
        return $keptRequestHeaders;
    }

    /**
     * The target of an HTML meta refresh of a read page: `<meta http-equiv="refresh" content="<delay>;url=<target>">`
     * outside `<noscript>`, delay at most META_REFRESH_MAX_DELAY_SECONDS, an absolute http(s) target other than the
     * page itself. Only the first META_REFRESH_SCAN_BYTES of the body are parsed, through {@see SafeXml::loadHtml()},
     * converted to UTF-8 first from the answer's charset, else the page's `<meta charset>` (text encodings only,
     * {@see HtmlMarkdownConverter::convertToUtf8()}); a non-ASCII target is requested as percent-encoded UTF-8.
     *
     * @param GuardedHttpFetchResult $guardedHttpFetchResult a successful answer
     * @param string $pageUrl the URL the body was read from
     * @return string|null the target to fetch next (it is guarded like a redirect), null = none to follow
     */
    protected function findMetaRefreshTarget(GuardedHttpFetchResult $guardedHttpFetchResult, string $pageUrl): ?string
    {
        if (!in_array($guardedHttpFetchResult->contentType, static::META_REFRESH_CONTENT_TYPES, true)
            || stripos($guardedHttpFetchResult->body, 'refresh') === false
        ) {
            return null;
        }
        try {
            $scannedBody = substr($guardedHttpFetchResult->body, 0, static::META_REFRESH_SCAN_BYTES);
            // the parser reads UTF-8 only: convert from the server's charset, else the page's declared one
            $domDocument = SafeXml::loadHtml(HtmlMarkdownConverter::convertToUtf8(
                $scannedBody,
                $guardedHttpFetchResult->charset ?? HtmlMarkdownConverter::findDeclaredCharsetOfHtml($scannedBody)
            ));
        } catch (UntrustedContentException) {
            return null;
        }
        $metaRefreshNodes = (new DOMXPath($domDocument))->query(
            "//meta[translate(@http-equiv, 'REFSH', 'refsh') = 'refresh'][not(ancestor::noscript)]"
        );
        foreach ($metaRefreshNodes === false ? [] : $metaRefreshNodes as $metaRefreshNode) {
            if (!$metaRefreshNode instanceof DOMElement) {
                continue;
            }
            $metaRefreshTarget = static::parseMetaRefreshTarget($metaRefreshNode->getAttribute('content'));
            if ($metaRefreshTarget === null) {
                continue;
            }
            // a non-ASCII target (read as UTF-8 above) is requested percent-encoded, as browsers do
            $metaRefreshTarget = (string)preg_replace_callback(
                '/[\x80-\xff]/',
                static fn(array $byteMatches): string => rawurlencode($byteMatches[0]),
                $metaRefreshTarget
            );
            $absoluteTarget = $this->resolveRedirectTarget(new GuardedHttpFetchResult(), $pageUrl, $metaRefreshTarget);
            // a refresh to the page itself (a fragment of it included) is no navigation
            if ($absoluteTarget === null || preg_match('#^https?://#i', $absoluteTarget) !== 1
                || explode('#', $absoluteTarget, 2)[0] === explode('#', $pageUrl, 2)[0]
            ) {
                return null;
            }
            return $absoluteTarget;
        }
        return null;
    }

    /**
     * The target of a meta refresh's `content` (`0; url='/next'`, `3;URL=https://…`): null without a target or with a
     * delay above META_REFRESH_MAX_DELAY_SECONDS.
     *
     * @param string $metaRefreshContent
     * @return string|null the target as written (relative or absolute)
     */
    public static function parseMetaRefreshTarget(string $metaRefreshContent): ?string
    {
        if (preg_match('/^\s*(\d+)(?:\.\d*)?\s*[;,]\s*(?:url\s*=\s*)?(.*)$/is', $metaRefreshContent, $metaRefreshMatches) !== 1) {
            return null;
        }
        if ((int)$metaRefreshMatches[1] > static::META_REFRESH_MAX_DELAY_SECONDS) {
            return null;
        }
        $metaRefreshTarget = trim($metaRefreshMatches[2]);
        if ($metaRefreshTarget !== '' && ($metaRefreshTarget[0] === '"' || $metaRefreshTarget[0] === "'")) {
            $quoteCharacter = $metaRefreshTarget[0];
            $closingQuotePosition = strpos($metaRefreshTarget, $quoteCharacter, 1);
            $metaRefreshTarget = $closingQuotePosition === false
                ? substr($metaRefreshTarget, 1)
                : substr($metaRefreshTarget, 1, $closingQuotePosition - 1);
        }
        $metaRefreshTarget = trim($metaRefreshTarget);
        return $metaRefreshTarget === '' || preg_match('/[\x00-\x1f\x7f]/', $metaRefreshTarget) === 1 ? null : $metaRefreshTarget;
    }

    /**
     * One hop over the checked addresses in order: each attempt pinned to one address; the next address only after a
     * connect failure (no answer received), at most MAX_CONNECT_ATTEMPTS, all within `$timeoutSeconds` for the hop.
     * The first attempt runs on `$httpClient`, every further one on a new client ({@see self::createHttpClient()}):
     * one client, one pinned address.
     *
     * @param HttpClientInterface $httpClient a client no other pinned address used (new for the hop)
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
                    $attemptIndex === 0 ? $httpClient : $this->createHttpClient(),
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
                // a proxy of the environment would connect by name and bypass the pinned address
                'no_proxy' => static::NO_PROXY_FOR_ANY_HOST,
                'user_data' => [static::USER_DATA_IDLE_TIMEOUT_SECONDS => $timeoutSeconds],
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
            $guardedHttpFetchResult->charset = UntrustedContentHeaders::findCharsetOfContentType((string)($responseHeaders['content-type'][0] ?? ''));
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
                foreach ($httpClient->stream($response, max(0.01, $this->findStreamWaitSeconds($waitLimitSeconds - $waitedSeconds))) as $chunk) {
                    if ($chunk->isTimeout()) {
                        $this->suspendBatchFetchFiber();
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
        $userData = $response->getInfo('user_data');
        $idleTimeoutSeconds = is_array($userData) && is_numeric($userData[static::USER_DATA_IDLE_TIMEOUT_SECONDS] ?? null)
            ? (float)$userData[static::USER_DATA_IDLE_TIMEOUT_SECONDS]
            : null;
        $lastActivityAt = microtime(true);
        while (true) {
            $streamWaitSeconds = $idleTimeoutSeconds === null
                ? null
                : max(0.01, $this->findStreamWaitSeconds($idleTimeoutSeconds - (microtime(true) - $lastActivityAt)));
            foreach ($httpClient->stream($response, $streamWaitSeconds) as $chunk) {
                if ($chunk->isTimeout()) {
                    if ($idleTimeoutSeconds === null || microtime(true) - $lastActivityAt >= $idleTimeoutSeconds) {
                        throw new TimeoutException('Idle timeout reached while reading the body.');
                    }
                    $this->suspendBatchFetchFiber();
                    continue 2;
                }
                $lastActivityAt = microtime(true);
                $body .= $chunk->getContent();
                if (strlen($body) > $maxBytes) {
                    $body = substr($body, 0, $maxBytes);
                    $guardedHttpFetchResult->isTruncated = true;
                    $response->cancel();
                    break 2;
                }
            }
            break;
        }
        $guardedHttpFetchResult->body = $body;
    }

    /**
     * How long to wait for one response in a stream call: the whole wait, but inside a fetch of
     * {@see self::fetchMultiple()} at most BATCH_STREAM_SLICE_SECONDS, so the other fetches of the batch go on.
     *
     * @param float $waitSeconds
     * @return float
     */
    protected function findStreamWaitSeconds(float $waitSeconds): float
    {
        return $this->isInBatchFetchFiber() ? min($waitSeconds, static::BATCH_STREAM_SLICE_SECONDS) : $waitSeconds;
    }

    /**
     * Lets the other fetches of a {@see self::fetchMultiple()} go on; outside one (also inside a fiber of someone
     * else) nothing happens.
     *
     * @return void
     */
    protected function suspendBatchFetchFiber(): void
    {
        if ($this->isInBatchFetchFiber()) {
            Fiber::suspend();
        }
    }

    /**
     * @return bool the code runs in a fiber of a running {@see self::fetchMultiple()}
     */
    protected function isInBatchFetchFiber(): bool
    {
        $currentFiber = Fiber::getCurrent();
        return $currentFiber !== null && isset($this->batchFetchFiberIds[spl_object_id($currentFiber)]);
    }

    /**
     * The target of a redirect (`Location`) or a meta refresh, resolved against the URL it came from as RFC 3986 5.2
     * says ({@see UrlReferenceResolver::resolveReference()}: `?page=2` keeps the path, `#top` the whole URL). Whether
     * the target may be fetched is decided by the guard of the next hop.
     *
     * @param GuardedHttpFetchResult $guardedHttpFetchResult
     * @param string $baseUrl
     * @param string $location
     * @return string|null absolute target, null (with the reason set) when none
     */
    protected function resolveRedirectTarget(GuardedHttpFetchResult $guardedHttpFetchResult, string $baseUrl, string $location): ?string
    {
        $location = trim($location);
        $absoluteTarget = $location === '' ? null : UrlReferenceResolver::resolveReference($baseUrl, $location);
        if ($absoluteTarget === null) {
            $guardedHttpFetchResult->refusalReason = GuardedHttpFetchResult::REASON_FETCH_FAILED;
            return null;
        }
        return $absoluteTarget;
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
            if ($this->guardDeadlineAt !== null && microtime(true) >= $this->guardDeadlineAt) {
                // the reason would cost a second resolution of the name: past the deadline the fetch ends as a timeout
                $guardedHttpFetchResult->refusalReason = GuardedHttpFetchResult::REASON_TIMEOUT;
                return null;
            }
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
