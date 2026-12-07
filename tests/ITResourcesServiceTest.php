<?php

namespace InfluxDB2Test;

use InfluxDB2\Service\ResourcesService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITResourcesServiceTest extends IntegrationBaseTestCase
{
    public function testGetResources(): void
    {
        /** @var ResourcesService $service */
        $service = $this->client->createService(ResourcesService::class);

        $resources = $service->getResources();
        self::assertIsArray($resources);
        foreach (['authorizations', 'buckets', 'dashboards', 'orgs', 'sources', 'tasks', 'telegrafs', 'users',
                     'variables', 'secrets', 'labels', 'checks', 'dbrp', 'notificationRules',
                     'notificationEndpoints'] as $expected) {
            self::assertContains($expected, $resources);
        }
        self::assertCount(count($resources), array_unique($resources));
    }
}
