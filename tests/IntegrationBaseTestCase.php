<?php

namespace InfluxDB2Test;

use InfluxDB2\Client;
use InfluxDB2\DefaultApi;
use InfluxDB2\Model\Bucket;
use InfluxDB2\Model\Organization;
use InfluxDB2\Model\PostBucketRequest;
use InfluxDB2\Model\WritePrecision;
use InfluxDB2\Service\BucketsService;
use InfluxDB2\Service\OrganizationsService;
use PHPUnit\Framework\TestCase;

/**
 * Base class for tests which communicate with a real InfluxDB 2.x server.
 *
 * The server is expected to be onboarded by `scripts/influxdb-onboarding.sh`.
 * Connection parameters can be overridden by the environment variables
 * INFLUXDB_URL, INFLUXDB_TOKEN, INFLUXDB_ORG and INFLUXDB_BUCKET.
 */
class IntegrationBaseTestCase extends TestCase
{
    /** @var Client */
    public $client;
    /**
     * @var array{
     *     url: string,
     *     token: string,
     *     bucket?: string,
     *     org?: string,
     *     precision?: WritePrecision::S|WritePrecision::MS|WritePrecision::US|WritePrecision::NS,
     *     allow_redirects?: bool,
     *     debug?: bool,
     *     logFile?: string,
     *     httpClient?: \Psr\Http\Client\ClientInterface,
     *     verifySSL?: bool,
     *     timeout?: int,
     *     proxy?: string,
     *     udpPort?: int<1, 65535>,
     *     ipVersion?: 4|6,
     *     tags?: array<string, string>,
     * } $options
     */
    public $options;

    /** @var Bucket[] buckets created by the test, deleted in tearDown */
    private $createdBuckets = [];

    public function setUp(): void
    {
        $this->options = [
            "url" => self::env("INFLUXDB_URL", "http://localhost:8086"),
            "token" => self::env("INFLUXDB_TOKEN", "my-token"),
            "bucket" => self::env("INFLUXDB_BUCKET", "my-bucket"),
            "precision" => WritePrecision::NS,
            "org" => self::env("INFLUXDB_ORG", "my-org"),
            "debug" => false
        ];
        $this->client = new Client($this->options);
    }

    public function tearDown(): void
    {
        if (count($this->createdBuckets) > 0) {
            $client = new Client($this->options);
            /** @var BucketsService $bucketsService */
            $bucketsService = $client->createService(BucketsService::class);
            foreach ($this->createdBuckets as $bucket) {
                try {
                    $bucketsService->deleteBucketsID($bucket->getId());
                } catch (\Exception $e) {
                    // already deleted by the test
                }
            }
            $client->close();
            $this->createdBuckets = [];
        }
        if ($this->client !== null) {
            $this->client->close();
        }
    }

    public static function env(string $name, string $default): string
    {
        $value = getenv($name);
        return ($value === false || $value === '') ? $default : $value;
    }

    public function findMyOrg(): ?Organization
    {
        /** @var OrganizationsService $orgService */
        $orgService = $this->client->createService(OrganizationsService::class);
        $orgs = $orgService->getOrgs()->getOrgs();
        foreach ($orgs as $org) {
            if ($org->getName() === $this->options["org"]) {
                return $org;
            }
        }
        return null;
    }

    public function orgName(): string
    {
        return $this->options['org'] ?? '';
    }

    public function defaultBucketName(): string
    {
        return $this->options['bucket'] ?? '';
    }

    public function generateBucketName(): string
    {
        return "IT-php-bucket-" . microtime();
    }

    /**
     * Creates a new empty bucket which is automatically deleted after the test.
     */
    public function createTemporaryBucket(): Bucket
    {
        /** @var BucketsService $bucketsService */
        $bucketsService = $this->client->createService(BucketsService::class);

        $request = new PostBucketRequest();
        $request->setName($this->generateBucketName())
            ->setOrgId($this->findMyOrg()->getId());

        $bucket = $bucketsService->postBuckets($request);
        self::assertInstanceOf(Bucket::class, $bucket);
        $this->createdBuckets[] = $bucket;

        return $bucket;
    }

    /**
     * Returns a Flux query selecting all data of the measurement in the bucket.
     */
    public static function fluxAll(string $bucket, string $measurement): string
    {
        return 'from(bucket: "' . $bucket . '")'
            . ' |> range(start: 0)'
            . ' |> filter(fn: (r) => r._measurement == "' . addcslashes($measurement, '"\\') . '")';
    }

    /**
     * Reads a resource as plain JSON, bypassing the generated (de)serialization.
     *
     * @param string $path path with an optional query, e.g. /api/v2/dashboards/0123?include=properties
     * @return array<mixed>
     */
    public function rawGet(string $path): array
    {
        $query = [];
        foreach (explode('&', (string) parse_url($path, PHP_URL_QUERY)) as $pair) {
            if ($pair !== '') {
                $keyValue = explode('=', $pair, 2);
                $query[urldecode($keyValue[0])] = urldecode($keyValue[1] ?? '');
            }
        }
        $api = new DefaultApi($this->options);
        $response = $api->sendRequest($api->createRequest('GET', (string) parse_url($path, PHP_URL_PATH), '', [], $query));
        self::assertSame(200, $response->getStatusCode());
        $json = json_decode((string) $response->getBody(), true);
        self::assertIsArray($json);
        return $json;
    }
}
