<?php

namespace InfluxDB2Test;

use InfluxDB2\Client;
use InfluxDB2\ClientOptions;
use InfluxDB2\HealthApi;
use InfluxDB2\Model\WritePrecision;
use InfluxDB2\QueryApi;
use InfluxDB2\UdpWriter;
use InfluxDB2\WriteApi;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ClientOptionsTest extends TestCase
{
    public function testConstructorInitializesOptionalOptions(): void
    {
        $options = new ClientOptions('http://localhost:8086', 'my-token');

        self::assertNull($options->bucket);
        self::assertNull($options->org);
        self::assertNull($options->udpPort);
        self::assertNull($options->tags);

        $client = new Client($options);
        self::assertEquals($options, $client->createQueryApi()->options);
        $client->close();
    }

    public function testUrlWithUnderscore(): void
    {
        $options = ClientOptions::fromArray([
            'url' => 'http://compose_node_1:8086',
            'token' => 'my-token',
        ]);

        self::assertEquals('http://compose_node_1:8086', $options->url);
    }

    public function testInvalidUrl(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ClientOptions::fromArray([
            'url' => 'localhost',
            'token' => 'my-token',
        ]);
    }

    public function testUdpHostFromIpv6Url(): void
    {
        $options = ClientOptions::fromArray([
            'url' => 'http://[::1]:8086',
            'token' => 'my-token',
            'udpPort' => 8094,
        ]);

        self::assertEquals('::1', $options->getUdpHost());
    }

    public function testArrayAccess(): void
    {
        $client = new Client([
            'url' => 'http://localhost:8086',
            'token' => 'my-token',
            'bucket' => 'my-bucket',
            'precision' => WritePrecision::NS,
            'allow_redirects' => false,
            'udpPort' => 8094,
        ]);

        self::assertEquals('my-bucket', $client->options['bucket']);
        self::assertEquals(WritePrecision::NS, $client->options['precision']);
        self::assertFalse($client->options['allow_redirects']);
        self::assertEquals(8094, $client->options['udpPort']);
        self::assertNull($client->options['udpHost']);
        self::assertEquals('localhost', $client->options->getUdpHost());
        self::assertTrue(isset($client->options['bucket']));
        self::assertFalse(isset($client->options['org']));
        self::assertNull($client->options['org']);

        $client->options['org'] = 'my-org';
        self::assertEquals('my-org', $client->options->org);

        unset($client->options['bucket']);
        self::assertNull($client->options->bucket);

        $client->close();
    }

    public function testArrayAccessValidatesValue(): void
    {
        $options = new ClientOptions('http://localhost:8086', 'my-token');

        $this->expectException(InvalidArgumentException::class);

        $options['precision'] = 'invalid';
    }

    public function testApiConstructorsAcceptArray(): void
    {
        $options = [
            'url' => 'http://localhost:8086',
            'token' => 'my-token',
            'bucket' => 'my-bucket',
            'org' => 'my-org',
            'udpPort' => 8094,
            'tags' => ['id' => '132-987-655'],
        ];

        $writeApi = new WriteApi($options);
        self::assertEquals('my-bucket', $writeApi->options->bucket);
        self::assertEquals(['id' => '132-987-655'], $writeApi->pointSettings->getDefaultTags());
        $writeApi->close();

        self::assertEquals('my-org', (new QueryApi($options))->options->org);
        self::assertEquals('http://localhost:8086', (new HealthApi($options))->options->url);

        $udpWriter = new UdpWriter($options);
        self::assertEquals(8094, $udpWriter->options->udpPort);
        $udpWriter->close();
    }

    public function testUdpWriterRequiresUdpPort(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('udpPort option is not specified');

        new UdpWriter(new ClientOptions('http://localhost:8086', 'my-token'));
    }

    public function testNumericStringsAreConverted(): void
    {
        $options = ClientOptions::fromArray([
            'url' => 'http://localhost:8086',
            'token' => 'my-token',
            'timeout' => '2.5',
            'udpPort' => '8094',
            'ipVersion' => '6',
        ]);

        self::assertSame(2.5, $options->timeout);
        self::assertSame(8094, $options->udpPort);
        self::assertSame(6, $options->ipVersion);
    }

    public function testFloatTimeout(): void
    {
        $options = ClientOptions::fromArray([
            'url' => 'http://localhost:8086',
            'timeout' => 0.5,
        ]);

        self::assertSame(0.5, $options->timeout);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public function invalidOptionValues(): array
    {
        return [
            'udpPort not numeric' => ['udpPort', 'abc'],
            'ipVersion not numeric' => ['ipVersion', 'v6'],
            'timeout not numeric' => ['timeout', 'abc'],
            'timeout negative' => ['timeout', -1],
            'token not string' => ['token', ['my-token']],
            'bucket not string' => ['bucket', ['my-bucket']],
            'debug not boolean' => ['debug', 'maybe'],
            'verifySSL invalid' => ['verifySSL', 2],
            'proxy invalid' => ['proxy', 8080],
            'tags not array' => ['tags', 'id=1'],
        ];
    }

    /**
     * @dataProvider invalidOptionValues
     * @param mixed $value
     */
    public function testInvalidOptionValue(string $key, $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        /** @phpstan-ignore argument.type (invalid value is tested) */
        ClientOptions::fromArray([
            'url' => 'http://localhost:8086',
            'token' => 'my-token',
            'udpPort' => 8094,
            $key => $value,
        ]);
    }

    public function testNullValuesAreIgnored(): void
    {
        /** @phpstan-ignore argument.type (null values are tested) */
        $options = ClientOptions::fromArray([
            'url' => 'http://localhost:8086',
            'token' => null,
            'precision' => null,
            'httpClient' => null,
            'timeout' => null,
            'udpHost' => null,
            'udpPort' => null,
            'ipVersion' => null,
        ]);

        self::assertNull($options->token);
        self::assertNull($options->precision);
        self::assertNull($options->httpClient);
        self::assertNull($options->timeout);
        self::assertNull($options->udpHost);
        self::assertNull($options->udpPort);
        self::assertNull($options->ipVersion);
    }

    public function testRoundTripThroughArray(): void
    {
        $options = new ClientOptions('http://localhost:8086', 'my-token');

        $copy = ClientOptions::fromArray($options->toArray());

        self::assertEquals($options, $copy);
    }

    public function testUdpWriterWithoutToken(): void
    {
        $client = new Client([
            'url' => 'http://localhost:8086',
            'udpPort' => 8094,
        ]);

        self::assertNull($client->options->token);
        $writer = $client->createUdpWriter();
        self::assertEquals(8094, $writer->options->udpPort);
        $writer->close();
        $client->close();
    }

    public function testScalarValuesAreConverted(): void
    {
        /** @phpstan-ignore argument.type (loosely typed values are tested) */
        $options = ClientOptions::fromArray([
            'url' => 'http://localhost:8086',
            'bucket' => 123,
            'org' => 456,
            'debug' => '1',
            'verifySSL' => 0,
        ]);

        self::assertSame('123', $options->bucket);
        self::assertSame('456', $options->org);
        self::assertTrue($options->debug);
        self::assertFalse($options->verifySSL);
    }

    public function testVerifySslCaBundleAndProxyArray(): void
    {
        $proxy = ['http' => 'tcp://localhost:8125', 'https' => 'tcp://localhost:9124', 'no' => ['.mit.edu', 'foo.com']];
        $options = ClientOptions::fromArray([
            'url' => 'http://localhost:8086',
            'verifySSL' => '/etc/ssl/certs/ca.pem',
            'proxy' => $proxy,
        ]);

        self::assertSame('/etc/ssl/certs/ca.pem', $options->verifySSL);
        self::assertSame($proxy, $options->proxy);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public function emptyUdpPortValues(): array
    {
        return [
            'false' => [false],
            'empty string' => [''],
            'zero' => [0],
            'zero string' => ['0'],
        ];
    }

    /**
     * @dataProvider emptyUdpPortValues
     * @param mixed $value
     */
    public function testEmptyUdpPortIsIgnored($value): void
    {
        $client = new Client([
            'url' => 'http://localhost:8086',
            'udpPort' => $value,
        ]);

        self::assertNull($client->options->udpPort);
        $client->close();
    }

    public function testApisHaveOwnCopyOfOptions(): void
    {
        $client = new Client([
            'url' => 'http://localhost:8086',
            'bucket' => 'my-bucket',
            'udpPort' => 8094,
        ]);
        $writeApi = $client->createWriteApi();
        $udpWriter = $client->createUdpWriter();

        $client->options['bucket'] = 'other-bucket';
        $client->options->udpPort = 8095;

        self::assertEquals('my-bucket', $writeApi->options->bucket);
        self::assertEquals(8094, $udpWriter->options->udpPort);
        $writeApi->close();
        $udpWriter->close();
        $client->close();
    }

    public function testUdpHostSetBeforeUdpPort(): void
    {
        $options = new ClientOptions('http://localhost:8086');
        $options['udpHost'] = '10.0.0.5';
        $options['udpPort'] = 8089;
        $options['url'] = 'http://other:8086';

        self::assertEquals('10.0.0.5', $options['udpHost']);
        self::assertEquals('10.0.0.5', $options->getUdpHost());
    }

    public function testUdpHostFollowsUrl(): void
    {
        $options = new ClientOptions('http://localhost:8086');
        $options->udpPort = 8089;
        $options->url = 'http://other:8086';

        self::assertEquals('other', $options->getUdpHost());
    }

    public function testEmptyValuesAreIgnored(): void
    {
        /** @phpstan-ignore argument.type (empty values from unset environment variables are tested) */
        $options = ClientOptions::fromArray([
            'url' => 'http://localhost:8086',
            'token' => false,
            'bucket' => false,
            'org' => '',
            'logFile' => '',
            'timeout' => '',
            'ipVersion' => false,
            'debug' => false,
            'verifySSL' => false,
            'allow_redirects' => false,
        ]);

        self::assertNull($options->token);
        self::assertNull($options->bucket);
        self::assertNull($options->org);
        self::assertNull($options->logFile);
        self::assertNull($options->timeout);
        self::assertNull($options->ipVersion);
        self::assertFalse($options->debug);
        self::assertFalse($options->verifySSL);
        self::assertFalse($options->allowRedirects);
    }

    public function testAllowRedirectsIsConverted(): void
    {
        /** @phpstan-ignore argument.type (string value from environment variable is tested) */
        $options = ClientOptions::fromArray([
            'url' => 'http://localhost:8086',
            'allow_redirects' => 'false',
        ]);

        self::assertFalse($options->allowRedirects);
    }

    public function testInvalidUdpOptionsDoNotAffectHttpApis(): void
    {
        $client = new Client([
            'url' => 'http://localhost:8086',
            'token' => 'my-token',
            'udpPort' => 70000,
            'ipVersion' => 5,
        ]);

        self::assertEquals('http://localhost:8086', $client->createQueryApi()->options->url);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('udpPort must be an integer between 1 and 65535');

        $client->createUdpWriter();
    }

    /**
     * @return array<string, array{int, int|null, string}>
     */
    public function invalidUdpWriterOptions(): array
    {
        return [
            'port zero' => [0, null, 'udpPort must be an integer between 1 and 65535'],
            'port out of range' => [70000, null, 'udpPort must be an integer between 1 and 65535'],
            'ipVersion invalid' => [8094, 5, 'ipVersion must be 4 or 6'],
        ];
    }

    /**
     * @dataProvider invalidUdpWriterOptions
     */
    public function testUdpWriterValidatesProperties(int $port, ?int $ipVersion, string $message): void
    {
        $options = new ClientOptions('http://localhost:8086');
        $options->udpPort = $port;
        $options->ipVersion = $ipVersion;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new UdpWriter($options);
    }

    public function testZeroTimeoutIsKept(): void
    {
        $options = ClientOptions::fromArray([
            'url' => 'http://localhost:8086',
            'timeout' => 0,
        ]);

        // 0 means to wait indefinitely, it must not be treated as an empty value
        self::assertSame(0.0, $options->timeout);
    }

    /**
     * @return array<string, array{mixed, bool}>
     */
    public function booleanValues(): array
    {
        return [
            'true string' => ['true', true],
            'false string' => ['false', false],
            'yes' => ['yes', true],
            'no' => ['no', false],
            'on' => ['on', true],
            'off' => ['off', false],
            'one' => [1, true],
            'zero string' => ['0', false],
        ];
    }

    /**
     * @dataProvider booleanValues
     * @param mixed $value
     */
    public function testBooleanValuesAreConverted($value, bool $expected): void
    {
        $options = ClientOptions::fromArray([
            'url' => 'http://localhost:8086',
            'debug' => $value,
            'verifySSL' => $value,
            'allow_redirects' => $value,
        ]);

        self::assertSame($expected, $options->debug);
        self::assertSame($expected, $options->verifySSL);
        self::assertSame($expected, $options->allowRedirects);
    }

    public function testAllowRedirectsArrayIsKept(): void
    {
        $options = ClientOptions::fromArray([
            'url' => 'http://localhost:8086',
            'allow_redirects' => ['strict' => true],
        ]);

        self::assertSame(['strict' => true], $options->allowRedirects);
    }

    public function testArrayAccessWithEmptyValueUnsetsOption(): void
    {
        $options = new ClientOptions('http://localhost:8086');
        $options['bucket'] = 'my-bucket';
        $options['bucket'] = '';

        self::assertNull($options->bucket);
        self::assertFalse(isset($options['bucket']));
    }

    public function testArrayAccessRejectsNonStringKey(): void
    {
        $options = new ClientOptions('http://localhost:8086');

        $this->expectException(InvalidArgumentException::class);

        $options[] = 'value';
    }

    public function testToNonNullArray(): void
    {
        $options = new ClientOptions('http://localhost:8086', 'my-token');
        $options->udpPort = 8094;

        self::assertSame(
            ['url' => 'http://localhost:8086', 'token' => 'my-token', 'udpPort' => 8094],
            $options->toNonNullArray()
        );
    }

    public function testRoundTripWithAllOptions(): void
    {
        $options = ClientOptions::fromArray([
            'url' => 'http://localhost:8086',
            'token' => 'my-token',
            'bucket' => 'my-bucket',
            'org' => 'my-org',
            'precision' => WritePrecision::MS,
            'allow_redirects' => ['strict' => true],
            'debug' => true,
            'logFile' => 'php://stderr',
            'verifySSL' => '/etc/ssl/certs/ca.pem',
            'timeout' => 2.5,
            'proxy' => ['http' => 'tcp://localhost:8125'],
            'udpHost' => '127.0.0.1',
            'udpPort' => 8094,
            'ipVersion' => 4,
            'tags' => ['id' => '1'],
        ]);

        self::assertEquals($options, ClientOptions::fromArray($options->toArray()));
    }

    public function testApiHasOwnCopyOfPassedOptions(): void
    {
        $options = ClientOptions::fromArray([
            'url' => 'http://localhost:8086',
            'bucket' => 'my-bucket',
        ]);
        $queryApi = new QueryApi($options);

        $options->bucket = 'other-bucket';

        self::assertNotSame($options, $queryApi->options);
        self::assertEquals('my-bucket', $queryApi->options->bucket);
    }

    public function testEmptyUdpHostPropertyFallsBackToUrl(): void
    {
        $options = new ClientOptions('http://influxdb:8086');
        $options->udpHost = '';

        self::assertEquals('influxdb', $options->getUdpHost());
    }

    public function testUdpWriterRequiresHost(): void
    {
        $options = new ClientOptions('not a url');
        $options->udpPort = 8094;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('UDP host cannot be determined');

        new UdpWriter($options);
    }

    public function testInvalidOptionsType(): void
    {
        $this->expectException(InvalidArgumentException::class);

        /** @phpstan-ignore argument.type (invalid type is tested) */
        ClientOptions::from('http://localhost:8086');
    }
}
