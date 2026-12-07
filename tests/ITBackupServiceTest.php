<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\DefaultApi;
use InfluxDB2\Model\WritePrecision;
use InfluxDB2\Service\BackupService;

require_once('IntegrationBaseTestCase.php');

/**
 * Read-only backup endpoints.
 *
 * GET /api/v2/backup/metadata is not tested by BackupService::getBackupMetadata(): the server responds
 * with a multipart/mixed body which the generated client tries to deserialize as JSON (empty MetadataBackup).
 *
 * @group integration
 */
class ITBackupServiceTest extends IntegrationBaseTestCase
{
    /** @var BackupService */
    private $service;

    public function setUp(): void
    {
        parent::setUp();
        /** @var BackupService $service */
        $service = $this->client->createService(BackupService::class);
        $this->service = $service;
    }

    public function testBackupKV(): void
    {
        $file = $this->service->getBackupKV();
        self::assertInstanceOf(\SplFileObject::class, $file);
        $path = (string)$file->getRealPath();
        try {
            $size = (int)filesize($path);
            // BoltDB file: pages of 4096 bytes, the first page is a meta page with the magic number 0xED0CDAED
            self::assertGreaterThan(0, $size);
            self::assertSame(0, $size % 4096);
            $header = (string)file_get_contents($path, false, null, 0, 32);
            self::assertSame("\xed\xda\x0c\xed", substr($header, 16, 4));
        } finally {
            unlink($path);
        }
    }

    public function testBackupShard(): void
    {
        $bucket = $this->createTemporaryBucket();
        $this->client->createWriteApi()->writeRaw('backup value=1i 1', WritePrecision::S, $bucket->getName());

        $shardIds = $this->shardIds($bucket->getId());
        self::assertCount(1, $shardIds);

        $file = $this->service->getBackupShardId($shardIds[0]);
        self::assertInstanceOf(\SplFileObject::class, $file);
        $path = (string)$file->getRealPath();
        try {
            $content = (string)file_get_contents($path);
            // tar archive with TSM files of the shard
            self::assertSame('ustar', substr($content, 257, 5));
            $name = rtrim(substr($content, 0, 100), "\0");
            self::assertStringStartsWith($bucket->getId() . '/autogen/' . $shardIds[0] . '/', $name);
            self::assertStringEndsWith('.tsm', $name);
        } finally {
            unlink($path);
        }

        // nothing changed since now
        $file = $this->service->getBackupShardId($shardIds[0], null, 'identity', new \DateTime('+1 hour'));
        self::assertInstanceOf(\SplFileObject::class, $file);
        $path = (string)$file->getRealPath();
        try {
            self::assertStringNotContainsString('.tsm', (string)file_get_contents($path));
        } finally {
            unlink($path);
        }
    }

    public function testBackupGzippedShard(): void
    {
        $bucket = $this->createTemporaryBucket();
        $this->client->createWriteApi()->writeRaw('backup value=2i 1', WritePrecision::S, $bucket->getName());
        $shardIds = $this->shardIds($bucket->getId());
        self::assertCount(1, $shardIds);

        $file = $this->service->getBackupShardId($shardIds[0], null, 'gzip');
        self::assertInstanceOf(\SplFileObject::class, $file);
        $path = (string)$file->getRealPath();
        try {
            $content = (string)file_get_contents($path);
            // the response is gzip-encoded, some HTTP clients (e.g. Guzzle) decode it transparently
            if (substr($content, 0, 2) === "\x1f\x8b") {
                $content = (string)gzdecode($content);
            }
            self::assertSame('ustar', substr($content, 257, 5));
            self::assertStringStartsWith($bucket->getId() . '/autogen/', $content);
        } finally {
            unlink($path);
        }
    }

    public function testBackupNotExistingShard(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->expectExceptionMessage('shard 999999999 not found');
        $this->service->getBackupShardId(999999999);
    }

    /**
     * Shard IDs of the bucket from the raw (multipart) response of GET /api/v2/backup/metadata.
     *
     * @return int[]
     */
    private function shardIds(string $bucketId): array
    {
        $response = (new DefaultApi($this->options))->get('', '/api/v2/backup/metadata', []);
        self::assertStringStartsWith('multipart/mixed', $response->getHeaderLine('Content-Type'));
        $body = (string)$response->getBody();
        self::assertSame(1, preg_match('/(\[\{"organizationID".*\])\s*--/s', $body, $match));
        $manifest = json_decode($match[1], true);
        self::assertIsArray($manifest);

        $ids = [];
        foreach ($manifest as $bucket) {
            if ($bucket['bucketID'] !== $bucketId) {
                continue;
            }
            foreach ($bucket['retentionPolicies'] as $rp) {
                foreach ($rp['shardGroups'] as $group) {
                    foreach ($group['shards'] as $shard) {
                        $ids[] = (int)$shard['id'];
                    }
                }
            }
        }
        return $ids;
    }
}
