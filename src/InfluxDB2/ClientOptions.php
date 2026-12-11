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
 *     token?: string|null,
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
 *     verifySSL?: bool|string,
 *     timeout?: int|float|numeric-string,
 *     proxy?: string|array{http?: string, https?: string, no?: string[]},
 *     udpHost?: string|false,
 *     udpPort?: int|numeric-string|''|false,
 *     ipVersion?: int|numeric-string|''|false,
 *     tags?: array<string, string>,
 * }
 */
class ClientOptions implements ArrayAccess
{
    private const BOOLEAN_OPTIONS = ['allow_redirects', 'debug', 'verifySSL'];

    public string $url;
    public ?string $token = null;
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
    /** @var bool|string|null $verifySSL boolean or path to a CA bundle */
    public $verifySSL = null;
    public ?float $timeout = null;
    /** @var string|array{http?: string, https?: string, no?: string[]}|null $proxy */
    public $proxy = null;
    /** @var string|null $udpHost host for the UDP Writer, the host from url is used when not set */
    public ?string $udpHost = null;
    /** @var int|null $udpPort port for the UDP Writer (1-65535) */
    public ?int $udpPort = null;
    /** @var int|null $ipVersion IP version for the UDP Writer (4 or 6), detected from the host when not set */
    public ?int $ipVersion = null;
    /** @var array<string, string>|null $tags */
    public ?array $tags = null;

    public function __construct(
        string $url,
        ?string $token = null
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
        $url = $options['url'];
        $urlParts = parse_url($url);
        if ($urlParts === false || !isset($urlParts['scheme'], $urlParts['host'])) {
            throw new InvalidArgumentException('url must be a valid URL with scheme and host');
        }
        // null and empty values are treated as if the option was not provided (e.g. unset environment variable),
        // except for boolean options where false is a valid value
        $options = array_filter($options, static function ($value, $key): bool {
            return $value !== null &&
                $value !== '' &&
                ($value !== false || in_array($key, self::BOOLEAN_OPTIONS, true)) &&
                ($key !== 'udpPort' || ($value !== 0 && $value !== '0'));
        }, ARRAY_FILTER_USE_BOTH);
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
        if (array_key_exists('proxy', $options) && !is_string($options['proxy']) && !is_array($options['proxy'])) {
            throw new InvalidArgumentException('proxy must be a string or an array');
        }
        if (array_key_exists('tags', $options) && !is_array($options['tags'])) {
            throw new InvalidArgumentException('tags must be an array');
        }
        if (
            array_key_exists('allow_redirects', $options) &&
            !is_array($options['allow_redirects'])
        ) {
            $options['allow_redirects'] = self::toBool($options, 'allow_redirects');
        }

        $clientOptions = new self($url, self::toString($options, 'token'));
        $clientOptions->bucket = self::toString($options, 'bucket');
        $clientOptions->org = self::toString($options, 'org');
        $clientOptions->precision = $options['precision'] ?? null;
        $clientOptions->allowRedirects = $options['allow_redirects'] ?? null;
        $clientOptions->debug = self::toBool($options, 'debug');
        $clientOptions->logFile = self::toString($options, 'logFile');
        $clientOptions->httpClient = $options['httpClient'] ?? null;
        $clientOptions->verifySSL = self::toBool($options, 'verifySSL', true);
        $clientOptions->timeout = self::toFloat($options, 'timeout');
        $clientOptions->proxy = $options['proxy'] ?? null;
        $clientOptions->udpHost = self::toString($options, 'udpHost');
        // UDP values (port range, IP version) are validated by UdpWriter, invalid UDP options do not affect HTTP APIs
        $clientOptions->udpPort = self::toInt($options, 'udpPort');
        $clientOptions->ipVersion = self::toInt($options, 'ipVersion');
        $clientOptions->tags = $options['tags'] ?? null;
        return $clientOptions;
    }

    /**
     * Converts the option to a string, scalar values (e.g. numeric bucket name) are accepted.
     *
     * @param array<string, mixed> $options
     * @throws InvalidArgumentException when the option is not a scalar value
     */
    private static function toString(array $options, string $key): ?string
    {
        if (!array_key_exists($key, $options)) {
            return null;
        }
        $value = $options[$key];
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        throw new InvalidArgumentException("{$key} must be a string");
    }

    /**
     * Converts the option to a boolean, values like 0, 1, '0', '1', 'true', 'false' (e.g. from environment variables)
     * are accepted.
     *
     * @param array<string, mixed> $options
     * @param bool $allowString whether a string that is not a boolean value is accepted as is (e.g. path to CA bundle)
     * @return ($allowString is true ? bool|string|null : bool|null)
     * @throws InvalidArgumentException when the value cannot be converted
     */
    private static function toBool(array $options, string $key, bool $allowString = false)
    {
        if (!array_key_exists($key, $options)) {
            return null;
        }
        $value = $options[$key];
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_string($value)) {
            $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if (is_bool($bool)) {
                return $bool;
            }
            if ($allowString && is_string($value)) {
                return $value;
            }
        }
        throw new InvalidArgumentException(
            $allowString ? "{$key} must be a boolean or a path to a CA bundle" : "{$key} must be a boolean"
        );
    }

    /**
     * Converts the option to a non-negative float, numeric strings (e.g. from environment variables) are accepted.
     *
     * @param array<string, mixed> $options
     * @throws InvalidArgumentException when the option is not a non-negative number
     */
    private static function toFloat(array $options, string $key): ?float
    {
        if (!array_key_exists($key, $options)) {
            return null;
        }
        $value = $options[$key];
        if (!is_numeric($value) || $value < 0) {
            throw new InvalidArgumentException("{$key} must be a non-negative number");
        }
        return (float) $value;
    }

    /**
     * Converts the option to an integer, numeric strings (e.g. from environment variables) are accepted.
     *
     * @param array<string, mixed> $options
     * @throws InvalidArgumentException when the option is not an integer
     */
    private static function toInt(array $options, string $key): ?int
    {
        if (!array_key_exists($key, $options)) {
            return null;
        }
        $value = is_int($options[$key]) ? $options[$key] : filter_var($options[$key], FILTER_VALIDATE_INT);
        if (!is_int($value)) {
            throw new InvalidArgumentException("{$key} must be an integer");
        }
        return $value;
    }

    /**
     * Returns the host for the UDP Writer: udpHost option or the host from url.
     *
     * @return string|null host, IPv6 address is without square brackets
     */
    public function getUdpHost(): ?string
    {
        if ($this->udpHost !== null && $this->udpHost !== '') {
            return $this->udpHost;
        }
        $host = parse_url($this->url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }
        // IPv6 address in URL is enclosed in square brackets
        return trim($host, '[]');
    }

    /**
     * Returns the options as an array with the keys accepted by {@see ClientOptions::fromArray()},
     * options that are not set are null.
     *
     * @return array{
     *     url: string,
     *     token: string|null,
     *     bucket: string|null,
     *     org: string|null,
     *     precision: WritePrecision::S|WritePrecision::MS|WritePrecision::US|WritePrecision::NS|null,
     *     allow_redirects: array{
     *         'preserve_header'?: bool|string[],
     *         'use_default_for_multiple'?: bool,
     *         'strict'?: bool,
     *         'stream_factory'?: StreamFactoryInterface,
     *     }|bool|null,
     *     debug: bool|null,
     *     logFile: string|null,
     *     httpClient: ClientInterface|null,
     *     verifySSL: bool|string|null,
     *     timeout: float|null,
     *     proxy: string|array{http?: string, https?: string, no?: string[]}|null,
     *     udpHost: string|null,
     *     udpPort: int|null,
     *     ipVersion: int|null,
     *     tags: array<string, string>|null,
     * }
     */
    public function toArray(): array
    {
        return [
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
            'udpHost' => $this->udpHost,
            'udpPort' => $this->udpPort,
            'ipVersion' => $this->ipVersion,
            'tags' => $this->tags,
        ];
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
     * Returns the options that are set as an array with the keys accepted by {@see ClientOptions::fromArray()}.
     *
     * @return array<string, mixed>
     */
    public function toNonNullArray(): array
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
        $this->udpHost = $new->udpHost;
        $this->udpPort = $new->udpPort;
        $this->ipVersion = $new->ipVersion;
        $this->tags = $new->tags;
    }
}
