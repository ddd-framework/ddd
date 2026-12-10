<?php

declare(strict_types=1);

namespace DDD\Tests\Presentation\Base\OpenApi\Components;

use DDD\Infrastructure\Reflection\ClassWithNamespace;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;
use DDD\Presentation\Base\OpenApi\Components\Schema;
use DDD\Presentation\Base\OpenApi\Document;
use DDD\Tests\Presentation\Base\OpenApi\Components\Fixtures\NullableReferenceProbeResponseDto;
use DDD\Tests\Presentation\Base\OpenApi\Components\Fixtures\NullableReferenceProbeValueObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\RouteCollection;

/**
 * OpenAPI 3.0 ignores every sibling of a `$ref`: a required object property whose value may be null is documented as
 * `allOf: [{$ref}], nullable: true`, every other object property keeps the plain `$ref`.
 */
class SchemaNullableReferenceTest extends TestCase
{
    protected string $valueObjectRef;

    protected function setUp(): void
    {
        $routeCollection = new RouteCollection();
        $document = new Document($routeCollection);
        $valueObjectClassWithNamespace = new ClassWithNamespace(NullableReferenceProbeValueObject::class);
        $this->valueObjectRef = $document->components->getSchemaRefForClass($valueObjectClassWithNamespace);
    }

    /** @return array<string, mixed> the serialized schema of the probe's properties, as the document emits them */
    protected function buildSerializedProperties(): array
    {
        $classWithNamespace = new ClassWithNamespace(NullableReferenceProbeResponseDto::class);
        $schema = new Schema($classWithNamespace, Parameter::RESPONSE);
        $schema->buildSchema();
        return json_decode(json_encode($schema->toObject(forPersistence: false)), true)['properties'];
    }

    public function testARequiredNullableObjectPropertyWrapsItsReferenceInAllOf(): void
    {
        $properties = $this->buildSerializedProperties();
        foreach (['acknowledgment' => 'The acknowledgment, null while none was given', 'confirmation' => 'The confirmation, null while none was given'] as $propertyName => $description) {
            $this->assertSame([['$ref' => $this->valueObjectRef]], $properties[$propertyName]['allOf'], $propertyName);
            $this->assertTrue($properties[$propertyName]['nullable'], $propertyName);
            $this->assertSame($description, $properties[$propertyName]['description'], $propertyName);
            $this->assertArrayNotHasKey('$ref', $properties[$propertyName], $propertyName);
            $this->assertArrayNotHasKey('type', $properties[$propertyName], $propertyName);
        }
    }

    public function testARequiredNullableObjectPropertyWithNotNullKeepsThePlainReference(): void
    {
        $receipt = $this->buildSerializedProperties()['receipt'];
        $this->assertSame($this->valueObjectRef, $receipt['$ref']);
        $this->assertArrayNotHasKey('allOf', $receipt);
    }

    public function testAnOptionalNullableObjectPropertyKeepsThePlainReference(): void
    {
        $note = $this->buildSerializedProperties()['note'];
        $this->assertSame($this->valueObjectRef, $note['$ref']);
        $this->assertArrayNotHasKey('allOf', $note);
    }

    public function testARequiredNonNullableObjectPropertyKeepsThePlainReference(): void
    {
        $record = $this->buildSerializedProperties()['record'];
        $this->assertSame(['$ref' => $this->valueObjectRef], $record);
    }

    public function testARequiredNullablePropertyOfAClassExposedAsAReferenceWrapsItInAllOf(): void
    {
        $properties = $this->buildSerializedProperties();
        $settlement = $properties['settlement'];
        $this->assertSame([['$ref' => $this->valueObjectRef]], $settlement['allOf']);
        $this->assertTrue($settlement['nullable']);
        $this->assertSame('The settlement, exposed as its inner object, null while none was given', $settlement['description']);
        $this->assertArrayNotHasKey('$ref', $settlement);
        $this->assertArrayNotHasKey('type', $settlement);

        $optionalSettlement = $properties['optionalSettlement'];
        $this->assertSame($this->valueObjectRef, $optionalSettlement['$ref']);
        $this->assertArrayNotHasKey('allOf', $optionalSettlement);
    }

    public function testARequiredNullableScalarIsUnchanged(): void
    {
        $remark = $this->buildSerializedProperties()['remark'];
        $this->assertSame('string', $remark['type']);
        $this->assertTrue($remark['nullable']);
        $this->assertArrayNotHasKey('allOf', $remark);
    }
}
