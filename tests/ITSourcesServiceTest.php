<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Model\Buckets;
use InfluxDB2\Model\HealthCheck;
use InfluxDB2\Model\Source;
use InfluxDB2\Model\Sources;
use InfluxDB2\Service\SourcesService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITSourcesServiceTest extends IntegrationBaseTestCase
{
    /** @var SourcesService */
    private $service;

    public function setUp(): void
    {
        parent::setUp();
        /** @var SourcesService $service */
        $service = $this->client->createService(SourcesService::class);
        $this->service = $service;
    }

    public function testSourceLifecycle(): void
    {
        $orgId = $this->findMyOrg()->getId();
        $name = 'IT-php-source-' . uniqid();

        // create
        $request = new Source();
        $request->setOrgId($orgId)
            ->setName($name)
            ->setType(Source::TYPE_V1)
            ->setUrl('http://localhost:8086')
            ->setDefaultRp('autogen');
        $source = $this->service->postSources($request);
        self::assertInstanceOf(Source::class, $source);

        try {
            self::assertNotEmpty($source->getId());
            self::assertSame($orgId, $source->getOrgId());
            self::assertSame($name, $source->getName());
            self::assertSame(Source::TYPE_V1, $source->getType());
            self::assertSame('http://localhost:8086', $source->getUrl());
            self::assertSame('autogen', $source->getDefaultRp());
            self::assertFalse($source->getDefault());
            self::assertSame('/api/v2/sources/' . $source->getId(), $source->getLinks()->getSelf());

            // read back
            $found = $this->service->getSourcesID($source->getId());
            self::assertInstanceOf(Source::class, $found);
            self::assertSame($name, $found->getName());
            self::assertSame('http://localhost:8086', $found->getUrl());

            // list
            $sources = $this->service->getSources(null, $this->orgName());
            self::assertInstanceOf(Sources::class, $sources);
            $names = [];
            foreach ($sources->getSources() as $item) {
                $names[] = $item->getName();
            }
            self::assertContains($name, $names);

            // update
            $patch = new Source();
            $patch->setName($name . '-updated')->setDefaultRp('rp2');
            $updated = $this->service->patchSourcesID($source->getId(), $patch);
            self::assertInstanceOf(Source::class, $updated);
            self::assertSame($source->getId(), $updated->getId());
            self::assertSame($name . '-updated', $updated->getName());
            self::assertSame('rp2', $updated->getDefaultRp());
            self::assertSame('http://localhost:8086', $updated->getUrl());

            $found = $this->service->getSourcesID($source->getId());
            self::assertInstanceOf(Source::class, $found);
            self::assertSame($name . '-updated', $found->getName());

            // health
            $health = $this->service->getSourcesIDHealth($source->getId());
            self::assertInstanceOf(HealthCheck::class, $health);
            self::assertSame('sources', $health->getName());
            self::assertSame(HealthCheck::STATUS_PASS, $health->getStatus());
            self::assertSame('source is healthy', $health->getMessage());
        } finally {
            // delete
            $this->service->deleteSourcesID($source->getId());
        }

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->expectExceptionMessage('source not found');
        $this->service->getSourcesID($source->getId());
    }

    public function testDefaultSource(): void
    {
        $sources = $this->service->getSources();
        self::assertInstanceOf(Sources::class, $sources);
        self::assertSame('/api/v2/sources', $sources->getLinks()->getSelf());

        $default = null;
        foreach ($sources->getSources() as $source) {
            if ($source->getDefault() === true) {
                $default = $source;
            }
        }
        self::assertNotNull($default);
        self::assertSame(Source::TYPE_SELF, $default->getType());

        $buckets = $this->service->getSourcesIDBuckets($default->getId(), null, $this->orgName());
        self::assertInstanceOf(Buckets::class, $buckets);
        $names = [];
        foreach ($buckets->getBuckets() as $bucket) {
            $names[] = $bucket->getName();
        }
        self::assertContains($this->defaultBucketName(), $names);
    }

    public function testNotExistingSource(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->service->getSourcesID('0fffffffffffffff');
    }
}
