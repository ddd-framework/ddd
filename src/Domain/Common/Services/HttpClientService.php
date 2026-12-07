<?php

declare(strict_types=1);

namespace DDD\Domain\Common\Services;

use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\Service;
use GuzzleHttp\Client;

class HttpClientService extends Service
{
    protected Client $client;

    public function __construct()
    {
        $this->client = new Client(self::getRequestSettings());
    }

    /** @var string Dot path of the client's settings ({@see Config::getSetting()}, `config/app/Common/HttpClient.php`) */
    public const string CONFIG_PATH = 'Common.HttpClient';

    /** @var string[] Header => its legacy env variable (deprecated: the header is set under `headers` in the config) */
    public const array LEGACY_ENV_NAMES_BY_HEADER = [
        'Connection' => 'HTTP_CLIENT_HEADERS_CONNECTION',
        'Keep-Alive' => 'HTTP_CLIENT_HEADERS_KEEP_ALIVE',
        'Accept-Charset' => 'HTTP_CLIENT_HEADERS_ACCEPT_CHARSET',
        'Accept-Language' => 'HTTP_CLIENT_HEADERS_ACCEPT_LANGUAGE',
        'Accept' => 'HTTP_CLIENT_HEADERS_ACCEPT',
        'Content-Encoding' => 'HTTP_CLIENT_HEADERS_CONTENT_ENCODING',
        'Accept-Encoding' => 'HTTP_CLIENT_HEADERS_ACCEPT_ENCODING',
    ];

    /** The Guzzle options from the settings `Common.HttpClient` (headers, httpErrors, timeoutSeconds) */
    protected static function getRequestSettings(): array
    {
        $headers = [];
        foreach (self::LEGACY_ENV_NAMES_BY_HEADER as $headerName => $legacyEnvName) {
            $headers[$headerName] = Config::getSetting(self::CONFIG_PATH . '.headers.' . $headerName, $legacyEnvName);
        }
        return [
            'headers' => $headers,
            'http_errors' => Config::getSetting(self::CONFIG_PATH . '.httpErrors', 'HTTP_CLIENT_HTTP_ERRORS'),
            'timeout' => Config::getSetting(self::CONFIG_PATH . '.timeoutSeconds', 'HTTP_CLIENT_HTTP_TIMEOUT'),
        ];
    }

    public function getClient(): Client
    {
        return $this->client;
    }
}