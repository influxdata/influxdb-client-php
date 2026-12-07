<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Model\DBRP;
use InfluxDB2\Model\DBRPCreate;
use InfluxDB2\Model\DBRPGet;
use InfluxDB2\Model\DBRPs;
use InfluxDB2\Model\DBRPUpdate;
use InfluxDB2\Service\DBRPsService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITDBRPsServiceTest extends IntegrationBaseTestCase
{
    /** @var DBRPsService */
    private $service;

    public function setUp(): void
    {
        parent::setUp();
        /** @var DBRPsService $service */
        $service = $this->client->createService(DBRPsService::class);
        $this->service = $service;
    }

    public function testDBRPLifecycle(): void
    {
        $bucket = $this->createTemporaryBucket();
        $orgId = $this->findMyOrg()->getId();
        $database = 'IT-php-db-' . uniqid();

        // create
        $request = new DBRPCreate();
        $request->setOrgId($orgId)
            ->setBucketId($bucket->getId())
            ->setDatabase($database)
            ->setRetentionPolicy('rp1')
            ->setDefault(true);
        $dbrp = $this->service->postDBRP($request);
        self::assertInstanceOf(DBRP::class, $dbrp);
        self::assertNotEmpty($dbrp->getId());
        self::assertSame($orgId, $dbrp->getOrgId());
        self::assertSame($bucket->getId(), $dbrp->getBucketId());
        self::assertSame($database, $dbrp->getDatabase());
        self::assertSame('rp1', $dbrp->getRetentionPolicy());
        self::assertTrue($dbrp->getDefault());
        self::assertFalse($dbrp->getVirtual());

        try {
            // read back
            $found = $this->service->getDBRPsID($dbrp->getId(), null, $orgId);
            self::assertInstanceOf(DBRPGet::class, $found);
            self::assertSame($dbrp->getId(), $found->getContent()->getId());
            self::assertSame($database, $found->getContent()->getDatabase());
            self::assertSame('rp1', $found->getContent()->getRetentionPolicy());

            // read back by org name
            $found = $this->service->getDBRPsID($dbrp->getId(), null, null, $this->orgName());
            self::assertInstanceOf(DBRPGet::class, $found);
            self::assertSame($dbrp->getId(), $found->getContent()->getId());

            // update
            $update = new DBRPUpdate();
            $update->setRetentionPolicy('rp2');
            $updated = $this->service->patchDBRPID($dbrp->getId(), $update, null, $orgId);
            self::assertInstanceOf(DBRPGet::class, $updated);
            self::assertSame($dbrp->getId(), $updated->getContent()->getId());
            self::assertSame('rp2', $updated->getContent()->getRetentionPolicy());
            self::assertSame($database, $updated->getContent()->getDatabase());

            $found = $this->service->getDBRPsID($dbrp->getId(), null, $orgId);
            self::assertInstanceOf(DBRPGet::class, $found);
            self::assertSame('rp2', $found->getContent()->getRetentionPolicy());
        } finally {
            // delete
            $this->service->deleteDBRPID($dbrp->getId(), null, $orgId);
        }

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->expectExceptionMessage('unable to find DBRP');
        $this->service->getDBRPsID($dbrp->getId(), null, $orgId);
    }

    public function testFindDBRPs(): void
    {
        $bucket = $this->createTemporaryBucket();
        $orgId = $this->findMyOrg()->getId();
        $database = 'IT-php-db-' . uniqid();

        $request = new DBRPCreate();
        $request->setOrg($this->orgName())
            ->setBucketId($bucket->getId())
            ->setDatabase($database)
            ->setRetentionPolicy('autogen');
        $dbrp = $this->service->postDBRP($request);
        self::assertInstanceOf(DBRP::class, $dbrp);

        try {
            // by bucket: the created mapping + the virtual mapping of the bucket itself
            $dbrps = $this->service->getDBRPs(null, $orgId, null, null, $bucket->getId());
            self::assertInstanceOf(DBRPs::class, $dbrps);
            $mappings = [];
            foreach ($dbrps->getContent() as $item) {
                self::assertSame($bucket->getId(), $item->getBucketId());
                $mappings[$item->getDatabase()] = $item->getVirtual();
            }
            self::assertFalse($mappings[$database]);
            self::assertTrue($mappings[$bucket->getName()]);

            // by database
            $dbrps = $this->service->getDBRPs(null, null, $this->orgName(), null, null, null, $database);
            self::assertInstanceOf(DBRPs::class, $dbrps);
            self::assertCount(1, $dbrps->getContent());
            self::assertSame($dbrp->getId(), $dbrps->getContent()[0]->getId());

            // by id
            $dbrps = $this->service->getDBRPs(null, $orgId, null, $dbrp->getId());
            self::assertInstanceOf(DBRPs::class, $dbrps);
            self::assertCount(1, $dbrps->getContent());
            self::assertSame($database, $dbrps->getContent()[0]->getDatabase());

            // by retention policy and database
            $dbrps = $this->service->getDBRPs(null, $orgId, null, null, null, null, $database, 'autogen');
            self::assertInstanceOf(DBRPs::class, $dbrps);
            self::assertCount(1, $dbrps->getContent());

            $dbrps = $this->service->getDBRPs(null, $orgId, null, null, null, null, $database, 'not-existing');
            self::assertInstanceOf(DBRPs::class, $dbrps);
            self::assertCount(0, $dbrps->getContent());
        } finally {
            $this->service->deleteDBRPID($dbrp->getId(), null, $orgId);
        }
    }

    public function testGetDBRPWithoutOrganization(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(400);
        $this->expectExceptionMessage("either 'org' or 'orgID' must be provided");
        $this->service->getDBRPsID('0fffffffffffffff');
    }

    public function testCreateDBRPForNotExistingBucket(): void
    {
        $request = new DBRPCreate();
        $request->setOrgId($this->findMyOrg()->getId())
            ->setBucketId('0fffffffffffffff')
            ->setDatabase('IT-php-db-' . uniqid())
            ->setRetentionPolicy('autogen');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->service->postDBRP($request);
    }
}
