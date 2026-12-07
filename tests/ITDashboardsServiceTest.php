<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Model\AddResourceMemberRequestBody;
use InfluxDB2\Model\Cell;
use InfluxDB2\Model\CellUpdate;
use InfluxDB2\Model\CreateCell;
use InfluxDB2\Model\CreateDashboardRequest;
use InfluxDB2\Model\Dashboard;
use InfluxDB2\Model\Dashboards;
use InfluxDB2\Model\LabelCreateRequest;
use InfluxDB2\Model\LabelMapping;
use InfluxDB2\Model\LabelResponse;
use InfluxDB2\Model\LabelsResponse;
use InfluxDB2\Model\PatchDashboardRequest;
use InfluxDB2\Model\PostUser;
use InfluxDB2\Model\ResourceMember;
use InfluxDB2\Model\ResourceMembers;
use InfluxDB2\Model\ResourceOwner;
use InfluxDB2\Model\ResourceOwners;
use InfluxDB2\Model\User;
use InfluxDB2\Model\View;
use InfluxDB2\Service\CellsService;
use InfluxDB2\Service\DashboardsService;
use InfluxDB2\Service\LabelsService;
use InfluxDB2\Service\UsersService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITDashboardsServiceTest extends IntegrationBaseTestCase
{
    /** @var DashboardsService */
    private $dashboardsService;
    /** @var string[] */
    private $createdDashboards = [];
    /** @var string[] */
    private $createdLabels = [];
    /** @var string[] */
    private $createdUsers = [];

    public function setUp(): void
    {
        parent::setUp();
        /** @var DashboardsService $service */
        $service = $this->client->createService(DashboardsService::class);
        $this->dashboardsService = $service;
    }

    public function tearDown(): void
    {
        foreach ($this->createdDashboards as $id) {
            try {
                $this->dashboardsService->deleteDashboardsID($id);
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

    public function testDashboardLifecycle(): void
    {
        $orgId = $this->findMyOrg()->getId();
        $name = 'IT-php-dashboard-' . uniqid();

        // create
        $request = new CreateDashboardRequest();
        $request->setOrgId($orgId)->setName($name)->setDescription('IT dashboard');
        $dashboard = $this->dashboardsService->postDashboards($request);
        self::assertInstanceOf(Dashboard::class, $dashboard);
        $this->createdDashboards[] = $dashboard->getId();

        self::assertNotEmpty($dashboard->getId());
        self::assertSame($name, $dashboard->getName());
        self::assertSame('IT dashboard', $dashboard->getDescription());
        self::assertSame($orgId, $dashboard->getOrgId());
        self::assertSame([], $dashboard->getCells());
        self::assertSame([], $dashboard->getLabels());
        self::assertNotNull($dashboard->getMeta()->getCreatedAt());
        self::assertSame('/api/v2/dashboards/' . $dashboard->getId(), $dashboard->getLinks()->getSelf());

        // read back
        $found = $this->dashboardsService->getDashboardsID($dashboard->getId());
        self::assertInstanceOf(Dashboard::class, $found);
        self::assertSame($name, $found->getName());
        self::assertSame('IT dashboard', $found->getDescription());

        // list by org and filter by id
        $byOrg = $this->dashboardsService->getDashboards(null, null, 100, false, null, null, null, $orgId);
        self::assertInstanceOf(Dashboards::class, $byOrg);
        self::assertContains($dashboard->getId(), $this->dashboardIds($byOrg));

        $byOrgName = $this->dashboardsService->getDashboards(null, null, 100, false, null, null, null, null, $this->orgName());
        self::assertInstanceOf(Dashboards::class, $byOrgName);
        self::assertContains($dashboard->getId(), $this->dashboardIds($byOrgName));

        // update
        $patch = new PatchDashboardRequest();
        $patch->setName($name . '-updated')->setDescription('updated description');
        $updated = $this->dashboardsService->patchDashboardsID($dashboard->getId(), null, $patch);
        self::assertInstanceOf(Dashboard::class, $updated);
        self::assertSame($name . '-updated', $updated->getName());
        self::assertSame('updated description', $updated->getDescription());

        $found = $this->dashboardsService->getDashboardsID($dashboard->getId());
        self::assertInstanceOf(Dashboard::class, $found);
        self::assertSame($name . '-updated', $found->getName());

        // delete
        $this->dashboardsService->deleteDashboardsID($dashboard->getId());

        $byOrg = $this->dashboardsService->getDashboards(null, null, 100, false, null, null, null, $orgId);
        self::assertInstanceOf(Dashboards::class, $byOrg);
        self::assertNotContains($dashboard->getId(), $this->dashboardIds($byOrg));

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->dashboardsService->getDashboardsID($dashboard->getId());
    }

    public function testCreateDashboardWithInvalidOrgIdFails(): void
    {
        $request = new CreateDashboardRequest();
        $request->setOrgId('invalid')->setName('IT-php-dashboard-' . uniqid());

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(400);
        $this->dashboardsService->postDashboards($request);
    }

    public function testGetNotExistingDashboard(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->dashboardsService->getDashboardsID('020f755c3c082000');
    }

    public function testCells(): void
    {
        /** @var CellsService $cellsService */
        $cellsService = $this->client->createService(CellsService::class);
        $dashboard = $this->createDashboard();

        // add
        $create = new CreateCell();
        $create->setName('IT cell')->setX(1)->setY(2)->setW(3)->setH(4);
        $cell = $cellsService->postDashboardsIDCells($dashboard->getId(), $create);
        self::assertInstanceOf(Cell::class, $cell);
        self::assertNotEmpty($cell->getId());
        self::assertSame([1, 2, 3, 4], [$cell->getX(), $cell->getY(), $cell->getW(), $cell->getH()]);
        self::assertSame(
            '/api/v2/dashboards/' . $dashboard->getId() . '/cells/' . $cell->getId() . '/view',
            $cell->getLinks()->getView()
        );

        $found = $this->dashboardsService->getDashboardsID($dashboard->getId());
        self::assertInstanceOf(Dashboard::class, $found);
        self::assertSame([$cell->getId()], $this->cellIds($found));

        // the view of the new cell is named after the cell
        $view = $cellsService->getDashboardsIDCellsIDView($dashboard->getId(), $cell->getId());
        self::assertInstanceOf(View::class, $view);
        self::assertSame('IT cell', $view->getName());

        // a second cell copying the view of the first one
        $create = new CreateCell();
        $create->setName('IT cell copy')->setX(0)->setY(0)->setW(6)->setH(2)->setUsingView($cell->getId());
        $copy = $cellsService->postDashboardsIDCells($dashboard->getId(), $create);
        self::assertInstanceOf(Cell::class, $copy);
        self::assertNotSame($cell->getId(), $copy->getId());

        // update
        $update = new CellUpdate();
        $update->setX(5)->setY(6)->setW(7)->setH(8);
        $updated = $cellsService->patchDashboardsIDCellsID($dashboard->getId(), $cell->getId(), $update);
        self::assertInstanceOf(Cell::class, $updated);
        self::assertSame($cell->getId(), $updated->getId());
        self::assertSame([5, 6, 7, 8], [$updated->getX(), $updated->getY(), $updated->getW(), $updated->getH()]);

        $found = $this->dashboardsService->getDashboardsID($dashboard->getId());
        self::assertInstanceOf(Dashboard::class, $found);
        $cells = $this->cellsById($found);
        self::assertCount(2, $cells);
        self::assertSame(8, $cells[$cell->getId()]->getH());
        self::assertSame(6, $cells[$copy->getId()]->getW());

        // delete
        $cellsService->deleteDashboardsIDCellsID($dashboard->getId(), $copy->getId());
        $found = $this->dashboardsService->getDashboardsID($dashboard->getId());
        self::assertInstanceOf(Dashboard::class, $found);
        self::assertSame([$cell->getId()], $this->cellIds($found));

        // replace all cells
        $replacement = new Cell();
        $replacement->setId($cell->getId())->setX(0)->setY(1)->setW(12)->setH(3);
        $replaced = $cellsService->putDashboardsIDCells($dashboard->getId(), [$replacement]);
        self::assertInstanceOf(Dashboard::class, $replaced);
        $cells = $this->cellsById($replaced);
        self::assertSame([$cell->getId()], array_keys($cells));
        self::assertSame([0, 1, 12, 3], [
            $cells[$cell->getId()]->getX(),
            $cells[$cell->getId()]->getY(),
            $cells[$cell->getId()]->getW(),
            $cells[$cell->getId()]->getH()
        ]);

        // the cell copy is gone
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $cellsService->getDashboardsIDCellsIDView($dashboard->getId(), $copy->getId());
    }

    public function testCellNotFound(): void
    {
        $dashboard = $this->createDashboard();
        $update = new CellUpdate();
        $update->setW(1);

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->dashboardsService->patchDashboardsIDCellsID($dashboard->getId(), '020f755c3c082000', $update);
    }

    public function testDashboardLabels(): void
    {
        $dashboard = $this->createDashboard();
        $labelId = $this->createLabel();

        $mapping = new LabelMapping();
        $mapping->setLabelId($labelId);
        $response = $this->dashboardsService->postDashboardsIDLabels($dashboard->getId(), $mapping);
        self::assertInstanceOf(LabelResponse::class, $response);
        self::assertSame($labelId, $response->getLabel()->getId());

        $labels = $this->dashboardsService->getDashboardsIDLabels($dashboard->getId());
        self::assertInstanceOf(LabelsResponse::class, $labels);
        self::assertCount(1, $labels->getLabels());
        self::assertSame($labelId, $labels->getLabels()[0]->getId());
        self::assertSame(['color' => 'ff00ff'], $labels->getLabels()[0]->getProperties());

        $found = $this->dashboardsService->getDashboardsID($dashboard->getId());
        self::assertInstanceOf(Dashboard::class, $found);
        self::assertCount(1, $found->getLabels());
        self::assertSame($labelId, $found->getLabels()[0]->getId());

        $this->dashboardsService->deleteDashboardsIDLabelsID($dashboard->getId(), $labelId);
        $labels = $this->dashboardsService->getDashboardsIDLabels($dashboard->getId());
        self::assertInstanceOf(LabelsResponse::class, $labels);
        self::assertSame([], $labels->getLabels());
    }

    public function testDashboardMembersAndOwners(): void
    {
        $dashboard = $this->createDashboard();
        $user = $this->createUser();

        // members
        $body = new AddResourceMemberRequestBody();
        $body->setId($user->getId());
        $member = $this->dashboardsService->postDashboardsIDMembers($dashboard->getId(), $body);
        self::assertInstanceOf(ResourceMember::class, $member);
        self::assertSame($user->getId(), $member->getId());
        self::assertSame($user->getName(), $member->getName());
        self::assertSame(ResourceMember::ROLE_MEMBER, $member->getRole());

        $members = $this->dashboardsService->getDashboardsIDMembers($dashboard->getId());
        self::assertInstanceOf(ResourceMembers::class, $members);
        self::assertContains($user->getId(), $this->memberIds($members->getUsers()));

        $this->dashboardsService->deleteDashboardsIDMembersID($user->getId(), $dashboard->getId());
        $members = $this->dashboardsService->getDashboardsIDMembers($dashboard->getId());
        self::assertInstanceOf(ResourceMembers::class, $members);
        self::assertNotContains($user->getId(), $this->memberIds($members->getUsers()));

        // owners
        $owner = $this->dashboardsService->postDashboardsIDOwners($dashboard->getId(), $body);
        self::assertInstanceOf(ResourceOwner::class, $owner);
        self::assertSame($user->getId(), $owner->getId());
        self::assertSame(ResourceOwner::ROLE_OWNER, $owner->getRole());

        $owners = $this->dashboardsService->getDashboardsIDOwners($dashboard->getId());
        self::assertInstanceOf(ResourceOwners::class, $owners);
        self::assertContains($user->getId(), $this->memberIds($owners->getUsers()));

        $this->dashboardsService->deleteDashboardsIDOwnersID($user->getId(), $dashboard->getId());
        $owners = $this->dashboardsService->getDashboardsIDOwners($dashboard->getId());
        self::assertInstanceOf(ResourceOwners::class, $owners);
        self::assertNotContains($user->getId(), $this->memberIds($owners->getUsers()));
    }

    private function createDashboard(): Dashboard
    {
        $request = new CreateDashboardRequest();
        $request->setOrgId($this->findMyOrg()->getId())->setName('IT-php-dashboard-' . uniqid());
        $dashboard = $this->dashboardsService->postDashboards($request);
        self::assertInstanceOf(Dashboard::class, $dashboard);
        $this->createdDashboards[] = $dashboard->getId();
        return $dashboard;
    }

    private function createLabel(): string
    {
        /** @var LabelsService $labelsService */
        $labelsService = $this->client->createService(LabelsService::class);
        $request = new LabelCreateRequest();
        $request->setOrgId($this->findMyOrg()->getId())
            ->setName('IT-php-label-' . uniqid())
            ->setProperties(['color' => 'ff00ff']);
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
    private function dashboardIds(Dashboards $dashboards): array
    {
        $ids = [];
        foreach ($dashboards->getDashboards() as $dashboard) {
            $ids[] = $dashboard->getId();
        }
        return $ids;
    }

    /**
     * @return string[]
     */
    private function cellIds(Dashboard $dashboard): array
    {
        return array_keys($this->cellsById($dashboard));
    }

    /**
     * @return array<string, Cell>
     */
    private function cellsById(Dashboard $dashboard): array
    {
        $cells = [];
        foreach ($dashboard->getCells() as $cell) {
            $cells[$cell->getId()] = $cell;
        }
        return $cells;
    }

    /**
     * @param ResourceMember[]|ResourceOwner[] $users
     * @return string[]
     */
    private function memberIds(array $users): array
    {
        $ids = [];
        foreach ($users as $user) {
            $ids[] = $user->getId();
        }
        return $ids;
    }
}
