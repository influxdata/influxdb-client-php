<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Model\AddResourceMemberRequestBody;
use InfluxDB2\Model\Bucket;
use InfluxDB2\Model\BucketRetentionRules;
use InfluxDB2\Model\Buckets;
use InfluxDB2\Model\LabelCreateRequest;
use InfluxDB2\Model\LabelMapping;
use InfluxDB2\Model\LabelResponse;
use InfluxDB2\Model\LabelsResponse;
use InfluxDB2\Model\PatchBucketRequest;
use InfluxDB2\Model\PatchRetentionRule;
use InfluxDB2\Model\PostBucketRequest;
use InfluxDB2\Model\PostUser;
use InfluxDB2\Model\ResourceMember;
use InfluxDB2\Model\ResourceMembers;
use InfluxDB2\Model\ResourceOwner;
use InfluxDB2\Model\ResourceOwners;
use InfluxDB2\Model\Sources;
use InfluxDB2\Model\User;
use InfluxDB2\ObjectSerializer;
use InfluxDB2\Service\BucketsService;
use InfluxDB2\Service\HealthService;
use InfluxDB2\Service\LabelsService;
use InfluxDB2\Service\SourcesService;
use InfluxDB2\Service\UsersService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITBucketServiceTest extends IntegrationBaseTestCase
{
    public function testHealthService(): void
    {
        $healthService = $this->client->createService(HealthService::class);
        $healthCheck = $healthService->getHealth();
        self::assertEquals("influxdb", $healthCheck->getName());
        self::assertEquals("pass", $healthCheck->getStatus());
    }

    public function testFixNanosTimeSerialization(): void
    {
        self::assertEquals(
            "2020-09-18T08:03:48.12345Z",
            ObjectSerializer::fixDatetimeNanos("2020-09-18T08:03:48.12345Z")
        );

        self::assertEquals(
            "2020-09-18T08:03:48.123456Z",
            ObjectSerializer::fixDatetimeNanos("2020-09-18T08:03:48.123456Z")
        );

        self::assertEquals(
            "2020-09-18T08:03:48.1234567Z",
            ObjectSerializer::fixDatetimeNanos("2020-09-18T08:03:48.1234567Z")
        );

        self::assertEquals(
            "2020-09-18T08:03:48.12345678Z",
            ObjectSerializer::fixDatetimeNanos("2020-09-18T08:03:48.12345678Z")
        );

        self::assertEquals(
            "2020-09-18T08:03:48.12345678Z",
            ObjectSerializer::fixDatetimeNanos("2020-09-18T08:03:48.123456789Z")
        );

        self::assertEquals(
            "2020-09-18T08:03:48.12345678Z",
            ObjectSerializer::fixDatetimeNanos("2020-09-18T08:03:48.1234567899Z")
        );

        self::assertEquals(
            "2021-09-29T06:32:56Z",
            ObjectSerializer::fixDatetimeNanos("2021-09-29T06:32:56Z")
        );
    }

    public function testBucketService(): void
    {
        /** @var BucketsService $bucketsService */
        $bucketsService = $this->client->createService(BucketsService::class);
        $buckets = $bucketsService->getBuckets(null, null, 100, null)->getBuckets();
        foreach ($buckets as $bucket) {
            self::assertNotEmpty($bucket->getName());
            self::assertNotEmpty($bucket->getId());
        }
    }

    public function testBucketServiceCreateBucket(): void
    {
        /** @var BucketsService $bucketsService */
        $bucketsService = $this->client->createService(BucketsService::class);

        $rule = new BucketRetentionRules();
        $rule->setEverySeconds(3600);

        $bucketName = $this->generateBucketName();
        $bucketRequest = new PostBucketRequest();
        $bucketRequest->setName($bucketName)
            ->setRetentionRules([$rule])
            ->setOrgId($this->findMyOrg()->getId());

        //create bucket
        $respBucket = $bucketsService->postBuckets($bucketRequest);
        print $respBucket;
        self::assertEquals($bucketName, $respBucket->getName());

        //find bucket
        $buckets = $bucketsService->getBuckets(null, null, 100, null)->getBuckets();
        $findBucket = null;
        foreach ($buckets as $bucket) {
            self::assertNotEmpty($bucket->getName());
            self::assertNotEmpty($bucket->getId());
            if ($bucket->getId() === $respBucket->getId()) {
                $findBucket = $bucket;
            }
        }
        self::assertNotNull($findBucket);

        //delete bucket
        $bucketsService->deleteBucketsID($findBucket->getId());

        //verify bucket deleted
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->expectExceptionMessage("bucket not found");
        $bucketsService->getBucketsID($findBucket->getId());
    }

    public function testPatchBucket(): void
    {
        /** @var BucketsService $bucketsService */
        $bucketsService = $this->client->createService(BucketsService::class);
        $bucket = $this->createTemporaryBucket();
        self::assertSame(Bucket::TYPE_USER, $bucket->getType());
        // infinite retention by default
        self::assertSame(0, $bucket->getRetentionRules()[0]->getEverySeconds());

        $rule = new PatchRetentionRule();
        $rule->setType(PatchRetentionRule::TYPE_EXPIRE)
            ->setEverySeconds(7200)
            ->setShardGroupDurationSeconds(3600);
        $patch = new PatchBucketRequest();
        $patch->setName($bucket->getName() . '-patched')
            ->setDescription('patched description')
            ->setRetentionRules([$rule]);

        $patched = $bucketsService->patchBucketsID($bucket->getId(), $patch);
        self::assertInstanceOf(Bucket::class, $patched);
        self::assertSame($bucket->getId(), $patched->getId());
        self::assertSame($bucket->getName() . '-patched', $patched->getName());
        self::assertSame('patched description', $patched->getDescription());
        self::assertCount(1, $patched->getRetentionRules());
        self::assertSame(7200, $patched->getRetentionRules()[0]->getEverySeconds());
        self::assertSame(3600, $patched->getRetentionRules()[0]->getShardGroupDurationSeconds());

        $found = $bucketsService->getBucketsID($bucket->getId());
        self::assertInstanceOf(Bucket::class, $found);
        self::assertSame($bucket->getName() . '-patched', $found->getName());
        self::assertSame('patched description', $found->getDescription());
        self::assertSame(7200, $found->getRetentionRules()[0]->getEverySeconds());
        self::assertNotNull($found->getUpdatedAt());
        self::assertGreaterThanOrEqual($found->getCreatedAt(), $found->getUpdatedAt());

        // back to infinite retention
        $rule = new PatchRetentionRule();
        $rule->setType(PatchRetentionRule::TYPE_EXPIRE)->setEverySeconds(0);
        $patch = new PatchBucketRequest();
        $patch->setRetentionRules([$rule]);
        $patched = $bucketsService->patchBucketsID($bucket->getId(), $patch);
        self::assertInstanceOf(Bucket::class, $patched);
        self::assertSame($bucket->getName() . '-patched', $patched->getName());
        self::assertSame(0, $patched->getRetentionRules()[0]->getEverySeconds());
    }

    public function testRetentionRuleShorterThanShardGroupDuration(): void
    {
        /** @var BucketsService $bucketsService */
        $bucketsService = $this->client->createService(BucketsService::class);
        $bucket = $this->createTemporaryBucket();

        $rule = new PatchRetentionRule();
        $rule->setType(PatchRetentionRule::TYPE_EXPIRE)
            ->setEverySeconds(3600)
            ->setShardGroupDurationSeconds(7200);
        $patch = new PatchBucketRequest();
        $patch->setRetentionRules([$rule]);

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(422);
        $bucketsService->patchBucketsID($bucket->getId(), $patch);
    }

    public function testCreateBucketWithDuplicateName(): void
    {
        /** @var BucketsService $bucketsService */
        $bucketsService = $this->client->createService(BucketsService::class);

        $request = new PostBucketRequest();
        $request->setName($this->defaultBucketName())->setOrgId($this->findMyOrg()->getId());

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(422);
        $this->expectExceptionMessage('bucket with name ' . $this->defaultBucketName() . ' already exists');
        $bucketsService->postBuckets($request);
    }

    public function testFindBuckets(): void
    {
        /** @var BucketsService $bucketsService */
        $bucketsService = $this->client->createService(BucketsService::class);
        $bucket = $this->createTemporaryBucket();
        $orgId = $this->findMyOrg()->getId();

        // by name
        $buckets = $bucketsService->getBuckets(null, null, 20, null, null, null, $bucket->getName());
        self::assertInstanceOf(Buckets::class, $buckets);
        self::assertSame([$bucket->getId()], $this->bucketIds($buckets));

        // by id
        $buckets = $bucketsService->getBuckets(null, null, 20, null, null, null, null, $bucket->getId());
        self::assertInstanceOf(Buckets::class, $buckets);
        self::assertSame([$bucket->getId()], $this->bucketIds($buckets));
        self::assertSame($bucket->getName(), $buckets->getBuckets()[0]->getName());

        // by organization name and id
        $buckets = $bucketsService->getBuckets(null, null, 100, null, $this->orgName());
        self::assertInstanceOf(Buckets::class, $buckets);
        $names = $this->bucketNames($buckets);
        self::assertContains($this->defaultBucketName(), $names);
        self::assertContains($bucket->getName(), $names);
        self::assertContains('_monitoring', $names);
        self::assertContains('_tasks', $names);
        foreach ($buckets->getBuckets() as $item) {
            self::assertSame($orgId, $item->getOrgId());
        }

        $buckets = $bucketsService->getBuckets(null, null, 100, null, null, $orgId);
        self::assertInstanceOf(Buckets::class, $buckets);
        self::assertContains($bucket->getName(), $this->bucketNames($buckets));

        // by organization and name
        $buckets = $bucketsService->getBuckets(null, null, 20, null, $this->orgName(), null, $this->defaultBucketName());
        self::assertInstanceOf(Buckets::class, $buckets);
        self::assertSame([$this->defaultBucketName()], $this->bucketNames($buckets));

        // pagination
        $buckets = $bucketsService->getBuckets(null, 0, 1, null, $this->orgName());
        self::assertInstanceOf(Buckets::class, $buckets);
        self::assertCount(1, $buckets->getBuckets());
        $first = $buckets->getBuckets()[0]->getId();
        $buckets = $bucketsService->getBuckets(null, 1, 1, null, $this->orgName());
        self::assertInstanceOf(Buckets::class, $buckets);
        self::assertCount(1, $buckets->getBuckets());
        self::assertNotSame($first, $buckets->getBuckets()[0]->getId());

        // after
        $buckets = $bucketsService->getBuckets(null, null, 1, $first, $this->orgName());
        self::assertInstanceOf(Buckets::class, $buckets);
        self::assertCount(1, $buckets->getBuckets());
        self::assertNotSame($first, $buckets->getBuckets()[0]->getId());
    }

    public function testFindBucketByNotExistingName(): void
    {
        /** @var BucketsService $bucketsService */
        $bucketsService = $this->client->createService(BucketsService::class);

        $buckets = $bucketsService->getBuckets(null, null, 20, null, null, null, 'IT-php-not-existing-' . uniqid());
        self::assertInstanceOf(Buckets::class, $buckets);
        self::assertSame([], $this->bucketIds($buckets));
    }

    public function testSourceBuckets(): void
    {
        /** @var SourcesService $sourcesService */
        $sourcesService = $this->client->createService(SourcesService::class);
        $sources = $sourcesService->getSources();
        self::assertInstanceOf(Sources::class, $sources);
        $sourceId = $sources->getSources()[0]->getId();

        /** @var BucketsService $bucketsService */
        $bucketsService = $this->client->createService(BucketsService::class);
        $buckets = $bucketsService->getSourcesIDBuckets($sourceId, null, $this->orgName());
        self::assertInstanceOf(Buckets::class, $buckets);
        self::assertContains($this->defaultBucketName(), $this->bucketNames($buckets));
    }

    public function testBucketLabels(): void
    {
        /** @var BucketsService $bucketsService */
        $bucketsService = $this->client->createService(BucketsService::class);
        /** @var LabelsService $labelsService */
        $labelsService = $this->client->createService(LabelsService::class);
        $bucket = $this->createTemporaryBucket();

        $request = new LabelCreateRequest();
        $request->setOrgId($this->findMyOrg()->getId())->setName('IT-php-bucket-label-' . uniqid());
        $response = $labelsService->postLabels($request);
        self::assertInstanceOf(LabelResponse::class, $response);
        $label = $response->getLabel();

        try {
            self::assertSame([], $this->bucketLabelNames($bucketsService, $bucket->getId()));

            $mapping = new LabelMapping();
            $mapping->setLabelId($label->getId());
            $response = $bucketsService->postBucketsIDLabels($bucket->getId(), $mapping);
            self::assertInstanceOf(LabelResponse::class, $response);
            self::assertSame($label->getId(), $response->getLabel()->getId());
            self::assertSame($label->getName(), $response->getLabel()->getName());

            self::assertSame([$label->getName()], $this->bucketLabelNames($bucketsService, $bucket->getId()));

            // the label is included in the bucket
            $found = $bucketsService->getBucketsID($bucket->getId());
            self::assertInstanceOf(Bucket::class, $found);
            self::assertCount(1, $found->getLabels());
            self::assertSame($label->getId(), $found->getLabels()[0]->getId());

            $bucketsService->deleteBucketsIDLabelsID($bucket->getId(), $label->getId());
            self::assertSame([], $this->bucketLabelNames($bucketsService, $bucket->getId()));
        } finally {
            $labelsService->deleteLabelsID($label->getId());
        }
    }

    public function testBucketMembersAndOwners(): void
    {
        /** @var BucketsService $bucketsService */
        $bucketsService = $this->client->createService(BucketsService::class);
        /** @var UsersService $usersService */
        $usersService = $this->client->createService(UsersService::class);
        $bucket = $this->createTemporaryBucket();

        $request = new PostUser();
        $request->setName('IT-php-bucket-user-' . uniqid());
        $user = $usersService->postUsers($request);
        self::assertInstanceOf(User::class, $user);

        try {
            $body = new AddResourceMemberRequestBody();
            $body->setId($user->getId());

            // members
            $member = $bucketsService->postBucketsIDMembers($bucket->getId(), $body);
            self::assertInstanceOf(ResourceMember::class, $member);
            self::assertSame($user->getId(), $member->getId());
            self::assertSame($user->getName(), $member->getName());
            self::assertSame(ResourceMember::ROLE_MEMBER, $member->getRole());

            $members = $bucketsService->getBucketsIDMembers($bucket->getId());
            self::assertInstanceOf(ResourceMembers::class, $members);
            self::assertContains($user->getId(), $this->userIds($members->getUsers()));

            $bucketsService->deleteBucketsIDMembersID($user->getId(), $bucket->getId());
            $members = $bucketsService->getBucketsIDMembers($bucket->getId());
            self::assertInstanceOf(ResourceMembers::class, $members);
            self::assertNotContains($user->getId(), $this->userIds($members->getUsers()));

            // owners
            $owner = $bucketsService->postBucketsIDOwners($bucket->getId(), $body);
            self::assertInstanceOf(ResourceOwner::class, $owner);
            self::assertSame($user->getId(), $owner->getId());
            self::assertSame(ResourceOwner::ROLE_OWNER, $owner->getRole());

            $owners = $bucketsService->getBucketsIDOwners($bucket->getId());
            self::assertInstanceOf(ResourceOwners::class, $owners);
            self::assertContains($user->getId(), $this->userIds($owners->getUsers()));

            $bucketsService->deleteBucketsIDOwnersID($user->getId(), $bucket->getId());
            $owners = $bucketsService->getBucketsIDOwners($bucket->getId());
            self::assertInstanceOf(ResourceOwners::class, $owners);
            self::assertNotContains($user->getId(), $this->userIds($owners->getUsers()));
        } finally {
            $usersService->deleteUsersID($user->getId());
        }
    }

    public function testDeleteNotExistingBucket(): void
    {
        /** @var BucketsService $bucketsService */
        $bucketsService = $this->client->createService(BucketsService::class);

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $bucketsService->deleteBucketsID('0fffffffffffffff');
    }

    /**
     * @return string[]
     */
    private function bucketIds(Buckets $buckets): array
    {
        $ids = [];
        foreach ($buckets->getBuckets() ?? [] as $bucket) {
            $ids[] = $bucket->getId();
        }
        return $ids;
    }

    /**
     * @return string[]
     */
    private function bucketNames(Buckets $buckets): array
    {
        $names = [];
        foreach ($buckets->getBuckets() ?? [] as $bucket) {
            $names[] = $bucket->getName();
        }
        return $names;
    }

    /**
     * @return string[]
     */
    private function bucketLabelNames(BucketsService $bucketsService, string $bucketId): array
    {
        $response = $bucketsService->getBucketsIDLabels($bucketId);
        self::assertInstanceOf(LabelsResponse::class, $response);
        $names = [];
        foreach ($response->getLabels() ?? [] as $label) {
            $names[] = $label->getName();
        }
        return $names;
    }

    /**
     * @param User[]|null $users
     * @return string[]
     */
    private function userIds(?array $users): array
    {
        $ids = [];
        foreach ($users ?? [] as $user) {
            $ids[] = $user->getId();
        }
        return $ids;
    }
}
