<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Model\Check;
use InfluxDB2\Model\CheckPatch;
use InfluxDB2\Model\Checks;
use InfluxDB2\Model\CheckStatusLevel;
use InfluxDB2\Model\DashboardQuery;
use InfluxDB2\Model\DeadmanCheck;
use InfluxDB2\Model\FluxResponse;
use InfluxDB2\Model\GreaterThreshold;
use InfluxDB2\Model\LabelCreateRequest;
use InfluxDB2\Model\LabelMapping;
use InfluxDB2\Model\LabelResponse;
use InfluxDB2\Model\LabelsResponse;
use InfluxDB2\Model\LesserThreshold;
use InfluxDB2\Model\RangeThreshold;
use InfluxDB2\Model\TaskStatusType;
use InfluxDB2\Model\ThresholdCheck;
use InfluxDB2\Model\ThresholdCheckTags;
use InfluxDB2\Service\ChecksService;
use InfluxDB2\Service\LabelsService;

require_once('IntegrationBaseTestCase.php');

/**
 * Checks are always created as inactive, so they are not executed by the shared server.
 *
 * @group integration
 */
class ITChecksServiceTest extends IntegrationBaseTestCase
{
    /** @var ChecksService */
    private $checksService;
    /** @var string */
    private $orgId;
    /** @var string[] */
    private $createdChecks = [];
    /** @var string[] */
    private $createdLabels = [];

    public function setUp(): void
    {
        parent::setUp();
        /** @var ChecksService $service */
        $service = $this->client->createService(ChecksService::class);
        $this->checksService = $service;
        $this->orgId = $this->findMyOrg()->getId();
    }

    public function tearDown(): void
    {
        foreach ($this->createdChecks as $id) {
            try {
                $this->checksService->deleteChecksID($id);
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
        parent::tearDown();
    }

    public function testThresholdCheckLifecycle(): void
    {
        $name = 'IT-php-threshold-check-' . microtime();
        $check = $this->newThresholdCheck($name);

        // create
        $created = $this->checksService->createCheck($check);
        self::assertInstanceOf(Check::class, $created);
        $this->createdChecks[] = $created->getId();

        self::assertNotEmpty($created->getId());
        self::assertNotEmpty($created->getTaskId());
        self::assertSame($name, $created->getName());
        self::assertSame($this->orgId, $created->getOrgId());
        self::assertSame('IT-php threshold check', $created->getDescription());
        self::assertSame(TaskStatusType::INACTIVE, $created->getStatus());
        self::assertSame($check->getQuery()->getText(), $created->getQuery()->getText());
        self::assertNotNull($created->getCreatedAt());
        self::assertSame('/api/v2/checks/' . $created->getId(), $created->getLinks()->getSelf());

        // the type specific values are stored by the server
        $raw = $this->rawGet('/api/v2/checks/' . $created->getId());
        self::assertSame('threshold', $raw['type']);
        self::assertSame('1m', $raw['every']);
        self::assertSame('10s', $raw['offset']);
        self::assertSame('Check: ${ r._check_name } is: ${ r._level }', $raw['statusMessageTemplate']);
        self::assertSame([['key' => 'env', 'value' => 'it']], $raw['tags']);
        self::assertCount(2, $raw['thresholds']);
        self::assertEquals(
            ['type' => 'greater', 'value' => 90.5, 'level' => 'CRIT', 'allValues' => true],
            $this->withoutNulls($raw['thresholds'][0])
        );
        self::assertEquals(
            ['type' => 'range', 'min' => 10, 'max' => 20, 'within' => true, 'level' => 'WARN', 'allValues' => false],
            $this->withoutNulls($raw['thresholds'][1])
        );

        // find by id
        $found = $this->checksService->getChecksID($created->getId());
        self::assertInstanceOf(Check::class, $found);
        self::assertSame($created->getId(), $found->getId());
        self::assertSame($name, $found->getName());
        self::assertSame($created->getTaskId(), $found->getTaskId());

        // generated Flux query contains the thresholds
        $query = $this->checksService->getChecksIDQuery($created->getId());
        self::assertInstanceOf(FluxResponse::class, $query);
        self::assertStringContainsString('monitor["check"](', $query->getFlux());
        self::assertStringContainsString($name, $query->getFlux());
        self::assertStringContainsString('crit = (r) => r["usage"] > 90.5', $query->getFlux());
        self::assertStringContainsString('warn = (r) => r["usage"] < 20.0 and r["usage"] > 10.0', $query->getFlux());
        self::assertStringContainsString('every: 1m, offset: 10s', $query->getFlux());

        // patch
        $patch = new CheckPatch();
        $patch->setName($name . '-patched')->setDescription('patched');
        $patched = $this->checksService->patchChecksID($created->getId(), $patch);
        self::assertInstanceOf(Check::class, $patched);
        self::assertSame($name . '-patched', $patched->getName());
        self::assertSame('patched', $patched->getDescription());
        self::assertSame(TaskStatusType::INACTIVE, $patched->getStatus());
        $raw = $this->rawGet('/api/v2/checks/' . $created->getId());
        self::assertSame('1m', $raw['every'], 'patch keeps the type specific values');
        self::assertCount(2, $raw['thresholds']);

        // put (full replace)
        $lesser = new LesserThreshold(['value' => 5.0, 'level' => CheckStatusLevel::INFO]);
        $replacement = $this->newThresholdCheck($name . '-replaced');
        $replacement->setEvery('5m')->setOffset('0s')->setThresholds([$lesser])->setDescription('replaced');
        $replaced = $this->checksService->putChecksID($created->getId(), $replacement);
        self::assertInstanceOf(Check::class, $replaced);
        self::assertSame($created->getId(), $replaced->getId());
        self::assertSame($name . '-replaced', $replaced->getName());
        self::assertSame('replaced', $replaced->getDescription());
        $raw = $this->rawGet('/api/v2/checks/' . $created->getId());
        self::assertSame('5m', $raw['every']);
        self::assertCount(1, $raw['thresholds']);
        self::assertSame('lesser', $raw['thresholds'][0]['type']);
        self::assertEquals(5, $raw['thresholds'][0]['value']);
        self::assertSame('INFO', $raw['thresholds'][0]['level']);

        // delete
        $this->checksService->deleteChecksID($created->getId());

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->checksService->getChecksID($created->getId());
    }

    public function testDeadmanCheckLifecycle(): void
    {
        $name = 'IT-php-deadman-check-' . microtime();
        $check = $this->newDeadmanCheck($name);

        $created = $this->checksService->createCheck($check);
        self::assertInstanceOf(Check::class, $created);
        $this->createdChecks[] = $created->getId();

        self::assertSame($name, $created->getName());
        self::assertSame(TaskStatusType::INACTIVE, $created->getStatus());

        $raw = $this->rawGet('/api/v2/checks/' . $created->getId());
        self::assertSame('deadman', $raw['type']);
        self::assertSame('90s', $raw['timeSince']);
        self::assertSame('10m', $raw['staleTime']);
        self::assertTrue($raw['reportZero']);
        self::assertSame('CRIT', $raw['level']);
        self::assertSame('1m', $raw['every']);
        self::assertSame('Deadman: ${ r._check_name }', $raw['statusMessageTemplate']);

        $query = $this->checksService->getChecksIDQuery($created->getId());
        self::assertInstanceOf(FluxResponse::class, $query);
        self::assertStringContainsString('monitor["deadman"](t: experimental["subDuration"](from: now(), d: 90s))', $query->getFlux());
        self::assertStringContainsString('crit = (r) => r["dead"]', $query->getFlux());
        self::assertStringContainsString('range(start: -10m)', $query->getFlux());

        // put changes deadman specific values
        $replacement = $this->newDeadmanCheck($name, '5m', CheckStatusLevel::WARN, false);
        $replaced = $this->checksService->putChecksID($created->getId(), $replacement);
        self::assertInstanceOf(Check::class, $replaced);
        $raw = $this->rawGet('/api/v2/checks/' . $created->getId());
        self::assertSame('5m', $raw['timeSince']);
        self::assertSame('WARN', $raw['level']);
        self::assertFalse($raw['reportZero'] ?? false);

        $this->checksService->deleteChecksID($created->getId());
        try {
            $this->checksService->getChecksID($created->getId());
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(404, $e->getCode());
        }
    }

    public function testListChecks(): void
    {
        $prefix = 'IT-php-list-check-' . microtime();
        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            $created = $this->checksService->createCheck($this->newThresholdCheck($prefix . '-' . $i));
            self::assertInstanceOf(Check::class, $created);
            $this->createdChecks[] = $created->getId();
            $ids[] = $created->getId();
        }

        $checks = $this->checksService->getChecks($this->orgId, null, 0, 100);
        self::assertInstanceOf(Checks::class, $checks);
        $found = [];
        foreach ($checks->getChecks() as $item) {
            if (in_array($item->getId(), $ids, true)) {
                $found[$item->getId()] = $item->getName();
                self::assertSame($this->orgId, $item->getOrgId());
            }
        }
        self::assertCount(3, $found);
        foreach ($ids as $i => $id) {
            self::assertSame($prefix . '-' . $i, $found[$id]);
        }

        // pagination
        $all = count($checks->getChecks());
        $page = $this->checksService->getChecks($this->orgId, null, 1, 2);
        self::assertInstanceOf(Checks::class, $page);
        self::assertCount(min(2, $all - 1), $page->getChecks());
        self::assertSame($checks->getChecks()[1]->getId(), $page->getChecks()[0]->getId());
    }

    public function testCheckLabels(): void
    {
        $created = $this->checksService->createCheck($this->newThresholdCheck('IT-php-label-check-' . microtime()));
        self::assertInstanceOf(Check::class, $created);
        $this->createdChecks[] = $created->getId();

        /** @var LabelsService $labelsService */
        $labelsService = $this->client->createService(LabelsService::class);
        $request = new LabelCreateRequest();
        $request->setOrgId($this->orgId)->setName('IT-php-check-label-' . microtime())->setProperties(['color' => 'ff0000']);
        $labelResponse = $labelsService->postLabels($request);
        self::assertInstanceOf(LabelResponse::class, $labelResponse);
        $label = $labelResponse->getLabel();
        $this->createdLabels[] = $label->getId();

        $labels = $this->checksService->getChecksIDLabels($created->getId());
        self::assertInstanceOf(LabelsResponse::class, $labels);
        self::assertCount(0, $labels->getLabels());

        $mapping = new LabelMapping();
        $mapping->setLabelId($label->getId());
        $added = $this->checksService->postChecksIDLabels($created->getId(), $mapping);
        self::assertInstanceOf(LabelResponse::class, $added);
        self::assertSame($label->getId(), $added->getLabel()->getId());
        self::assertSame($label->getName(), $added->getLabel()->getName());

        $labels = $this->checksService->getChecksIDLabels($created->getId());
        self::assertInstanceOf(LabelsResponse::class, $labels);
        self::assertCount(1, $labels->getLabels());
        self::assertSame($label->getId(), $labels->getLabels()[0]->getId());
        self::assertSame(['color' => 'ff0000'], $labels->getLabels()[0]->getProperties());

        // labels are also part of the check
        $check = $this->checksService->getChecksID($created->getId());
        self::assertInstanceOf(Check::class, $check);
        self::assertCount(1, $check->getLabels());
        self::assertSame($label->getId(), $check->getLabels()[0]->getId());

        $this->checksService->deleteChecksIDLabelsID($created->getId(), $label->getId());
        $labels = $this->checksService->getChecksIDLabels($created->getId());
        self::assertInstanceOf(LabelsResponse::class, $labels);
        self::assertCount(0, $labels->getLabels());
    }

    public function testCreateInvalidCheck(): void
    {
        $check = $this->newThresholdCheck('IT-php-invalid-check-' . microtime());
        $check->setEvery('not-a-duration');

        try {
            $created = $this->checksService->createCheck($check);
            if ($created instanceof Check) {
                $this->createdChecks[] = $created->getId();
            }
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(400, $e->getCode());
            self::assertStringContainsString('invalid', (string)$e->getResponseBody());
        }
    }

    public function testNotFound(): void
    {
        try {
            $this->checksService->getChecksIDQuery('020f755c3c082000');
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(404, $e->getCode());
        }

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->checksService->deleteChecksID('020f755c3c082000');
    }

    private function newQuery(): DashboardQuery
    {
        // without an explicit edit mode the server returns "" which cannot be deserialized
        $query = new DashboardQuery(['edit_mode' => 'advanced']);
        $query->setText(
            'from(bucket: "' . $this->defaultBucketName() . '")'
            . ' |> range(start: v.timeRangeStart, stop: v.timeRangeStop)'
            . ' |> filter(fn: (r) => r._measurement == "it_php_cpu")'
            . ' |> filter(fn: (r) => r._field == "usage")'
            . ' |> aggregateWindow(every: 1m, fn: mean, createEmpty: false)'
        );
        return $query;
    }

    private function newThresholdCheck(string $name): ThresholdCheck
    {
        $greater = new GreaterThreshold(['value' => 90.5, 'level' => CheckStatusLevel::CRIT, 'all_values' => true]);
        $range = new RangeThreshold([
            'min' => 10.0,
            'max' => 20.0,
            'within' => true,
            'level' => CheckStatusLevel::WARN,
            'all_values' => false
        ]);

        $tag = new ThresholdCheckTags();
        $tag->setKey('env')->setValue('it');

        $check = new ThresholdCheck(['status' => TaskStatusType::INACTIVE]);
        $check->setName($name)
            ->setOrgId($this->orgId)
            ->setDescription('IT-php threshold check')
            ->setQuery($this->newQuery())
            ->setEvery('1m')
            ->setOffset('10s')
            ->setTags([$tag])
            ->setStatusMessageTemplate('Check: ${ r._check_name } is: ${ r._level }')
            ->setThresholds([$greater, $range]);
        return $check;
    }

    private function newDeadmanCheck(
        string $name,
        string $timeSince = '90s',
        string $level = CheckStatusLevel::CRIT,
        bool $reportZero = true
    ): DeadmanCheck {
        $check = new DeadmanCheck(['status' => TaskStatusType::INACTIVE, 'level' => $level]);
        $check->setName($name)
            ->setOrgId($this->orgId)
            ->setQuery($this->newQuery())
            ->setEvery('1m')
            ->setTimeSince($timeSince)
            ->setStaleTime('10m')
            ->setReportZero($reportZero)
            ->setStatusMessageTemplate('Deadman: ${ r._check_name }');
        return $check;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function withoutNulls(array $values): array
    {
        return array_filter($values, function ($value) {
            return $value !== null;
        });
    }
}
