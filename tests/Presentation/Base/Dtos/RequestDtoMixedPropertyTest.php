<?php

declare(strict_types=1);

namespace DDD\Tests\Presentation\Base\Dtos;

use DDD\Tests\Presentation\Base\Dtos\Fixtures\MixedPayloadProbeRequestDto;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A request DTO property typed `mixed` takes any JSON value of the body: a scalar as it is, a list and an object as
 * a PHP array (an object becomes an associative array, at every depth), null as null. Its strings are sanitized like
 * every other body string.
 */
class RequestDtoMixedPropertyTest extends TestCase
{
    protected function hydrateRequestDto(string $jsonBody): MixedPayloadProbeRequestDto
    {
        $request = Request::create('/probe', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $jsonBody);
        $mixedPayloadProbeRequestDto = new MixedPayloadProbeRequestDto();
        $mixedPayloadProbeRequestDto->setPropertiesFromRequest($request);
        return $mixedPayloadProbeRequestDto;
    }

    public function testAJsonObjectBecomesAnAssociativeArray(): void
    {
        $mixedPayloadProbeRequestDto = $this->hydrateRequestDto('{"payload": {"count": 2, "nested": {"flag": true}, "list": [1, {"a": "b"}]}}');
        $this->assertSame(['count' => 2, 'nested' => ['flag' => true], 'list' => [1, ['a' => 'b']]], $mixedPayloadProbeRequestDto->payload);
    }

    public function testAnEmptyJsonObjectBecomesAnEmptyArray(): void
    {
        $this->assertSame([], $this->hydrateRequestDto('{"payload": {}}')->payload);
    }

    public function testAListStaysAList(): void
    {
        $this->assertSame([1, 'two', null], $this->hydrateRequestDto('{"payload": [1, "two", null]}')->payload);
    }

    public function testScalarsStayAsTheyAre(): void
    {
        $this->assertSame(5, $this->hydrateRequestDto('{"payload": 5}')->payload);
        $this->assertSame(1.5, $this->hydrateRequestDto('{"payload": 1.5}')->payload);
        $this->assertTrue($this->hydrateRequestDto('{"payload": true}')->payload);
        $this->assertSame('text', $this->hydrateRequestDto('{"payload": "text"}')->payload);
        $this->assertNull($this->hydrateRequestDto('{"payload": null}')->payload);
    }

    public function testStringsAreSanitizedAtEveryDepth(): void
    {
        $mixedPayloadProbeRequestDto = $this->hydrateRequestDto('{"payload": {"note": "a <div> b", "items": ["<script>x</script>c"]}}');
        $this->assertSame(['note' => 'a <div> b</div>', 'items' => ['c']], $mixedPayloadProbeRequestDto->payload);
        $this->assertSame('a <div> b</div>', $this->hydrateRequestDto('{"payload": "a <div> b"}')->payload);
    }
}
