<?php

namespace InfluxDB2;

use Exception;
use InfluxDB2\Model\HealthCheck;

/**
 * @phpstan-import-type ClientOptionsArray from ClientOptions
 */
class HealthApi extends DefaultApi
{
    /**
     * HealthApi constructor.
     * @param ClientOptionsArray|ClientOptions $options client options, array is deprecated, use ClientOptions
     */
    public function __construct($options)
    {
        parent::__construct($options);
    }

    /**
     * Get the health of an instance.
     *
     * @return HealthCheck
     */
    public function health(): HealthCheck
    {
        try {
            $response = $this->get('', "/health", []);
            return ObjectSerializer::deserialize($response->getBody()->getContents(), '\InfluxDB2\Model\HealthCheck');
        } catch (Exception $e) {
            return new HealthCheck([
                "name" => "influxdb",
                "message" => $e->getMessage(),
                "status" => "fail",
            ]);
        }
    }
}
