<?php

declare(strict_types=1);

/**
 * Framework DEFAULT of the CORS settings. Read per key with `Config::getSetting('Common.Cors.<key>')` by
 * {@see DDD\Symfony\EventListeners\CorsListener}: an application sets only the keys it changes, in
 * `config/app/Common/Cors.php` (per stage in `config/app/@stages/<APP_STAGE>/Common/Cors.php`; a stage file's list
 * replaces the base list, it is not merged: repeat every origin the stage needs).
 *
 * 'allowedOrigins'   — the origins a browser may read the API from, with credentials: exact `scheme://host[:port]`
 *                      entries (`https://app.example.com`, `http://localhost:5173`) and subdomain wildcards
 *                      (`https://*.example.com`: every subdomain over https on the default port, not the domain
 *                      itself). Any other origin gets no CORS header. Empty (the default): every origin is reflected
 *                      with credentials and the process logs a warning once; a future minor turns an empty list into
 *                      "no origin". Set the list now.
 * 'allowCredentials' — false: an allowed origin gets no `Access-Control-Allow-Credentials` (no cookies or HTTP auth
 *                      cross-origin; a bearer token in a header still works).
 */
return [
    'allowedOrigins' => [],
    'allowCredentials' => true,
];
