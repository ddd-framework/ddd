<?php

declare(strict_types=1);

namespace DDD\Tests\Presentation\Base\OpenApi\Pathes;

use DDD\Infrastructure\Reflection\ReflectionClass;
use DDD\Presentation\Base\Dtos\RedirectResponseDto;
use DDD\Presentation\Base\OpenApi\Pathes\Path;
use DDD\Presentation\Base\OpenApi\Pathes\PathResponse;
use DDD\Tests\Presentation\Base\OpenApi\Pathes\Fixtures\UnionReturnFirstResponseDto;
use DDD\Tests\Presentation\Base\OpenApi\Pathes\Fixtures\UnionReturnProbeController;
use DDD\Tests\Presentation\Base\OpenApi\Pathes\Fixtures\UnionReturnSecondResponseDto;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/** An action with a union return type is documented (oneOf per status) instead of breaking the whole document */
class PathUnionReturnTypeTest extends TestCase
{
    public function testTheResponseDtoClassesOfAnActionAreReadFromANamedAndFromAUnionReturnType(): void
    {
        self::assertSame([UnionReturnFirstResponseDto::class], $this->responseDtoClassNamesOf('answersOne'));
        self::assertSame([UnionReturnFirstResponseDto::class, UnionReturnSecondResponseDto::class], $this->responseDtoClassNamesOf('answersOneOfTwo'));
        self::assertSame([UnionReturnFirstResponseDto::class, RedirectResponseDto::class], $this->responseDtoClassNamesOf('answersOrRedirects'), 'null is left out');
        self::assertSame([], $this->responseDtoClassNamesOf('answersNothing'));
    }

    public function testTwoResponsesOfOneStatusBecomeOneResponseWhoseJsonSchemaIsOneOfBoth(): void
    {
        $firstReflectionClass = ReflectionClass::instance(UnionReturnFirstResponseDto::class);
        $secondReflectionClass = ReflectionClass::instance(UnionReturnSecondResponseDto::class);
        $pathResponse = (new PathResponse($firstReflectionClass))->withAlternative(new PathResponse($secondReflectionClass));

        $schema = $pathResponse->content['application/json']->schema;
        self::assertIsArray($schema);
        self::assertCount(2, $schema['oneOf']);
        self::assertStringContainsString('UnionReturnFirstResponseDto', $schema['oneOf'][0]['$ref']);
        self::assertStringContainsString('UnionReturnSecondResponseDto', $schema['oneOf'][1]['$ref']);
        self::assertSame("The first answer of an action with a union return type\n\nThe second answer of an action with a union return type", $pathResponse->description);

        $pathResponse->withAlternative(new PathResponse($secondReflectionClass));
        self::assertCount(2, $pathResponse->content['application/json']->schema['oneOf'], 'an alternative already listed is not repeated');
    }

    public function testOnlyAParameterOfOneClassNamesAClassAndNoOtherParameterBreaksTheDocument(): void
    {
        $parameters = (new ReflectionMethod(UnionReturnProbeController::class, 'takesParametersOfEveryKind'))->getParameters();
        self::assertSame(
            [UnionReturnFirstResponseDto::class, null, null, null],
            array_map(static fn (\ReflectionParameter $reflectionParameter): ?string => Path::getClassNameOfParameter($reflectionParameter), $parameters)
        );
    }

    /** @return string[] */
    protected function responseDtoClassNamesOf(string $methodName): array
    {
        return Path::getResponseDtoClassNamesOfMethod(new ReflectionMethod(UnionReturnProbeController::class, $methodName));
    }
}
