<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Model\AddResourceMemberRequestBody;
use InfluxDB2\Model\Organization;
use InfluxDB2\Model\Organizations;
use InfluxDB2\Model\PatchOrganizationRequest;
use InfluxDB2\Model\PostOrganizationRequest;
use InfluxDB2\Model\PostUser;
use InfluxDB2\Model\ResourceMember;
use InfluxDB2\Model\ResourceMembers;
use InfluxDB2\Model\ResourceOwner;
use InfluxDB2\Model\ResourceOwners;
use InfluxDB2\Model\User;
use InfluxDB2\Service\OrganizationsService;
use InfluxDB2\Service\UsersService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITOrganizationsServiceTest extends IntegrationBaseTestCase
{
    /** @var OrganizationsService */
    private $orgService;
    /** @var UsersService */
    private $usersService;
    /** @var string[] ids of organizations created by the test */
    private $createdOrgIds = [];
    /** @var string[] ids of users created by the test */
    private $createdUserIds = [];

    public function setUp(): void
    {
        parent::setUp();
        /** @var OrganizationsService $orgService */
        $orgService = $this->client->createService(OrganizationsService::class);
        $this->orgService = $orgService;
        /** @var UsersService $usersService */
        $usersService = $this->client->createService(UsersService::class);
        $this->usersService = $usersService;
    }

    public function tearDown(): void
    {
        foreach ($this->createdOrgIds as $orgId) {
            try {
                $this->orgService->deleteOrgsID($orgId);
            } catch (ApiException $e) {
                // already deleted by the test
            }
        }
        foreach ($this->createdUserIds as $userId) {
            try {
                $this->usersService->deleteUsersID($userId);
            } catch (ApiException $e) {
                // already deleted by the test
            }
        }
        parent::tearDown();
    }

    public function testOrganizationLifecycle(): void
    {
        $name = 'IT-php-org-' . uniqid();

        // create
        $org = $this->createOrg($name, 'created by integration test');
        self::assertNotEmpty($org->getId());
        self::assertSame($name, $org->getName());
        self::assertSame('created by integration test', $org->getDescription());
        self::assertSame('active', $org->getStatus());
        self::assertNotNull($org->getCreatedAt());
        self::assertSame('/api/v2/orgs/' . $org->getId(), $org->getLinks()->getSelf());

        // read back
        $found = $this->orgService->getOrgsID($org->getId());
        self::assertInstanceOf(Organization::class, $found);
        self::assertSame($org->getId(), $found->getId());
        self::assertSame($name, $found->getName());
        self::assertSame('created by integration test', $found->getDescription());

        // update
        $patch = new PatchOrganizationRequest();
        $patch->setName($name . '-updated')->setDescription('updated description');
        $updated = $this->orgService->patchOrgsID($org->getId(), $patch);
        self::assertInstanceOf(Organization::class, $updated);
        self::assertSame($org->getId(), $updated->getId());
        self::assertSame($name . '-updated', $updated->getName());
        self::assertSame('updated description', $updated->getDescription());

        $found = $this->orgService->getOrgsID($org->getId());
        self::assertInstanceOf(Organization::class, $found);
        self::assertSame($name . '-updated', $found->getName());
        self::assertSame('updated description', $found->getDescription());

        // delete
        $this->orgService->deleteOrgsID($org->getId());

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->orgService->getOrgsID($org->getId());
    }

    public function testFindOrganizations(): void
    {
        $org = $this->createOrg('IT-php-org-' . uniqid(), null);

        // all organizations
        $orgs = $this->orgService->getOrgs(null, null, 100);
        self::assertInstanceOf(Organizations::class, $orgs);
        $names = $this->orgNames($orgs);
        self::assertContains($this->orgName(), $names);
        self::assertContains($org->getName(), $names);

        // by name
        $orgs = $this->orgService->getOrgs(null, null, 20, false, $org->getName());
        self::assertInstanceOf(Organizations::class, $orgs);
        self::assertSame([$org->getName()], $this->orgNames($orgs));
        self::assertSame($org->getId(), $orgs->getOrgs()[0]->getId());

        // by id
        $orgs = $this->orgService->getOrgs(null, null, 20, false, null, $org->getId());
        self::assertInstanceOf(Organizations::class, $orgs);
        self::assertSame([$org->getName()], $this->orgNames($orgs));

        // by user - the operator user is a member of the default organization
        $me = $this->usersService->getMe();
        self::assertInstanceOf(User::class, $me);
        $orgs = $this->orgService->getOrgs(null, null, 100, false, null, null, $me->getId());
        self::assertInstanceOf(Organizations::class, $orgs);
        self::assertContains($this->orgName(), $this->orgNames($orgs));

        // a user without organizations
        $user = $this->createUser();
        $orgs = $this->orgService->getOrgs(null, null, 100, false, null, null, $user->getId());
        self::assertInstanceOf(Organizations::class, $orgs);
        self::assertSame([], $this->orgNames($orgs));

        // pagination
        $orgs = $this->orgService->getOrgs(null, 0, 1);
        self::assertInstanceOf(Organizations::class, $orgs);
        self::assertCount(1, $orgs->getOrgs());
    }

    public function testFindOrganizationByNotExistingName(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->orgService->getOrgs(null, null, 20, false, 'IT-php-org-not-existing-' . uniqid());
    }

    public function testCreateOrganizationWithDuplicateName(): void
    {
        $org = $this->createOrg('IT-php-org-' . uniqid(), null);

        $request = new PostOrganizationRequest();
        $request->setName($org->getName());

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(422);
        $this->expectExceptionMessage('organization with name ' . $org->getName() . ' already exists');
        $duplicate = $this->orgService->postOrgs($request);
        self::assertInstanceOf(Organization::class, $duplicate);
        $this->createdOrgIds[] = $duplicate->getId();
    }

    public function testDeleteNotExistingOrganization(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->orgService->deleteOrgsID('0fffffffffffffff');
    }

    public function testMembers(): void
    {
        $org = $this->createOrg('IT-php-org-' . uniqid(), null);
        $user = $this->createUser();

        // the creator (operator) is the owner, there are no members yet
        self::assertSame([], $this->memberIds($org->getId()));

        // add member
        $body = new AddResourceMemberRequestBody();
        $body->setId($user->getId());
        $member = $this->orgService->postOrgsIDMembers($org->getId(), $body);
        self::assertInstanceOf(ResourceMember::class, $member);
        self::assertSame($user->getId(), $member->getId());
        self::assertSame($user->getName(), $member->getName());
        self::assertSame(ResourceMember::ROLE_MEMBER, $member->getRole());

        self::assertSame([$user->getId()], $this->memberIds($org->getId()));

        // the user now belongs to the organization
        $orgs = $this->orgService->getOrgs(null, null, 100, false, null, null, $user->getId());
        self::assertInstanceOf(Organizations::class, $orgs);
        self::assertSame([$org->getName()], $this->orgNames($orgs));

        // remove member
        $this->orgService->deleteOrgsIDMembersID($user->getId(), $org->getId());
        self::assertSame([], $this->memberIds($org->getId()));
    }

    public function testOwners(): void
    {
        $org = $this->createOrg('IT-php-org-' . uniqid(), null);
        $user = $this->createUser();
        $me = $this->usersService->getMe();
        self::assertInstanceOf(User::class, $me);

        // the creator of the organization is its owner
        self::assertSame([$me->getId()], $this->ownerIds($org->getId()));

        // add owner
        $body = new AddResourceMemberRequestBody();
        $body->setId($user->getId());
        $owner = $this->orgService->postOrgsIDOwners($org->getId(), $body);
        self::assertInstanceOf(ResourceOwner::class, $owner);
        self::assertSame($user->getId(), $owner->getId());
        self::assertSame($user->getName(), $owner->getName());
        self::assertSame(ResourceOwner::ROLE_OWNER, $owner->getRole());

        $owners = $this->ownerIds($org->getId());
        sort($owners);
        $expected = [$me->getId(), $user->getId()];
        sort($expected);
        self::assertSame($expected, $owners);

        // remove owner
        $this->orgService->deleteOrgsIDOwnersID($user->getId(), $org->getId());
        self::assertSame([$me->getId()], $this->ownerIds($org->getId()));
    }

    public function testMembersOfNotExistingOrganization(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->orgService->getOrgsIDMembers('0fffffffffffffff');
    }

    private function createOrg(string $name, ?string $description): Organization
    {
        $request = new PostOrganizationRequest();
        $request->setName($name);
        if ($description !== null) {
            $request->setDescription($description);
        }
        $org = $this->orgService->postOrgs($request);
        self::assertInstanceOf(Organization::class, $org);
        $this->createdOrgIds[] = $org->getId();
        return $org;
    }

    private function createUser(): User
    {
        $request = new PostUser();
        $request->setName('IT-php-user-' . uniqid());
        $user = $this->usersService->postUsers($request);
        self::assertInstanceOf(User::class, $user);
        $this->createdUserIds[] = $user->getId();
        return $user;
    }

    /**
     * @return string[]
     */
    private function orgNames(Organizations $orgs): array
    {
        $names = [];
        foreach ($orgs->getOrgs() ?? [] as $org) {
            $names[] = $org->getName();
        }
        return $names;
    }

    /**
     * @return string[]
     */
    private function memberIds(string $orgId): array
    {
        $members = $this->orgService->getOrgsIDMembers($orgId);
        self::assertInstanceOf(ResourceMembers::class, $members);
        $ids = [];
        foreach ($members->getUsers() ?? [] as $member) {
            self::assertSame(ResourceMember::ROLE_MEMBER, $member->getRole());
            $ids[] = $member->getId();
        }
        return $ids;
    }

    /**
     * @return string[]
     */
    private function ownerIds(string $orgId): array
    {
        $owners = $this->orgService->getOrgsIDOwners($orgId);
        self::assertInstanceOf(ResourceOwners::class, $owners);
        $ids = [];
        foreach ($owners->getUsers() ?? [] as $owner) {
            self::assertSame(ResourceOwner::ROLE_OWNER, $owner->getRole());
            $ids[] = $owner->getId();
        }
        return $ids;
    }
}
