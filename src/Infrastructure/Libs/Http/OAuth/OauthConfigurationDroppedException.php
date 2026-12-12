<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Libs\Http\OAuth;

use RuntimeException;

/**
 * The OAuth configuration of {@see \DDD\Domain\Common\Services\OauthHttpClientService} was dropped because the active
 * database scope changed to another scope (its tokens belonged to the previous tenant). The client refuses every use —
 * no request goes out unauthenticated — until {@see \DDD\Domain\Common\Services\OauthHttpClientService::setOauthConfig()}
 * runs again.
 */
class OauthConfigurationDroppedException extends RuntimeException
{
}
