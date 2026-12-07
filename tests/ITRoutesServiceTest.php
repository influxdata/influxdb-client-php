<?php

namespace InfluxDB2Test;

use InfluxDB2\Model\Routes;
use InfluxDB2\Service\RoutesService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITRoutesServiceTest extends IntegrationBaseTestCase
{
    public function testGetRoutes(): void
    {
        /** @var RoutesService $service */
        $service = $this->client->createService(RoutesService::class);

        $routes = $service->getRoutes();
        self::assertInstanceOf(Routes::class, $routes);
        self::assertSame('/api/v2/authorizations', $routes->getAuthorizations());
        self::assertSame('/api/v2/buckets', $routes->getBuckets());
        self::assertSame('/api/v2/orgs', $routes->getOrgs());
        self::assertSame('/api/v2/me', $routes->getMe());
        self::assertSame('/api/v2/setup', $routes->getSetup());
        self::assertSame('/api/v2/signin', $routes->getSignin());
        self::assertSame('/api/v2/signout', $routes->getSignout());
        self::assertSame('/api/v2/sources', $routes->getSources());
        self::assertSame('/api/v2/tasks', $routes->getTasks());
        self::assertSame('/api/v2/users', $routes->getUsers());
        self::assertSame('/api/v2/write', $routes->getWrite());
        self::assertSame('/api/v2/query', $routes->getQuery()->getSelf());
        self::assertSame('/metrics', $routes->getSystem()->getMetrics());
        self::assertSame('/health', $routes->getSystem()->getHealth());
        self::assertSame('/debug/pprof', $routes->getSystem()->getDebug());
    }
}
