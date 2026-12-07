<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Model\AddResourceMemberRequestBody;
use InfluxDB2\Model\LabelCreateRequest;
use InfluxDB2\Model\LabelMapping;
use InfluxDB2\Model\LabelResponse;
use InfluxDB2\Model\LabelsResponse;
use InfluxDB2\Model\PostUser;
use InfluxDB2\Model\ResourceMember;
use InfluxDB2\Model\ResourceMembers;
use InfluxDB2\Model\ResourceOwner;
use InfluxDB2\Model\ResourceOwners;
use InfluxDB2\Model\Telegraf;
use InfluxDB2\Model\TelegrafPluginRequest;
use InfluxDB2\Model\TelegrafPlugins;
use InfluxDB2\Model\TelegrafRequestMetadata;
use InfluxDB2\Model\Telegrafs;
use InfluxDB2\Model\User;
use InfluxDB2\Service\LabelsService;
use InfluxDB2\Service\TelegrafPluginsService;
use InfluxDB2\Service\TelegrafsService;
use InfluxDB2\Service\UsersService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITTelegrafsServiceTest extends IntegrationBaseTestCase
{
    const CONFIG = "[agent]\n  interval = \"10s\"\n\n[[inputs.cpu]]\n  percpu = true\n";

    /** @var TelegrafsService */
    private $telegrafsService;
    /** @var string[] */
    private $createdTelegrafs = [];
    /** @var string[] */
    private $createdLabels = [];
    /** @var string[] */
    private $createdUsers = [];

    public function setUp(): void
    {
        parent::setUp();
        /** @var TelegrafsService $service */
        $service = $this->client->createService(TelegrafsService::class);
        $this->telegrafsService = $service;
    }

    public function tearDown(): void
    {
        foreach ($this->createdTelegrafs as $id) {
            try {
                $this->telegrafsService->deleteTelegrafsID($id);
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

    public function testTelegrafLifecycle(): void
    {
        $orgId = $this->findMyOrg()->getId();
        $name = 'IT-php-telegraf-' . uniqid();

        // create
        $telegraf = $this->createTelegraf($name);
        self::assertNotEmpty($telegraf->getId());
        self::assertSame($name, $telegraf->getName());
        self::assertSame('IT telegraf', $telegraf->getDescription());
        self::assertSame($orgId, $telegraf->getOrgId());
        self::assertSame(self::CONFIG, $telegraf->getConfig());
        self::assertSame([$this->defaultBucketName()], $telegraf->getMetadata()->getBuckets());
        self::assertSame('/api/v2/telegrafs/' . $telegraf->getId(), $telegraf->getLinks()->getSelf());

        // the JSON representation
        $json = $this->telegrafsService->getTelegrafsID($telegraf->getId(), null, 'application/json');
        self::assertIsString($json);
        $decoded = json_decode($json, true);
        self::assertIsArray($decoded);
        self::assertSame($telegraf->getId(), $decoded['id']);
        self::assertSame($name, $decoded['name']);
        self::assertSame(self::CONFIG, $decoded['config']);

        // list by org
        $telegrafs = $this->telegrafsService->getTelegrafs(null, $orgId);
        self::assertInstanceOf(Telegrafs::class, $telegrafs);
        self::assertContains($telegraf->getId(), $this->telegrafIds($telegrafs));

        $all = $this->telegrafsService->getTelegrafs();
        self::assertInstanceOf(Telegrafs::class, $all);
        self::assertContains($telegraf->getId(), $this->telegrafIds($all));

        // update
        $newConfig = "[agent]\n  interval = \"30s\"\n\n[[inputs.mem]]\n";
        $metadata = new TelegrafRequestMetadata();
        $metadata->setBuckets(['other-bucket']);
        $request = new TelegrafPluginRequest();
        $request->setName($name . '-updated')
            ->setDescription('updated description')
            ->setOrgId($orgId)
            ->setMetadata($metadata)
            ->setConfig($newConfig);
        $updated = $this->telegrafsService->putTelegrafsID($telegraf->getId(), $request);
        self::assertInstanceOf(Telegraf::class, $updated);
        self::assertSame($telegraf->getId(), $updated->getId());
        self::assertSame($name . '-updated', $updated->getName());
        self::assertSame('updated description', $updated->getDescription());
        self::assertSame($newConfig, $updated->getConfig());
        self::assertSame(['other-bucket'], $updated->getMetadata()->getBuckets());

        $json = $this->telegrafsService->getTelegrafsID($telegraf->getId(), null, 'application/json');
        self::assertIsString($json);
        $decoded = json_decode($json, true);
        self::assertIsArray($decoded);
        self::assertSame($newConfig, $decoded['config']);
        self::assertSame(['buckets' => ['other-bucket']], $decoded['metadata']);

        // delete
        $this->telegrafsService->deleteTelegrafsID($telegraf->getId());

        $telegrafs = $this->telegrafsService->getTelegrafs(null, $orgId);
        self::assertInstanceOf(Telegrafs::class, $telegrafs);
        self::assertNotContains($telegraf->getId(), $this->telegrafIds($telegrafs));

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->telegrafsService->getTelegrafsID($telegraf->getId());
    }

    public function testDeleteNotExistingTelegraf(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->telegrafsService->deleteTelegrafsID('020f755c3c082000');
    }

    public function testTelegrafLabels(): void
    {
        $telegraf = $this->createTelegraf('IT-php-telegraf-' . uniqid());
        $labelId = $this->createLabel();

        $mapping = new LabelMapping();
        $mapping->setLabelId($labelId);
        $response = $this->telegrafsService->postTelegrafsIDLabels($telegraf->getId(), $mapping);
        self::assertInstanceOf(LabelResponse::class, $response);
        self::assertSame($labelId, $response->getLabel()->getId());

        $labels = $this->telegrafsService->getTelegrafsIDLabels($telegraf->getId());
        self::assertInstanceOf(LabelsResponse::class, $labels);
        self::assertCount(1, $labels->getLabels());
        self::assertSame($labelId, $labels->getLabels()[0]->getId());
        self::assertSame(['color' => '00ffff'], $labels->getLabels()[0]->getProperties());

        $this->telegrafsService->deleteTelegrafsIDLabelsID($telegraf->getId(), $labelId);
        $labels = $this->telegrafsService->getTelegrafsIDLabels($telegraf->getId());
        self::assertInstanceOf(LabelsResponse::class, $labels);
        self::assertSame([], $labels->getLabels());
    }

    public function testTelegrafMembersAndOwners(): void
    {
        $telegraf = $this->createTelegraf('IT-php-telegraf-' . uniqid());
        $user = $this->createUser();

        $body = new AddResourceMemberRequestBody();
        $body->setId($user->getId());

        // members
        $member = $this->telegrafsService->postTelegrafsIDMembers($telegraf->getId(), $body);
        self::assertInstanceOf(ResourceMember::class, $member);
        self::assertSame($user->getId(), $member->getId());
        self::assertSame($user->getName(), $member->getName());
        self::assertSame(ResourceMember::ROLE_MEMBER, $member->getRole());

        $members = $this->telegrafsService->getTelegrafsIDMembers($telegraf->getId());
        self::assertInstanceOf(ResourceMembers::class, $members);
        self::assertContains($user->getId(), $this->userIds($members->getUsers()));

        $this->telegrafsService->deleteTelegrafsIDMembersID($user->getId(), $telegraf->getId());
        $members = $this->telegrafsService->getTelegrafsIDMembers($telegraf->getId());
        self::assertInstanceOf(ResourceMembers::class, $members);
        self::assertNotContains($user->getId(), $this->userIds($members->getUsers()));

        // owners
        $owner = $this->telegrafsService->postTelegrafsIDOwners($telegraf->getId(), $body);
        self::assertInstanceOf(ResourceOwner::class, $owner);
        self::assertSame($user->getId(), $owner->getId());
        self::assertSame(ResourceOwner::ROLE_OWNER, $owner->getRole());

        $owners = $this->telegrafsService->getTelegrafsIDOwners($telegraf->getId());
        self::assertInstanceOf(ResourceOwners::class, $owners);
        self::assertContains($user->getId(), $this->userIds($owners->getUsers()));

        $this->telegrafsService->deleteTelegrafsIDOwnersID($user->getId(), $telegraf->getId());
        $owners = $this->telegrafsService->getTelegrafsIDOwners($telegraf->getId());
        self::assertInstanceOf(ResourceOwners::class, $owners);
        self::assertNotContains($user->getId(), $this->userIds($owners->getUsers()));
    }

    public function testTelegrafPlugins(): void
    {
        /** @var TelegrafPluginsService $pluginsService */
        $pluginsService = $this->client->createService(TelegrafPluginsService::class);

        // unfiltered list cannot be deserialized (processor/aggregator types are rejected), filter by type
        $inputs = $pluginsService->getTelegrafPlugins(null, 'input');
        self::assertInstanceOf(TelegrafPlugins::class, $inputs);
        self::assertNotEmpty($inputs->getVersion());
        self::assertSame('linux', $inputs->getOs());
        $inputNames = $this->pluginNames($inputs, 'input');
        self::assertContains('cpu', $inputNames);
        self::assertContains('mem', $inputNames);
        self::assertNotContains('influxdb_v2', $inputNames);

        $outputs = $pluginsService->getTelegrafPlugins(null, 'output');
        self::assertInstanceOf(TelegrafPlugins::class, $outputs);
        $outputNames = $this->pluginNames($outputs, 'output');
        self::assertContains('influxdb_v2', $outputNames);
        self::assertNotContains('cpu', $outputNames);
    }

    /**
     * @return string[]
     */
    private function pluginNames(TelegrafPlugins $plugins, string $expectedType): array
    {
        self::assertNotEmpty($plugins->getPlugins());
        $names = [];
        foreach ($plugins->getPlugins() as $plugin) {
            self::assertSame($expectedType, $plugin->getType());
            self::assertNotEmpty($plugin->getDescription());
            $names[] = $plugin->getName();
        }
        return $names;
    }

    private function createTelegraf(string $name): Telegraf
    {
        $metadata = new TelegrafRequestMetadata();
        $metadata->setBuckets([$this->defaultBucketName()]);
        $request = new TelegrafPluginRequest();
        $request->setName($name)
            ->setDescription('IT telegraf')
            ->setOrgId($this->findMyOrg()->getId())
            ->setMetadata($metadata)
            ->setConfig(self::CONFIG);
        $telegraf = $this->telegrafsService->postTelegrafs($request);
        self::assertInstanceOf(Telegraf::class, $telegraf);
        $this->createdTelegrafs[] = $telegraf->getId();
        return $telegraf;
    }

    private function createLabel(): string
    {
        /** @var LabelsService $labelsService */
        $labelsService = $this->client->createService(LabelsService::class);
        $request = new LabelCreateRequest();
        $request->setOrgId($this->findMyOrg()->getId())
            ->setName('IT-php-label-' . uniqid())
            ->setProperties(['color' => '00ffff']);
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
    private function telegrafIds(Telegrafs $telegrafs): array
    {
        $ids = [];
        foreach ($telegrafs->getConfigurations() as $telegraf) {
            $ids[] = $telegraf->getId();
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
