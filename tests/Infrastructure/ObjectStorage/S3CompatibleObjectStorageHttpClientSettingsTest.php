<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\ObjectStorage;

use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\ObjectStorage\ObjectStorageSettings;
use DDD\Tests\Infrastructure\ObjectStorage\Fixtures\MockHttpClientS3CompatibleObjectStorage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Per-store timeout and retries: read from the committed configuration, unset keeps async-aws's own client, set
 * reaches every request of the S3 client.
 */
class S3CompatibleObjectStorageHttpClientSettingsTest extends TestCase
{
    protected const string STORE_NAME = 'thumbs-timeout-test';

    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
    }

    /** A setting of the store, committed (a setting is never read from the environment) */
    protected function setSetting(string $configKey, string $value): void
    {
        Config::overrideSettingForTest(
            ObjectStorageSettings::CONFIG_PATH . '.' . ObjectStorageSettings::CONFIG_KEY_STORES . '.' . self::STORE_NAME . '.' . $configKey,
            $value
        );
    }

    public function testUnsetSettingsKeepTheDefaults(): void
    {
        $objectStorageSettings = ObjectStorageSettings::fromEnvironment(self::STORE_NAME);
        self::assertNull($objectStorageSettings->timeoutSeconds);
        self::assertNull($objectStorageSettings->maxDurationSeconds);
        self::assertNull($objectStorageSettings->maxRetries);
        self::assertNull($objectStorageSettings->httpVersion);
        self::assertFalse($objectStorageSettings->hasHttpClientSettings());

        $objectStorage = $this->createObjectStorage(new ObjectStorageSettings(...$this->getBaseSettings()));
        self::assertNull($objectStorage->getHttpClientForS3Client(), 'unset: async-aws builds its default client');
    }

    public function testSettingsAreReadFromTheCommittedConfigNeverFromTheEnvironment(): void
    {
        $this->setSetting('timeoutSeconds', '5');
        $this->setSetting('maxDurationSeconds', '12.5');
        $this->setSetting('maxRetries', '0');
        putenv('PLATFORM_STORAGE_THUMBS_TIMEOUT_TEST_TIMEOUT_SECONDS=99');
        try {
            $objectStorageSettings = ObjectStorageSettings::fromEnvironment(self::STORE_NAME);
        } finally {
            putenv('PLATFORM_STORAGE_THUMBS_TIMEOUT_TEST_TIMEOUT_SECONDS');
        }
        self::assertSame(5.0, $objectStorageSettings->timeoutSeconds);
        self::assertSame(12.5, $objectStorageSettings->maxDurationSeconds);
        self::assertSame(0, $objectStorageSettings->maxRetries);
        self::assertTrue($objectStorageSettings->hasHttpClientSettings());
    }

    public function testInvalidValuesFallBackToTheDefault(): void
    {
        $this->setSetting('timeoutSeconds', '0');
        $this->setSetting('maxRetries', '-1');
        $objectStorageSettings = ObjectStorageSettings::fromEnvironment(self::STORE_NAME);
        self::assertNull($objectStorageSettings->timeoutSeconds);
        self::assertNull($objectStorageSettings->maxRetries);
    }

    public function testTimeoutReachesEveryRequestOfTheS3Client(): void
    {
        $recordedOptions = [];
        $mockHttpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$recordedOptions): MockResponse {
            $recordedOptions[] = ['method' => $method, 'timeout' => $options['timeout'], 'max_duration' => $options['max_duration']];
            return new MockResponse('', ['http_code' => 200]);
        });
        $objectStorage = $this->createObjectStorage(
            new ObjectStorageSettings(...$this->getBaseSettings(), timeoutSeconds: 5.0, maxDurationSeconds: 20.0),
            $mockHttpClient
        );

        $objectStorage->putObject('thumb.jpg', 'jpeg-bytes', 'image/jpeg');
        $objectStorage->deleteObject('thumb.jpg');

        self::assertCount(2, $recordedOptions);
        foreach ($recordedOptions as $recordedOption) {
            self::assertSame(5.0, $recordedOption['timeout']);
            self::assertSame(20.0, $recordedOption['max_duration']);
        }
        self::assertSame(['PUT', 'DELETE'], array_column($recordedOptions, 'method'));
    }

    public function testMaxRetriesLimitsTheAttempts(): void
    {
        $attemptCount = 0;
        $mockHttpClient = new MockHttpClient(static function () use (&$attemptCount): MockResponse {
            $attemptCount++;
            return new MockResponse('', ['http_code' => 503]);
        });
        $objectStorage = $this->createObjectStorage(
            new ObjectStorageSettings(...$this->getBaseSettings(), timeoutSeconds: 1.0, maxRetries: 0),
            $mockHttpClient
        );

        try {
            $objectStorage->putObject('thumb.jpg', 'jpeg-bytes');
            self::fail('a 503 must fail the put');
        } catch (InternalErrorException $internalErrorException) {
            self::assertStringContainsString('put of "thumb.jpg" failed', $internalErrorException->getMessage());
        }
        self::assertSame(1, $attemptCount, 'maxRetries 0: one attempt, no retry');
    }

    public function testHttpVersionIsReadAndReachesEveryRequest(): void
    {
        $this->setSetting('httpVersion', '1.1');
        $objectStorageSettings = ObjectStorageSettings::fromEnvironment(self::STORE_NAME);
        self::assertSame('1.1', $objectStorageSettings->httpVersion);
        self::assertTrue($objectStorageSettings->hasHttpClientSettings(), 'an HTTP version alone gives the store its own client');
        $this->setSetting('httpVersion', '2');
        self::assertSame('2.0', ObjectStorageSettings::fromEnvironment(self::STORE_NAME)->httpVersion);
        $this->setSetting('httpVersion', 'h2');
        self::assertNull(ObjectStorageSettings::fromEnvironment(self::STORE_NAME)->httpVersion, 'unknown: the client chooses');

        $recordedHttpVersions = [];
        $mockHttpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$recordedHttpVersions): MockResponse {
            $recordedHttpVersions[] = $options['http_version'];
            return new MockResponse('', ['http_code' => 200]);
        });
        $objectStorage = $this->createObjectStorage(new ObjectStorageSettings(...$this->getBaseSettings(), httpVersion: '1.1'), $mockHttpClient);
        $objectStorage->putObject('thumb.jpg', 'jpeg-bytes');
        self::assertSame(['1.1'], $recordedHttpVersions);
    }

    public function testRetryAfterATimeoutRunsOnANewConnection(): void
    {
        $createdTransportCount = 0;
        $attemptTransports = [];
        $objectStorage = new MockHttpClientS3CompatibleObjectStorage(
            new ObjectStorageSettings(...$this->getBaseSettings(), timeoutSeconds: 0.1, maxRetries: 3)
        );
        // every transport stands for one connection pool; the first one stalls: a transport error before any header,
        // as curl reports an idle timeout of a request that got no answer
        $objectStorage->mockHttpClientFactory = static function () use (&$createdTransportCount, &$attemptTransports): MockHttpClient {
            $transportNumber = ++$createdTransportCount;
            return new MockHttpClient(static function () use ($transportNumber, &$attemptTransports): MockResponse {
                $attemptTransports[] = $transportNumber;
                if ($transportNumber === 1) {
                    return new MockResponse('', ['error' => 'Idle timeout reached for "http://127.0.0.1:9/thumbs/thumb.jpg".']);
                }
                return new MockResponse('', ['http_code' => 200]);
            });
        };

        $objectStorage->putObject('thumb.jpg', 'jpeg-bytes', 'image/jpeg');

        self::assertSame([1, 2], $attemptTransports, 'the timed-out attempt ran on transport 1, the retry on a new transport 2');
    }

    public function testRetryAfterAnHttpErrorKeepsTheConnection(): void
    {
        $createdTransportCount = 0;
        $attemptTransports = [];
        $objectStorage = new MockHttpClientS3CompatibleObjectStorage(
            new ObjectStorageSettings(...$this->getBaseSettings(), timeoutSeconds: 1.0, maxRetries: 1)
        );
        $objectStorage->mockHttpClientFactory = static function () use (&$createdTransportCount, &$attemptTransports): MockHttpClient {
            $transportNumber = ++$createdTransportCount;
            $attemptNumber = 0;
            return new MockHttpClient(static function () use ($transportNumber, &$attemptNumber, &$attemptTransports): MockResponse {
                $attemptTransports[] = $transportNumber;
                return new MockResponse('', ['http_code' => ++$attemptNumber === 1 ? 503 : 200]);
            });
        };

        $objectStorage->putObject('thumb.jpg', 'jpeg-bytes');

        self::assertSame([1, 1], $attemptTransports, 'a 503 is an answer: the retry reuses the connection');
    }

    /** @return array<string, mixed> */
    protected function getBaseSettings(): array
    {
        return [
            'name' => self::STORE_NAME,
            'driver' => ObjectStorageSettings::DRIVER_S3,
            'endpoint' => 'http://127.0.0.1:9',
            'bucket' => 'thumbs',
            'accessKey' => 'ddd-test',
            'secretKey' => 'ddd-test-secret',
            'pathStyle' => true,
        ];
    }

    protected function createObjectStorage(ObjectStorageSettings $objectStorageSettings, ?MockHttpClient $mockHttpClient = null): MockHttpClientS3CompatibleObjectStorage
    {
        $objectStorage = new MockHttpClientS3CompatibleObjectStorage($objectStorageSettings);
        $objectStorage->mockHttpClient = $mockHttpClient ?? new MockHttpClient();
        return $objectStorage;
    }
}
