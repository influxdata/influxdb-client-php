<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Model\HTTPNotificationEndpoint;
use InfluxDB2\Model\LabelCreateRequest;
use InfluxDB2\Model\LabelMapping;
use InfluxDB2\Model\LabelResponse;
use InfluxDB2\Model\LabelsResponse;
use InfluxDB2\Model\NotificationEndpoint;
use InfluxDB2\Model\NotificationEndpoints;
use InfluxDB2\Model\NotificationEndpointType;
use InfluxDB2\Model\NotificationEndpointUpdate;
use InfluxDB2\Model\PagerDutyNotificationEndpoint;
use InfluxDB2\Model\SlackNotificationEndpoint;
use InfluxDB2\Service\LabelsService;
use InfluxDB2\Service\NotificationEndpointsService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITNotificationEndpointsServiceTest extends IntegrationBaseTestCase
{
    /** @var NotificationEndpointsService */
    private $endpointsService;
    /** @var string */
    private $orgId;
    /** @var string[] */
    private $createdEndpoints = [];
    /** @var string[] */
    private $createdLabels = [];

    public function setUp(): void
    {
        parent::setUp();
        /** @var NotificationEndpointsService $service */
        $service = $this->client->createService(NotificationEndpointsService::class);
        $this->endpointsService = $service;
        $this->orgId = $this->findMyOrg()->getId();
    }

    public function tearDown(): void
    {
        foreach ($this->createdEndpoints as $id) {
            try {
                $this->endpointsService->deleteNotificationEndpointsID($id);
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

    public function testSlackEndpointLifecycle(): void
    {
        $name = 'IT-php-slack-endpoint-' . microtime();

        // create
        $created = $this->create($this->newSlackEndpoint($name));
        self::assertSame(NotificationEndpointType::SLACK, $created->getType());
        self::assertSame($name, $created->getName());
        self::assertSame($this->orgId, $created->getOrgId());
        self::assertSame('IT-php slack', $created->getDescription());
        self::assertSame('active', $created->getStatus());
        self::assertNotNull($created->getCreatedAt());
        self::assertSame('/api/v2/notificationEndpoints/' . $created->getId(), $created->getLinks()->getSelf());

        $raw = $this->rawGet('/api/v2/notificationEndpoints/' . $created->getId());
        self::assertSame('slack', $raw['type']);
        self::assertSame('https://hooks.slack.com/services/IT/php/test', $raw['url']);
        // the token is stored as a secret
        self::assertSame('secret: ' . $created->getId() . '-token', $raw['token']);

        // find by id
        $found = $this->endpointsService->getNotificationEndpointsID($created->getId());
        self::assertInstanceOf(NotificationEndpoint::class, $found);
        self::assertSame($created->getId(), $found->getId());
        self::assertSame($name, $found->getName());
        self::assertSame(NotificationEndpointType::SLACK, $found->getType());

        // patch
        $patch = new NotificationEndpointUpdate();
        $patch->setName($name . '-patched')->setDescription('patched')->setStatus('inactive');
        $patched = $this->endpointsService->patchNotificationEndpointsID($created->getId(), $patch);
        self::assertInstanceOf(NotificationEndpoint::class, $patched);
        self::assertSame($name . '-patched', $patched->getName());
        self::assertSame('patched', $patched->getDescription());
        self::assertSame('inactive', $patched->getStatus());
        self::assertSame(NotificationEndpointType::SLACK, $patched->getType());
        $raw = $this->rawGet('/api/v2/notificationEndpoints/' . $created->getId());
        self::assertSame('https://hooks.slack.com/services/IT/php/test', $raw['url'], 'patch keeps the type specific values');

        // put (full replace)
        $replacement = $this->newSlackEndpoint($name . '-replaced');
        $replacement->setUrl('https://hooks.slack.com/services/IT/php/replaced')->setDescription('replaced');
        $replaced = $this->endpointsService->putNotificationEndpointsID($created->getId(), $replacement);
        self::assertInstanceOf(NotificationEndpoint::class, $replaced);
        self::assertSame($created->getId(), $replaced->getId());
        self::assertSame($name . '-replaced', $replaced->getName());
        self::assertSame('replaced', $replaced->getDescription());
        self::assertSame('active', $replaced->getStatus());
        $raw = $this->rawGet('/api/v2/notificationEndpoints/' . $created->getId());
        self::assertSame('https://hooks.slack.com/services/IT/php/replaced', $raw['url']);

        // delete
        $this->endpointsService->deleteNotificationEndpointsID($created->getId());

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->endpointsService->getNotificationEndpointsID($created->getId());
    }

    public function testHttpEndpointLifecycle(): void
    {
        $name = 'IT-php-http-endpoint-' . microtime();

        $created = $this->create($this->newHttpEndpoint($name));
        self::assertSame(NotificationEndpointType::HTTP, $created->getType());
        self::assertSame($name, $created->getName());

        $raw = $this->rawGet('/api/v2/notificationEndpoints/' . $created->getId());
        self::assertSame('http', $raw['type']);
        self::assertSame('http://localhost:9999/it-php-hook', $raw['url']);
        self::assertSame('POST', $raw['method']);
        self::assertSame('basic', $raw['authMethod']);
        self::assertSame('secret: ' . $created->getId() . '-username', $raw['username']);
        self::assertSame('secret: ' . $created->getId() . '-password', $raw['password']);
        self::assertSame(['X-IT-Header' => 'php'], $raw['headers']);
        self::assertSame('{"text": "${ r._message }"}', $raw['contentTemplate']);

        // switch to bearer authentication
        $replacement = new HTTPNotificationEndpoint(['type' => NotificationEndpointType::HTTP]);
        $replacement->setName($name)
            ->setOrgId($this->orgId)
            ->setUrl('http://localhost:9999/it-php-hook-v2')
            ->setMethod(HTTPNotificationEndpoint::METHOD_PUT)
            ->setAuthMethod(HTTPNotificationEndpoint::AUTH_METHOD_BEARER)
            ->setToken('bearer-token');
        $replaced = $this->endpointsService->putNotificationEndpointsID($created->getId(), $replacement);
        self::assertInstanceOf(NotificationEndpoint::class, $replaced);
        self::assertSame(NotificationEndpointType::HTTP, $replaced->getType());

        $raw = $this->rawGet('/api/v2/notificationEndpoints/' . $created->getId());
        self::assertSame('http://localhost:9999/it-php-hook-v2', $raw['url']);
        self::assertSame('PUT', $raw['method']);
        self::assertSame('bearer', $raw['authMethod']);
        self::assertSame('secret: ' . $created->getId() . '-token', $raw['token']);

        $this->endpointsService->deleteNotificationEndpointsID($created->getId());
        $this->assertNotFound($created->getId());
    }

    public function testPagerDutyEndpointLifecycle(): void
    {
        $name = 'IT-php-pagerduty-endpoint-' . microtime();

        $created = $this->create($this->newPagerDutyEndpoint($name));
        self::assertSame(NotificationEndpointType::PAGERDUTY, $created->getType());
        self::assertSame($name, $created->getName());

        $raw = $this->rawGet('/api/v2/notificationEndpoints/' . $created->getId());
        self::assertSame('pagerduty', $raw['type']);
        self::assertSame('http://localhost:9999/pagerduty', $raw['clientURL']);
        self::assertSame('secret: ' . $created->getId() . '-routing-key', $raw['routingKey']);

        $replacement = $this->newPagerDutyEndpoint($name);
        $replacement->setClientUrl('http://localhost:9999/pagerduty-v2')->setRoutingKey('other-key');
        $replaced = $this->endpointsService->putNotificationEndpointsID($created->getId(), $replacement);
        self::assertInstanceOf(NotificationEndpoint::class, $replaced);
        $raw = $this->rawGet('/api/v2/notificationEndpoints/' . $created->getId());
        self::assertSame('http://localhost:9999/pagerduty-v2', $raw['clientURL']);

        $this->endpointsService->deleteNotificationEndpointsID($created->getId());
        $this->assertNotFound($created->getId());
    }

    public function testListEndpoints(): void
    {
        $prefix = 'IT-php-list-endpoint-' . microtime();
        $expected = [
            $this->create($this->newSlackEndpoint($prefix . '-slack'))->getId() => [$prefix . '-slack', 'slack'],
            $this->create($this->newHttpEndpoint($prefix . '-http'))->getId() => [$prefix . '-http', 'http'],
            $this->create($this->newPagerDutyEndpoint($prefix . '-pd'))->getId() => [$prefix . '-pd', 'pagerduty'],
        ];

        $endpoints = $this->endpointsService->getNotificationEndpoints($this->orgId, null, 0, 100);
        self::assertInstanceOf(NotificationEndpoints::class, $endpoints);
        $found = [];
        foreach ($endpoints->getNotificationEndpoints() as $endpoint) {
            if (isset($expected[$endpoint->getId()])) {
                $found[$endpoint->getId()] = [$endpoint->getName(), $endpoint->getType()];
            }
        }
        ksort($expected);
        ksort($found);
        self::assertSame($expected, $found);

        // pagination
        $all = $endpoints->getNotificationEndpoints();
        $page = $this->endpointsService->getNotificationEndpoints($this->orgId, null, 1, 1);
        self::assertInstanceOf(NotificationEndpoints::class, $page);
        self::assertCount(1, $page->getNotificationEndpoints());
        self::assertSame($all[1]->getId(), $page->getNotificationEndpoints()[0]->getId());
    }

    public function testEndpointLabels(): void
    {
        $created = $this->create($this->newSlackEndpoint('IT-php-label-endpoint-' . microtime()));

        /** @var LabelsService $labelsService */
        $labelsService = $this->client->createService(LabelsService::class);
        $request = new LabelCreateRequest();
        $request->setOrgId($this->orgId)->setName('IT-php-endpoint-label-' . microtime())->setProperties(['color' => '0000ff']);
        $labelResponse = $labelsService->postLabels($request);
        self::assertInstanceOf(LabelResponse::class, $labelResponse);
        $label = $labelResponse->getLabel();
        $this->createdLabels[] = $label->getId();

        self::assertSame([], $this->labelIds($created->getId()));

        $mapping = new LabelMapping();
        $mapping->setLabelId($label->getId());
        $added = $this->endpointsService->postNotificationEndpointIDLabels($created->getId(), $mapping);
        self::assertInstanceOf(LabelResponse::class, $added);
        self::assertSame($label->getId(), $added->getLabel()->getId());
        self::assertSame(['color' => '0000ff'], $added->getLabel()->getProperties());

        self::assertSame([$label->getId()], $this->labelIds($created->getId()));

        $endpoint = $this->endpointsService->getNotificationEndpointsID($created->getId());
        self::assertInstanceOf(NotificationEndpoint::class, $endpoint);
        self::assertCount(1, $endpoint->getLabels());
        self::assertSame($label->getName(), $endpoint->getLabels()[0]->getName());

        $this->endpointsService->deleteNotificationEndpointsIDLabelsID($created->getId(), $label->getId());
        self::assertSame([], $this->labelIds($created->getId()));
    }

    public function testCreateInvalidHttpEndpointFails(): void
    {
        $endpoint = new HTTPNotificationEndpoint(['type' => NotificationEndpointType::HTTP]);
        $endpoint->setName('IT-php-invalid-endpoint-' . microtime())
            ->setOrgId($this->orgId)
            ->setUrl('http://localhost:9999/hook')
            ->setMethod(HTTPNotificationEndpoint::METHOD_POST)
            ->setAuthMethod(HTTPNotificationEndpoint::AUTH_METHOD_BASIC);

        try {
            $created = $this->endpointsService->createNotificationEndpoint($endpoint);
            if ($created instanceof NotificationEndpoint) {
                $this->createdEndpoints[] = $created->getId();
            }
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(400, $e->getCode());
        }
    }

    public function testDeleteNotFound(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->endpointsService->deleteNotificationEndpointsID('020f755c3c082000');
    }

    private function create(NotificationEndpoint $endpoint): NotificationEndpoint
    {
        $created = $this->endpointsService->createNotificationEndpoint($endpoint);
        self::assertInstanceOf(NotificationEndpoint::class, $created);
        $this->createdEndpoints[] = $created->getId();
        self::assertNotEmpty($created->getId());
        return $created;
    }

    private function assertNotFound(string $id): void
    {
        try {
            $this->endpointsService->getNotificationEndpointsID($id);
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(404, $e->getCode());
        }
    }

    private function newSlackEndpoint(string $name): SlackNotificationEndpoint
    {
        $endpoint = new SlackNotificationEndpoint(['type' => NotificationEndpointType::SLACK]);
        $endpoint->setName($name)
            ->setOrgId($this->orgId)
            ->setDescription('IT-php slack')
            ->setStatus('active')
            ->setUrl('https://hooks.slack.com/services/IT/php/test')
            ->setToken('slack-token');
        return $endpoint;
    }

    private function newHttpEndpoint(string $name): HTTPNotificationEndpoint
    {
        $endpoint = new HTTPNotificationEndpoint(['type' => NotificationEndpointType::HTTP]);
        $endpoint->setName($name)
            ->setOrgId($this->orgId)
            ->setUrl('http://localhost:9999/it-php-hook')
            ->setMethod(HTTPNotificationEndpoint::METHOD_POST)
            ->setAuthMethod(HTTPNotificationEndpoint::AUTH_METHOD_BASIC)
            ->setUsername('user')
            ->setPassword('pass')
            ->setHeaders(['X-IT-Header' => 'php'])
            ->setContentTemplate('{"text": "${ r._message }"}');
        return $endpoint;
    }

    private function newPagerDutyEndpoint(string $name): PagerDutyNotificationEndpoint
    {
        $endpoint = new PagerDutyNotificationEndpoint(['type' => NotificationEndpointType::PAGERDUTY]);
        $endpoint->setName($name)
            ->setOrgId($this->orgId)
            ->setClientUrl('http://localhost:9999/pagerduty')
            ->setRoutingKey('routing-key');
        return $endpoint;
    }

    /**
     * @return string[]
     */
    private function labelIds(string $endpointId): array
    {
        $response = $this->endpointsService->getNotificationEndpointsIDLabels($endpointId);
        self::assertInstanceOf(LabelsResponse::class, $response);
        $ids = [];
        foreach ($response->getLabels() as $label) {
            $ids[] = $label->getId();
        }
        return $ids;
    }
}
