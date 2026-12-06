<?php

declare(strict_types=1);

namespace DDD\Tests\Presentation\Base\OpenApi\Pathes\Fixtures;

use DDD\Presentation\Base\Dtos\RedirectResponseDto;

/** Actions with the return types the documenter must read (never routed) */
class UnionReturnProbeController
{
    public function answersOne(): UnionReturnFirstResponseDto
    {
        return new UnionReturnFirstResponseDto();
    }

    public function answersOneOfTwo(): UnionReturnFirstResponseDto|UnionReturnSecondResponseDto
    {
        return new UnionReturnSecondResponseDto();
    }

    public function answersOrRedirects(): UnionReturnFirstResponseDto|RedirectResponseDto|null
    {
        return null;
    }

    public function answersNothing(): void
    {
    }

    public function takesParametersOfEveryKind(UnionReturnFirstResponseDto $namedParameter, int|string $unionParameter, $untypedParameter, ?int $builtinParameter): void
    {
    }
}
