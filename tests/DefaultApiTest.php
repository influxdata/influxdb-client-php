<?php

namespace InfluxDB2Test;

use GuzzleHttp\Psr7\Response;
use InfluxDB2\ApiException;
use InfluxDB2\Client;
use InfluxDB2\Model\WritePrecision;
use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;
use ReflectionObject;

require_once('BasicTest.php');

class DefaultApiTest extends BasicTest
{
    public function testUserAgent(): void
    {
        $this->mockHandler->append(new Response(204));
        $this->writeApi->write('h2o,location=west value=33i 15');

        $request = $this->mockHandler->getLastRequest();

        self::assertInstanceOf(RequestInterface::class, $request);
        self::assertStringStartsWith(
            'influxdb-client-php/',
            strval($request->getHeader("User-Agent")[0])
        );
    }

    public function testTrailingSlashInUrl(): void
    {
        $this->mockHandler->append(new Response(204));
        $this->writeApi->write('h2o,location=west value=33i 15');

        $request = $this->mockHandler->getLastRequest();

        self::assertInstanceOf(RequestInterface::class, $request);
        self::assertEquals('http://localhost:8086/api/v2/write?org=my-org&bucket=my-bucket&precision=ns', strval($request->getUri()));

        $this->tearDown();
        $this->setUp("http://localhost:8086/");

        $this->mockHandler->append(new Response(204));
        $this->writeApi->write('h2o,location=west value=33i 15');

        $request = $this->mockHandler->getLastRequest();

        self::assertInstanceOf(RequestInterface::class, $request);
        self::assertEquals('http://localhost:8086/api/v2/write?org=my-org&bucket=my-bucket&precision=ns', strval($request->getUri()));
    }

    public function testContentType(): void
    {
        $this->mockHandler->append(new Response(204));
        $this->writeApi->write('h2o,location=west value=33i 15');

        $request = $this->mockHandler->getLastRequest();

        self::assertNotEmpty($request->getHeader("Content-Type"));
    }

    public function testApiException(): void
    {
        $this->mockHandler->append(new Response(400));

        $this->expectException(ApiException::class);

        $this->writeApi->write('h2o,location=west value=33i 15');
    }

    public function testInvalidArgument(): void
    {
        $this->mockHandler->append(new Response(204));

        $this->writeApi->options->org = '';

        $this->expectException(InvalidArgumentException::class);

        $this->writeApi->write('h2o,location=west value=33i 15');
    }

    public function testInvalidArgumentMessageDoesNotContainToken(): void
    {
        $this->writeApi->options->org = null;

        try {
            $this->writeApi->write('h2o,location=west value=33i 15');
            self::fail('InvalidArgumentException expected');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString("The 'org' should be defined", $e->getMessage());
            self::assertStringContainsString('bucket=my-bucket', $e->getMessage());
            self::assertStringContainsString('token=***', $e->getMessage());
            self::assertStringNotContainsString('my-token', $e->getMessage());
        }
    }

    public function testInvalidArgumentMessageDoesNotContainCredentials(): void
    {
        $this->writeApi->options->url = 'http://user:secret@localhost:8086';
        $this->writeApi->options->proxy = ['http' => 'http://proxy-user:proxy-secret@proxy:8080'];
        $this->writeApi->options->org = null;

        try {
            $this->writeApi->write('h2o,location=west value=33i 15');
            self::fail('InvalidArgumentException expected');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('url=http://***@localhost:8086', $e->getMessage());
            self::assertStringContainsString('proxy[]=http://***@proxy:8080', $e->getMessage());
            self::assertStringNotContainsString('secret', $e->getMessage());
        }
    }

    public function testWithoutTokenAuthorizationHeaderIsOmitted(): void
    {
        $writeApi = new \InfluxDB2\WriteApi(\InfluxDB2\ClientOptions::fromArray([
            'url' => 'http://localhost:8086',
            'bucket' => 'my-bucket',
            'org' => 'my-org',
            'precision' => WritePrecision::NS,
        ]));
        $writeApi->http = $writeApi->configuredClient(new \GuzzleHttp\Client([
            'handler' => \GuzzleHttp\HandlerStack::create($this->mockHandler),
        ]));
        $this->mockHandler->append(new Response(204));

        $writeApi->write('h2o,location=west value=33i 15');

        $request = $this->mockHandler->getLastRequest();
        self::assertInstanceOf(RequestInterface::class, $request);
        self::assertFalse($request->hasHeader('Authorization'));
        $writeApi->close();
    }

    public function testInvalidArgumentMessageWithoutCredentials(): void
    {
        $this->writeApi->options->proxy = 'http://proxy:8080';
        $this->writeApi->options->org = null;

        try {
            $this->writeApi->write('h2o,location=west value=33i 15');
            self::fail('InvalidArgumentException expected');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('url=http://localhost:8086', $e->getMessage());
            self::assertStringContainsString('proxy=http://proxy:8080', $e->getMessage());
        }
    }

    public function testDefaultVerifySSL(): void
    {
        $guzzle = $this->property_value($this->property_value($this->writeApi->http, 'client'), 'httpClient');

        self::assertInstanceOf(\GuzzleHttp\Client::class, $guzzle);
        self::assertTrue($guzzle->getConfig()['verify']);
    }

    public function testConfigureVerifySSL(): void
    {
        $client = new Client([
            "url" => "http://localhost:8086",
            "token" => "my-token",
            "bucket" => "my-bucket",
            "precision" => WritePrecision::NS,
            "org" => "my-org",
            "logFile" => "php://output",
            "verifySSL" => false
        ]);

        $guzzle = $this->property_value($this->property_value($client->createQueryApi()->http, 'client'), 'httpClient');

        self::assertInstanceOf(\GuzzleHttp\Client::class, $guzzle);
        self::assertFalse($guzzle->getConfig()['verify']);

        $client->close();
    }

    public function testFollowRedirect(): void
    {
        $this->mockHandler->append(
            new Response(
                307,
                ['location' => 'http://localhost:8086']
            ),
            new Response(204, [], "{\"status\": \"pass\"}")
        );
        $this->writeApi->write('h2o,location=west value=33i 15');

        self::assertCount(2, $this->requests);

        self::assertEquals('Token my-token', $this->getHeader($this->requests[0]['request']));
        self::assertEquals('Token my-token', $this->getHeader($this->requests[1]['request']));
    }

    public function testDisabledRedirectByEmptyArray(): void
    {
        $this->writeApi->options->allowRedirects = [];
        $this->writeApi->http = $this->writeApi->configuredClient(new \GuzzleHttp\Client([
            'handler' => \GuzzleHttp\HandlerStack::create($this->mockHandler),
        ]));
        $this->mockHandler->append(
            new Response(
                307,
                ['location' => 'http://localhost:8086']
            ),
            new Response(204, [], "{\"status\": \"pass\"}")
        );

        $this->expectException(ApiException::class);

        $this->writeApi->write('h2o,location=west value=33i 15');
    }

    public function testJsonBodyWithMessageReturnsMessage(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionMessageMatches('~^\[500\].*\(a failure\)$~');
        $this->mockHandler->append(
            new Response(500, [], "{\"message\": \"a failure\"}")
        );
        $this->queryApi->query('some broken query');
    }

    public function testJsonBodyWithErrorReturnsMessage(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionMessageMatches('~^\[500\].*\(another failure\)$~');
        $this->mockHandler->append(
            new Response(500, [], "{\"error\": \"another failure\"}")
        );
        $this->queryApi->query('some broken query');
    }

    /**
     * @param RequestInterface $request with headers
     * @return string Authorization headers
     */
    private function getHeader(RequestInterface $request): string
    {
        return implode(' ', $request->getHeaders()['Authorization']);
    }

    /**
     * @throws \ReflectionException fail to access property
     */
    private function property_value(object $object, string $property_name): object
    {
        $reflection = new ReflectionObject($object);
        $property = $reflection->getProperty($property_name);
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        return $property->getValue($object);
    }
}
