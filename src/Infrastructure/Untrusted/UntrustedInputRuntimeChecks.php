<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Untrusted;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The result of a runtime check of the untrusted-input rule.
 *
 * @property UntrustedInputRuntimeCheck[] $elements
 * @method UntrustedInputRuntimeCheck[] getElements()
 */
class UntrustedInputRuntimeChecks extends ObjectSet
{
    /**
     * @return bool true when every check is SAFE or UNAVAILABLE (an optional capability missing is no risk)
     */
    public function isSafe(): bool
    {
        foreach ($this->getElements() as $untrustedInputRuntimeCheck) {
            if ($untrustedInputRuntimeCheck->status !== UntrustedInputRuntimeCheck::STATUS_SAFE
                && $untrustedInputRuntimeCheck->status !== UntrustedInputRuntimeCheck::STATUS_UNAVAILABLE
            ) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return bool true when an optional capability is not installed (a check with status UNAVAILABLE)
     */
    public function hasUnavailableCapabilities(): bool
    {
        foreach ($this->getElements() as $untrustedInputRuntimeCheck) {
            if ($untrustedInputRuntimeCheck->status === UntrustedInputRuntimeCheck::STATUS_UNAVAILABLE) {
                return true;
            }
        }
        return false;
    }
}
