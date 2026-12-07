<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Client;
use InfluxDB2\Model\Config;
use InfluxDB2\Service\ConfigService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITConfigServiceTest extends IntegrationBaseTestCase
{
    public function testGetConfig(): void
    {
        /** @var ConfigService $service */
        $service = $this->client->createService(ConfigService::class);

        $config = $service->getConfig();
        self::assertInstanceOf(Config::class, $config);
        $values = $config->getConfig();
        self::assertIsArray($values);
        self::assertArrayHasKey('bolt-path', $values);
        self::assertArrayHasKey('engine-path', $values);
        self::assertArrayHasKey('http-bind-address', $values);
        // scalar values of `map[string,object]` are deserialized into a single-item array
        self::assertSame([':8086'], (array)$values['http-bind-address']);
        self::assertStringEndsWith('.bolt', ((array)$values['bolt-path'])[0]);
    }

    public function testGetConfigRequiresOperatorToken(): void
    {
        $client = new Client(array_merge($this->options, ['token' => 'IT-php-invalid-token']));
        try {
            /** @var ConfigService $service */
            $service = $client->createService(ConfigService::class);

            $this->expectException(ApiException::class);
            $this->expectExceptionCode(401);
            $service->getConfig();
        } finally {
            $client->close();
        }
    }
}
