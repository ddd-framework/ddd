<?php

declare(strict_types=1);

namespace DDD\Tests\Presentation\Base\Dtos;

use DDD\Tests\Presentation\Base\Dtos\Fixtures\RawInputProbeRequestDto;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * `#[KeepRawInput]`: a JSON body string of such a property skips `Datafilter::sanitizeInput()` — at the top level, in a
 * nested value object, in an array of objects, for a whole class, and for everything below a marked property. Every
 * other body string is sanitized as before.
 */
class RequestDtoKeepRawInputTest extends TestCase
{
    protected const string MARKUP_PROMPT = 'write a <div> component & a <span class="x">label</span>';

    protected function hydrateRequestDto(array $body): RawInputProbeRequestDto
    {
        $request = Request::create('/probe', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body));
        $rawInputProbeRequestDto = new RawInputProbeRequestDto();
        $rawInputProbeRequestDto->setPropertiesFromRequest($request);
        return $rawInputProbeRequestDto;
    }

    public function testATopLevelPropertyKeepsItsStringByteExact(): void
    {
        $rawInputProbeRequestDto = $this->hydrateRequestDto(['prompt' => self::MARKUP_PROMPT]);
        $this->assertSame(self::MARKUP_PROMPT, $rawInputProbeRequestDto->prompt);
    }

    public function testAPropertyOfANestedValueObjectKeepsItsStringByteExact(): void
    {
        $rawInputProbeRequestDto = $this->hydrateRequestDto(['frame' => ['model' => '<synthetic>', 'label' => 'Answer <synthetic>']]);
        $this->assertSame('<synthetic>', $rawInputProbeRequestDto->frame->model);
        $this->assertSame('Answer ', $rawInputProbeRequestDto->frame->label);
    }

    public function testAPropertyOfEachObjectOfAnArrayKeepsItsStringByteExact(): void
    {
        $rawInputProbeRequestDto = $this->hydrateRequestDto(['messages' => [
            ['content' => self::MARKUP_PROMPT, 'author' => 'Ann <synthetic>'],
            ['content' => '<synthetic>', 'author' => 'Bo'],
        ]]);
        $this->assertCount(2, $rawInputProbeRequestDto->messages);
        $this->assertSame(self::MARKUP_PROMPT, $rawInputProbeRequestDto->messages[0]->content);
        $this->assertSame('Ann ', $rawInputProbeRequestDto->messages[0]->author);
        $this->assertSame('<synthetic>', $rawInputProbeRequestDto->messages[1]->content);
    }

    public function testTheClassLevelFormKeepsEveryPropertyOfTheClassByteExact(): void
    {
        $rawInputProbeRequestDto = $this->hydrateRequestDto(['rawObject' => ['text' => '<synthetic>', 'lines' => ['<div>', 'a & b']]]);
        $this->assertSame('<synthetic>', $rawInputProbeRequestDto->rawObject->text);
        $this->assertSame(['<div>', 'a & b'], $rawInputProbeRequestDto->rawObject->lines);
    }

    public function testEverythingBelowAMarkedPropertyStaysByteExact(): void
    {
        $rawInputProbeRequestDto = $this->hydrateRequestDto(['rawLabel' => ['text' => '<synthetic>'], 'label' => ['text' => '<synthetic>']]);
        $this->assertSame('<synthetic>', $rawInputProbeRequestDto->rawLabel->text);
        $this->assertSame('', $rawInputProbeRequestDto->label->text);
    }

    public function testAPropertyWithoutTheAttributeIsSanitizedAsBefore(): void
    {
        $rawInputProbeRequestDto = $this->hydrateRequestDto(['note' => 'write a <div> component', 'prompt' => '<synthetic>']);
        $this->assertSame('write a <div> component</div>', $rawInputProbeRequestDto->note);
        $this->assertSame('<synthetic>', $rawInputProbeRequestDto->prompt);
    }
}
