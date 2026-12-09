<?php

declare(strict_types=1);

namespace InfluxDB2;

use InfluxDB2\Model\WritePrecision;
use ArrayAccess;
use InvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Client options.
 *
 * For backward compatibility, the options can be also accessed as an array
 * with the same keys as accepted by {@see ClientOptions::fromArray()},
 * e.g. `$client->options['bucket']`. This is deprecated, use properties instead.
 *
 * @implements ArrayAccess<string, mixed>
 * @phpstan-type ClientOptionsArray array{
 *     url: string,
 *     token: string,
 *     bucket?: string,
 *     org?: string,
 *     precision?: WritePrecision::S|WritePrecision::MS|WritePrecision::US|WritePrecision::NS,
 *     allow_redirects?: array{
 *         'preserve_header'?: bool|string[],
 *         'use_default_for_multiple'?: bool,
 *         'strict'?: bool,
 *         'stream_factory'?: StreamFactoryInterface,
 *     }|bool,
 *     debug?: bool,
 *     logFile?: string,
 *     httpClient?: ClientInterface,
 *     verifySSL?: bool,
 *     timeout?: int,
 *     proxy?: string,
 *     udpHost?: string,
 *     udpPort?: int<1, 65535>,
 *     ipVersion?: 4|6,
 *     tags?: array<string, string>,
 * }
 */
class ClientOptions implements ArrayAccess
{
    public string $url;
    public string $token;
    public ?string $bucket = null;
    public ?string $org = null;
    /** @var WritePrecision::S|WritePrecision::MS|WritePrecision::US|WritePrecision::NS|null $precision */
    public ?string $precision = null;
    /** @var array{
     *     'preserve_header'?: bool|string[],
     *     'use_default_for_multiple'?: bool,
     *     'strict'?: bool,
     *     'stream_factory'?:StreamFactoryInterface,
     * }|bool|null $allowRedirects */
    public $allowRedirects = null;
    public ?bool $debug = null;
    public ?string $logFile = null;
    public ?ClientInterface $httpClient = null;
    public ?bool $verifySSL = null;
    public ?int $timeout = null;
    public ?string $proxy = null;
    public ?ClientOptionsUdp $udp = null;
    /** @var array<string, string>|null $tags */
    public ?array $tags = null;

    public function __construct(
        string $url,
        string $token
    ) {
        $this->url = $url;
        $this->token = $token;
    }

    /**
     * Creates options from the given array or returns the given options as is.
     *
     * @param ClientOptionsArray|ClientOptions $options
     * @throws InvalidArgumentException when options are neither an array nor ClientOptions
     */
    public static function from($options): self
    {
        if ($options instanceof self) {
            return $options;
        }
        if (!is_array($options)) {
            throw new InvalidArgumentException('Options must be an array or ClientOptions');
        }
        return self::fromArray($options);
    }

    /**
     * @param ClientOptionsArray $options
     */
    public static function fromArray(array $options): self
    {
        if (
            !array_key_exists('url', $options) ||
            !is_string($options['url'])
        ) {
            throw new InvalidArgumentException('url is required and must be a string');
        }
        // FILTER_VALIDATE_URL is not used, because it rejects valid host names with underscores (e.g. Docker Compose services)
        $urlParts = parse_url($options['url']);
        if ($urlParts === false || !isset($urlParts['scheme'], $urlParts['host'])) {
            throw new InvalidArgumentException('url must be a valid URL with scheme and host');
        }
        if (
            !array_key_exists('token', $options) ||
            !is_string($options['token'])
        ) {
            throw new InvalidArgumentException('token is required and must be a string');
        }
        if (
            array_key_exists('precision', $options) &&
            !in_array($options['precision'], WritePrecision::getAllowableEnumValues(), true)
        ) {
            throw new InvalidArgumentException('precision must be a valid WritePrecision value');
        }
        if (
            array_key_exists('httpClient', $options) &&
            !($options['httpClient'] instanceof ClientInterface)
        ) {
            throw new InvalidArgumentException('httpClient must be an instance of Psr\Http\Client\ClientInterface');
        }
        if (
            array_key_exists('ipVersion', $options) &&
            !in_array($options['ipVersion'], [4, 6], true)
        ) {
            throw new InvalidArgumentException('ipVersion must be 4, 6');
        }
        $clientOptions = new self(
            $options['url'],
            $options['token'],
        );
        $clientOptions->bucket = $options['bucket'] ?? null;
        $clientOptions->org = $options['org'] ?? null;
        $clientOptions->precision = $options['precision'] ?? null;
        $clientOptions->allowRedirects = $options['allow_redirects'] ?? null;
        $clientOptions->debug = $options['debug'] ?? null;
        $clientOptions->logFile = $options['logFile'] ?? null;
        $clientOptions->httpClient = $options['httpClient'] ?? null;
        $clientOptions->verifySSL = $options['verifySSL'] ?? null;
        $clientOptions->timeout = $options['timeout'] ?? null;
        $clientOptions->proxy = $options['proxy'] ?? null;
        if (array_key_exists('udpPort', $options)) {
            $clientOptions->udp = ClientOptionsUdp::fromArray($options);
        } else {
            $clientOptions->udp = null;
        }
        $clientOptions->tags = $options['tags'] ?? null;
        return $clientOptions;
    }

    /**
     * @return array{
     *     url: string,
     *     token: string,
     *     bucket?: string,
     *     org?: string,
     *     precision?: WritePrecision::S|WritePrecision::MS|WritePrecision::US|WritePrecision::NS,
     *     allow_redirects?: array{
     *         'preserve_header'?: bool|string[],
     *         'use_default_for_multiple'?: bool,
     *         'strict'?: bool,
     *         'stream_factory'?: StreamFactoryInterface,
     *     }|bool|null,
     *     debug?: bool,
     *     logFile?: string,
     *     httpClient?: ClientInterface,
     *     verifySSL?: bool,
     *     timeout?: int,
     *     proxy?: string,
     *     udpHost?: string,
     *     udpPort?: int<1, 65535>,
     *     ipVersion?: 4|6,
     *     tags?: array<string, string>,
     * }
     */
    public function toArray(): array
    {
        return array_merge(
            [
                'url' => $this->url,
                'token' => $this->token,
                'bucket' => $this->bucket,
                'org' => $this->org,
                'precision' => $this->precision,
                'allow_redirects' => $this->allowRedirects,
                'debug' => $this->debug,
                'logFile' => $this->logFile,
                'httpClient' => $this->httpClient,
                'verifySSL' => $this->verifySSL,
                'timeout' => $this->timeout,
                'proxy' => $this->proxy,
                'tags' => $this->tags,
            ],
            ($this->udp instanceof ClientOptionsUdp) ? $this->udp->toArray() : [],
        );
    }

    /**
     * @param mixed $offset
     * @deprecated Use properties instead of array access
     */
    public function offsetExists($offset): bool
    {
        return isset($this->toArray()[$offset]);
    }

    /**
     * @param mixed $offset
     * @return mixed
     * @deprecated Use properties instead of array access
     */
    #[\ReturnTypeWillChange]
    public function offsetGet($offset)
    {
        return $this->toArray()[$offset] ?? null;
    }

    /**
     * @param mixed $offset
     * @param mixed $value
     * @deprecated Use properties instead of array access
     */
    public function offsetSet($offset, $value): void
    {
        if (!is_string($offset)) {
            throw new InvalidArgumentException('Option name must be a string');
        }
        $options = $this->toNonNullArray();
        $options[$offset] = $value;
        $this->replaceWith($options);
    }

    /**
     * @param mixed $offset
     * @deprecated Use properties instead of array access
     */
    public function offsetUnset($offset): void
    {
        $options = $this->toNonNullArray();
        unset($options[$offset]);
        $this->replaceWith($options);
    }

    /**
     * @return array<string, mixed>
     */
    private function toNonNullArray(): array
    {
        return array_filter($this->toArray(), static function ($value): bool {
            return $value !== null;
        });
    }

    /**
     * Validates options and replaces the current values with them.
     *
     * @param array<string, mixed> $options
     */
    private function replaceWith(array $options): void
    {
        /** @phpstan-ignore argument.type (options are validated by fromArray) */
        $new = self::fromArray($options);
        $this->url = $new->url;
        $this->token = $new->token;
        $this->bucket = $new->bucket;
        $this->org = $new->org;
        $this->precision = $new->precision;
        $this->allowRedirects = $new->allowRedirects;
        $this->debug = $new->debug;
        $this->logFile = $new->logFile;
        $this->httpClient = $new->httpClient;
        $this->verifySSL = $new->verifySSL;
        $this->timeout = $new->timeout;
        $this->proxy = $new->proxy;
        $this->udp = $new->udp;
        $this->tags = $new->tags;
    }
}
