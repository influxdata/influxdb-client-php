<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Model\HealthCheck;
use InfluxDB2\ObjectSerializer;
use InfluxDB2\Service\HealthService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITHealthServiceTest extends IntegrationBaseTestCase
{
    public function testGetHealth(): void
    {
        /** @var HealthService $service */
        $service = $this->client->createService(HealthService::class);

        try {
            $health = $service->getHealth();
            self::assertInstanceOf(HealthCheck::class, $health);
            self::assertSame(HealthCheck::STATUS_PASS, $health->getStatus());
            // the message differs between versions of InfluxDB
            self::assertNotEmpty($health->getMessage());
        } catch (ApiException $e) {
            // the server reports 503 when one of its checks fails (e.g. a stalled task scheduler)
            self::assertSame(503, $e->getCode());
            $health = ObjectSerializer::deserialize($e->getResponseBody(), HealthCheck::class);
            self::assertInstanceOf(HealthCheck::class, $health);
            self::assertSame(HealthCheck::STATUS_FAIL, $health->getStatus());
            self::assertNotEmpty($health->getMessage());
        }

        self::assertSame('influxdb', $health->getName());
        self::assertStringStartsWith('v2.', $health->getVersion());
        self::assertNotEmpty($health->getCommit());

        // the checks differ between versions of InfluxDB
        foreach ($health->getChecks() ?? [] as $check) {
            self::assertNotEmpty($check->getName());
            self::assertContains($check->getStatus(), [HealthCheck::STATUS_PASS, HealthCheck::STATUS_FAIL]);
        }
    }
}
