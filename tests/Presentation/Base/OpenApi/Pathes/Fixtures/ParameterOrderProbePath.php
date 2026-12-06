<?php

declare(strict_types=1);

namespace DDD\Tests\Presentation\Base\OpenApi\Pathes\Fixtures;

use DDD\Presentation\Base\OpenApi\Pathes\Path;

/** A path without a controller: only its parameters, to check their order */
class ParameterOrderProbePath extends Path
{
    public function __construct()
    {
    }

    /** @param string[] $routePathVariables */
    public function orderPathParametersByRouteTemplateForTest(array $routePathVariables): void
    {
        $this->orderPathParametersByRouteTemplate($routePathVariables);
    }
}
