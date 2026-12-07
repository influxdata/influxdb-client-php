<?php

namespace InfluxDB2Test;

use InfluxDB2\Service\MetricsService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITMetricsServiceTest extends IntegrationBaseTestCase
{
    public function testGetMetrics(): void
    {
        /** @var MetricsService $service */
        $service = $this->client->createService(MetricsService::class);

        // the requests to /metrics are counted since the first one
        $service->getMetrics();
        $metrics = $service->getMetrics();
        self::assertIsString($metrics);
        // Prometheus exposition format
        self::assertStringContainsString("# HELP boltdb_reads_total ", $metrics);
        self::assertStringContainsString("# TYPE boltdb_reads_total counter\n", $metrics);
        self::assertRegExp('/^go_goroutines \d+$/m', $metrics);
        self::assertRegExp('/^influxdb_buckets_total \d+$/m', $metrics);
        self::assertRegExp('/^http_api_requests_total\{.*path="\/metrics".*\} \d+$/m', $metrics);
    }
}
