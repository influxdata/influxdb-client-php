<?php

namespace InfluxDB2Test;

use InfluxDB2\Model\Ready;
use InfluxDB2\Service\ReadyService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITReadyServiceTest extends IntegrationBaseTestCase
{
    public function testGetReady(): void
    {
        /** @var ReadyService $service */
        $service = $this->client->createService(ReadyService::class);

        $ready = $service->getReady();
        self::assertInstanceOf(Ready::class, $ready);
        self::assertSame(Ready::STATUS_READY, $ready->getStatus());
        self::assertInstanceOf(\DateTime::class, $ready->getStarted());
        self::assertLessThanOrEqual(new \DateTime(), $ready->getStarted());
        // Go duration, e.g. "10m28.978065482s"
        self::assertRegExp('/^([0-9]+h)?([0-9]+m)?[0-9.]+(s|ms|µs|ns)$/u', $ready->getUp());
    }
}
