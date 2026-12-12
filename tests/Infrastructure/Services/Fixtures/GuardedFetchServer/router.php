<?php

declare(strict_types=1);

// Router of the local server the guarded-fetch network tests talk to (php -S). Answers by path.
$requestPath = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if ($requestPath === '/slow') {
    usleep(400000);
}
header('Content-Type: text/plain; charset=utf-8');
echo 'direct:' . $requestPath;
