<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Model\AddResourceMemberRequestBody;
use InfluxDB2\Model\Authorization;
use InfluxDB2\Model\Authorizations;
use InfluxDB2\Model\Organization;
use InfluxDB2\Model\Organizations;
use InfluxDB2\Model\PostOrganizationRequest;
use InfluxDB2\Model\PostUser;
use InfluxDB2\Model\ResourceMembers;
use InfluxDB2\Model\ResourceOwners;
use InfluxDB2\Model\SecretKeys;
use InfluxDB2\Model\SecretKeysResponse;
use InfluxDB2\Model\User;
use InfluxDB2\Model\Users;
use InfluxDB2\Service\OrganizationsService;
use InfluxDB2\Service\SecretsService;
use InfluxDB2\Service\SecurityAndAccessEndpointsService;
use InfluxDB2\Service\UsersService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITSecurityAndAccessEndpointsServiceTest extends IntegrationBaseTestCase
{
    /** @var SecurityAndAccessEndpointsService */
    private $service;
    /** @var UsersService */
    private $usersService;
    /** @var OrganizationsService */
    private $orgService;
    /** @var string[] */
    private $createdUserIds = [];
    /** @var string[] */
    private $createdOrgIds = [];

    public function setUp(): void
    {
        parent::setUp();
        /** @var SecurityAndAccessEndpointsService $service */
        $service = $this->client->createService(SecurityAndAccessEndpointsService::class);
        $this->service = $service;
        /** @var UsersService $usersService */
        $usersService = $this->client->createService(UsersService::class);
        $this->usersService = $usersService;
        /** @var OrganizationsService $orgService */
        $orgService = $this->client->createService(OrganizationsService::class);
        $this->orgService = $orgService;
    }

    public function tearDown(): void
    {
        foreach ($this->createdOrgIds as $orgId) {
            try {
                $this->orgService->deleteOrgsID($orgId);
            } catch (ApiException $e) {
                // already deleted
            }
        }
        foreach ($this->createdUserIds as $userId) {
            try {
                $this->usersService->deleteUsersID($userId);
            } catch (ApiException $e) {
                // already deleted
            }
        }
        parent::tearDown();
    }

    public function testUsers(): void
    {
        $user = $this->createUser();

        $users = $this->service->getUsers(null, null, 20, null, $user->getName());
        self::assertInstanceOf(Users::class, $users);
        self::assertCount(1, $users->getUsers());
        self::assertSame($user->getId(), $users->getUsers()[0]->getId());

        $users = $this->service->getUsers(null, null, 100);
        self::assertInstanceOf(Users::class, $users);
        $names = [];
        foreach ($users->getUsers() as $item) {
            $names[] = $item->getName();
        }
        self::assertContains('my-user', $names);
        self::assertContains($user->getName(), $names);

        $found = $this->service->getUsersID($user->getId());
        self::assertInstanceOf(User::class, $found);
        self::assertSame($user->getName(), $found->getName());

        $this->usersService->deleteUsersID($user->getId());
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->service->getUsersID($user->getId());
    }

    public function testOrganizations(): void
    {
        $org = $this->createOrg();

        $orgs = $this->service->getOrgs(null, null, 20, false, $org->getName());
        self::assertInstanceOf(Organizations::class, $orgs);
        self::assertCount(1, $orgs->getOrgs());
        self::assertSame($org->getId(), $orgs->getOrgs()[0]->getId());

        $orgs = $this->service->getOrgs(null, null, 20, false, null, $this->findMyOrg()->getId());
        self::assertInstanceOf(Organizations::class, $orgs);
        self::assertSame($this->orgName(), $orgs->getOrgs()[0]->getName());

        $found = $this->service->getOrgsID($org->getId());
        self::assertInstanceOf(Organization::class, $found);
        self::assertSame($org->getName(), $found->getName());
    }

    public function testOrganizationMembersAndOwners(): void
    {
        $org = $this->createOrg();
        $member = $this->createUser();
        $owner = $this->createUser();

        $body = new AddResourceMemberRequestBody();
        $body->setId($member->getId());
        $this->orgService->postOrgsIDMembers($org->getId(), $body);
        $body = new AddResourceMemberRequestBody();
        $body->setId($owner->getId());
        $this->orgService->postOrgsIDOwners($org->getId(), $body);

        self::assertSame([$member->getId()], $this->memberIds($org->getId()));
        self::assertContains($owner->getId(), $this->ownerIds($org->getId()));

        $this->service->deleteOrgsIDMembersID($member->getId(), $org->getId());
        $this->service->deleteOrgsIDOwnersID($owner->getId(), $org->getId());

        self::assertSame([], $this->memberIds($org->getId()));
        self::assertNotContains($owner->getId(), $this->ownerIds($org->getId()));
    }

    public function testSecrets(): void
    {
        $orgId = $this->findMyOrg()->getId();
        $key1 = 'IT-php-secret-' . uniqid();
        $key2 = $key1 . '-2';

        /** @var SecretsService $secretsService */
        $secretsService = $this->client->createService(SecretsService::class);
        $secretsService->patchOrgsIDSecrets($orgId, [$key1 => 'value-1', $key2 => 'value-2']);
        try {
            self::assertContains($key1, $this->secretKeys($orgId));
            self::assertContains($key2, $this->secretKeys($orgId));

            // delete by POST /secrets/delete
            $keys = new SecretKeys();
            $keys->setSecrets([$key1]);
            $this->service->postOrgsIDSecrets($orgId, $keys);
            self::assertNotContains($key1, $this->secretKeys($orgId));
            self::assertContains($key2, $this->secretKeys($orgId));

            // delete by DELETE /secrets/{secretID}
            $this->service->deleteOrgsIDSecretsID($orgId, $key2);
            self::assertNotContains($key2, $this->secretKeys($orgId));
        } finally {
            $keys = new SecretKeys();
            $keys->setSecrets([$key1, $key2]);
            $secretsService->postOrgsIDSecrets($orgId, $keys);
        }
    }

    public function testAuthorizations(): void
    {
        $authorizations = $this->service->getAuthorizations(null, null, null, null, $this->orgName());
        self::assertInstanceOf(Authorizations::class, $authorizations);
        self::assertNotEmpty($authorizations->getAuthorizations());
        foreach ($authorizations->getAuthorizations() as $authorization) {
            self::assertSame($this->orgName(), $authorization->getOrg());
        }

        $authorizations = $this->service->getAuthorizations(null, null, 'my-user');
        self::assertInstanceOf(Authorizations::class, $authorizations);
        self::assertNotEmpty($authorizations->getAuthorizations());
        foreach ($authorizations->getAuthorizations() as $authorization) {
            self::assertSame('my-user', $authorization->getUser());
        }
        $first = $authorizations->getAuthorizations()[0];

        $found = $this->service->getAuthorizationsID($first->getId());
        self::assertInstanceOf(Authorization::class, $found);
        self::assertSame($first->getId(), $found->getId());
        self::assertSame('my-user', $found->getUser());
        self::assertSame($first->getOrgId(), $found->getOrgId());
        self::assertNotEmpty($found->getPermissions());
    }

    public function testNotExistingAuthorization(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->service->getAuthorizationsID('0fffffffffffffff');
    }

    /**
     * @return string[]
     */
    private function secretKeys(string $orgId): array
    {
        $response = $this->service->getOrgsIDSecrets($orgId);
        self::assertInstanceOf(SecretKeysResponse::class, $response);
        return $response->getSecrets() ?? [];
    }

    /**
     * @return string[]
     */
    private function memberIds(string $orgId): array
    {
        $members = $this->service->getOrgsIDMembers($orgId);
        self::assertInstanceOf(ResourceMembers::class, $members);
        $ids = [];
        foreach ($members->getUsers() ?? [] as $member) {
            $ids[] = $member->getId();
        }
        return $ids;
    }

    /**
     * @return string[]
     */
    private function ownerIds(string $orgId): array
    {
        $owners = $this->service->getOrgsIDOwners($orgId);
        self::assertInstanceOf(ResourceOwners::class, $owners);
        $ids = [];
        foreach ($owners->getUsers() ?? [] as $owner) {
            $ids[] = $owner->getId();
        }
        return $ids;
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

    private function createOrg(): Organization
    {
        $request = new PostOrganizationRequest();
        $request->setName('IT-php-org-' . uniqid());
        $org = $this->orgService->postOrgs($request);
        self::assertInstanceOf(Organization::class, $org);
        $this->createdOrgIds[] = $org->getId();
        return $org;
    }
}
