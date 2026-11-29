<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\ObjectStorage;

use DDD\Infrastructure\ObjectStorage\ObjectStorageByteRange;
use DDD\Infrastructure\ObjectStorage\ObjectStorageSettings;
use DDD\Tests\Infrastructure\ObjectStorage\Fixtures\MockHttpClientS3CompatibleObjectStorage;
use ArrayObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Reading an object into a file or as chunks keeps no local copy of the body: one signed GET with `buffer: false`,
 * read chunk by chunk (through async-aws' body the object lay on the disk twice more: the response buffer and the
 * php://temp copy of `ResultStream::getChunks()`).
 */
class S3CompatibleObjectStorageSaveToFileTest extends TestCase
{
    protected string $targetFilePath;

    protected function setUp(): void
    {
        $this->targetFilePath = (string)tempnam(sys_get_temp_dir(), 'ddd-save-to-file-test-');
    }

    protected function tearDown(): void
    {
        @unlink($this->targetFilePath);
    }

    protected function createObjectStorage(MockHttpClient $mockHttpClient, ?string $httpVersion = null): MockHttpClientS3CompatibleObjectStorage
    {
        $objectStorage = new MockHttpClientS3CompatibleObjectStorage(new ObjectStorageSettings(
            name: 'save-to-file-test',
            driver: ObjectStorageSettings::DRIVER_S3,
            endpoint: 'http://127.0.0.1:9',
            bucket: 'files',
            accessKey: 'ddd-test',
            secretKey: 'ddd-test-secret',
            prefix: 'tenant/',
            pathStyle: true,
            timeoutSeconds: 5.0,
            maxRetries: 0,
            httpVersion: $httpVersion,
        ));
        $objectStorage->mockHttpClient = $mockHttpClient;
        return $objectStorage;
    }

    public function testTheObjectIsStreamedIntoTheFileWithoutAResponseBuffer(): void
    {
        $chunks = [str_repeat('a', 300000), str_repeat('b', 300000), str_repeat('c', 123)];
        $recordedRequests = [];
        $mockHttpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$recordedRequests, $chunks): MockResponse {
            $recordedRequests[] = ['method' => $method, 'url' => $url, 'buffer' => $options['buffer'] ?? true];
            return new MockResponse($chunks, ['http_code' => 200]);
        });
        $objectStorage = $this->createObjectStorage($mockHttpClient);

        self::assertTrue($objectStorage->saveObjectToFile('drive/blob-1', $this->targetFilePath));
        self::assertSame(implode('', $chunks), file_get_contents($this->targetFilePath));
        self::assertCount(1, $recordedRequests);
        self::assertSame('GET', $recordedRequests[0]['method']);
        // the HTTP client keeps no copy of the body: no response buffer (php://temp) holding the whole object
        self::assertFalse($recordedRequests[0]['buffer']);
        self::assertStringContainsString('/files/tenant/drive/blob-1', $recordedRequests[0]['url']);
    }

    public function testAMissingObjectIsFalseAndLeavesTheFileAlone(): void
    {
        $mockHttpClient = new MockHttpClient(static fn (): MockResponse => new MockResponse(
            '<?xml version="1.0"?><Error><Code>NoSuchKey</Code></Error>',
            ['http_code' => 404]
        ));
        $objectStorage = $this->createObjectStorage($mockHttpClient);
        file_put_contents($this->targetFilePath, 'before');

        self::assertFalse($objectStorage->saveObjectToFile('drive/missing', $this->targetFilePath));
        self::assertSame('before', file_get_contents($this->targetFilePath));
    }

    public function testAFailingStoreIsAnErrorNotAnEmptyFile(): void
    {
        $mockHttpClient = new MockHttpClient(static fn (): MockResponse => new MockResponse('<Error><Code>InternalError</Code></Error>', ['http_code' => 500]));
        $objectStorage = $this->createObjectStorage($mockHttpClient);

        $this->expectExceptionMessageMatches('/stream of "drive\/blob-2" failed/');
        $objectStorage->saveObjectToFile('drive/blob-2', $this->targetFilePath);
    }

    public function testRangedChunksComeWithoutAResponseBuffer(): void
    {
        $recordedBuffers = [];
        $mockHttpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$recordedBuffers): MockResponse {
            $recordedBuffers[] = $options['buffer'] ?? true;
            return new MockResponse(['cdef', 'gh'], ['http_code' => 206]);
        });
        $objectStorage = $this->createObjectStorage($mockHttpClient);

        $chunks = $objectStorage->readObjectChunks('files/a.bin', ObjectStorageByteRange::fromFirstAndLastByte(2, 7), 3);
        self::assertSame(['cde', 'fgh'], iterator_to_array($chunks, false));
        self::assertSame([false], $recordedBuffers);
    }

    /**
     * A ranged read for a client download (`ObjectStorageStreamResponseDto` answers 206 with its own Content-Range from
     * the head): the store gets the Range header unsigned, the request is signed SigV4 in the query (credential, date,
     * signed header `host`, signature) instead of an Authorization header, and only the range comes back.
     */
    public function testARangedReadIsASignedGetWithTheRangeAndAnswersTheRangeOnly(): void
    {
        $recordedRequest = [];
        $mockHttpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$recordedRequest): MockResponse {
            $recordedRequest = ['method' => $method, 'url' => $url, 'headers' => $options['headers']];
            return new MockResponse(['234', '56'], ['http_code' => 206, 'response_headers' => ['content-range' => 'bytes 2-6/100', 'content-length' => '5']]);
        });
        $objectStorage = $this->createObjectStorage($mockHttpClient);

        $chunks = $objectStorage->readObjectChunks('drive/blob-3', ObjectStorageByteRange::fromFirstAndLastByte(2, 6));
        self::assertSame('23456', implode('', iterator_to_array($chunks, false)));

        self::assertSame('GET', $recordedRequest['method']);
        $headers = implode("\n", $recordedRequest['headers']);
        self::assertMatchesRegularExpression('/^range: bytes=2-6$/mi', $headers);
        self::assertDoesNotMatchRegularExpression('/^authorization:/mi', $headers);
        parse_str((string)parse_url($recordedRequest['url'], PHP_URL_QUERY), $query);
        self::assertSame('/files/tenant/drive/blob-3', parse_url($recordedRequest['url'], PHP_URL_PATH));
        self::assertSame('AWS4-HMAC-SHA256', $query['X-Amz-Algorithm'] ?? null);
        self::assertMatchesRegularExpression('#^ddd-test/\d{8}/us-east-1/s3/aws4_request$#', (string)($query['X-Amz-Credential'] ?? ''));
        self::assertSame('host', $query['X-Amz-SignedHeaders'] ?? null);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string)($query['X-Amz-Signature'] ?? ''));
        // the settings carry no session token, so neither the SDK nor this path sends X-Amz-Security-Token
        self::assertArrayNotHasKey('X-Amz-Security-Token', $query);
    }

    public function testAStoreThatIgnoresTheRangeIsAnErrorNotTheWholeObject(): void
    {
        $mockHttpClient = new MockHttpClient(static fn (): MockResponse => new MockResponse('the whole object', ['http_code' => 200]));
        $objectStorage = $this->createObjectStorage($mockHttpClient);

        $this->expectExceptionMessageMatches('/answered 200 to a range request/');
        $objectStorage->readObjectChunks('drive/blob-4', ObjectStorageByteRange::fromFirstAndLastByte(0, 3));
    }

    /** A refused or missing object is known before the first byte: 404 is null, 403 an exception, never a partial body */
    public function testStoreErrorsComeBeforeAnyByte(): void
    {
        $missing = $this->createObjectStorage(new MockHttpClient(static fn (): MockResponse => new MockResponse('<Error><Code>NoSuchKey</Code></Error>', ['http_code' => 404])));
        self::assertNull($missing->readObjectChunks('drive/missing'));

        $refused = $this->createObjectStorage(new MockHttpClient(static fn (): MockResponse => new MockResponse('<Error><Code>AccessDenied</Code></Error>', ['http_code' => 403])));
        try {
            $refused->readObjectChunks('drive/refused');
            self::fail('a 403 must throw before any chunk');
        } catch (\Throwable $throwable) {
            self::assertStringContainsString('stream of "drive/refused" failed', $throwable->getMessage());
            self::assertStringContainsString('HTTP status 403', $throwable->getMessage());
        }
    }

    /** A client that goes away stops the read: the rest of the object is not fetched from the store */
    public function testAReaderThatStopsEarlyStopsTheDownload(): void
    {
        $mockHttpClient = new MockHttpClient(static fn (): MockResponse => new MockResponse(array_fill(0, 50, str_repeat('x', 1000)), ['http_code' => 200]));
        // records the transport's response, so the test sees whether it was cancelled
        $recordedResponses = new ArrayObject();
        $recordingHttpClient = new class ($mockHttpClient, $recordedResponses) implements HttpClientInterface {
            use DecoratorTrait;

            // shared by the clones withOptions() makes
            public function __construct(HttpClientInterface $client, public ArrayObject $recordedResponses)
            {
                $this->client = $client;
            }

            public function request(string $method, string $url, array $options = []): ResponseInterface
            {
                $response = $this->client->request($method, $url, $options);
                $this->recordedResponses->append($response);
                return $response;
            }
        };
        $objectStorage = $this->createObjectStorage($mockHttpClient);
        $objectStorage->mockHttpClientFactory = static fn () => $recordingHttpClient;

        $chunks = $objectStorage->readObjectChunks('drive/blob-5', null, 1000);
        foreach ($chunks as $chunk) {
            break;
        }
        self::assertNotTrue($recordedResponses[0]->getInfo('canceled'));
        unset($chunks);
        gc_collect_cycles();

        self::assertTrue($recordedResponses[0]->getInfo('canceled'));
    }

    public function testAReaderThatReadsToTheEndDoesNotCancel(): void
    {
        $mockHttpClient = new MockHttpClient(static fn (): MockResponse => new MockResponse(['ab', 'cd'], ['http_code' => 200]));
        $recordedResponses = new ArrayObject();
        $recordingHttpClient = new class ($mockHttpClient, $recordedResponses) implements HttpClientInterface {
            use DecoratorTrait;

            // shared by the clones withOptions() makes
            public function __construct(HttpClientInterface $client, public ArrayObject $recordedResponses)
            {
                $this->client = $client;
            }

            public function request(string $method, string $url, array $options = []): ResponseInterface
            {
                $response = $this->client->request($method, $url, $options);
                $this->recordedResponses->append($response);
                return $response;
            }
        };
        $objectStorage = $this->createObjectStorage($mockHttpClient);
        $objectStorage->mockHttpClientFactory = static fn () => $recordingHttpClient;

        self::assertSame('abcd', implode('', iterator_to_array($objectStorage->readObjectChunks('drive/blob-7', null, 10), false)));
        self::assertNotTrue($recordedResponses[0]->getInfo('canceled'));
    }

    public function testTheHttpVersionOfTheSettingsIsUsed(): void
    {
        $recordedHttpVersions = [];
        $mockHttpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$recordedHttpVersions): MockResponse {
            $recordedHttpVersions[] = $options['http_version'] ?? null;
            return new MockResponse('abc', ['http_code' => 200]);
        });
        $objectStorage = $this->createObjectStorage($mockHttpClient, ObjectStorageSettings::HTTP_VERSION_1_1);

        self::assertTrue($objectStorage->saveObjectToFile('drive/blob-6', $this->targetFilePath));
        self::assertSame([ObjectStorageSettings::HTTP_VERSION_1_1], $recordedHttpVersions);
    }
}
