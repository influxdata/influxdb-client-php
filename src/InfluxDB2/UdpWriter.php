<?php

namespace InfluxDB2;

/**
 * Class UdpWriter
 * @package InfluxDB2
 *
 * UDP Writer Requirements:
 * 1. Installed ext-sockets
 * 2. Since Influxdb 2.0+ does not support UDP protocol natively you need to install and configure Telegraf plugin:
 *    https://docs.influxdata.com/telegraf/v1.16/plugins/#socket_listener
 * 3. Extra config option passed to client: udpPort. Optionally you can specify udpHost, otherwise udpHost will parsed from url option
 *
 * Example:
 * $client = new InfluxDB2\Client(["url" => "http://localhost:8086", "token" => "my-token",
 *       "bucket" => "my-bucket",
 *       "org" => "my-org",
 *       "precision" => InfluxDB2\Model\WritePrecision::NS,
 *       "udpPort" => 8094,
 *   ]);
 *   $writer = $client->createUdpWriter();
 *   // Write parameter matches WriterApi, so you can write strings, Point objects, arrays
 *   $writer->write('h2o,location=west value=33i 15');
 *
 * @phpstan-import-type ClientOptionsArray from ClientOptions
 */
class UdpWriter implements Writer
{
    public ClientOptions $options;
    private string $host;
    /** @var int<1, 65535> $port */
    private int $port;
    private int $socketDomain;

    /**
     * Socket resource (PHP 7.4) or Socket object (PHP 8.0+), is_resource() cannot be used to check it
     * @var resource|null
     */
    protected $socket = null;

    /**
     * UdpWriter constructor.
     * @param ClientOptionsArray|ClientOptions $options client options, array is deprecated, use ClientOptions
     * @throws \Exception when UDP options are not set
     * @throws \InvalidArgumentException when UDP options are invalid
     */
    public function __construct($options)
    {
        $this->options = clone ClientOptions::from($options);
        if ($this->options->udpPort === null) {
            throw new \Exception('udpPort option is not specified');
        }
        $port = $this->options->udpPort;
        if ($port < 1 || $port > 65535) {
            throw new \InvalidArgumentException('udpPort must be an integer between 1 and 65535');
        }
        $host = $this->options->getUdpHost();
        if ($host === null) {
            throw new \InvalidArgumentException('UDP host cannot be determined, specify udpHost option');
        }
        $ipVersion = $this->options->ipVersion;
        if ($ipVersion === null) {
            // IPv6 is used for IPv6 address (e.g. from url http://[::1]:8086), IPv4 otherwise
            $ipVersion = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? 6 : 4;
        }
        if ($ipVersion !== 4 && $ipVersion !== 6) {
            throw new \InvalidArgumentException('ipVersion must be 4 or 6');
        }
        $this->host = $host;
        $this->port = $port;
        $this->socketDomain = $ipVersion === 6 ? AF_INET6 : AF_INET;
    }

    /**
     * @inheritDoc
     */
    public function write($data): void
    {
        $payload = WritePayloadSerializer::generatePayload($data);
        if (empty($payload)) {
            return;
        }
        if ($payload instanceof BatchItem) {
            throw new \InvalidArgumentException("Batch mode not allowed for writing by UDP");
        }
        $bytesSent = $this->writeSocket($payload);
        if ($bytesSent === false) {
            throw new \Exception('Unable to write data');
        }
    }

    /**
     * @param string $payload
     * @return false|int
     * @throws \Exception
     */
    protected function writeSocket(string $payload)
    {
        return socket_sendto(
            $this->getSocket(),
            $payload,
            strlen($payload),
            0,
            $this->host,
            $this->port
        );
    }

    /**
     * Create (if not exists) socket to write UDP datagrams
     * @return resource Socket resource (PHP 7.4) or Socket object (PHP 8.0+)
     * @throws \Exception
     */
    protected function getSocket()
    {
        if ($this->socket === null) {
            $socket = socket_create($this->socketDomain, SOCK_DGRAM, SOL_UDP);
            if ($socket === false) {
                throw new \Exception('Unable to create socket: ' . socket_strerror(socket_last_error()));
            }
            $this->socket = $socket;
        }
        return $this->socket;
    }

    /**
     * Closes connection
     */
    public function close(): void
    {
        if ($this->socket !== null) {
            socket_close($this->socket);
        }

        $this->socket = null;
    }
}
