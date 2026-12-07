<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Model\IsOnboarding;
use InfluxDB2\Model\OnboardingRequest;
use InfluxDB2\Service\SetupService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITSetupServiceTest extends IntegrationBaseTestCase
{
    public function testSetupIsNotAllowedOnOnboardedInstance(): void
    {
        /** @var SetupService $service */
        $service = $this->client->createService(SetupService::class);

        $result = $service->getSetup();
        self::assertInstanceOf(IsOnboarding::class, $result);
        self::assertFalse($result->getAllowed());
    }

    public function testSetupOnOnboardedInstanceFails(): void
    {
        /** @var SetupService $service */
        $service = $this->client->createService(SetupService::class);

        $request = new OnboardingRequest();
        $request->setUsername('IT-php-setup-user-' . uniqid())
            ->setPassword('IT-php-setup-password')
            ->setOrg('IT-php-setup-org-' . uniqid())
            ->setBucket('IT-php-setup-bucket');

        try {
            $service->postSetup($request);
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(422, $e->getCode());
            self::assertStringContainsString('onboarding has already been completed', $e->getMessage());
        }

        // the instance is still onboarded with the original organization only
        $result = $service->getSetup();
        self::assertInstanceOf(IsOnboarding::class, $result);
        self::assertFalse($result->getAllowed());
        self::assertNotNull($this->findMyOrg());
    }
}
