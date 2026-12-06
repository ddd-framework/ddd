<?php

declare(strict_types=1);

namespace DDD\Tests\Presentation\Base\OpenApi\Pathes;

use DDD\Presentation\Base\OpenApi\Attributes\Parameter;
use DDD\Presentation\Base\OpenApi\Pathes\PathParameter;
use DDD\Tests\Presentation\Base\OpenApi\Pathes\Fixtures\ParameterOrderProbePath;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Route;

/** A placeholder of the controller's class route that no request DTO declares is still a documented path parameter */
class PathUndeclaredRoutePathVariableTest extends TestCase
{
    public function testThePlaceholderIsARequiredPathParameterTypedByItsRequirement(): void
    {
        $route = new Route('/locations/{locationId}/files/{slug}', [], ['locationId' => '\d+', 'slug' => '[a-z-]+']);

        $locationParameter = PathParameter::forUndeclaredRoutePathVariable('locationId', $route);
        self::assertSame(Parameter::PATH, $locationParameter->in);
        self::assertTrue($locationParameter->required);
        self::assertSame('integer', $locationParameter->schema->type);
        self::assertNull($locationParameter->schema->pattern);

        $slugParameter = PathParameter::forUndeclaredRoutePathVariable('slug', $route);
        self::assertSame('string', $slugParameter->schema->type);
        self::assertSame('^(?:[a-z-]+)$', $slugParameter->schema->pattern);
        self::assertSame('^(?:en|de)$', PathParameter::forUndeclaredRoutePathVariable('_locale', new Route('/{_locale}', [], ['_locale' => 'en|de']))->schema->pattern, 'alternatives stay inside the anchors');
        self::assertSame('integer', PathParameter::forUndeclaredRoutePathVariable('page', new Route('/{page}', [], ['page' => '[1-9][0-9]*']))->schema->type);

        $serialized = json_decode(json_encode($slugParameter->toObject(forPersistence: false)), true);
        self::assertSame('slug', $serialized['name']);
        self::assertSame('path', $serialized['in']);
        self::assertSame('string', $serialized['schema']['type']);
    }

    public function testTheFrameworksIdDefaultIsAnIntegerAndPathParametersFollowTheTemplate(): void
    {
        $route = new Route('/locations/{locationId}/files/{source}/{id}', [], ['locationId' => '\d*', 'source' => '[a-z]+', 'id' => '[A-Za-z0-9_-]+']);
        self::assertSame('integer', PathParameter::forUndeclaredRoutePathVariable('locationId', $route)->schema->type);

        $path = new ParameterOrderProbePath();
        $queryParameter = PathParameter::forUndeclaredRoutePathVariable('variant', $route);
        $queryParameter->in = 'query';
        foreach ([PathParameter::forUndeclaredRoutePathVariable('source', $route), $queryParameter, PathParameter::forUndeclaredRoutePathVariable('id', $route), PathParameter::forUndeclaredRoutePathVariable('locationId', $route)] as $pathParameter) {
            $path->addParamter($pathParameter);
        }
        $path->orderPathParametersByRouteTemplateForTest($route->compile()->getPathVariables());

        self::assertSame(['locationId', 'source', 'id', 'variant'], array_map(static fn (PathParameter $parameter): ?string => $parameter->name, $path->parameters));
    }

    public function testAPlaceholderWithoutRequirementIsAPlainString(): void
    {
        $pathParameter = PathParameter::forUndeclaredRoutePathVariable('locationId', new Route('/locations/{locationId}'));

        self::assertSame('string', $pathParameter->schema->type);
        self::assertNull($pathParameter->schema->pattern);
    }
}
