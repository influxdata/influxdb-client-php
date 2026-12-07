<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Model\RemoteConnection;
use InfluxDB2\Model\RemoteConnectionCreationRequest;
use InfluxDB2\Model\RemoteConnections;
use InfluxDB2\Model\RemoteConnectionUpdateRequest;
use InfluxDB2\Model\Replication;
use InfluxDB2\Model\ReplicationCreationRequest;
use InfluxDB2\Model\Replications;
use InfluxDB2\Model\ReplicationUpdateRequest;
use InfluxDB2\Model\WritePrecision;
use InfluxDB2\Service\RemoteConnectionsService;
use InfluxDB2\Service\ReplicationsService;

require_once('IntegrationBaseTestCase.php');

/**
 * Remote connections point back to the same server, replications are between temporary buckets.
 *
 * @group integration
 */
class ITReplicationsServiceTest extends IntegrationBaseTestCase
{
    /** @var RemoteConnectionsService */
    private $remotesService;
    /** @var ReplicationsService */
    private $replicationsService;
    /** @var string */
    private $orgId;
    /** @var string[] */
    private $createdRemotes = [];
    /** @var string[] */
    private $createdReplications = [];

    public function setUp(): void
    {
        parent::setUp();
        /** @var RemoteConnectionsService $remotesService */
        $remotesService = $this->client->createService(RemoteConnectionsService::class);
        $this->remotesService = $remotesService;
        /** @var ReplicationsService $replicationsService */
        $replicationsService = $this->client->createService(ReplicationsService::class);
        $this->replicationsService = $replicationsService;
        $this->orgId = $this->findMyOrg()->getId();
    }

    public function tearDown(): void
    {
        // replications have to be deleted before the remotes and the buckets
        foreach ($this->createdReplications as $id) {
            try {
                $this->replicationsService->deleteReplicationByID($id);
            } catch (ApiException $e) {
                // already deleted by the test
            }
        }
        foreach ($this->createdRemotes as $id) {
            try {
                $this->remotesService->deleteRemoteConnectionByID($id);
            } catch (ApiException $e) {
                // already deleted by the test
            }
        }
        parent::tearDown();
    }

    public function testRemoteConnectionLifecycle(): void
    {
        $name = 'IT-php-remote-' . microtime();

        // create
        $remote = $this->createRemote($name);
        self::assertNotEmpty($remote->getId());
        self::assertSame($name, $remote->getName());
        self::assertSame('IT-php remote', $remote->getDescription());
        self::assertSame($this->orgId, $remote->getOrgId());
        self::assertSame($this->remoteUrl(), $remote->getRemoteUrl());
        self::assertSame($this->orgId, $remote->getRemoteOrgId());
        self::assertFalse($remote->getAllowInsecureTls());

        // find by id
        $found = $this->remotesService->getRemoteConnectionByID($remote->getId());
        self::assertInstanceOf(RemoteConnection::class, $found);
        self::assertSame($remote->getId(), $found->getId());
        self::assertSame($name, $found->getName());
        self::assertSame($this->remoteUrl(), $found->getRemoteUrl());

        // list and filter
        $remotes = $this->remotesService->getRemoteConnections($this->orgId);
        self::assertInstanceOf(RemoteConnections::class, $remotes);
        self::assertContains($remote->getId(), $this->remoteIds($remotes));

        $remotes = $this->remotesService->getRemoteConnections($this->orgId, null, $name);
        self::assertInstanceOf(RemoteConnections::class, $remotes);
        self::assertSame([$remote->getId()], $this->remoteIds($remotes));

        $remotes = $this->remotesService->getRemoteConnections($this->orgId, null, null, $this->remoteUrl());
        self::assertInstanceOf(RemoteConnections::class, $remotes);
        self::assertContains($remote->getId(), $this->remoteIds($remotes));

        $remotes = $this->remotesService->getRemoteConnections($this->orgId, null, null, 'http://IT-php-not-existing:8086');
        self::assertInstanceOf(RemoteConnections::class, $remotes);
        self::assertSame([], $this->remoteIds($remotes));

        // update
        $update = new RemoteConnectionUpdateRequest();
        $update->setName($name . '-updated')
            ->setDescription('updated')
            ->setRemoteUrl('http://127.0.0.1:8086')
            ->setAllowInsecureTls(true);
        $updated = $this->remotesService->patchRemoteConnectionByID($remote->getId(), $update);
        self::assertInstanceOf(RemoteConnection::class, $updated);
        self::assertSame($name . '-updated', $updated->getName());
        self::assertSame('updated', $updated->getDescription());
        self::assertSame('http://127.0.0.1:8086', $updated->getRemoteUrl());
        self::assertTrue($updated->getAllowInsecureTls());
        self::assertSame($this->orgId, $updated->getRemoteOrgId());

        // delete
        $this->remotesService->deleteRemoteConnectionByID($remote->getId());

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->remotesService->getRemoteConnectionByID($remote->getId());
    }

    public function testRemoteConnectionErrors(): void
    {
        try {
            $this->remotesService->patchRemoteConnectionByID('020f755c3c082000', new RemoteConnectionUpdateRequest(['name' => 'x']));
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(404, $e->getCode());
        }

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->remotesService->deleteRemoteConnectionByID('020f755c3c082000');
    }

    public function testReplicationLifecycle(): void
    {
        $remote = $this->createRemote('IT-php-replication-remote-' . microtime());
        $source = $this->createTemporaryBucket();
        $target = $this->createTemporaryBucket();
        $name = 'IT-php-replication-' . microtime();

        // create
        $request = new ReplicationCreationRequest();
        $request->setName($name)
            ->setDescription('IT-php replication')
            ->setOrgId($this->orgId)
            ->setRemoteId($remote->getId())
            ->setLocalBucketId($source->getId())
            ->setRemoteBucketId($target->getId())
            ->setMaxQueueSizeBytes(67108860)
            ->setDropNonRetryableData(true)
            ->setMaxAgeSeconds(3600);
        $replication = $this->replicationsService->postReplication($request);
        self::assertInstanceOf(Replication::class, $replication);
        $this->createdReplications[] = $replication->getId();

        self::assertNotEmpty($replication->getId());
        self::assertSame($name, $replication->getName());
        self::assertSame('IT-php replication', $replication->getDescription());
        self::assertSame($this->orgId, $replication->getOrgId());
        self::assertSame($remote->getId(), $replication->getRemoteId());
        self::assertSame($source->getId(), $replication->getLocalBucketId());
        self::assertSame($target->getId(), $replication->getRemoteBucketId());
        self::assertSame(67108860, $replication->getMaxQueueSizeBytes());
        self::assertTrue($replication->getDropNonRetryableData());

        // find by id
        $found = $this->replicationsService->getReplicationByID($replication->getId());
        self::assertInstanceOf(Replication::class, $found);
        self::assertSame($replication->getId(), $found->getId());
        self::assertSame($name, $found->getName());

        // validate
        $this->replicationsService->postValidateReplicationByID($replication->getId());

        // list and filter
        $replications = $this->replicationsService->getReplications($this->orgId);
        self::assertInstanceOf(Replications::class, $replications);
        self::assertContains($replication->getId(), $this->replicationIds($replications));

        foreach ([[$name, null, null], [null, $remote->getId(), null], [null, null, $source->getId()]] as $filter) {
            $replications = $this->replicationsService->getReplications($this->orgId, null, $filter[0], $filter[1], $filter[2]);
            self::assertInstanceOf(Replications::class, $replications);
            self::assertSame([$replication->getId()], $this->replicationIds($replications));
        }

        $replications = $this->replicationsService->getReplications($this->orgId, null, null, null, $target->getId());
        self::assertInstanceOf(Replications::class, $replications);
        self::assertSame([], $this->replicationIds($replications));

        // the written data are replicated into the target bucket
        $this->client->createWriteApi()->writeRaw('replicated,host=a value=42i 1', WritePrecision::S, $source->getName());
        $value = null;
        for ($i = 0; $i < 50 && $value === null; $i++) {
            $tables = $this->client->createQueryApi()->query(self::fluxAll($target->getName(), 'replicated'));
            if (count($tables) > 0) {
                $value = $tables[0]->records[0]->getValue();
            } else {
                usleep(200000);
            }
        }
        self::assertSame(42, $value);

        // update
        $update = new ReplicationUpdateRequest();
        $update->setName($name . '-updated')
            ->setDescription('updated')
            ->setMaxQueueSizeBytes(33554430)
            ->setDropNonRetryableData(false);
        $updated = $this->replicationsService->patchReplicationByID($replication->getId(), $update);
        self::assertInstanceOf(Replication::class, $updated);
        self::assertSame($name . '-updated', $updated->getName());
        self::assertSame('updated', $updated->getDescription());
        self::assertSame(33554430, $updated->getMaxQueueSizeBytes());
        self::assertFalse($updated->getDropNonRetryableData());
        self::assertSame($target->getId(), $updated->getRemoteBucketId());

        // delete
        $this->replicationsService->deleteReplicationByID($replication->getId());

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->replicationsService->getReplicationByID($replication->getId());
    }

    public function testReplicationValidationFails(): void
    {
        // the remote uses invalid token
        $request = new RemoteConnectionCreationRequest();
        $request->setName('IT-php-remote-bad-token-' . microtime())
            ->setOrgId($this->orgId)
            ->setRemoteUrl($this->remoteUrl())
            ->setRemoteApiToken('IT-php-invalid-token')
            ->setRemoteOrgId($this->orgId)
            ->setAllowInsecureTls(false);
        $remote = $this->remotesService->postRemoteConnection($request);
        self::assertInstanceOf(RemoteConnection::class, $remote);
        $this->createdRemotes[] = $remote->getId();

        $source = $this->createTemporaryBucket();
        $target = $this->createTemporaryBucket();
        $replicationRequest = new ReplicationCreationRequest();
        $replicationRequest->setName('IT-php-replication-invalid-' . microtime())
            ->setOrgId($this->orgId)
            ->setRemoteId($remote->getId())
            ->setLocalBucketId($source->getId())
            ->setRemoteBucketId($target->getId())
            ->setMaxQueueSizeBytes(67108860);

        // the replication is created, but the validation fails
        $replication = $this->replicationsService->postReplication($replicationRequest);
        self::assertInstanceOf(Replication::class, $replication);
        $this->createdReplications[] = $replication->getId();

        try {
            $this->replicationsService->postValidateReplicationByID($replication->getId());
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(400, $e->getCode());
            self::assertStringContainsString('invalid response code 401', (string)$e->getResponseBody());
        }

        // a remote used by a replication cannot be deleted
        try {
            $this->remotesService->deleteRemoteConnectionByID($remote->getId());
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertStringContainsString('replication references it', (string)$e->getResponseBody());
        }
    }

    public function testReplicationErrors(): void
    {
        // not existing remote
        $request = new ReplicationCreationRequest();
        $request->setName('IT-php-replication-invalid-' . microtime())
            ->setOrgId($this->orgId)
            ->setRemoteId('020f755c3c082000')
            ->setLocalBucketId($this->createTemporaryBucket()->getId())
            ->setRemoteBucketName('target')
            ->setMaxQueueSizeBytes(67108860);
        try {
            $created = $this->replicationsService->postReplication($request);
            if ($created instanceof Replication) {
                $this->createdReplications[] = $created->getId();
            }
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertContains($e->getCode(), [400, 404]);
        }

        try {
            $this->replicationsService->postValidateReplicationByID('020f755c3c082000');
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(404, $e->getCode());
        }

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->replicationsService->deleteReplicationByID('020f755c3c082000');
    }

    private function remoteUrl(): string
    {
        return 'http://localhost:8086';
    }

    private function createRemote(string $name): RemoteConnection
    {
        $request = new RemoteConnectionCreationRequest();
        $request->setName($name)
            ->setDescription('IT-php remote')
            ->setOrgId($this->orgId)
            ->setRemoteUrl($this->remoteUrl())
            ->setRemoteApiToken($this->options['token'])
            ->setRemoteOrgId($this->orgId)
            ->setAllowInsecureTls(false);
        $remote = $this->remotesService->postRemoteConnection($request);
        self::assertInstanceOf(RemoteConnection::class, $remote);
        $this->createdRemotes[] = $remote->getId();
        return $remote;
    }

    /**
     * @return string[]
     */
    private function remoteIds(RemoteConnections $remotes): array
    {
        $ids = [];
        foreach ($remotes->getRemotes() ?? [] as $remote) {
            $ids[] = $remote->getId();
        }
        return $ids;
    }

    /**
     * @return string[]
     */
    private function replicationIds(Replications $replications): array
    {
        $ids = [];
        foreach ($replications->getReplications() ?? [] as $replication) {
            $ids[] = $replication->getId();
        }
        return $ids;
    }
}
