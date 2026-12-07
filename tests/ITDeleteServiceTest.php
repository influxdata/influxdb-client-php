<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Model\Bucket;
use InfluxDB2\Model\DeletePredicateRequest;
use InfluxDB2\Model\WritePrecision;
use InfluxDB2\Service\DeleteService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITDeleteServiceTest extends IntegrationBaseTestCase
{
    /** @var DeleteService */
    private $deleteService;

    public function setUp(): void
    {
        parent::setUp();
        /** @var DeleteService $service */
        $service = $this->client->createService(DeleteService::class);
        $this->deleteService = $service;
    }

    public function testDeleteByTagPredicate(): void
    {
        $bucket = $this->createBucketWithData();

        $request = $this->request('host="a"');
        $this->deleteService->postDelete($request, null, $this->orgName(), $bucket->getName());

        self::assertSame(
            ['cpu' => ['b' => [3, 4]], 'mem' => ['b' => [7, 8]]],
            $this->values($bucket)
        );
    }

    public function testDeleteByMeasurementAndTag(): void
    {
        $bucket = $this->createBucketWithData();

        $request = $this->request('_measurement="cpu" AND host="b"');
        $this->deleteService->postDelete($request, null, $this->orgName(), $bucket->getName());

        self::assertSame(
            ['cpu' => ['a' => [1, 2]], 'mem' => ['a' => [5, 6], 'b' => [7, 8]]],
            $this->values($bucket)
        );
    }

    public function testDeleteTimeRangeByIds(): void
    {
        $bucket = $this->createBucketWithData();

        // no predicate, only data in [10s, 15s] are deleted, the stop is inclusive
        $request = new DeletePredicateRequest();
        $request->setStart(new \DateTime('@10'))->setStop(new \DateTime('@15'));
        $this->deleteService->postDelete($request, null, null, null, $this->findMyOrg()->getId(), $bucket->getId());

        self::assertSame(
            ['cpu' => ['a' => [2], 'b' => [4]], 'mem' => ['a' => [6], 'b' => [8]]],
            $this->values($bucket)
        );
    }

    public function testDeleteAll(): void
    {
        $bucket = $this->createBucketWithData();

        $request = new DeletePredicateRequest();
        $request->setStart(new \DateTime('1970-01-01T00:00:00Z'))->setStop(new \DateTime('2100-01-01T00:00:00Z'));
        $this->deleteService->postDelete($request, null, $this->orgName(), $bucket->getName());

        self::assertSame([], $this->values($bucket));
    }

    public function testDeleteNotMatchingPredicate(): void
    {
        $bucket = $this->createBucketWithData();

        $this->deleteService->postDelete($this->request('host="not-existing"'), null, $this->orgName(), $bucket->getName());

        self::assertSame(
            ['cpu' => ['a' => [1, 2], 'b' => [3, 4]], 'mem' => ['a' => [5, 6], 'b' => [7, 8]]],
            $this->values($bucket)
        );
    }

    public function testUnsupportedPredicate(): void
    {
        $bucket = $this->createTemporaryBucket();

        // OR is not supported
        try {
            $this->deleteService->postDelete($this->request('host="a" OR host="b"'), null, $this->orgName(), $bucket->getName());
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(400, $e->getCode());
            self::assertStringContainsString('invalid', (string)$e->getResponseBody());
        }

        // syntax error
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(400);
        $this->deleteService->postDelete($this->request('host="a'), null, $this->orgName(), $bucket->getName());
    }

    public function testInvertedTimeRangeDeletesNothing(): void
    {
        $bucket = $this->createBucketWithData();

        // InfluxDB OSS accepts start after stop, but nothing is deleted
        $request = new DeletePredicateRequest();
        $request->setStart(new \DateTime('@20'))->setStop(new \DateTime('@10'));
        $this->deleteService->postDelete($request, null, $this->orgName(), $bucket->getName());

        self::assertSame(
            ['cpu' => ['a' => [1, 2], 'b' => [3, 4]], 'mem' => ['a' => [5, 6], 'b' => [7, 8]]],
            $this->values($bucket)
        );
    }

    public function testNotExistingBucket(): void
    {
        try {
            $this->deleteService->postDelete($this->request(null), null, $this->orgName(), 'IT-php-not-existing-' . uniqid());
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(404, $e->getCode());
        }

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->deleteService->postDelete($this->request(null), null, null, null, $this->findMyOrg()->getId(), '020f755c3c082000');
    }

    public function testMissingOrganization(): void
    {
        $bucket = $this->createTemporaryBucket();

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(400);
        $this->deleteService->postDelete($this->request(null), null, null, $bucket->getName());
    }

    private function request(?string $predicate): DeletePredicateRequest
    {
        $request = new DeletePredicateRequest();
        $request->setStart(new \DateTime('1970-01-01T00:00:00Z'))->setStop(new \DateTime('2100-01-01T00:00:00Z'));
        if ($predicate !== null) {
            $request->setPredicate($predicate);
        }
        return $request;
    }

    private function createBucketWithData(): Bucket
    {
        $bucket = $this->createTemporaryBucket();
        $this->client->createWriteApi()->writeRaw(implode("\n", [
            'cpu,host=a value=1i 10',
            'cpu,host=a value=2i 20',
            'cpu,host=b value=3i 10',
            'cpu,host=b value=4i 20',
            'mem,host=a value=5i 10',
            'mem,host=a value=6i 20',
            'mem,host=b value=7i 10',
            'mem,host=b value=8i 20',
        ]), WritePrecision::S, $bucket->getName());
        return $bucket;
    }

    /**
     * @return array<string, array<string, int[]>> values by measurement and host
     */
    private function values(Bucket $bucket): array
    {
        $tables = $this->client->createQueryApi()->query(
            'from(bucket: "' . $bucket->getName() . '") |> range(start: 0)'
            . ' |> group() |> sort(columns: ["_measurement", "host", "_time"])'
        );
        $values = [];
        foreach ($tables as $table) {
            foreach ($table->records as $record) {
                $values[(string)$record->getMeasurement()][(string)$record['host']][] = (int)$record->getValue();
            }
        }
        return $values;
    }
}
