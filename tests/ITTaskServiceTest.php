<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Model\Run;
use InfluxDB2\Model\Runs;
use InfluxDB2\Model\Task;
use InfluxDB2\Model\TaskCreateRequest;
use InfluxDB2\Model\Tasks;
use InfluxDB2\Model\TaskStatusType;
use InfluxDB2\Model\TaskUpdateRequest;
use InfluxDB2\Service\TasksService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITTaskServiceTest extends IntegrationBaseTestCase
{
    public function testCreateTask(): void
    {
        /** @var TasksService $taskService */
        $taskService = $this->client->createService(TasksService::class);

        $flux = "option task = {
  name: \"task-name\",
  every: 6h
}
from(bucket: \"telegraf\") |> range(start: -1h)
";

        $taskCreateRequest = new TaskCreateRequest();
        $taskCreateRequest
            ->setFlux($flux)
            ->setOrgId($this->findMyOrg()->getId());

        $task = $taskService->postTasks($taskCreateRequest);
        self::assertInstanceOf(Task::class, $task);

        try {
            self::assertEquals("task-name", $task->getName());
        } finally {
            $taskService->deleteTasksID($task->getId());
        }
    }

    public function testTaskLifecycle(): void
    {
        /** @var TasksService $taskService */
        $taskService = $this->client->createService(TasksService::class);
        $orgId = $this->findMyOrg()->getId();
        $source = $this->createTemporaryBucket();
        $target = $this->createTemporaryBucket();
        $name = 'IT-php-task-' . microtime();

        $flux = 'option task = {name: "' . $name . '", every: 1h}' . "\n"
            . 'from(bucket: "' . $source->getName() . '") |> range(start: -1h) |> to(bucket: "' . $target->getName() . '")';

        // create
        $request = new TaskCreateRequest();
        $request->setFlux($flux)->setOrgId($orgId)->setDescription('IT-php task');
        $task = $taskService->postTasks($request);
        self::assertInstanceOf(Task::class, $task);

        try {
            self::assertSame($name, $task->getName());
            self::assertSame('1h', $task->getEvery());
            self::assertSame(TaskStatusType::ACTIVE, $task->getStatus());
            self::assertSame($orgId, $task->getOrgId());

            // find by name
            $tasks = $taskService->getTasks(null, $name);
            self::assertInstanceOf(Tasks::class, $tasks);
            $found = $tasks->getTasks();
            self::assertCount(1, $found);
            self::assertSame($task->getId(), $found[0]->getId());

            // manual run
            $run = $taskService->postTasksIDRuns($task->getId());
            self::assertInstanceOf(Run::class, $run);
            self::assertSame($task->getId(), $run->getTaskId());
            self::assertNotEmpty($run->getId());

            // the run is listed when it is processed by the scheduler
            $runIds = [];
            for ($i = 0; $i < 100 && !in_array($run->getId(), $runIds, true); $i++) {
                usleep(100000);
                $runs = $taskService->getTasksIDRuns($task->getId());
                self::assertInstanceOf(Runs::class, $runs);
                $runIds = [];
                foreach ($runs->getRuns() ?? [] as $item) {
                    $runIds[] = $item->getId();
                }
            }
            self::assertContains($run->getId(), $runIds);

            // update
            $update = new TaskUpdateRequest(['status' => TaskStatusType::INACTIVE, 'every' => '2h', 'description' => 'updated']);
            $updated = $taskService->patchTasksID($task->getId(), $update);
            self::assertInstanceOf(Task::class, $updated);
            self::assertSame(TaskStatusType::INACTIVE, $updated->getStatus());
            self::assertSame('2h', $updated->getEvery());
            self::assertSame('updated', $updated->getDescription());
        } finally {
            // delete
            $taskService->deleteTasksID($task->getId());
        }

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $taskService->getTasksID($task->getId());
    }
}
