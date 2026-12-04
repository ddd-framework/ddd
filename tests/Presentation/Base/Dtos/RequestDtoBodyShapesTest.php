<?php

declare(strict_types=1);

namespace DDD\Tests\Presentation\Base\Dtos;

use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Tests\Presentation\Base\Dtos\Fixtures\JsonBodyProbeRequestDto;
use DDD\Tests\Presentation\Base\Dtos\Fixtures\PathOnlyProbeRequestDto;
use DDD\Tests\Presentation\Base\Dtos\Fixtures\RawBodyProbeChildRequestDto;
use DDD\Tests\Presentation\Base\Dtos\Fixtures\RawBodyProbeRequestDto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Which JSON bodies set properties of a request DTO: only a JSON object, never the body of a DTO with
 * #[RawRequestBody] (the content of a file), and no other JSON value ever ends in a TypeError.
 */
class RequestDtoBodyShapesTest extends TestCase
{
    /** null: no Content-Type header */
    public const array CONTENT_TYPES = ['application/octet-stream', 'application/json', 'text/plain', null];

    /** @return array<string, array{0: string}> bodies a file may hold */
    public static function provideFileBodies(): array
    {
        return [
            'number' => ['12345'],
            'true' => ['true'],
            'false' => ['false'],
            'string' => ['"text"'],
            'list' => ['[1,2]'],
            'empty list' => ['[]'],
            'object naming DTO properties' => ['{"driveBlobId": 999, "partNumber": 5, "parts": ["x"], "noCache": true, "outputFormat": "llm"}'],
            'object with a property of the wrong type' => ['{"parts": "not a list"}'],
            'empty body' => [''],
            'binary' => ["\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\xff\xfe{\"driveBlobId\":1}"],
        ];
    }

    /** @return array<string, array{0: string, 1: string|null}> */
    public static function provideFileBodiesWithContentTypes(): array
    {
        $cases = [];
        foreach (static::provideFileBodies() as $bodyName => [$body]) {
            foreach (static::CONTENT_TYPES as $contentType) {
                $cases[$bodyName . ' as ' . ($contentType ?? 'no Content-Type')] = [$body, $contentType];
            }
        }
        return $cases;
    }

    protected function buildRequest(string $body, ?string $contentType, int $driveBlobId = 7, ?int $partNumber = 2): Request
    {
        $server = $contentType !== null ? ['CONTENT_TYPE' => $contentType] : [];
        $request = Request::create('/workingCopies/blobs/' . $driveBlobId . '/parts/' . $partNumber, 'PUT', [], [], [], $server, $body);
        if ($contentType === null) {
            $request->headers->remove('Content-Type');
        }
        $request->attributes->set('driveBlobId', $driveBlobId);
        if ($partNumber !== null) {
            $request->attributes->set('partNumber', $partNumber);
        }
        return $request;
    }

    /** @dataProvider provideFileBodiesWithContentTypes */
    #[DataProvider('provideFileBodiesWithContentTypes')]
    public function testARawBodyNeverSetsAPropertyWhateverTheContentType(string $body, ?string $contentType): void
    {
        $request = $this->buildRequest($body, $contentType);
        $requestDto = new RawBodyProbeRequestDto();
        $requestDto->setPropertiesFromRequest($request);

        self::assertSame(7, $requestDto->driveBlobId, 'the path names the blob, never the content of the file');
        self::assertSame(2, $requestDto->partNumber);
        self::assertNull($requestDto->parts);
        self::assertFalse($requestDto->noCache);
        self::assertNull($requestDto->outputFormat);
        self::assertSame($body, stream_get_contents($request->getContent(true)), 'the body is still there for the controller');
    }

    /** @dataProvider provideFileBodiesWithContentTypes */
    #[DataProvider('provideFileBodiesWithContentTypes')]
    public function testARawBodyIsInheritedBySubclasses(string $body, ?string $contentType): void
    {
        $requestDto = new RawBodyProbeChildRequestDto();
        $requestDto->setPropertiesFromRequest($this->buildRequest($body, $contentType));

        self::assertTrue(RawBodyProbeChildRequestDto::hasRawRequestBody());
        self::assertSame(7, $requestDto->driveBlobId);
        self::assertSame(2, $requestDto->partNumber);
    }

    public function testAMultipartBodyOfARawDtoIsNotReadEither(): void
    {
        $request = Request::create('/upload', 'PUT', ['body' => '{"driveBlobId": 999}'], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=x']);
        $request->attributes->set('driveBlobId', 7);
        $requestDto = new RawBodyProbeRequestDto();
        $requestDto->setPropertiesFromRequest($request);
        self::assertSame(7, $requestDto->driveBlobId);
    }

    /** @return array<string, array{0: string}> JSON values that are no object and no empty list */
    public static function provideNonObjectJsonBodies(): array
    {
        return ['number' => ['12345'], 'true' => ['true'], 'false' => ['false'], 'zero' => ['0'], 'string' => ['"text"'], 'list' => ['[1,2]']];
    }

    /** @dataProvider provideNonObjectJsonBodies */
    #[DataProvider('provideNonObjectJsonBodies')]
    public function testANonObjectBodyIsIgnoredByADtoWithoutBodyParameters(string $body): void
    {
        foreach (['application/json', 'text/plain', null] as $contentType) {
            $requestDto = new PathOnlyProbeRequestDto();
            $requestDto->setPropertiesFromRequest($this->buildRequest($body, $contentType, partNumber: null));
            self::assertSame(7, $requestDto->driveBlobId);
        }
    }

    /** @dataProvider provideNonObjectJsonBodies */
    #[DataProvider('provideNonObjectJsonBodies')]
    public function testANonObjectBodyIsABadRequestForADtoThatReadsABody(string $body): void
    {
        foreach (['application/json', 'text/plain', null] as $contentType) {
            $requestDto = new JsonBodyProbeRequestDto();
            try {
                $requestDto->setPropertiesFromRequest($this->buildRequest($body, $contentType, partNumber: null));
                self::fail('a ' . $body . ' body was accepted');
            } catch (BadRequestException $badRequestException) {
                self::assertStringContainsString('must be a JSON object', $badRequestException->getMessage());
            }
        }
    }

    public function testAnEmptyListOrNullOrNoBodyStaysAnEmptyBody(): void
    {
        foreach (['[]', 'null', ''] as $body) {
            $requestDto = new JsonBodyProbeRequestDto();
            $requestDto->setPropertiesFromRequest($this->buildRequest($body, 'application/json', partNumber: null));
            self::assertNull($requestDto->comment);
            self::assertSame(7, $requestDto->driveBlobId);
        }
    }

    public function testAJsonObjectStillSetsItsProperties(): void
    {
        $requestDto = new JsonBodyProbeRequestDto();
        $requestDto->setPropertiesFromRequest($this->buildRequest('{"comment": "hello"}', 'application/json', partNumber: null));
        self::assertSame('hello', $requestDto->comment);

        // unchanged behaviour of a DTO without #[RawRequestBody]: a JSON object still sets any of its properties
        $pathOnlyRequestDto = new PathOnlyProbeRequestDto();
        $pathOnlyRequestDto->setPropertiesFromRequest($this->buildRequest('{"noCache": true}', 'application/json', partNumber: null));
        self::assertTrue($pathOnlyRequestDto->noCache);
    }

    public function testOnlyAnAttributedDtoHasARawBody(): void
    {
        self::assertTrue(RawBodyProbeRequestDto::hasRawRequestBody());
        self::assertFalse(PathOnlyProbeRequestDto::hasRawRequestBody());
        self::assertFalse(RequestDto::hasRawRequestBody());
        self::assertTrue(JsonBodyProbeRequestDto::hasBodyParameters());
        self::assertFalse(PathOnlyProbeRequestDto::hasBodyParameters());
    }
}
