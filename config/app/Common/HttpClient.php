<?php

declare(strict_types=1);

/**
 * Framework DEFAULT settings of the Guzzle client of {@see DDD\Domain\Common\Services\HttpClientService}. Read per key
 * with `Config::getSetting()`: an application sets a key in its own `config/app/Common/HttpClient.php` (or a stage file
 * `config/app/@stages/<APP_STAGE>/Common/HttpClient.php`); a key it leaves out keeps this default. null = not sent / the
 * client's own default.
 *
 * Legacy env variables (deprecated, read only while the application's config does not set the key):
 * HTTP_CLIENT_HEADERS_CONNECTION, _KEEP_ALIVE, _ACCEPT_CHARSET, _ACCEPT_LANGUAGE, _ACCEPT, _CONTENT_ENCODING,
 * _ACCEPT_ENCODING (→ `headers.<Header>`), HTTP_CLIENT_HTTP_ERRORS (→ `httpErrors`), HTTP_CLIENT_HTTP_TIMEOUT
 * (→ `timeoutSeconds`).
 */
return [
    // request headers sent with every request; null = not set
    'headers' => [
        'Connection' => null,
        'Keep-Alive' => null,
        'Accept-Charset' => null,
        'Accept-Language' => null,
        'Accept' => null,
        'Content-Encoding' => null,
        'Accept-Encoding' => null,
    ],
    // Guzzle `http_errors`: throw on 4xx / 5xx; null = Guzzle's default (true)
    'httpErrors' => null,
    // Guzzle `timeout` in seconds; null = no timeout
    'timeoutSeconds' => null,
];
