<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Model\AddResourceMemberRequestBody;
use InfluxDB2\Model\Bucket;
use InfluxDB2\Model\LabelCreateRequest;
use InfluxDB2\Model\LabelMapping;
use InfluxDB2\Model\LabelResponse;
use InfluxDB2\Model\LabelsResponse;
use InfluxDB2\Model\PostUser;
use InfluxDB2\Model\ResourceMember;
use InfluxDB2\Model\ResourceMembers;
use InfluxDB2\Model\ResourceOwner;
use InfluxDB2\Model\ResourceOwners;
use InfluxDB2\Model\ScraperTargetRequest;
use InfluxDB2\Model\ScraperTargetResponse;
use InfluxDB2\Model\ScraperTargetResponses;
use InfluxDB2\Model\User;
use InfluxDB2\Service\LabelsService;
use InfluxDB2\Service\ScraperTargetsService;
use InfluxDB2\Service\UsersService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITScraperTargetsServiceTest extends IntegrationBaseTestCase
{
    /** @var ScraperTargetsService */
    private $scrapersService;
    /** @var string[] */
    private $createdScrapers = [];
    /** @var string[] */
    private $createdLabels = [];
    /** @var string[] */
    private $createdUsers = [];

    public function setUp(): void
    {
        parent::setUp();
        /** @var ScraperTargetsService $service */
        $service = $this->client->createService(ScraperTargetsService::class);
        $this->scrapersService = $service;
    }

    public function tearDown(): void
    {
        foreach ($this->createdScrapers as $id) {
            try {
                $this->scrapersService->deleteScrapersID($id);
            } catch (ApiException $e) {
                // already deleted by the test
            }
        }
        /** @var LabelsService $labelsService */
        $labelsService = $this->client->createService(LabelsService::class);
        foreach ($this->createdLabels as $id) {
            try {
                $labelsService->deleteLabelsID($id);
            } catch (ApiException $e) {
                // already deleted by the test
            }
        }
        /** @var UsersService $usersService */
        $usersService = $this->client->createService(UsersService::class);
        foreach ($this->createdUsers as $id) {
            try {
                $usersService->deleteUsersID($id);
            } catch (ApiException $e) {
                // already deleted by the test
            }
        }
        parent::tearDown();
    }

    public function testScraperLifecycle(): void
    {
        $org = $this->findMyOrg();
        $bucket = $this->createTemporaryBucket();
        $name = 'IT-php-scraper-' . uniqid();

        // create
        $scraper = $this->createScraper($name, $bucket);
        self::assertNotEmpty($scraper->getId());
        self::assertSame($name, $scraper->getName());
        self::assertSame(ScraperTargetRequest::TYPE_PROMETHEUS, $scraper->getType());
        self::assertSame('http://localhost:8086/metrics', $scraper->getUrl());
        self::assertSame($org->getId(), $scraper->getOrgId());
        self::assertSame($org->getName(), $scraper->getOrg());
        self::assertSame($bucket->getId(), $scraper->getBucketId());
        self::assertSame($bucket->getName(), $scraper->getBucket());
        self::assertFalse((bool)$scraper->getAllowInsecure());
        self::assertSame('/api/v2/scrapers/' . $scraper->getId(), $scraper->getLinks()->getSelf());
        self::assertSame('/api/v2/buckets/' . $bucket->getId(), $scraper->getLinks()->getBucket());

        // read back
        $found = $this->scrapersService->getScrapersID($scraper->getId());
        self::assertInstanceOf(ScraperTargetResponse::class, $found);
        self::assertSame($name, $found->getName());
        self::assertSame($bucket->getId(), $found->getBucketId());

        // list and filter
        $byName = $this->scrapersService->getScrapers(null, $name);
        self::assertSame([$scraper->getId()], $this->scraperIds($byName));

        $byOrgId = $this->scrapersService->getScrapers(null, null, null, $org->getId());
        self::assertContains($scraper->getId(), $this->scraperIds($byOrgId));

        $byOrg = $this->scrapersService->getScrapers(null, null, null, null, $org->getName());
        self::assertContains($scraper->getId(), $this->scraperIds($byOrg));

        $notExisting = $this->scrapersService->getScrapers(null, 'IT-php-not-existing-' . uniqid());
        self::assertSame([], $this->scraperIds($notExisting));

        // update
        // the server resets the type to an empty string when it is missing in the patch
        $update = new ScraperTargetRequest();
        $update->setName($name . '-updated')
            ->setType(ScraperTargetRequest::TYPE_PROMETHEUS)
            ->setUrl('http://127.0.0.1:8086/metrics')
            ->setAllowInsecure(true);
        $updated = $this->scrapersService->patchScrapersID($scraper->getId(), $update);
        self::assertInstanceOf(ScraperTargetResponse::class, $updated);
        self::assertSame($scraper->getId(), $updated->getId());
        self::assertSame($name . '-updated', $updated->getName());
        self::assertSame('http://127.0.0.1:8086/metrics', $updated->getUrl());
        self::assertTrue($updated->getAllowInsecure());
        self::assertSame(ScraperTargetRequest::TYPE_PROMETHEUS, $updated->getType());
        self::assertSame($bucket->getId(), $updated->getBucketId());

        $found = $this->scrapersService->getScrapersID($scraper->getId());
        self::assertInstanceOf(ScraperTargetResponse::class, $found);
        self::assertSame($name . '-updated', $found->getName());
        self::assertTrue($found->getAllowInsecure());

        // delete
        $this->scrapersService->deleteScrapersID($scraper->getId());
        self::assertSame([], $this->scraperIds($this->scrapersService->getScrapers(null, $name . '-updated')));

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->scrapersService->getScrapersID($scraper->getId());
    }

    public function testScraperLabels(): void
    {
        $scraper = $this->createScraper('IT-php-scraper-' . uniqid(), $this->createTemporaryBucket());
        $labelId = $this->createLabel();

        $mapping = new LabelMapping();
        $mapping->setLabelId($labelId);
        $response = $this->scrapersService->postScrapersIDLabels($scraper->getId(), $mapping);
        self::assertInstanceOf(LabelResponse::class, $response);
        self::assertSame($labelId, $response->getLabel()->getId());

        $labels = $this->scrapersService->getScrapersIDLabels($scraper->getId());
        self::assertInstanceOf(LabelsResponse::class, $labels);
        self::assertCount(1, $labels->getLabels());
        self::assertSame($labelId, $labels->getLabels()[0]->getId());
        self::assertSame(['color' => 'ffff00'], $labels->getLabels()[0]->getProperties());

        $this->scrapersService->deleteScrapersIDLabelsID($scraper->getId(), $labelId);
        $labels = $this->scrapersService->getScrapersIDLabels($scraper->getId());
        self::assertInstanceOf(LabelsResponse::class, $labels);
        self::assertSame([], $labels->getLabels());
    }

    public function testScraperMembersAndOwners(): void
    {
        $scraper = $this->createScraper('IT-php-scraper-' . uniqid(), $this->createTemporaryBucket());
        $user = $this->createUser();

        $body = new AddResourceMemberRequestBody();
        $body->setId($user->getId());

        // members
        $member = $this->scrapersService->postScrapersIDMembers($scraper->getId(), $body);
        self::assertInstanceOf(ResourceMember::class, $member);
        self::assertSame($user->getId(), $member->getId());
        self::assertSame($user->getName(), $member->getName());
        self::assertSame(ResourceMember::ROLE_MEMBER, $member->getRole());

        $members = $this->scrapersService->getScrapersIDMembers($scraper->getId());
        self::assertInstanceOf(ResourceMembers::class, $members);
        self::assertContains($user->getId(), $this->userIds($members->getUsers()));

        $this->scrapersService->deleteScrapersIDMembersID($user->getId(), $scraper->getId());
        $members = $this->scrapersService->getScrapersIDMembers($scraper->getId());
        self::assertInstanceOf(ResourceMembers::class, $members);
        self::assertNotContains($user->getId(), $this->userIds($members->getUsers()));

        // owners
        $owner = $this->scrapersService->postScrapersIDOwners($scraper->getId(), $body);
        self::assertInstanceOf(ResourceOwner::class, $owner);
        self::assertSame($user->getId(), $owner->getId());
        self::assertSame(ResourceOwner::ROLE_OWNER, $owner->getRole());

        $owners = $this->scrapersService->getScrapersIDOwners($scraper->getId());
        self::assertInstanceOf(ResourceOwners::class, $owners);
        self::assertContains($user->getId(), $this->userIds($owners->getUsers()));

        $this->scrapersService->deleteScrapersIDOwnersID($user->getId(), $scraper->getId());
        $owners = $this->scrapersService->getScrapersIDOwners($scraper->getId());
        self::assertInstanceOf(ResourceOwners::class, $owners);
        self::assertNotContains($user->getId(), $this->userIds($owners->getUsers()));
    }

    private function createScraper(string $name, Bucket $bucket): ScraperTargetResponse
    {
        $request = new ScraperTargetRequest();
        $request->setName($name)
            ->setType(ScraperTargetRequest::TYPE_PROMETHEUS)
            ->setUrl('http://localhost:8086/metrics')
            ->setOrgId($this->findMyOrg()->getId())
            ->setBucketId($bucket->getId());
        $scraper = $this->scrapersService->postScrapers($request);
        self::assertInstanceOf(ScraperTargetResponse::class, $scraper);
        $this->createdScrapers[] = $scraper->getId();
        return $scraper;
    }

    private function createLabel(): string
    {
        /** @var LabelsService $labelsService */
        $labelsService = $this->client->createService(LabelsService::class);
        $request = new LabelCreateRequest();
        $request->setOrgId($this->findMyOrg()->getId())
            ->setName('IT-php-label-' . uniqid())
            ->setProperties(['color' => 'ffff00']);
        $response = $labelsService->postLabels($request);
        self::assertInstanceOf(LabelResponse::class, $response);
        $id = $response->getLabel()->getId();
        $this->createdLabels[] = $id;
        return $id;
    }

    private function createUser(): User
    {
        /** @var UsersService $usersService */
        $usersService = $this->client->createService(UsersService::class);
        $request = new PostUser();
        $request->setName('IT-php-user-' . uniqid());
        $user = $usersService->postUsers($request);
        self::assertInstanceOf(User::class, $user);
        $this->createdUsers[] = $user->getId();
        return $user;
    }

    /**
     * @return string[]
     */
    private function scraperIds(ScraperTargetResponses $responses): array
    {
        $ids = [];
        foreach ($responses->getConfigurations() as $scraper) {
            $ids[] = $scraper->getId();
        }
        return $ids;
    }

    /**
     * @param ResourceMember[]|ResourceOwner[] $users
     * @return string[]
     */
    private function userIds(array $users): array
    {
        $ids = [];
        foreach ($users as $user) {
            $ids[] = $user->getId();
        }
        return $ids;
    }
}
