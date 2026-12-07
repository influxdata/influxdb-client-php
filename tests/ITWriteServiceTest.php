<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Client;
use InfluxDB2\FluxRecord;
use InfluxDB2\Service\WriteService;

require_once('IntegrationBaseTestCase.php');

/**
 * Tests the generated WriteService (/api/v2/write) directly.
 *
 * @group integration
 */
class ITWriteServiceTest extends IntegrationBaseTestCase
{
    /** @var WriteService */
    private $writeService;

    public function setUp(): void
    {
        parent::setUp();
        /** @var WriteService $service */
        $service = $this->client->createService(WriteService::class);
        $this->writeService = $service;
    }

    public function testWriteDefaultPrecisionIsNanoseconds(): void
    {
        $bucket = $this->createTemporaryBucket();
        $this->writeService->postWrite($this->orgName(), $bucket->getName(), 'default value=1i 1700000000000000001');

        $records = $this->queryRecords($bucket->getName(), 'default');
        self::assertCount(1, $records);
        self::assertSame('2023-11-14T22:13:20.000000001Z', $records[0]->getTime());
    }

    public function testWriteGzip(): void
    {
        $bucket = $this->createTemporaryBucket();
        $lines = [];
        for ($i = 1; $i <= 100; $i++) {
            $lines[] = 'gzip,host=h' . ($i % 2) . ' value=' . $i . 'i ' . $i;
        }
        $body = gzencode(implode("\n", $lines));
        self::assertIsString($body);

        $this->writeService->postWrite(
            $this->orgName(),
            $bucket->getName(),
            $body,
            null,
            'gzip'
        );

        $tables = $this->client->createQueryApi()->query(
            self::fluxAll($bucket->getName(), 'gzip') . ' |> group() |> sum()'
        );
        self::assertCount(1, $tables);
        self::assertSame(5050, $tables[0]->records[0]->getValue());
    }

    public function testWriteByIds(): void
    {
        $bucket = $this->createTemporaryBucket();
        $orgId = $this->findMyOrg()->getId();

        // org and bucket can be identified by ID
        $this->writeService->postWrite($orgId, $bucket->getId(), "ids,t=a value=1.5\nids,t=b value=2.5");

        // the orgID parameter
        $this->writeService->postWrite(
            $this->orgName(),
            $bucket->getName(),
            'ids,t=c value=3.5',
            null,
            'identity',
            'text/plain; charset=utf-8',
            null,
            'application/json',
            $orgId
        );

        $values = [];
        foreach ($this->queryRecords($bucket->getName(), 'ids') as $record) {
            $values[$record['t']] = $record->getValue();
        }
        ksort($values);
        self::assertSame(['a' => 1.5, 'b' => 2.5, 'c' => 3.5], $values);
    }

    public function testWriteInvalidLineProtocol(): void
    {
        $bucket = $this->createTemporaryBucket();

        try {
            $this->writeService->postWrite($this->orgName(), $bucket->getName(), "invalid,tag value=\nvalid value=1i");
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(400, $e->getCode());
            self::assertStringContainsString('unable to parse', (string)$e->getResponseBody());
            $body = json_decode((string)$e->getResponseBody(), true);
            self::assertIsArray($body);
            self::assertSame('invalid', $body['code']);
        }

        // nothing is written
        self::assertCount(0, $this->queryRecords($bucket->getName(), 'valid'));
    }

    public function testWriteFieldTypeConflict(): void
    {
        $bucket = $this->createTemporaryBucket();
        $this->writeService->postWrite($this->orgName(), $bucket->getName(), 'conflict value=1i 1');

        try {
            $this->writeService->postWrite($this->orgName(), $bucket->getName(), 'conflict value="text" 2');
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(422, $e->getCode());
            self::assertStringContainsString('field type conflict', (string)$e->getResponseBody());
        }

        $records = $this->queryRecords($bucket->getName(), 'conflict');
        self::assertCount(1, $records);
        self::assertSame(1, $records[0]->getValue());
    }

    public function testWriteNotExistingBucket(): void
    {
        try {
            $this->writeService->postWrite($this->orgName(), 'IT-php-not-existing-' . uniqid(), 'm value=1i');
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(404, $e->getCode());
            self::assertStringContainsString('not found', (string)$e->getResponseBody());
        }

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->writeService->postWrite('IT-php-not-existing-org-' . uniqid(), $this->defaultBucketName(), 'm value=1i');
    }

    public function testWriteUnauthorized(): void
    {
        $client = new Client(array_merge($this->options, ['token' => 'IT-php-invalid-token']));
        try {
            /** @var WriteService $service */
            $service = $client->createService(WriteService::class);
            $this->expectException(ApiException::class);
            $this->expectExceptionCode(401);
            $service->postWrite($this->orgName(), $this->defaultBucketName(), 'm value=1i');
        } finally {
            $client->close();
        }
    }

    /**
     * @return FluxRecord[]
     */
    private function queryRecords(string $bucket, string $measurement): array
    {
        $tables = $this->client->createQueryApi()->query(self::fluxAll($bucket, $measurement) . ' |> group() |> sort(columns: ["_time"])');
        $records = [];
        foreach ($tables as $table) {
            foreach ($table->records as $record) {
                $records[] = $record;
            }
        }
        return $records;
    }
}
