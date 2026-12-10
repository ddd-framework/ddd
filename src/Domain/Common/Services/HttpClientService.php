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

    /** @var string[] The headers read from `headers` of the config, each key by key (application, then package default) */
    public const array HEADER_NAMES = [
        'Connection',
        'Keep-Alive',
        'Accept-Charset',
        'Accept-Language',
        'Accept',
        'Content-Encoding',
        'Accept-Encoding',
    ];

    /** The Guzzle options from the settings `Common.HttpClient` (headers, httpErrors, timeoutSeconds) */
    protected static function getRequestSettings(): array
    {
        $headers = [];
        foreach (self::HEADER_NAMES as $headerName) {
            $headers[$headerName] = Config::getSetting(self::CONFIG_PATH . '.headers.' . $headerName);
        }
        return [
            'headers' => $headers,
            'http_errors' => Config::getSetting(self::CONFIG_PATH . '.httpErrors'),
            'timeout' => Config::getSetting(self::CONFIG_PATH . '.timeoutSeconds'),
        ];
    }

    public function getClient(): Client
    {
        return $this->client;
    }
}