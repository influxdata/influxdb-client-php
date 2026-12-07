<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Model\ConstantVariableProperties;
use InfluxDB2\Model\Label;
use InfluxDB2\Model\LabelCreateRequest;
use InfluxDB2\Model\LabelResponse;
use InfluxDB2\Model\LabelsResponse;
use InfluxDB2\Model\ListStacksResponse;
use InfluxDB2\Model\PatchStackRequest1;
use InfluxDB2\Model\PatchStackRequestAdditionalResources;
use InfluxDB2\Model\PostStackRequest1;
use InfluxDB2\Model\Stack;
use InfluxDB2\Model\TemplateApply;
use InfluxDB2\Model\TemplateApplyTemplate;
use InfluxDB2\Model\TemplateExportByID;
use InfluxDB2\Model\TemplateExportByIDResources;
use InfluxDB2\Model\TemplateKind;
use InfluxDB2\Model\TemplateSummary;
use InfluxDB2\Model\Variable;
use InfluxDB2\Service\LabelsService;
use InfluxDB2\Service\TemplatesService;
use InfluxDB2\Service\VariablesService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITTemplatesServiceTest extends IntegrationBaseTestCase
{
    /** @var TemplatesService */
    private $templatesService;
    /** @var LabelsService */
    private $labelsService;
    /** @var string[] */
    private $createdStacks = [];
    /** @var string[] */
    private $createdLabels = [];
    /** @var string[] */
    private $createdVariables = [];

    public function setUp(): void
    {
        parent::setUp();
        /** @var TemplatesService $templatesService */
        $templatesService = $this->client->createService(TemplatesService::class);
        $this->templatesService = $templatesService;
        /** @var LabelsService $labelsService */
        $labelsService = $this->client->createService(LabelsService::class);
        $this->labelsService = $labelsService;
    }

    public function tearDown(): void
    {
        $orgId = $this->findMyOrg()->getId();
        foreach ($this->createdStacks as $id) {
            try {
                $this->templatesService->deleteStack($id, $orgId);
            } catch (ApiException $e) {
                // already deleted by the test
            }
        }
        foreach ($this->createdLabels as $id) {
            try {
                $this->labelsService->deleteLabelsID($id);
            } catch (ApiException $e) {
                // already deleted by the test
            }
        }
        /** @var VariablesService $variablesService */
        $variablesService = $this->client->createService(VariablesService::class);
        foreach ($this->createdVariables as $id) {
            try {
                $variablesService->deleteVariablesID($id);
            } catch (ApiException $e) {
                // already deleted by the test
            }
        }
        parent::tearDown();
    }

    public function testExportResources(): void
    {
        $label = $this->createLabel('IT-php-label-' . uniqid(), 'ff0000');
        $variable = $this->createVariable('IT_php_var_' . uniqid(), ['one', 'two']);

        $export = new TemplateExportByID();
        $export->setResources([
            new TemplateExportByIDResources(['id' => $label->getId(), 'kind' => TemplateKind::LABEL]),
            new TemplateExportByIDResources(['id' => $variable->getId(), 'kind' => TemplateKind::VARIABLE])
        ]);
        $template = $this->templatesService->exportTemplate($export);
        self::assertIsArray($template);

        $byKind = [];
        foreach ($template as $object) {
            self::assertIsArray($object);
            self::assertSame('influxdata.com/v2alpha1', $object['apiVersion']);
            self::assertNotEmpty($object['metadata']->name);
            $byKind[$object['kind']] = $object;
        }
        self::assertCount(2, $template);
        self::assertSame(['Label', 'Variable'], array_keys($byKind));

        $labelSpec = $byKind['Label']['spec'];
        self::assertSame($label->getName(), $labelSpec->name);
        self::assertSame('ff0000', $labelSpec->color);

        $variableSpec = $byKind['Variable']['spec'];
        self::assertSame($variable->getName(), $variableSpec->name);
        self::assertSame('constant', $variableSpec->type);
        self::assertSame(['one', 'two'], $variableSpec->values);
    }

    public function testApplyDryRun(): void
    {
        $orgId = $this->findMyOrg()->getId();
        $labelName = 'IT-php-template-label-' . uniqid();

        $apply = new TemplateApply();
        $apply->setDryRun(true)
            ->setOrgId($orgId)
            ->setTemplate(new TemplateApplyTemplate(['contents' => $this->labelTemplate('it-label', $labelName)]));
        $summary = $this->templatesService->applyTemplate($apply);
        self::assertInstanceOf(TemplateSummary::class, $summary);
        self::assertSame('', $summary->getStackId());
        self::assertEmpty($summary->getErrors());

        $labels = $summary->getSummary()->getLabels();
        self::assertCount(1, $labels);
        self::assertSame($labelName, $labels[0]->getName());
        self::assertSame('it-label', $labels[0]->getTemplateMetaName());
        self::assertSame(TemplateKind::LABEL, $labels[0]->getKind());
        self::assertSame('#326BBA', $labels[0]->getProperties()->getColor());
        self::assertSame('IT label', $labels[0]->getProperties()->getDescription());

        $diff = $summary->getDiff()->getLabels();
        self::assertCount(1, $diff);
        self::assertSame('new', $diff[0]->getStateStatus());
        self::assertSame($labelName, $diff[0]->getNew()->getName());
        self::assertSame('#326BBA', $diff[0]->getNew()->getColor());
        self::assertNull($diff[0]->getOld());

        // nothing was created
        self::assertNull($this->findLabel($labelName));
    }

    public function testApplyInvalidTemplateFails(): void
    {
        $apply = new TemplateApply();
        $apply->setDryRun(true)
            ->setOrgId($this->findMyOrg()->getId())
            ->setTemplate(new TemplateApplyTemplate(['contents' => [
                ['apiVersion' => 'influxdata.com/v2alpha1', 'kind' => 'Label', 'metadata' => ['name' => 'it-label'], 'spec' => []]
            ]]));

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(422);
        $this->templatesService->applyTemplate($apply);
    }

    public function testApplyCreatesStack(): void
    {
        $orgId = $this->findMyOrg()->getId();
        $labelName = 'IT-php-template-label-' . uniqid();

        // apply
        $apply = new TemplateApply();
        $apply->setDryRun(false)
            ->setOrgId($orgId)
            ->setTemplate(new TemplateApplyTemplate(['contents' => $this->labelTemplate('it-label', $labelName)]));
        $summary = $this->templatesService->applyTemplate($apply);
        self::assertInstanceOf(TemplateSummary::class, $summary);
        $stackId = $summary->getStackId();
        self::assertNotEmpty($stackId);
        $this->createdStacks[] = $stackId;

        $label = $this->findLabel($labelName);
        self::assertNotNull($label);
        $this->createdLabels[] = $label->getId();
        self::assertSame('#326BBA', $label->getProperties()['color']);
        // the server returns the IDs in the summary as JSON numbers instead of hex strings
        self::assertSame($labelName, $summary->getSummary()->getLabels()[0]->getName());

        // the stack tracks the label
        $stack = $this->templatesService->readStack($stackId);
        self::assertInstanceOf(Stack::class, $stack);
        self::assertSame($orgId, $stack->getOrgId());
        $resources = $stack->getEvents()[count($stack->getEvents()) - 1]->getResources();
        self::assertCount(1, $resources);
        self::assertSame(TemplateKind::LABEL, $resources[0]->getKind());
        self::assertSame($label->getId(), $resources[0]->getResourceId());
        self::assertSame('it-label', $resources[0]->getTemplateMetaName());

        // apply a changed template to the same stack updates the label
        $apply = new TemplateApply();
        $apply->setOrgId($orgId)
            ->setStackId($stackId)
            ->setTemplate(new TemplateApplyTemplate(['contents' => $this->labelTemplate('it-label', $labelName, '#FF0000')]));
        $summary = $this->templatesService->applyTemplate($apply);
        self::assertInstanceOf(TemplateSummary::class, $summary);
        self::assertSame($stackId, $summary->getStackId());
        $diff = $summary->getDiff()->getLabels()[0];
        self::assertSame('exists', $diff->getStateStatus());
        self::assertSame('#326BBA', $diff->getOld()->getColor());
        self::assertSame('#FF0000', $diff->getNew()->getColor());
        $updatedLabel = $this->findLabel($labelName);
        self::assertNotNull($updatedLabel);
        self::assertSame($label->getId(), $updatedLabel->getId());
        self::assertSame('#FF0000', $updatedLabel->getProperties()['color']);

        // deleting the stack removes its resources
        // (uninstallStack() cannot be used, it does not send the orgID required by InfluxDB OSS)
        $this->templatesService->deleteStack($stackId, $orgId);
        self::assertNull($this->findLabel($labelName));

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->templatesService->readStack($stackId);
    }

    public function testStackLifecycle(): void
    {
        $orgId = $this->findMyOrg()->getId();
        $name = 'IT-php-stack-' . uniqid();

        // create
        $request = new PostStackRequest1();
        $request->setOrgId($orgId)->setName($name)->setDescription('IT stack')->setUrls([]);
        $stack = $this->templatesService->createStack($request);
        self::assertInstanceOf(Stack::class, $stack);
        $this->createdStacks[] = $stack->getId();
        self::assertNotEmpty($stack->getId());
        self::assertSame($orgId, $stack->getOrgId());
        self::assertNotNull($stack->getCreatedAt());
        self::assertCount(1, $stack->getEvents());
        self::assertSame('create', $stack->getEvents()[0]->getEventType());
        self::assertSame($name, $stack->getEvents()[0]->getName());
        self::assertSame('IT stack', $stack->getEvents()[0]->getDescription());
        self::assertSame([], $stack->getEvents()[0]->getResources());

        // read
        $found = $this->templatesService->readStack($stack->getId());
        self::assertInstanceOf(Stack::class, $found);
        self::assertSame($stack->getId(), $found->getId());
        self::assertSame($name, $found->getEvents()[0]->getName());

        // list
        $byName = $this->templatesService->listStacks($orgId, $name);
        self::assertInstanceOf(ListStacksResponse::class, $byName);
        self::assertSame([$stack->getId()], $this->stackIds($byName));

        $byId = $this->templatesService->listStacks($orgId, null, $stack->getId());
        self::assertInstanceOf(ListStacksResponse::class, $byId);
        self::assertSame([$stack->getId()], $this->stackIds($byId));

        $all = $this->templatesService->listStacks($orgId);
        self::assertInstanceOf(ListStacksResponse::class, $all);
        self::assertContains($stack->getId(), $this->stackIds($all));

        // update
        $label = $this->createLabel('IT-php-label-' . uniqid(), '00ff00');
        $patch = new PatchStackRequest1();
        $patch->setName($name . '-updated')
            ->setDescription('updated description')
            ->setAdditionalResources([new PatchStackRequestAdditionalResources([
                'resource_id' => $label->getId(),
                'kind' => TemplateKind::LABEL,
                'template_meta_name' => 'it-stack-label'
            ])]);
        $updated = $this->templatesService->updateStack($stack->getId(), $patch);
        self::assertInstanceOf(Stack::class, $updated);
        $lastEvent = $updated->getEvents()[count($updated->getEvents()) - 1];
        self::assertSame('update', $lastEvent->getEventType());
        self::assertSame($name . '-updated', $lastEvent->getName());
        self::assertSame('updated description', $lastEvent->getDescription());
        self::assertCount(1, $lastEvent->getResources());
        self::assertSame($label->getId(), $lastEvent->getResources()[0]->getResourceId());
        self::assertSame('it-stack-label', $lastEvent->getResources()[0]->getTemplateMetaName());

        $byName = $this->templatesService->listStacks($orgId, $name . '-updated');
        self::assertInstanceOf(ListStacksResponse::class, $byName);
        self::assertSame([$stack->getId()], $this->stackIds($byName));

        // export the resources of the stack
        $export = new TemplateExportByID();
        $export->setStackId($stack->getId());
        $template = $this->templatesService->exportTemplate($export);
        self::assertIsArray($template);
        self::assertCount(1, $template);
        $object = $template[0];
        self::assertIsArray($object);
        self::assertSame('Label', $object['kind']);
        self::assertSame('it-stack-label', $object['metadata']->name);
        self::assertSame($label->getName(), $object['spec']->name);

        // delete
        $this->templatesService->deleteStack($stack->getId(), $orgId);

        $byId = $this->templatesService->listStacks($orgId, null, $stack->getId());
        self::assertInstanceOf(ListStacksResponse::class, $byId);
        self::assertSame([], $this->stackIds($byId));

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->templatesService->readStack($stack->getId());
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function labelTemplate(string $metaName, string $labelName, string $color = '#326BBA'): array
    {
        return [[
            'apiVersion' => 'influxdata.com/v2alpha1',
            'kind' => 'Label',
            'metadata' => ['name' => $metaName],
            'spec' => ['name' => $labelName, 'color' => $color, 'description' => 'IT label']
        ]];
    }

    private function createLabel(string $name, string $color): Label
    {
        $request = new LabelCreateRequest();
        $request->setOrgId($this->findMyOrg()->getId())->setName($name)->setProperties(['color' => $color]);
        $response = $this->labelsService->postLabels($request);
        self::assertInstanceOf(LabelResponse::class, $response);
        $label = $response->getLabel();
        $this->createdLabels[] = $label->getId();
        return $label;
    }

    /**
     * @param string[] $values
     */
    private function createVariable(string $name, array $values): Variable
    {
        /** @var VariablesService $variablesService */
        $variablesService = $this->client->createService(VariablesService::class);
        $arguments = new ConstantVariableProperties();
        $arguments->setType(ConstantVariableProperties::TYPE_CONSTANT)->setValues($values);
        $variable = new Variable();
        $variable->setOrgId($this->findMyOrg()->getId())->setName($name)->setArguments($arguments);
        $created = $variablesService->postVariables($variable);
        self::assertInstanceOf(Variable::class, $created);
        $this->createdVariables[] = $created->getId();
        return $created;
    }

    private function findLabel(string $name): ?Label
    {
        $labels = $this->labelsService->getLabels(null, $this->findMyOrg()->getId());
        self::assertInstanceOf(LabelsResponse::class, $labels);
        foreach ($labels->getLabels() as $label) {
            if ($label->getName() === $name) {
                return $label;
            }
        }
        return null;
    }

    /**
     * @return string[]
     */
    private function stackIds(ListStacksResponse $response): array
    {
        $ids = [];
        foreach ($response->getStacks() as $stack) {
            $ids[] = $stack->getId();
        }
        return $ids;
    }
}
