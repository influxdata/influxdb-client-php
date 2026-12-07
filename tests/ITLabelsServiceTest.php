<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Model\LabelCreateRequest;
use InfluxDB2\Model\LabelMapping;
use InfluxDB2\Model\LabelResponse;
use InfluxDB2\Model\LabelsResponse;
use InfluxDB2\Model\LabelUpdate;
use InfluxDB2\Service\BucketsService;
use InfluxDB2\Service\LabelsService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITLabelsServiceTest extends IntegrationBaseTestCase
{
    public function testLabelLifecycle(): void
    {
        /** @var LabelsService $labelsService */
        $labelsService = $this->client->createService(LabelsService::class);
        $orgId = $this->findMyOrg()->getId();
        $name = 'IT-php-label-' . microtime();

        // create
        $request = new LabelCreateRequest();
        $request->setOrgId($orgId)
            ->setName($name)
            ->setProperties(['color' => 'ff0000', 'description' => 'red label']);
        $response = $labelsService->postLabels($request);
        self::assertInstanceOf(LabelResponse::class, $response);
        $label = $response->getLabel();

        try {
            self::assertNotEmpty($label->getId());
            self::assertSame($name, $label->getName());
            self::assertSame($orgId, $label->getOrgId());
            self::assertSame(['color' => 'ff0000', 'description' => 'red label'], $label->getProperties());

            // find
            $labels = $labelsService->getLabels(null, $orgId);
            self::assertInstanceOf(LabelsResponse::class, $labels);
            $ids = [];
            foreach ($labels->getLabels() as $item) {
                $ids[] = $item->getId();
            }
            self::assertContains($label->getId(), $ids);

            // update
            $update = new LabelUpdate();
            $update->setName($name . '-updated')->setProperties(['color' => '00ff00']);
            $response = $labelsService->patchLabelsID($label->getId(), $update);
            self::assertInstanceOf(LabelResponse::class, $response);
            $updated = $response->getLabel();
            self::assertSame($name . '-updated', $updated->getName());
            self::assertSame('00ff00', $updated->getProperties()['color']);

            // assign to a bucket
            $bucket = $this->createTemporaryBucket();
            /** @var BucketsService $bucketsService */
            $bucketsService = $this->client->createService(BucketsService::class);
            $mapping = new LabelMapping();
            $mapping->setLabelId($label->getId());
            $bucketsService->postBucketsIDLabels($bucket->getId(), $mapping);

            self::assertSame([$label->getId()], $this->bucketLabelIds($bucketsService, $bucket->getId()));

            $bucketsService->deleteBucketsIDLabelsID($bucket->getId(), $label->getId());
            self::assertSame([], $this->bucketLabelIds($bucketsService, $bucket->getId()));
        } finally {
            // delete
            $labelsService->deleteLabelsID($label->getId());
        }

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $labelsService->getLabelsID($label->getId());
    }

    /**
     * @return string[]
     */
    private function bucketLabelIds(BucketsService $bucketsService, string $bucketId): array
    {
        $response = $bucketsService->getBucketsIDLabels($bucketId);
        self::assertInstanceOf(LabelsResponse::class, $response);
        $ids = [];
        foreach ($response->getLabels() as $label) {
            $ids[] = $label->getId();
        }
        return $ids;
    }
}
