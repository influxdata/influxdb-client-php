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
        self::assertNull($options->udp);
        self::assertNull($options->tags);

        $client = new Client($options);
        self::assertSame($options, $client->createQueryApi()->options);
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

        self::assertNotNull($options->udp);
        self::assertEquals('::1', $options->udp->host);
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
        self::assertEquals('localhost', $client->options['udpHost']);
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
        self::assertEquals(8094, $udpWriter->options->port);
        $udpWriter->close();
    }

    public function testUdpWriterRequiresUdpPort(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('udpPort option does not specified');

        new UdpWriter(new ClientOptions('http://localhost:8086', 'my-token'));
    }

    public function testInvalidOptionsType(): void
    {
        $this->expectException(InvalidArgumentException::class);

        /** @phpstan-ignore argument.type (invalid type is tested) */
        ClientOptions::from('http://localhost:8086');
    }
}
