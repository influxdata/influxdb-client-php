<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Client;
use InfluxDB2\Service\PingService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITPingServiceTest extends IntegrationBaseTestCase
{
    public function testGetPing(): void
    {
        /** @var PingService $service */
        $service = $this->client->createService(PingService::class);

        $response = $service->getPingWithHttpInfo();
        self::assertNull($response[0]);
        self::assertSame(204, $response[1]);
        self::assertSame(['OSS'], $response[2]['X-Influxdb-Build']);
        self::assertStringStartsWith('v2.', $response[2]['X-Influxdb-Version'][0]);
    }

    public function testHeadPing(): void
    {
        /** @var PingService $service */
        $service = $this->client->createService(PingService::class);

        $response = $service->headPingWithHttpInfo();
        self::assertSame(204, $response[1]);
        self::assertSame(['OSS'], $response[2]['X-Influxdb-Build']);
        self::assertStringStartsWith('v2.', $response[2]['X-Influxdb-Version'][0]);
    }

    public function testPingDoesNotRequireAuthentication(): void
    {
        $client = new Client(array_merge($this->options, ['token' => 'IT-php-invalid-token']));
        try {
            /** @var PingService $service */
            $service = $client->createService(PingService::class);
            $service->getPing();
            $service->headPing();
            self::assertSame(204, $service->getPingWithHttpInfo()[1]);
        } finally {
            $client->close();
        }
    }

    public function testPingOfNotRunningServer(): void
    {
        $client = new Client(array_merge($this->options, ['url' => 'http://localhost:9999', 'timeout' => 2]));
        try {
            /** @var PingService $service */
            $service = $client->createService(PingService::class);

            $this->expectException(ApiException::class);
            $service->getPing();
        } finally {
            $client->close();
        }
    }
}
