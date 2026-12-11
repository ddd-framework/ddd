<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Cache;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Common\Entities\Charts\TimeInterval;
use DDD\Domain\Common\Services\IssuesTrendService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Quota\QuotaContext;
use DDD\Infrastructure\Quota\QuotaKeyResolver;
use DDD\Infrastructure\Quota\QuotaKeyStrategy;
use DDD\Presentation\Base\Router\RouteAttributes\RequestCache;
use DDD\Symfony\EventListeners\RequestCacheSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Shared caches whose content belongs to a database put the active scope in their keys: the response cache, the issues
 * trend and the quota subjects of a database. Without an active scope every key is byte-identical to before.
 */
class ScopedCacheKeysTest extends TestCase
{
    protected function tearDown(): void
    {
        EntityManagerFactory::setActiveScope(null);
    }

    protected function buildRequestCacheKey(): string
    {
        $requestCacheSubscriber = new class () extends RequestCacheSubscriber {
            public function buildKeyForTest(Request $request, RequestCache $requestCache): string
            {
                return $this->makeCacheKey($request, $requestCache);
            }
        };
        return $requestCacheSubscriber->buildKeyForTest(
            Request::create('/public/menu?b=2&a=1'),
            new RequestCache(ttl: 60, considerCurrentAuthAccountForCacheKey: false)
        );
    }

    public function testTheResponseCacheKeyCarriesTheScope(): void
    {
        $this->assertSame('req_cache_' . md5('GET_/public/menu?a=1&b=2'), $this->buildRequestCacheKey(), 'unchanged without a scope');
        EntityManagerFactory::setActiveScope('TENANT_A');
        $tenantAKey = $this->buildRequestCacheKey();
        EntityManagerFactory::setActiveScope('TENANT_B');
        $this->assertNotSame($tenantAKey, $this->buildRequestCacheKey());
        EntityManagerFactory::setActiveScope('TENANT_B', 'g2');
        $this->assertNotSame($tenantAKey, $this->buildRequestCacheKey());
    }

    public function testTheIssuesTrendCacheKeyCarriesTheScope(): void
    {
        $issuesTrendService = new IssuesTrendService();
        $closedInterval = new TimeInterval(DateTime::fromTimestamp(1700000000), DateTime::fromTimestamp(1700003600));
        $unscopedKey = $issuesTrendService->buildTrendCacheKey(['prod'], 'abc', $closedInterval, 60);
        $this->assertSame(
            IssuesTrendService::CACHE_KEY_PREFIX . md5('prod|abc|1699999980|1700003580|60'),
            $unscopedKey,
            'unchanged without a scope'
        );
        EntityManagerFactory::setActiveScope('TENANT_A');
        $tenantAKey = $issuesTrendService->buildTrendCacheKey(['prod'], 'abc', $closedInterval, 60);
        EntityManagerFactory::setActiveScope('TENANT_B');
        $this->assertNotSame($tenantAKey, $issuesTrendService->buildTrendCacheKey(['prod'], 'abc', $closedInterval, 60));
        $this->assertNotSame($unscopedKey, $tenantAKey);
    }

    public function testQuotaSubjectsOfADatabaseCarryTheScopeAndTheIpDoesNot(): void
    {
        $quotaKeyResolver = new QuotaKeyResolver();
        $quotaContext = new QuotaContext(accountId: 42, clientIp: '203.0.113.9');
        $this->assertSame('acct:42', $quotaKeyResolver->resolve(QuotaKeyStrategy::BY_ACCOUNT, $quotaContext), 'unchanged without a scope');

        EntityManagerFactory::setActiveScope('TENANT_A');
        $tenantAKey = $quotaKeyResolver->resolve(QuotaKeyStrategy::BY_ACCOUNT, $quotaContext);
        $this->assertMatchesRegularExpression('/^scope:[0-9a-f]{16}:acct:42$/', $tenantAKey);
        $this->assertSame('ip:203.0.113.9', $quotaKeyResolver->resolve(QuotaKeyStrategy::BY_IP, $quotaContext));
        EntityManagerFactory::setActiveScope('TENANT_B');
        $this->assertNotSame($tenantAKey, $quotaKeyResolver->resolve(QuotaKeyStrategy::BY_ACCOUNT, $quotaContext));
    }
}
