<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Client;
use InfluxDB2\Model\Authorization;
use InfluxDB2\Model\AuthorizationPostRequest;
use InfluxDB2\Model\AuthorizationUpdateRequest;
use InfluxDB2\Model\Authorizations;
use InfluxDB2\Model\Permission;
use InfluxDB2\Model\PermissionResource;
use InfluxDB2\Model\WritePrecision;
use InfluxDB2\Service\AuthorizationsService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITAuthorizationsServiceTest extends IntegrationBaseTestCase
{
    /** @var AuthorizationsService */
    private $authorizationsService;
    /** @var Authorization[] */
    private $createdAuthorizations = [];

    public function setUp(): void
    {
        parent::setUp();
        /** @var AuthorizationsService $service */
        $service = $this->client->createService(AuthorizationsService::class);
        $this->authorizationsService = $service;
    }

    public function tearDown(): void
    {
        foreach ($this->createdAuthorizations as $authorization) {
            try {
                $this->authorizationsService->deleteAuthorizationsID($authorization->getId());
            } catch (ApiException $e) {
                // already deleted by the test
            }
        }
        parent::tearDown();
    }

    public function testBucketScopedTokenCanWriteAndQuery(): void
    {
        $bucket = $this->createTemporaryBucket();
        $authorization = $this->createBucketAuthorization($bucket->getId(), [Permission::ACTION_READ, Permission::ACTION_WRITE]);

        self::assertNotEmpty($authorization->getToken());
        self::assertSame('active', $authorization->getStatus());
        self::assertCount(2, $authorization->getPermissions());

        $client = new Client(array_merge($this->options, ['token' => $authorization->getToken()]));
        try {
            $client->createWriteApi()->writeRaw('auth value=7i 1', WritePrecision::S, $bucket->getName());
            $tables = $client->createQueryApi()->query(self::fluxAll($bucket->getName(), 'auth'));

            self::assertCount(1, $tables);
            self::assertSame(7, $tables[0]->records[0]->getValue());

            // the token has no access to other buckets
            try {
                $client->createWriteApi()->writeRaw('auth value=7i 1', WritePrecision::S, $this->defaultBucketName());
                self::fail('ApiException expected');
            } catch (ApiException $e) {
                self::assertContains($e->getCode(), [403, 404]);
            }
        } finally {
            $client->close();
        }
    }

    public function testReadOnlyTokenCannotWrite(): void
    {
        $bucket = $this->createTemporaryBucket();
        $authorization = $this->createBucketAuthorization($bucket->getId(), [Permission::ACTION_READ]);

        $client = new Client(array_merge($this->options, ['token' => $authorization->getToken()]));
        try {
            $client->createWriteApi()->writeRaw('auth value=1i 1', WritePrecision::S, $bucket->getName());
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertContains($e->getCode(), [403, 404]);
        } finally {
            $client->close();
        }
    }

    public function testInactiveTokenIsRejected(): void
    {
        $bucket = $this->createTemporaryBucket();
        $authorization = $this->createBucketAuthorization($bucket->getId(), [Permission::ACTION_READ]);

        $client = new Client(array_merge($this->options, ['token' => $authorization->getToken()]));
        try {
            self::assertSame([], $client->createQueryApi()->query(self::fluxAll($bucket->getName(), 'auth')));

            $update = new AuthorizationUpdateRequest();
            $update->setStatus(AuthorizationUpdateRequest::STATUS_INACTIVE);
            $updated = $this->authorizationsService->patchAuthorizationsID($authorization->getId(), $update);
            self::assertInstanceOf(Authorization::class, $updated);
            self::assertSame('inactive', $updated->getStatus());

            try {
                $client->createQueryApi()->query(self::fluxAll($bucket->getName(), 'auth'));
                self::fail('ApiException expected');
            } catch (ApiException $e) {
                self::assertContains($e->getCode(), [401, 403, 404]);
            }
        } finally {
            $client->close();
        }
    }

    public function testFindAndDeleteAuthorization(): void
    {
        $bucket = $this->createTemporaryBucket();
        $authorization = $this->createBucketAuthorization($bucket->getId(), [Permission::ACTION_READ]);

        $found = $this->authorizationsService->getAuthorizationsID($authorization->getId());
        self::assertInstanceOf(Authorization::class, $found);
        self::assertSame($authorization->getId(), $found->getId());
        self::assertSame('IT-php authorization', $found->getDescription());

        $authorizations = $this->authorizationsService->getAuthorizations(null, null, null, null, $this->orgName());
        self::assertInstanceOf(Authorizations::class, $authorizations);
        $ids = [];
        foreach ($authorizations->getAuthorizations() as $item) {
            $ids[] = $item->getId();
        }
        self::assertContains($authorization->getId(), $ids);

        $this->authorizationsService->deleteAuthorizationsID($authorization->getId());

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->authorizationsService->getAuthorizationsID($authorization->getId());
    }

    /**
     * @param string[] $actions
     */
    private function createBucketAuthorization(string $bucketId, array $actions): Authorization
    {
        $orgId = $this->findMyOrg()->getId();

        $permissions = [];
        foreach ($actions as $action) {
            $resource = new PermissionResource();
            $resource->setType(PermissionResource::TYPE_BUCKETS)
                ->setId($bucketId)
                ->setOrgId($orgId);
            $permission = new Permission();
            $permission->setAction($action)->setResource($resource);
            $permissions[] = $permission;
        }

        $request = new AuthorizationPostRequest();
        $request->setOrgId($orgId)
            ->setDescription('IT-php authorization')
            ->setPermissions($permissions);

        $authorization = $this->authorizationsService->postAuthorizations($request);
        self::assertInstanceOf(Authorization::class, $authorization);
        $this->createdAuthorizations[] = $authorization;

        return $authorization;
    }
}
