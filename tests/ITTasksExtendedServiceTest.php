<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Model\AddResourceMemberRequestBody;
use InfluxDB2\Model\LabelCreateRequest;
use InfluxDB2\Model\LabelMapping;
use InfluxDB2\Model\LabelResponse;
use InfluxDB2\Model\LabelsResponse;
use InfluxDB2\Model\Logs;
use InfluxDB2\Model\PostUser;
use InfluxDB2\Model\ResourceMember;
use InfluxDB2\Model\ResourceMembers;
use InfluxDB2\Model\ResourceOwner;
use InfluxDB2\Model\ResourceOwners;
use InfluxDB2\Model\Run;
use InfluxDB2\Model\RunManually;
use InfluxDB2\Model\Runs;
use InfluxDB2\Model\Task;
use InfluxDB2\Model\TaskCreateRequest;
use InfluxDB2\Model\Tasks;
use InfluxDB2\Model\TaskStatusType;
use InfluxDB2\Model\User;
use InfluxDB2\Service\LabelsService;
use InfluxDB2\Service\TasksService;
use InfluxDB2\Service\UsersService;

require_once('IntegrationBaseTestCase.php');

/**
 * Covers the parts of the Tasks API which are not tested by ITTaskServiceTest.
 *
 * The tasks are scheduled every 24h and are deleted after the test,
 * so the shared server does not execute them on its own.
 *
 * @group integration
 */
class ITTasksExtendedServiceTest extends IntegrationBaseTestCase
{
    /** @var TasksService */
    private $tasksService;
    /** @var string */
    private $orgId;
    /** @var string[] */
    private $createdTasks = [];
    /** @var string[] */
    private $createdLabels = [];
    /** @var string[] */
    private $createdUsers = [];

    public function setUp(): void
    {
        parent::setUp();
        /** @var TasksService $service */
        $service = $this->client->createService(TasksService::class);
        $this->tasksService = $service;
        $this->orgId = $this->findMyOrg()->getId();
    }

    public function tearDown(): void
    {
        foreach ($this->createdTasks as $id) {
            try {
                $this->tasksService->deleteTasksID($id);
            } catch (ApiException $e) {
                // already deleted by the test
            }
        }
        if (count($this->createdLabels) > 0) {
            /** @var LabelsService $labelsService */
            $labelsService = $this->client->createService(LabelsService::class);
            foreach ($this->createdLabels as $id) {
                try {
                    $labelsService->deleteLabelsID($id);
                } catch (ApiException $e) {
                    // already deleted by the test
                }
            }
        }
        if (count($this->createdUsers) > 0) {
            /** @var UsersService $usersService */
            $usersService = $this->client->createService(UsersService::class);
            foreach ($this->createdUsers as $id) {
                try {
                    $usersService->deleteUsersID($id);
                } catch (ApiException $e) {
                    // already deleted by the test
                }
            }
        }
        parent::tearDown();
    }

    public function testRunAndLogs(): void
    {
        $task = $this->createTask('IT-php-task-run-' . microtime());

        // run manually and wait for completion
        $run = $this->tasksService->postTasksIDRuns($task->getId());
        self::assertInstanceOf(Run::class, $run);
        self::assertSame($task->getId(), $run->getTaskId());
        $run = $this->waitForRun($task->getId(), $run->getId());
        self::assertSame(Run::STATUS_SUCCESS, $run->getStatus());
        self::assertNotNull($run->getStartedAt());
        self::assertNotNull($run->getFinishedAt());
        self::assertSame(
            '/api/v2/tasks/' . $task->getId() . '/runs/' . $run->getId(),
            $run->getLinks()->getSelf()
        );
        $messages = $this->logMessages($run->getLog());
        self::assertContains('Completed(success)', $messages);

        // run logs
        $runLogs = $this->tasksService->getTasksIDRunsIDLogs($task->getId(), $run->getId());
        self::assertInstanceOf(Logs::class, $runLogs);
        $messages = $this->logMessages($runLogs->getEvents());
        self::assertStringStartsWith('Started task from script:', $messages[0]);
        self::assertContains('Completed(success)', $messages);
        foreach ($runLogs->getEvents() as $event) {
            self::assertSame($run->getId(), $event->getRunId());
            self::assertNotNull($event->getTime());
        }

        // task logs contain the events of all runs
        $taskLogs = $this->tasksService->getTasksIDLogs($task->getId());
        self::assertInstanceOf(Logs::class, $taskLogs);
        $runIds = [];
        foreach ($taskLogs->getEvents() as $event) {
            $runIds[] = $event->getRunId();
        }
        self::assertContains($run->getId(), $runIds);

        // the run is listed, also with time filters
        $runs = $this->tasksService->getTasksIDRuns($task->getId(), null, null, 10);
        self::assertInstanceOf(Runs::class, $runs);
        self::assertSame([$run->getId()], $this->runIds($runs));

        $runs = $this->tasksService->getTasksIDRuns(
            $task->getId(),
            null,
            null,
            10,
            new \DateTime('-1 hour'),
            new \DateTime('+1 hour')
        );
        self::assertInstanceOf(Runs::class, $runs);
        self::assertSame([$run->getId()], $this->runIds($runs));

        $runs = $this->tasksService->getTasksIDRuns(
            $task->getId(),
            null,
            null,
            10,
            new \DateTime('-2 hours'),
            new \DateTime('-1 hour')
        );
        self::assertInstanceOf(Runs::class, $runs);
        self::assertSame([], $this->runIds($runs));

        // retry the finished run
        $retry = $this->tasksService->postTasksIDRunsIDRetry($task->getId(), $run->getId());
        self::assertInstanceOf(Run::class, $retry);
        self::assertSame($task->getId(), $retry->getTaskId());
        self::assertNotSame($run->getId(), $retry->getId());
        $retry = $this->waitForRun($task->getId(), $retry->getId());
        self::assertSame(Run::STATUS_SUCCESS, $retry->getStatus());

        $runs = $this->tasksService->getTasksIDRuns($task->getId());
        self::assertInstanceOf(Runs::class, $runs);
        $ids = $this->runIds($runs);
        sort($ids);
        $expected = [$run->getId(), $retry->getId()];
        sort($expected);
        self::assertSame($expected, $ids);
    }

    public function testFailedRun(): void
    {
        $name = 'IT-php-task-fail-' . microtime();
        $flux = 'option task = {name: "' . $name . '", every: 24h}' . "\n"
            . 'from(bucket: "IT-php-not-existing-bucket-' . uniqid() . '") |> range(start: -1h) |> yield()';
        $task = $this->createTaskFromFlux($flux);

        $run = $this->tasksService->postTasksIDRuns($task->getId());
        self::assertInstanceOf(Run::class, $run);
        $run = $this->waitForRun($task->getId(), $run->getId());
        self::assertSame(Run::STATUS_FAILED, $run->getStatus());

        $logs = $this->tasksService->getTasksIDRunsIDLogs($task->getId(), $run->getId());
        self::assertInstanceOf(Logs::class, $logs);
        $messages = $this->logMessages($logs->getEvents());
        self::assertContains('Completed(failed)', $messages);
        self::assertStringContainsString('could not find bucket', implode("\n", $messages));

        $updated = $this->tasksService->getTasksID($task->getId());
        self::assertInstanceOf(Task::class, $updated);
        self::assertSame(Task::LAST_RUN_STATUS_FAILED, $updated->getLastRunStatus());
        self::assertStringContainsString('could not find bucket', (string)$updated->getLastRunError());
    }

    public function testCancelScheduledRun(): void
    {
        $task = $this->createTask('IT-php-task-cancel-' . microtime());

        // schedule a run into the future, so it is still pending
        $scheduledFor = new \DateTime('+1 day');
        $manually = new RunManually();
        $manually->setScheduledFor($scheduledFor);
        $run = $this->tasksService->postTasksIDRuns($task->getId(), null, $manually);
        self::assertInstanceOf(Run::class, $run);
        self::assertSame(Run::STATUS_SCHEDULED, $run->getStatus());
        self::assertSame($scheduledFor->getTimestamp(), $run->getScheduledFor()->getTimestamp());

        $found = $this->tasksService->getTasksIDRunsID($task->getId(), $run->getId());
        self::assertInstanceOf(Run::class, $found);
        self::assertSame(Run::STATUS_SCHEDULED, $found->getStatus());

        // cancel
        $this->tasksService->deleteTasksIDRunsID($task->getId(), $run->getId());
        $found = $this->tasksService->getTasksIDRunsID($task->getId(), $run->getId());
        self::assertInstanceOf(Run::class, $found);
        self::assertSame(Run::STATUS_CANCELED, $found->getStatus());

        // a canceled run is not listed among the finished runs
        $runs = $this->tasksService->getTasksIDRuns($task->getId());
        self::assertInstanceOf(Runs::class, $runs);
        self::assertSame([], $this->runIds($runs));
    }

    public function testRunNotFound(): void
    {
        $task = $this->createTask('IT-php-task-404-' . microtime());

        try {
            $this->tasksService->getTasksIDRunsID($task->getId(), '020f755c3c082000');
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(404, $e->getCode());
        }

        try {
            $this->tasksService->postTasksIDRunsIDRetry($task->getId(), '020f755c3c082000');
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(404, $e->getCode());
        }

        // inactive task cannot be run
        $inactive = $this->createTask('IT-php-task-inactive-' . microtime(), TaskStatusType::INACTIVE);
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(400);
        $this->tasksService->postTasksIDRuns($inactive->getId());
    }

    public function testLabels(): void
    {
        $task = $this->createTask('IT-php-task-labels-' . microtime());

        /** @var LabelsService $labelsService */
        $labelsService = $this->client->createService(LabelsService::class);
        $request = new LabelCreateRequest();
        $request->setOrgId($this->orgId)->setName('IT-php-task-label-' . microtime())->setProperties(['color' => 'ffff00']);
        $labelResponse = $labelsService->postLabels($request);
        self::assertInstanceOf(LabelResponse::class, $labelResponse);
        $label = $labelResponse->getLabel();
        $this->createdLabels[] = $label->getId();

        self::assertSame([], $this->labelIds($task->getId()));

        $mapping = new LabelMapping();
        $mapping->setLabelId($label->getId());
        $added = $this->tasksService->postTasksIDLabels($task->getId(), $mapping);
        self::assertInstanceOf(LabelResponse::class, $added);
        self::assertSame($label->getId(), $added->getLabel()->getId());
        self::assertSame(['color' => 'ffff00'], $added->getLabel()->getProperties());

        self::assertSame([$label->getId()], $this->labelIds($task->getId()));
        $found = $this->tasksService->getTasksID($task->getId());
        self::assertInstanceOf(Task::class, $found);
        self::assertCount(1, $found->getLabels());
        self::assertSame($label->getName(), $found->getLabels()[0]->getName());

        $this->tasksService->deleteTasksIDLabelsID($task->getId(), $label->getId());
        self::assertSame([], $this->labelIds($task->getId()));
    }

    public function testMembersAndOwners(): void
    {
        $task = $this->createTask('IT-php-task-members-' . microtime());
        $user = $this->createUser();

        // members
        $body = new AddResourceMemberRequestBody();
        $body->setId($user->getId());
        $member = $this->tasksService->postTasksIDMembers($task->getId(), $body);
        self::assertInstanceOf(ResourceMember::class, $member);
        self::assertSame($user->getId(), $member->getId());
        self::assertSame($user->getName(), $member->getName());
        self::assertSame(ResourceMember::ROLE_MEMBER, $member->getRole());

        $members = $this->tasksService->getTasksIDMembers($task->getId());
        self::assertInstanceOf(ResourceMembers::class, $members);
        self::assertContains($user->getId(), $this->userIds($members->getUsers()));

        $this->tasksService->deleteTasksIDMembersID($user->getId(), $task->getId());
        $members = $this->tasksService->getTasksIDMembers($task->getId());
        self::assertInstanceOf(ResourceMembers::class, $members);
        self::assertNotContains($user->getId(), $this->userIds($members->getUsers()));

        // owners
        $owner = $this->tasksService->postTasksIDOwners($task->getId(), $body);
        self::assertInstanceOf(ResourceOwner::class, $owner);
        self::assertSame($user->getId(), $owner->getId());
        self::assertSame(ResourceOwner::ROLE_OWNER, $owner->getRole());

        $owners = $this->tasksService->getTasksIDOwners($task->getId());
        self::assertInstanceOf(ResourceOwners::class, $owners);
        self::assertContains($user->getId(), $this->userIds($owners->getUsers()));

        $this->tasksService->deleteTasksIDOwnersID($user->getId(), $task->getId());
        $owners = $this->tasksService->getTasksIDOwners($task->getId());
        self::assertInstanceOf(ResourceOwners::class, $owners);
        self::assertNotContains($user->getId(), $this->userIds($owners->getUsers()));
    }

    public function testFilterTasks(): void
    {
        $prefix = 'IT-php-task-filter-' . microtime();
        $active = $this->createTask($prefix . '-active');
        $inactive = $this->createTask($prefix . '-inactive', TaskStatusType::INACTIVE);
        $ids = [$active->getId(), $inactive->getId()];

        // by organization name and id
        foreach ([[null, $this->orgName(), null], [null, null, $this->orgId]] as $filter) {
            $tasks = $this->tasksService->getTasks(null, null, null, null, $filter[1], $filter[2], null, 500);
            self::assertInstanceOf(Tasks::class, $tasks);
            $found = $this->taskIds($tasks);
            self::assertContains($active->getId(), $found);
            self::assertContains($inactive->getId(), $found);
            foreach ($tasks->getTasks() as $task) {
                self::assertSame($this->orgId, $task->getOrgId());
            }
        }

        // by status
        $tasks = $this->tasksService->getTasks(null, null, null, null, null, $this->orgId, TaskStatusType::INACTIVE, 500);
        self::assertInstanceOf(Tasks::class, $tasks);
        $found = $this->taskIds($tasks);
        self::assertContains($inactive->getId(), $found);
        self::assertNotContains($active->getId(), $found);
        foreach ($tasks->getTasks() as $task) {
            self::assertSame(TaskStatusType::INACTIVE, $task->getStatus());
        }

        // by owner
        $tasks = $this->tasksService->getTasks(null, null, null, $active->getOwnerId(), null, null, null, 500);
        self::assertInstanceOf(Tasks::class, $tasks);
        self::assertContains($active->getId(), $this->taskIds($tasks));

        // by type, the created tasks are of the 'basic' type (or without type)
        $tasks = $this->tasksService->getTasks(null, null, null, null, null, $this->orgId, null, 500, 'basic');
        self::assertInstanceOf(Tasks::class, $tasks);
        self::assertContains($active->getId(), $this->taskIds($tasks));

        // by name
        $tasks = $this->tasksService->getTasks(null, $prefix . '-inactive');
        self::assertInstanceOf(Tasks::class, $tasks);
        self::assertSame([$inactive->getId()], $this->taskIds($tasks));

        // limit and after (pagination by ID)
        sort($ids);
        $tasks = $this->tasksService->getTasks(null, null, null, null, null, $this->orgId, null, 1);
        self::assertInstanceOf(Tasks::class, $tasks);
        self::assertCount(1, $tasks->getTasks());

        $tasks = $this->tasksService->getTasks(null, null, $ids[0], null, null, $this->orgId, null, 500);
        self::assertInstanceOf(Tasks::class, $tasks);
        $found = $this->taskIds($tasks);
        self::assertNotContains($ids[0], $found);
        self::assertContains($ids[1], $found);
        foreach ($found as $id) {
            self::assertGreaterThan($ids[0], $id);
        }

        // invalid limit is rejected by the client
        $this->expectException(\InvalidArgumentException::class);
        $this->tasksService->getTasks(null, null, null, null, null, null, null, 0);
    }

    private function createTask(string $name, string $status = TaskStatusType::ACTIVE): Task
    {
        $flux = 'import "array"' . "\n"
            . 'option task = {name: "' . $name . '", every: 24h}' . "\n"
            . 'array.from(rows: [{_time: now(), _measurement: "it_php", _field: "value", _value: 1}]) |> yield()';
        return $this->createTaskFromFlux($flux, $status);
    }

    private function createTaskFromFlux(string $flux, string $status = TaskStatusType::ACTIVE): Task
    {
        $request = new TaskCreateRequest(['status' => $status]);
        $request->setOrgId($this->orgId)->setFlux($flux);
        $task = $this->tasksService->postTasks($request);
        self::assertInstanceOf(Task::class, $task);
        $this->createdTasks[] = $task->getId();
        self::assertSame($status, $task->getStatus());
        return $task;
    }

    private function createUser(): User
    {
        /** @var UsersService $usersService */
        $usersService = $this->client->createService(UsersService::class);
        $request = new PostUser();
        $request->setName('IT-php-task-user-' . uniqid());
        $user = $usersService->postUsers($request);
        self::assertInstanceOf(User::class, $user);
        $this->createdUsers[] = $user->getId();
        return $user;
    }

    private function waitForRun(string $taskId, string $runId): Run
    {
        for ($i = 0; $i < 100; $i++) {
            try {
                $run = $this->tasksService->getTasksIDRunsID($taskId, $runId);
            } catch (ApiException $e) {
                // the manually started run can be shortly not found while it is moved to the scheduler
                self::assertSame(404, $e->getCode());
                usleep(100000);
                continue;
            }
            self::assertInstanceOf(Run::class, $run);
            if (!in_array($run->getStatus(), [Run::STATUS_SCHEDULED, Run::STATUS_STARTED], true)) {
                return $run;
            }
            usleep(100000);
        }
        self::fail('The run ' . $runId . ' did not finish');
    }

    /**
     * @param \InfluxDB2\Model\LogEvent[]|null $events
     * @return string[]
     */
    private function logMessages(?array $events): array
    {
        $messages = [];
        foreach ($events ?? [] as $event) {
            $messages[] = (string)$event->getMessage();
        }
        return $messages;
    }

    /**
     * @return string[]
     */
    private function runIds(Runs $runs): array
    {
        $ids = [];
        foreach ($runs->getRuns() ?? [] as $run) {
            $ids[] = $run->getId();
        }
        return $ids;
    }

    /**
     * @return string[]
     */
    private function taskIds(Tasks $tasks): array
    {
        $ids = [];
        foreach ($tasks->getTasks() ?? [] as $task) {
            $ids[] = $task->getId();
        }
        return $ids;
    }

    /**
     * @param User[] $users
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

    /**
     * @return string[]
     */
    private function labelIds(string $taskId): array
    {
        $response = $this->tasksService->getTasksIDLabels($taskId);
        self::assertInstanceOf(LabelsResponse::class, $response);
        $ids = [];
        foreach ($response->getLabels() as $label) {
            $ids[] = $label->getId();
        }
        return $ids;
    }
}
