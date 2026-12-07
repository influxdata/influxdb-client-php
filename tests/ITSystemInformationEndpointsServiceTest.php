<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Model\HealthCheck;
use InfluxDB2\Model\Ready;
use InfluxDB2\Model\Routes;
use InfluxDB2\Service\SystemInformationEndpointsService;

require_once('IntegrationBaseTestCase.php');
require_once('ITDebugServiceTest.php');

/**
 * @group integration
 */
class ITSystemInformationEndpointsServiceTest extends IntegrationBaseTestCase
{
    /** @var SystemInformationEndpointsService */
    private $service;

    public function setUp(): void
    {
        parent::setUp();
        /** @var SystemInformationEndpointsService $service */
        $service = $this->client->createService(SystemInformationEndpointsService::class);
        $this->service = $service;
    }

    public function testPing(): void
    {
        $this->service->getPing();
        $response = $this->service->getPingWithHttpInfo();
        self::assertSame(204, $response[1]);
        self::assertSame(['OSS'], $response[2]['X-Influxdb-Build']);
    }

    public function testReady(): void
    {
        $ready = $this->service->getReady();
        self::assertInstanceOf(Ready::class, $ready);
        self::assertSame(Ready::STATUS_READY, $ready->getStatus());
    }

    public function testHealth(): void
    {
        try {
            $health = $this->service->getHealth();
            self::assertInstanceOf(HealthCheck::class, $health);
            self::assertSame(HealthCheck::STATUS_PASS, $health->getStatus());
            self::assertSame('influxdb', $health->getName());
        } catch (ApiException $e) {
            // the server reports 503 when one of its checks fails (e.g. a stalled task scheduler)
            self::assertSame(503, $e->getCode());
            self::assertStringContainsString('"name":"influxdb"', (string)$e->getResponseBody());
        }
    }

    public function testMetrics(): void
    {
        $metrics = $this->service->getMetrics();
        self::assertIsString($metrics);
        self::assertRegExp('/^go_goroutines \d+$/m', $metrics);
    }

    public function testResources(): void
    {
        $resources = $this->service->getResources();
        self::assertIsArray($resources);
        self::assertContains('buckets', $resources);
        self::assertContains('orgs', $resources);
    }

    public function testRoutes(): void
    {
        $routes = $this->service->getRoutes();
        self::assertInstanceOf(Routes::class, $routes);
        self::assertSame('/api/v2/buckets', $routes->getBuckets());
        self::assertSame('/health', $routes->getSystem()->getHealth());
    }

    public function testPprof(): void
    {
        $cmdline = $this->service->getDebugPprofCmdline();
        self::assertIsString($cmdline);
        self::assertStringStartsWith("influxd", $cmdline);

        $content = ITDebugServiceTest::readAndDelete($this->service->getDebugPprofGoroutine(null, 1));
        self::assertStringStartsWith('goroutine profile: total ', $content);

        $content = ITDebugServiceTest::readAndDelete($this->service->getDebugPprofThreadCreate(null, 1));
        self::assertStringStartsWith('threadcreate profile: total ', $content);

        $content = ITDebugServiceTest::readAndDelete($this->service->getDebugPprofBlock(null, 1));
        self::assertStringStartsWith("--- contention:\n", $content);

        $content = ITDebugServiceTest::readAndDelete($this->service->getDebugPprofMutex(null, 1));
        self::assertStringStartsWith("--- mutex:\n", $content);

        foreach ([
                     $this->service->getDebugPprofHeap(),
                     $this->service->getDebugPprofAllocs(),
                     $this->service->getDebugPprofProfile(null, '1')
                 ] as $file) {
            $content = ITDebugServiceTest::readAndDelete($file);
            self::assertSame("\x1f\x8b", substr($content, 0, 2));
        }

        $content = ITDebugServiceTest::readAndDelete($this->service->getDebugPprofTrace(null, '1'));
        self::assertStringStartsWith('go 1.', $content);

        $content = ITDebugServiceTest::readAndDelete($this->service->getDebugPprofAllProfiles());
        self::assertSame('ustar', substr($content, 257, 5));
    }
}
