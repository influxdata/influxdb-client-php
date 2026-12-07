<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Model\ConstantVariableProperties;
use InfluxDB2\Model\LabelCreateRequest;
use InfluxDB2\Model\LabelMapping;
use InfluxDB2\Model\LabelResponse;
use InfluxDB2\Model\LabelsResponse;
use InfluxDB2\Model\MapVariableProperties;
use InfluxDB2\Model\QueryVariableProperties;
use InfluxDB2\Model\QueryVariablePropertiesValues;
use InfluxDB2\Model\Variable;
use InfluxDB2\Model\VariableProperties;
use InfluxDB2\Model\Variables;
use InfluxDB2\Service\LabelsService;
use InfluxDB2\Service\VariablesService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITVariablesServiceTest extends IntegrationBaseTestCase
{
    /** @var VariablesService */
    private $variablesService;
    /** @var string[] */
    private $createdVariables = [];
    /** @var string[] */
    private $createdLabels = [];

    public function setUp(): void
    {
        parent::setUp();
        /** @var VariablesService $service */
        $service = $this->client->createService(VariablesService::class);
        $this->variablesService = $service;
    }

    public function tearDown(): void
    {
        foreach ($this->createdVariables as $id) {
            try {
                $this->variablesService->deleteVariablesID($id);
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
        parent::tearDown();
    }

    public function testQueryVariableLifecycle(): void
    {
        $orgId = $this->findMyOrg()->getId();
        $name = 'IT_php_query_' . uniqid();
        $query = 'buckets() |> filter(fn: (r) => r.name !~ /^_/) |> rename(columns: {name: "_value"}) |> keep(columns: ["_value"])';

        $values = new QueryVariablePropertiesValues();
        $values->setQuery($query)->setLanguage('flux');
        $arguments = new QueryVariableProperties();
        $arguments->setType(QueryVariableProperties::TYPE_QUERY)->setValues($values);

        // create
        $variable = $this->createVariable($name, $arguments, 'IT query variable', ['my-bucket']);
        self::assertNotEmpty($variable->getId());
        self::assertSame($name, $variable->getName());
        self::assertSame($orgId, $variable->getOrgId());
        self::assertSame('IT query variable', $variable->getDescription());
        self::assertSame(['my-bucket'], $variable->getSelected());
        self::assertInstanceOf(VariableProperties::class, $variable->getArguments());
        self::assertNotNull($variable->getCreatedAt());
        self::assertSame('/api/v2/variables/' . $variable->getId(), $variable->getLinks()->getSelf());

        // read back
        $found = $this->variablesService->getVariablesID($variable->getId());
        self::assertInstanceOf(Variable::class, $found);
        self::assertSame($name, $found->getName());
        self::assertSame('IT query variable', $found->getDescription());

        $raw = $this->rawGet('/api/v2/variables/' . $variable->getId());
        self::assertSame(['type' => 'query', 'values' => ['query' => $query, 'language' => 'flux']], $raw['arguments']);

        // list by org name and by org id
        $byOrg = $this->variablesService->getVariables(null, $this->orgName());
        self::assertInstanceOf(Variables::class, $byOrg);
        self::assertContains($variable->getId(), $this->variableIds($byOrg));

        $byOrgId = $this->variablesService->getVariables(null, null, $orgId);
        self::assertInstanceOf(Variables::class, $byOrgId);
        self::assertContains($variable->getId(), $this->variableIds($byOrgId));

        // update
        $patch = new Variable();
        $patch->setDescription('updated description')->setSelected(['other-bucket']);
        $updated = $this->variablesService->patchVariablesID($variable->getId(), $patch);
        self::assertInstanceOf(Variable::class, $updated);
        self::assertSame($name, $updated->getName());
        self::assertSame('updated description', $updated->getDescription());
        self::assertSame(['other-bucket'], $updated->getSelected());

        // arguments are not touched by the patch
        $raw = $this->rawGet('/api/v2/variables/' . $variable->getId());
        self::assertSame('query', $raw['arguments']['type']);
        self::assertSame($query, $raw['arguments']['values']['query']);

        // delete
        $this->variablesService->deleteVariablesID($variable->getId());

        $byOrgId = $this->variablesService->getVariables(null, null, $orgId);
        self::assertInstanceOf(Variables::class, $byOrgId);
        self::assertNotContains($variable->getId(), $this->variableIds($byOrgId));

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->variablesService->getVariablesID($variable->getId());
    }

    public function testConstantVariable(): void
    {
        $arguments = new ConstantVariableProperties();
        $arguments->setType(ConstantVariableProperties::TYPE_CONSTANT)->setValues(['first', 'second', 'third']);

        $variable = $this->createVariable('IT_php_constant_' . uniqid(), $arguments, '', ['second']);
        self::assertSame(['second'], $variable->getSelected());

        $raw = $this->rawGet('/api/v2/variables/' . $variable->getId());
        self::assertSame(['type' => 'constant', 'values' => ['first', 'second', 'third']], $raw['arguments']);

        // change the values by a patch
        $newArguments = new ConstantVariableProperties();
        $newArguments->setType(ConstantVariableProperties::TYPE_CONSTANT)->setValues(['fourth']);
        $patch = new Variable();
        $patch->setArguments($newArguments)->setSelected(['fourth']);
        $updated = $this->variablesService->patchVariablesID($variable->getId(), $patch);
        self::assertInstanceOf(Variable::class, $updated);
        self::assertSame(['fourth'], $updated->getSelected());

        $raw = $this->rawGet('/api/v2/variables/' . $variable->getId());
        self::assertSame(['type' => 'constant', 'values' => ['fourth']], $raw['arguments']);
    }

    public function testMapVariableReplace(): void
    {
        $orgId = $this->findMyOrg()->getId();
        $name = 'IT_php_map_' . uniqid();
        $arguments = new MapVariableProperties();
        $arguments->setType(MapVariableProperties::TYPE_MAP)->setValues(['key1' => 'value1', 'key2' => 'value2']);

        $variable = $this->createVariable($name, $arguments, 'map', ['key1']);

        $raw = $this->rawGet('/api/v2/variables/' . $variable->getId());
        self::assertSame(['type' => 'map', 'values' => ['key1' => 'value1', 'key2' => 'value2']], $raw['arguments']);

        // replace the whole variable
        $newArguments = new MapVariableProperties();
        $newArguments->setType(MapVariableProperties::TYPE_MAP)->setValues(['key3' => 'value3']);
        $replacement = new Variable();
        $replacement->setOrgId($orgId)
            ->setName($name . '_replaced')
            ->setDescription('replaced')
            ->setSelected(['key3'])
            ->setArguments($newArguments);
        $replaced = $this->variablesService->putVariablesID($variable->getId(), $replacement);
        self::assertInstanceOf(Variable::class, $replaced);
        self::assertSame($variable->getId(), $replaced->getId());
        self::assertSame($name . '_replaced', $replaced->getName());
        self::assertSame('replaced', $replaced->getDescription());
        self::assertSame(['key3'], $replaced->getSelected());

        $raw = $this->rawGet('/api/v2/variables/' . $variable->getId());
        self::assertSame($name . '_replaced', $raw['name']);
        self::assertSame(['type' => 'map', 'values' => ['key3' => 'value3']], $raw['arguments']);
    }

    public function testDuplicateNameIsRejected(): void
    {
        $arguments = new ConstantVariableProperties();
        $arguments->setType(ConstantVariableProperties::TYPE_CONSTANT)->setValues(['a']);
        $name = 'IT_php_duplicate_' . uniqid();
        $this->createVariable($name, $arguments, '', ['a']);

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(422);
        $this->createVariable($name, $arguments, '', ['a']);
    }

    public function testVariableLabels(): void
    {
        $arguments = new ConstantVariableProperties();
        $arguments->setType(ConstantVariableProperties::TYPE_CONSTANT)->setValues(['a', 'b']);
        $variable = $this->createVariable('IT_php_labels_' . uniqid(), $arguments, '', ['a']);
        $labelId = $this->createLabel();

        $mapping = new LabelMapping();
        $mapping->setLabelId($labelId);
        $response = $this->variablesService->postVariablesIDLabels($variable->getId(), $mapping);
        self::assertInstanceOf(LabelResponse::class, $response);
        self::assertSame($labelId, $response->getLabel()->getId());

        $labels = $this->variablesService->getVariablesIDLabels($variable->getId());
        self::assertInstanceOf(LabelsResponse::class, $labels);
        self::assertCount(1, $labels->getLabels());
        self::assertSame($labelId, $labels->getLabels()[0]->getId());
        self::assertSame(['color' => '0000ff'], $labels->getLabels()[0]->getProperties());

        $found = $this->variablesService->getVariablesID($variable->getId());
        self::assertInstanceOf(Variable::class, $found);
        self::assertCount(1, $found->getLabels());
        self::assertSame($labelId, $found->getLabels()[0]->getId());

        $this->variablesService->deleteVariablesIDLabelsID($variable->getId(), $labelId);
        $labels = $this->variablesService->getVariablesIDLabels($variable->getId());
        self::assertInstanceOf(LabelsResponse::class, $labels);
        self::assertSame([], $labels->getLabels());
    }

    /**
     * @param string[] $selected
     */
    private function createVariable(string $name, VariableProperties $arguments, string $description, array $selected): Variable
    {
        $variable = new Variable();
        $variable->setOrgId($this->findMyOrg()->getId())
            ->setName($name)
            ->setDescription($description)
            ->setSelected($selected)
            ->setArguments($arguments);
        $created = $this->variablesService->postVariables($variable);
        self::assertInstanceOf(Variable::class, $created);
        $this->createdVariables[] = $created->getId();
        return $created;
    }

    private function createLabel(): string
    {
        /** @var LabelsService $labelsService */
        $labelsService = $this->client->createService(LabelsService::class);
        $request = new LabelCreateRequest();
        $request->setOrgId($this->findMyOrg()->getId())
            ->setName('IT-php-label-' . uniqid())
            ->setProperties(['color' => '0000ff']);
        $response = $labelsService->postLabels($request);
        self::assertInstanceOf(LabelResponse::class, $response);
        $id = $response->getLabel()->getId();
        $this->createdLabels[] = $id;
        return $id;
    }

    /**
     * @return string[]
     */
    private function variableIds(Variables $variables): array
    {
        $ids = [];
        foreach ($variables->getVariables() as $variable) {
            $ids[] = $variable->getId();
        }
        return $ids;
    }
}
