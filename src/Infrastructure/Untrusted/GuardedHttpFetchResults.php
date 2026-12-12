<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Untrusted;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The results of {@see \DDD\Infrastructure\Services\GuardedHttpFetchService::fetchMultiple()}: one
 * {@see GuardedHttpFetchResult} per requested URL, in the order of the request (a URL asked twice has two results).
 *
 * @property GuardedHttpFetchResult[] $elements
 * @method GuardedHttpFetchResult[] getElements()
 * @method GuardedHttpFetchResult|null first()
 */
class GuardedHttpFetchResults extends ObjectSet
{
    /**
     * @param string $requestedUrl
     * @return GuardedHttpFetchResult|null the first result of that URL as it was requested
     */
    public function findByRequestedUrl(string $requestedUrl): ?GuardedHttpFetchResult
    {
        foreach ($this->getElements() as $guardedHttpFetchResult) {
            if ($guardedHttpFetchResult->requestedUrl === $requestedUrl) {
                return $guardedHttpFetchResult;
            }
        }
        return null;
    }

    /**
     * @return GuardedHttpFetchResults the results with a 2xx answer read, in order
     */
    public function getSuccessfulResults(): GuardedHttpFetchResults
    {
        $successfulGuardedHttpFetchResults = new static();
        foreach ($this->getElements() as $guardedHttpFetchResult) {
            if ($guardedHttpFetchResult->isSuccessful()) {
                $successfulGuardedHttpFetchResults->add($guardedHttpFetchResult);
            }
        }
        return $successfulGuardedHttpFetchResults;
    }
}
