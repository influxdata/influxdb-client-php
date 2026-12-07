<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Model\SecretKeys;
use InfluxDB2\Model\SecretKeysResponse;
use InfluxDB2\Service\SecretsService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITSecretsServiceTest extends IntegrationBaseTestCase
{
    /** @var SecretsService */
    private $service;
    /** @var string */
    private $orgId;
    /** @var string[] */
    private $keys = [];

    public function setUp(): void
    {
        parent::setUp();
        /** @var SecretsService $service */
        $service = $this->client->createService(SecretsService::class);
        $this->service = $service;
        $this->orgId = $this->findMyOrg()->getId();
    }

    public function tearDown(): void
    {
        if (count($this->keys) > 0) {
            $keys = new SecretKeys();
            $keys->setSecrets($this->keys);
            try {
                $this->service->postOrgsIDSecrets($this->orgId, $keys);
            } catch (ApiException $e) {
                // already deleted
            }
        }
        parent::tearDown();
    }

    public function testSecretsLifecycle(): void
    {
        $key1 = $this->generateKey();
        $key2 = $this->generateKey();
        $key3 = $this->generateKey();

        // put
        $this->service->patchOrgsIDSecrets($this->orgId, [$key1 => 'value-1', $key2 => 'value-2']);
        $keys = $this->secretKeys();
        self::assertContains($key1, $keys);
        self::assertContains($key2, $keys);
        self::assertNotContains($key3, $keys);

        // values are never returned
        $response = $this->service->getOrgsIDSecrets($this->orgId);
        self::assertInstanceOf(SecretKeysResponse::class, $response);
        self::assertStringNotContainsString('value-1', (string)$response);
        self::assertSame('/api/v2/orgs/' . $this->orgId . '/secrets', $response->getLinks()->getSelf());
        self::assertSame('/api/v2/orgs/' . $this->orgId, $response->getLinks()->getOrg());

        // update existing + add new
        $this->service->patchOrgsIDSecrets($this->orgId, [$key2 => 'value-2-updated', $key3 => 'value-3']);
        $keys = $this->secretKeys();
        self::assertContains($key1, $keys);
        self::assertContains($key2, $keys);
        self::assertContains($key3, $keys);
        self::assertCount(1, array_keys($keys, $key2, true));

        // delete one by DELETE /secrets/{secretID}
        $this->service->deleteOrgsIDSecretsID($this->orgId, $key1);
        $keys = $this->secretKeys();
        self::assertNotContains($key1, $keys);
        self::assertContains($key2, $keys);

        // delete several by POST /secrets/delete
        $delete = new SecretKeys();
        $delete->setSecrets([$key2, $key3]);
        $this->service->postOrgsIDSecrets($this->orgId, $delete);
        $keys = $this->secretKeys();
        self::assertNotContains($key2, $keys);
        self::assertNotContains($key3, $keys);
    }

    public function testSecretsOfNotExistingOrganization(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->service->patchOrgsIDSecrets('0fffffffffffffff', [$this->generateKey() => 'value']);
    }

    private function generateKey(): string
    {
        $key = 'IT-php-secret-' . uniqid() . '-' . count($this->keys);
        $this->keys[] = $key;
        return $key;
    }

    /**
     * @return string[]
     */
    private function secretKeys(): array
    {
        $response = $this->service->getOrgsIDSecrets($this->orgId);
        self::assertInstanceOf(SecretKeysResponse::class, $response);
        return $response->getSecrets() ?? [];
    }
}
