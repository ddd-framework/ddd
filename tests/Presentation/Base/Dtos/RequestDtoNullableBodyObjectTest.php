<?php

declare(strict_types=1);

namespace DDD\Tests\Presentation\Base\Dtos;

use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Reflection\ClassWithNamespace;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;
use DDD\Presentation\Base\OpenApi\Components\Schema;
use DDD\Presentation\Base\OpenApi\Document;
use DDD\Tests\Presentation\Base\Dtos\Fixtures\NullableBodyObjectProbeRequestDto;
use DDD\Tests\Presentation\Base\OpenApi\Components\Fixtures\NullableReferenceProbeValueObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouteCollection;

/**
 * A body object whose declared type allows null: the request schema offers `null` only where RequestDto accepts it.
 * A required body parameter refuses `null` as missing (400) and keeps the plain `$ref`; a property that is only
 * `#[Required]` takes `null` and is documented as `allOf` + `nullable`.
 */
class RequestDtoNullableBodyObjectTest extends TestCase
{
    protected function buildJsonRequest(string $body): Request
    {
        return Request::create('/probe', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);
    }

    /** @return array<string, mixed> the serialized request body schema's properties */
    protected function buildSerializedRequestProperties(): array
    {
        $routeCollection = new RouteCollection();
        new Document($routeCollection);
        $classWithNamespace = new ClassWithNamespace(NullableBodyObjectProbeRequestDto::class);
        $schema = new Schema($classWithNamespace, Parameter::BODY);
        $schema->buildSchema();
        return json_decode(json_encode($schema->toObject(forPersistence: false)), true)['properties'];
    }

    public function testARequiredBodyParameterSentAsNullIsRefusedAsMissing(): void
    {
        $requestDto = new NullableBodyObjectProbeRequestDto();
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Property "acknowledgment" is missing');
        $requestDto->setPropertiesFromRequest($this->buildJsonRequest('{"acknowledgment": null}'));
    }

    public function testARequiredBodyParameterKeepsThePlainReferenceInTheRequestSchema(): void
    {
        $valueObjectClassWithNamespace = new ClassWithNamespace(NullableReferenceProbeValueObject::class);
        $acknowledgment = $this->buildSerializedRequestProperties()['acknowledgment'];
        $this->assertSame(Document::getInstance()->components->getSchemaRefForClass($valueObjectClassWithNamespace), $acknowledgment['$ref']);
        $this->assertArrayNotHasKey('allOf', $acknowledgment);
    }

    public function testARequiredOnlyBodyObjectSentAsNullIsHydratedAsNullAndDocumentedNullable(): void
    {
        $requestDto = new NullableBodyObjectProbeRequestDto();
        $requestDto->setPropertiesFromRequest($this->buildJsonRequest('{"acknowledgment": {"reference": "a"}, "confirmation": null}'));
        $this->assertSame('a', $requestDto->acknowledgment->reference);
        $this->assertNull($requestDto->confirmation);

        $confirmation = $this->buildSerializedRequestProperties()['confirmation'];
        $this->assertArrayHasKey('allOf', $confirmation);
        $this->assertTrue($confirmation['nullable']);
        $this->assertArrayNotHasKey('$ref', $confirmation);
    }
}
