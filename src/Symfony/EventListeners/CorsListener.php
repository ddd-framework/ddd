<?php

declare (strict_types=1);

namespace DDD\Symfony\EventListeners;

use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Throwable;

/**
 * The CORS headers of every response and the answer to every preflight (`OPTIONS`).
 *
 * Which origins a browser may read the API from is the setting `Common.Cors.allowedOrigins`
 * ({@see self::SETTING_ALLOWED_ORIGINS}): exact origins (`https://app.example.com`, `http://localhost:5173`) and
 * subdomain wildcards (`https://*.example.com`: every subdomain of `example.com` over https on the default port, not
 * `example.com` itself).
 *
 * - **Allowlist set:** an origin on the list is reflected in `Access-Control-Allow-Origin`, with
 *   `Access-Control-Allow-Credentials: true` unless `Common.Cors.allowCredentials` is false; any other origin gets no
 *   CORS header at all, its preflight included. Every response carries `Vary: Origin`.
 * - **Allowlist not set (legacy, the default of this major):** every origin is reflected with credentials, as before,
 *   and the process logs one warning ({@see self::LEGACY_REFLECTION_WARNING}). A later minor flips
 *   {@see self::REFLECT_EVERY_ORIGIN_WHEN_ALLOWLIST_UNSET} to false: an application without an allowlist then answers
 *   no origin.
 * - The origins `null` (sandboxed frames, local files, redirects) and `file://…` are never reflected, in either mode.
 * - A response whose route set `Access-Control-Allow-Origin: *` itself (a public file, readable without credentials,
 *   e.g. fonts a sandboxed frame with the origin `null` loads) keeps it for every origin; only
 *   `Access-Control-Allow-Credentials` is removed from it ({@see self::WILDCARD_ORIGIN}).
 */
class CorsListener implements EventSubscriberInterface
{
    /**
     * @var string Response headers a cross-origin browser client may read: file downloads (`Content-Disposition`,
     *      `Content-Length`) and when to retry a 429 or 503 (`Retry-After`)
     */
    public const string EXPOSED_RESPONSE_HEADERS = 'Content-Disposition,Content-Length,Retry-After';

    /** @var string The methods a preflight allows */
    public const string ALLOWED_METHODS = 'GET,POST,PUT,PATCH,DELETE,OPTIONS';

    /** @var string Setting: the origins (`scheme://host[:port]`, or `scheme://*.domain[:port]`) a browser may read from */
    public const string SETTING_ALLOWED_ORIGINS = 'Common.Cors.allowedOrigins';

    /** @var string Setting: whether an allowed origin gets `Access-Control-Allow-Credentials: true` (default true) */
    public const string SETTING_ALLOW_CREDENTIALS = 'Common.Cors.allowCredentials';

    /**
     * @var bool Whether an application without `Common.Cors.allowedOrigins` reflects every origin with credentials
     *      (legacy). A future minor sets it to false: no allowlist then means no cross-origin access.
     */
    public const bool REFLECT_EVERY_ORIGIN_WHEN_ALLOWLIST_UNSET = true;

    /** @var string The warning a process logs once when it reflects every origin because no allowlist is set */
    public const string LEGACY_REFLECTION_WARNING = 'CORS reflects every origin with credentials; set Common.Cors.allowedOrigins';

    /** @var string The `Origin` value of sandboxed frames, local files and some redirects: never reflected */
    public const string NULL_ORIGIN = 'null';

    /**
     * @var string `Access-Control-Allow-Origin` value a route may set itself for a public resource: kept for every
     *      origin (`null` included), never with credentials
     */
    public const string WILDCARD_ORIGIN = '*';

    /** @var string[] Response headers this listener sets (removed again for an origin it refuses) */
    public const array CORS_RESPONSE_HEADER_NAMES = [
        'Access-Control-Allow-Origin',
        'Access-Control-Allow-Methods',
        'Access-Control-Allow-Credentials',
        'Access-Control-Allow-Headers',
        'Access-Control-Expose-Headers',
    ];

    /** @var bool Whether this process already logged {@see self::LEGACY_REFLECTION_WARNING} */
    protected static bool $legacyReflectionWarningLogged = false;

    /**
     * @param LoggerInterface|null $corsLogger Logger of the legacy warning; null = the application logger
     */
    public function __construct(protected ?LoggerInterface $corsLogger = null)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 9999],
            KernelEvents::RESPONSE => ['onKernelResponse', 9999],
            KernelEvents::EXCEPTION => ['onKernelException', 9999],
        ];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        if ($exception instanceof AccessDeniedException) {
            $exception = new ForbiddenException('Insufficient permissions to access endpoint');
            $response = new RestResponseDto($exception->toJSON(), $exception->getCode(), [], true);
            $event->setResponse($response);
        }
        $response = $event->getResponse();
        if ($response) {
            $this->applyCorsHeadersToResponse($event->getRequest(), $response);
        }
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        // Don't do anything if it's not the master request.
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (Request::METHOD_OPTIONS === $request->getRealMethod()) {
            $response = new Response();
            $this->applyCorsHeadersToResponse($request, $response);
            $event->setResponse($response);
        }
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        // Don't do anything if it's not the master request.
        if (!$event->isMainRequest()) {
            return;
        }

        $response = $event->getResponse();
        if ($response) {
            $this->applyCorsHeadersToResponse($event->getRequest(), $response);
        }
    }

    /**
     * Sets the CORS headers the request's origin gets, or removes them when the origin is refused; adds `Vary: Origin`.
     * A response that already carries `Access-Control-Allow-Origin: *` (set by its route) is left as it is, without
     * `Access-Control-Allow-Credentials`.
     *
     * @param Request $request
     * @param Response $response
     * @return void
     */
    public function applyCorsHeadersToResponse(Request $request, Response $response): void
    {
        if (!in_array('Origin', $response->getVary(), true)) {
            $response->setVary('Origin', false);
        }
        if ($response->headers->get('Access-Control-Allow-Origin') === static::WILDCARD_ORIGIN) {
            // the route answers every origin itself (a public resource): kept, but never with credentials
            $response->headers->remove('Access-Control-Allow-Credentials');
            return;
        }
        $allowedOrigin = $this->findAllowedOriginForRequest($request);
        if ($allowedOrigin === null) {
            foreach (static::CORS_RESPONSE_HEADER_NAMES as $corsResponseHeaderName) {
                $response->headers->remove($corsResponseHeaderName);
            }
            return;
        }
        $response->headers->set('Access-Control-Allow-Origin', $allowedOrigin);
        $response->headers->set('Access-Control-Allow-Methods', static::ALLOWED_METHODS);
        if ($this->isCredentialsAllowed()) {
            $response->headers->set('Access-Control-Allow-Credentials', 'true');
        } else {
            $response->headers->remove('Access-Control-Allow-Credentials');
        }
        $response->headers->set('Access-Control-Allow-Headers', $request->headers->get('Access-Control-Request-Headers', '*'));
        $response->headers->set('Access-Control-Expose-Headers', static::EXPOSED_RESPONSE_HEADERS);
    }

    /**
     * The value of `Access-Control-Allow-Origin` for the request; null = no CORS headers.
     *
     * @param Request $request
     * @return string|null
     */
    public function findAllowedOriginForRequest(Request $request): ?string
    {
        $origin = trim((string)$request->headers->get('Origin', ''));
        $allowedOrigins = $this->getAllowedOrigins();
        if ($allowedOrigins === []) {
            if (!static::REFLECT_EVERY_ORIGIN_WHEN_ALLOWLIST_UNSET) {
                return null;
            }
            if ($origin === '') {
                // no browser cross-origin request: unchanged legacy answer
                return '*';
            }
            if (static::isNeverReflectedOrigin($origin)) {
                return null;
            }
            $this->logLegacyReflectionWarningOnce();
            return $origin;
        }
        if ($origin === '' || static::isNeverReflectedOrigin($origin)) {
            return null;
        }
        return static::isOriginAllowed($origin, $allowedOrigins) ? $origin : null;
    }

    /**
     * The configured allowlist, normalised (lower case, no trailing slash, empty entries dropped).
     *
     * @return string[]
     */
    public function getAllowedOrigins(): array
    {
        $configuredOrigins = Config::getSetting(static::SETTING_ALLOWED_ORIGINS);
        if (is_string($configuredOrigins)) {
            $configuredOrigins = [$configuredOrigins];
        }
        if (!is_array($configuredOrigins)) {
            return [];
        }
        $allowedOrigins = [];
        foreach ($configuredOrigins as $configuredOrigin) {
            if (!is_string($configuredOrigin)) {
                continue;
            }
            $normalisedOrigin = static::normaliseOrigin($configuredOrigin);
            if ($normalisedOrigin !== '') {
                $allowedOrigins[] = $normalisedOrigin;
            }
        }
        return $allowedOrigins;
    }

    /** Whether an allowed origin gets `Access-Control-Allow-Credentials: true` (`Common.Cors.allowCredentials`) */
    public function isCredentialsAllowed(): bool
    {
        return Config::getSetting(static::SETTING_ALLOW_CREDENTIALS) !== false;
    }

    /**
     * Whether the origin matches an entry of the allowlist: exactly, or as a subdomain of a wildcard entry
     * (`https://*.example.com` matches `https://a.example.com` and `https://a.b.example.com`, not `https://example.com`,
     * not `http://a.example.com`, not `https://a.example.com:8443`).
     *
     * @param string $origin
     * @param string[] $allowedOrigins normalised entries ({@see self::getAllowedOrigins()})
     * @return bool
     */
    public static function isOriginAllowed(string $origin, array $allowedOrigins): bool
    {
        $normalisedOrigin = static::normaliseOrigin($origin);
        foreach ($allowedOrigins as $allowedOrigin) {
            if ($normalisedOrigin === $allowedOrigin) {
                return true;
            }
            $wildcardPosition = strpos($allowedOrigin, '://*.');
            if ($wildcardPosition === false) {
                continue;
            }
            $schemePrefix = substr($allowedOrigin, 0, $wildcardPosition + 3);
            $domainSuffix = substr($allowedOrigin, $wildcardPosition + 4);
            if (!str_starts_with($normalisedOrigin, $schemePrefix) || !str_ends_with($normalisedOrigin, $domainSuffix)) {
                continue;
            }
            $subdomainLabels = substr($normalisedOrigin, strlen($schemePrefix), -strlen($domainSuffix));
            if (preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/', $subdomainLabels) === 1) {
                return true;
            }
        }
        return false;
    }

    /** Whether the origin is never reflected, whatever the configuration: `null` and `file://…` */
    public static function isNeverReflectedOrigin(string $origin): bool
    {
        $normalisedOrigin = static::normaliseOrigin($origin);
        return $normalisedOrigin === static::NULL_ORIGIN || str_starts_with($normalisedOrigin, 'file:');
    }

    /** An origin in the form compared against the allowlist: trimmed, lower case, without a trailing slash */
    public static function normaliseOrigin(string $origin): string
    {
        return rtrim(strtolower(trim($origin)), '/');
    }

    /** TESTS ONLY: forgets that the legacy warning was logged in this process */
    public static function resetLegacyReflectionWarningForTest(): void
    {
        static::$legacyReflectionWarningLogged = false;
    }

    /** Logs {@see self::LEGACY_REFLECTION_WARNING} the first time this process reflects an origin in legacy mode */
    protected function logLegacyReflectionWarningOnce(): void
    {
        if (static::$legacyReflectionWarningLogged) {
            return;
        }
        static::$legacyReflectionWarningLogged = true;
        $this->getCorsLogger()?->warning(static::LEGACY_REFLECTION_WARNING);
    }

    /** The logger of the legacy warning: the one given to the constructor, else the application logger */
    protected function getCorsLogger(): ?LoggerInterface
    {
        if ($this->corsLogger !== null) {
            return $this->corsLogger;
        }
        try {
            return DDDService::instance()->getLogger();
        } catch (Throwable) {
            return null;
        }
    }
}
