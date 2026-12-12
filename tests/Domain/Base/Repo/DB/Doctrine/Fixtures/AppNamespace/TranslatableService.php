<?php

declare(strict_types=1);

namespace App\Domain\Base\Services;

/**
 * Fixture: an application's override of Core's TranslatableService at the mirrored App name, registered under its own
 * id (getService() maps the Core class to it). Loaded with require_once by the test (no App autoloading in Core).
 */
class TranslatableService extends \DDD\Domain\Base\Services\TranslatableService
{
}
