<?php

namespace InfluxDB2;

/**
 * Class UdpWriter
 * @package InfluxDB2
 * @phpstan-import-type ClientOptionsArray from ClientOptions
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
    public ClientOptionsUdp $options;

    /**
     * Socket resource (PHP 7.4) or Socket object (PHP 8.0+), is_resource() cannot be used to check it
     * @var resource|null
     */
    protected $socket = null;

    /**
     * UdpWriter constructor.
     * @param ClientOptionsArray|ClientOptions $options client options, array is deprecated, use ClientOptions
     * @throws \Exception when UDP options are not set
     */
    public function __construct($options)
    {
        $udp = ClientOptions::from($options)->udp;
        if ($udp === null) {
            throw new \Exception('udpPort option does not specified');
        }
        $this->options = $udp;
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
            $this->options->host,
            $this->options->port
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
            $socket = socket_create($this->options->getSocketDomain(), SOCK_DGRAM, SOL_UDP);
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
