<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Model\Bucket;
use InfluxDB2\Model\BucketMetadataManifest;
use InfluxDB2\Model\RestoredBucketMappings;
use InfluxDB2\Model\RetentionPolicyManifest;
use InfluxDB2\Model\WritePrecision;
use InfluxDB2\Service\BucketsService;
use InfluxDB2\Service\RestoreService;

require_once('IntegrationBaseTestCase.php');

/**
 * Only the non-destructive restore of bucket metadata into a NEW bucket is tested.
 * The restore of KV store, SQL store, shards or existing buckets would overwrite the data of the shared server.
 *
 * @group integration
 */
class ITRestoreServiceTest extends IntegrationBaseTestCase
{
    /** @var RestoreService */
    private $restoreService;
    /** @var BucketsService */
    private $bucketsService;
    /** @var string[] */
    private $restoredBuckets = [];

    public function setUp(): void
    {
        parent::setUp();
        /** @var RestoreService $restoreService */
        $restoreService = $this->client->createService(RestoreService::class);
        $this->restoreService = $restoreService;
        /** @var BucketsService $bucketsService */
        $bucketsService = $this->client->createService(BucketsService::class);
        $this->bucketsService = $bucketsService;
    }

    public function tearDown(): void
    {
        foreach ($this->restoredBuckets as $id) {
            try {
                $this->bucketsService->deleteBucketsID($id);
            } catch (ApiException $e) {
                // already deleted by the test
            }
        }
        parent::tearDown();
    }

    public function testRestoreBucketMetadataIntoNewBucket(): void
    {
        $name = 'IT-php-restored-' . uniqid();
        $manifest = $this->manifest($name, 3600);

        $mappings = $this->restoreService->postRestoreBucketMetadata($manifest);
        self::assertInstanceOf(RestoredBucketMappings::class, $mappings);
        $this->restoredBuckets[] = $mappings->getId();

        self::assertNotEmpty($mappings->getId());
        self::assertNotSame($manifest->getBucketId(), $mappings->getId());
        self::assertSame($name, $mappings->getName());
        self::assertSame([], $mappings->getShardMappings());

        // the bucket is created with the restored metadata
        $bucket = $this->bucketsService->getBucketsID($mappings->getId());
        self::assertInstanceOf(Bucket::class, $bucket);
        self::assertSame($name, $bucket->getName());
        self::assertSame('IT-php restored bucket', $bucket->getDescription());
        self::assertSame($this->findMyOrg()->getId(), $bucket->getOrgId());
        self::assertCount(1, $bucket->getRetentionRules());
        self::assertSame(3600, $bucket->getRetentionRules()[0]->getEverySeconds());

        // the restored bucket is usable
        $this->client->createWriteApi()->writeRaw('restored value=1i', WritePrecision::NS, $name);
        $tables = $this->client->createQueryApi()->query(self::fluxAll($name, 'restored'));
        self::assertCount(1, $tables);
        self::assertSame(1, $tables[0]->records[0]->getValue());
    }

    public function testRestoreBucketMetadataInfiniteRetention(): void
    {
        $name = 'IT-php-restored-' . uniqid();

        $mappings = $this->restoreService->postRestoreBucketMetadata($this->manifest($name, 0));
        self::assertInstanceOf(RestoredBucketMappings::class, $mappings);
        $this->restoredBuckets[] = $mappings->getId();

        $bucket = $this->bucketsService->getBucketsID($mappings->getId());
        self::assertInstanceOf(Bucket::class, $bucket);
        self::assertSame($name, $bucket->getName());
        $everySeconds = 0;
        foreach ($bucket->getRetentionRules() as $rule) {
            $everySeconds += $rule->getEverySeconds();
        }
        self::assertSame(0, $everySeconds);
    }

    public function testRestoreBucketMetadataExistingName(): void
    {
        $existing = $this->createTemporaryBucket();

        try {
            $mappings = $this->restoreService->postRestoreBucketMetadata($this->manifest($existing->getName(), 0));
            if ($mappings instanceof RestoredBucketMappings) {
                $this->restoredBuckets[] = $mappings->getId();
            }
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertGreaterThanOrEqual(400, $e->getCode());
            self::assertStringContainsString('already exists', (string)$e->getResponseBody());
        }

        // the existing bucket is untouched
        $bucket = $this->bucketsService->getBucketsID($existing->getId());
        self::assertInstanceOf(Bucket::class, $bucket);
        self::assertSame($existing->getName(), $bucket->getName());
    }

    private function manifest(string $bucketName, int $retentionSeconds): BucketMetadataManifest
    {
        $policy = new RetentionPolicyManifest([
            'name' => 'autogen',
            'replica_n' => 1,
            'duration' => $retentionSeconds * 1000000000,
            'shard_group_duration' => $retentionSeconds > 0 ? 3600 * 1000000000 : 7 * 24 * 3600 * 1000000000,
            'shard_groups' => [],
            'subscriptions' => []
        ]);

        return new BucketMetadataManifest([
            'organization_id' => $this->findMyOrg()->getId(),
            'organization_name' => $this->orgName(),
            'bucket_id' => '020f755c3c082000',
            'bucket_name' => $bucketName,
            'description' => 'IT-php restored bucket',
            'default_retention_policy' => 'autogen',
            'retention_policies' => [$policy]
        ]);
    }
}
