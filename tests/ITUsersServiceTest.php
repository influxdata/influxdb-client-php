<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Model\PostUser;
use InfluxDB2\Model\User;
use InfluxDB2\Model\Users;
use InfluxDB2\Service\UsersService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITUsersServiceTest extends IntegrationBaseTestCase
{
    /** @var UsersService */
    private $usersService;
    /** @var string[] ids of users created by the test */
    private $createdUserIds = [];

    public function setUp(): void
    {
        parent::setUp();
        /** @var UsersService $usersService */
        $usersService = $this->client->createService(UsersService::class);
        $this->usersService = $usersService;
    }

    public function tearDown(): void
    {
        foreach ($this->createdUserIds as $userId) {
            try {
                $this->usersService->deleteUsersID($userId);
            } catch (ApiException $e) {
                // already deleted by the test
            }
        }
        parent::tearDown();
    }

    public function testUserService(): void
    {
        $users = $this->usersService->getUsers()->getUsers();
        foreach ($users as $user) {
            self::assertNotEmpty($user->getName());
            self::assertNotEmpty($user->getId());
            self::assertNotEmpty($user->getLinks()->getSelf());
        }
    }

    public function testUserLifecycle(): void
    {
        $name = 'IT-php-user-' . uniqid();

        // create
        $request = new PostUser();
        $request->setName($name)->setStatus(PostUser::STATUS_ACTIVE);
        $user = $this->usersService->postUsers($request);
        self::assertInstanceOf(User::class, $user);
        $this->createdUserIds[] = $user->getId();
        self::assertNotEmpty($user->getId());
        self::assertSame($name, $user->getName());
        self::assertSame(User::STATUS_ACTIVE, $user->getStatus());
        self::assertSame('/api/v2/users/' . $user->getId(), $user->getLinks()->getSelf());

        // read back
        $found = $this->usersService->getUsersID($user->getId());
        self::assertInstanceOf(User::class, $found);
        self::assertSame($user->getId(), $found->getId());
        self::assertSame($name, $found->getName());

        // update
        $patch = new PostUser();
        $patch->setName($name . '-updated')->setStatus(PostUser::STATUS_INACTIVE);
        $updated = $this->usersService->patchUsersID($user->getId(), $patch);
        self::assertInstanceOf(User::class, $updated);
        self::assertSame($user->getId(), $updated->getId());
        self::assertSame($name . '-updated', $updated->getName());
        self::assertSame(User::STATUS_INACTIVE, $updated->getStatus());

        $found = $this->usersService->getUsersID($user->getId());
        self::assertInstanceOf(User::class, $found);
        self::assertSame($name . '-updated', $found->getName());
        self::assertSame(User::STATUS_INACTIVE, $found->getStatus());

        // delete
        $this->usersService->deleteUsersID($user->getId());

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->expectExceptionMessage('user not found');
        $this->usersService->getUsersID($user->getId());
    }

    public function testFindUsers(): void
    {
        $user = $this->createUser();

        // all
        $users = $this->usersService->getUsers(null, null, 100);
        self::assertInstanceOf(Users::class, $users);
        $names = $this->userNames($users);
        self::assertContains('my-user', $names);
        self::assertContains($user->getName(), $names);

        // by name
        $users = $this->usersService->getUsers(null, null, 20, null, $user->getName());
        self::assertInstanceOf(Users::class, $users);
        self::assertSame([$user->getName()], $this->userNames($users));
        self::assertSame($user->getId(), $users->getUsers()[0]->getId());

        // by id
        $users = $this->usersService->getUsers(null, null, 20, null, null, $user->getId());
        self::assertInstanceOf(Users::class, $users);
        self::assertSame([$user->getName()], $this->userNames($users));

        // pagination
        $users = $this->usersService->getUsers(null, 0, 1);
        self::assertInstanceOf(Users::class, $users);
        self::assertCount(1, $users->getUsers());
    }

    public function testFindUserByNotExistingName(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->usersService->getUsers(null, null, 20, null, 'IT-php-user-not-existing-' . uniqid());
    }

    public function testCreateUserWithDuplicateName(): void
    {
        $request = new PostUser();
        $request->setName('my-user');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(422);
        $this->expectExceptionMessage('user with name my-user already exists');
        $this->usersService->postUsers($request);
    }

    public function testMe(): void
    {
        $me = $this->usersService->getMe();
        self::assertInstanceOf(User::class, $me);
        self::assertSame('my-user', $me->getName());
        self::assertSame(User::STATUS_ACTIVE, $me->getStatus());

        $user = $this->usersService->getUsersID($me->getId());
        self::assertInstanceOf(User::class, $user);
        self::assertSame('my-user', $user->getName());
    }

    public function testFlags(): void
    {
        $flags = $this->usersService->getFlags();
        self::assertIsArray($flags);
        // the actual values are not asserted: ObjectSerializer wraps scalar values of `map[string,object]`
        // into arrays, e.g. ['appMetrics' => [false]]
        self::assertArrayHasKey('appMetrics', $flags);
        self::assertArrayHasKey('newAutoRefresh', $flags);
    }

    public function testDeleteNotExistingUser(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->usersService->deleteUsersID('0fffffffffffffff');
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
    private function userNames(Users $users): array
    {
        $names = [];
        foreach ($users->getUsers() ?? [] as $user) {
            $names[] = $user->getName();
        }
        return $names;
    }
}
