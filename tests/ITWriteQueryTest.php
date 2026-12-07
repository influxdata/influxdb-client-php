<?php

namespace InfluxDB2Test;

use DateTime;
use DateTimeZone;
use InfluxDB2\ApiException;
use InfluxDB2\Client;
use InfluxDB2\FluxRecord;
use InfluxDB2\Model\Bucket;
use InfluxDB2\Model\DeletePredicateRequest;
use InfluxDB2\Model\Query;
use InfluxDB2\Model\WritePrecision;
use InfluxDB2\Point;
use InfluxDB2\Service\DeleteService;
use InfluxDB2\WriteType;

require_once('IntegrationBaseTestCase.php');

/**
 * End-to-end tests: data are written into a real InfluxDB and read back by Flux queries.
 * Every test works with its own temporary bucket.
 *
 * @group integration
 */
class ITWriteQueryTest extends IntegrationBaseTestCase
{
    /** @var Bucket */
    private $bucket;

    public function setUp(): void
    {
        parent::setUp();
        $this->bucket = $this->createTemporaryBucket();
    }

    public function testWritePointFieldTypesRoundTrip(): void
    {
        $point = Point::measurement('types')
            ->addTag('host', 'server01')
            ->addField('int', 42)
            ->addField('float', 3.25)
            ->addField('bool', true)
            ->addField('string', 'hello world')
            ->time(1600000000, WritePrecision::S);

        $this->client->createWriteApi()->write($point, WritePrecision::S, $this->bucket->getName());

        $values = $this->queryFieldValues('types');

        self::assertSame(['bool', 'float', 'int', 'string'], array_keys($values));
        self::assertSame(42, $values['int']);
        self::assertSame(3.25, $values['float']);
        self::assertTrue($values['bool']);
        self::assertSame('hello world', $values['string']);

        $record = $this->queryRecords(self::fluxAll($this->bucket->getName(), 'types'))[0];
        self::assertSame('types', $record->getMeasurement());
        self::assertSame('server01', $record['host']);
        self::assertSame('2020-09-13T12:26:40Z', $record->getTime());
    }

    /**
     * @return array<string, array{WritePrecision::S|WritePrecision::MS|WritePrecision::US|WritePrecision::NS, int, string}>
     */
    public function precisionProvider(): array
    {
        return [
            's' => [WritePrecision::S, 1600000000, '2020-09-13T12:26:40Z'],
            'ms' => [WritePrecision::MS, 1600000000123, '2020-09-13T12:26:40.123Z'],
            'us' => [WritePrecision::US, 1600000000123456, '2020-09-13T12:26:40.123456Z'],
            'ns' => [WritePrecision::NS, 1600000000123456789, '2020-09-13T12:26:40.123456789Z'],
        ];
    }

    /**
     * @dataProvider precisionProvider
     * @param WritePrecision::S|WritePrecision::MS|WritePrecision::US|WritePrecision::NS $precision
     */
    public function testWritePrecision(string $precision, int $timestamp, string $expectedTime): void
    {
        $writeApi = $this->client->createWriteApi();
        $writeApi->write(
            Point::measurement('precision')->addField('value', 1)->time($timestamp),
            $precision,
            $this->bucket->getName()
        );

        $records = $this->queryRecords(self::fluxAll($this->bucket->getName(), 'precision'));

        self::assertCount(1, $records);
        self::assertSame($expectedTime, $records[0]->getTime());
    }

    public function testWritePointWithDateTime(): void
    {
        $time = new DateTime('2021-01-02T03:04:05Z', new DateTimeZone('UTC'));
        $point = Point::measurement('datetime')
            ->addField('value', 1)
            ->time($time, WritePrecision::S);

        $this->client->createWriteApi()->write($point, WritePrecision::S, $this->bucket->getName());

        $records = $this->queryRecords(self::fluxAll($this->bucket->getName(), 'datetime'));
        self::assertCount(1, $records);
        self::assertSame('2021-01-02T03:04:05Z', $records[0]->getTime());
    }

    public function testWriteRawMultipleLines(): void
    {
        $lines = implode("\n", [
            'mem,host=a used=10i 1',
            'mem,host=b used=20i 2',
            'mem,host=c used=30i 3',
        ]);

        $this->client->createWriteApi()->writeRaw($lines, WritePrecision::S, $this->bucket->getName());

        $records = $this->queryRecords(self::fluxAll($this->bucket->getName(), 'mem') . ' |> group()');

        self::assertCount(3, $records);
        $byHost = [];
        foreach ($records as $record) {
            $byHost[$record['host']] = $record->getValue();
        }
        ksort($byHost);
        self::assertSame(['a' => 10, 'b' => 20, 'c' => 30], $byHost);
    }

    public function testWriteArrayStructures(): void
    {
        $data = [
            ['name' => 'cpu', 'tags' => ['core' => '0'], 'fields' => ['usage' => 0.5], 'time' => 10],
            ['name' => 'cpu', 'tags' => ['core' => '1'], 'fields' => ['usage' => 0.75], 'time' => 10],
        ];

        $this->client->createWriteApi()->write($data, WritePrecision::S, $this->bucket->getName());

        $tables = $this->client->createQueryApi()->query(self::fluxAll($this->bucket->getName(), 'cpu'));

        // grouped by tag "core" => two tables
        self::assertCount(2, $tables);
        $values = [];
        foreach ($tables as $table) {
            self::assertCount(1, $table->records);
            $values[$table->records[0]['core']] = $table->records[0]->getValue();
        }
        ksort($values);
        self::assertSame(['0' => 0.5, '1' => 0.75], $values);
    }

    public function testWriteEscapedCharacters(): void
    {
        $measurement = 'my measurement,with=special';
        $point = Point::measurement($measurement)
            ->addTag('tag key', 'tag value,with=special')
            ->addField('field key', "quote \" and backslash \\ text")
            ->time(1, WritePrecision::S);

        $this->client->createWriteApi()->write($point, WritePrecision::S, $this->bucket->getName());

        $records = $this->queryRecords(self::fluxAll($this->bucket->getName(), $measurement));

        self::assertCount(1, $records);
        self::assertSame($measurement, $records[0]->getMeasurement());
        self::assertSame('tag value,with=special', $records[0]['tag key']);
        self::assertSame('field key', $records[0]->getField());
        self::assertSame("quote \" and backslash \\ text", $records[0]->getValue());
    }

    public function testWriteWithDefaultTags(): void
    {
        putenv('IT_PHP_DATA_CENTER=eu-west');
        try {
            $writeApi = $this->client->createWriteApi(null, [
                'id' => '132-987-655',
                'data_center' => '${env.IT_PHP_DATA_CENTER}',
            ]);
            $writeApi->write(
                Point::measurement('default_tags')->addField('value', 1)->time(1, WritePrecision::S),
                WritePrecision::S,
                $this->bucket->getName()
            );
        } finally {
            putenv('IT_PHP_DATA_CENTER');
        }

        $records = $this->queryRecords(self::fluxAll($this->bucket->getName(), 'default_tags'));

        self::assertCount(1, $records);
        self::assertSame('132-987-655', $records[0]['id']);
        self::assertSame('eu-west', $records[0]['data_center']);
    }

    public function testBatchingWriteFlushesOnClose(): void
    {
        $writeApi = $this->client->createWriteApi(['writeType' => WriteType::BATCHING, 'batchSize' => 3]);

        for ($i = 1; $i <= 7; $i++) {
            $writeApi->write(
                Point::measurement('batch')->addField('value', $i)->time($i, WritePrecision::S),
                WritePrecision::S,
                $this->bucket->getName()
            );
        }

        // two full batches (6 points) were already sent
        $records = $this->queryRecords(self::fluxAll($this->bucket->getName(), 'batch'));
        self::assertCount(6, $records);

        // the rest is sent on close
        $writeApi->close();

        $records = $this->queryRecords(self::fluxAll($this->bucket->getName(), 'batch'));
        $values = array_map(function (FluxRecord $record) {
            return $record->getValue();
        }, $records);
        self::assertSame([1, 2, 3, 4, 5, 6, 7], $values);
    }

    public function testQueryRaw(): void
    {
        $this->client->createWriteApi()->writeRaw('raw,location=prague level=2i 1', WritePrecision::S, $this->bucket->getName());

        $csv = $this->client->createQueryApi()->queryRaw(self::fluxAll($this->bucket->getName(), 'raw'));

        self::assertStringContainsString('#datatype,string,long,dateTime:RFC3339,dateTime:RFC3339,dateTime:RFC3339,long,string,string,string', $csv);
        self::assertStringContainsString(',result,table,_start,_stop,_time,_value,_field,_measurement,location', $csv);
        self::assertStringContainsString(',1970-01-01T00:00:01Z,2,level,raw,prague', $csv);
    }

    public function testQueryStream(): void
    {
        $lines = [];
        for ($i = 0; $i < 100; $i++) {
            $lines[] = "stream value={$i}i " . ($i + 1);
        }
        $this->client->createWriteApi()->writeRaw(implode("\n", $lines), WritePrecision::S, $this->bucket->getName());

        $parser = $this->client->createQueryApi()->queryStream(self::fluxAll($this->bucket->getName(), 'stream'));

        $values = [];
        foreach ($parser->each() as $record) {
            self::assertInstanceOf(FluxRecord::class, $record);
            $values[] = $record->getValue();
        }
        self::assertSame(range(0, 99), $values);
        self::assertTrue($parser->closed);
    }

    public function testQueryEmptyResult(): void
    {
        $tables = $this->client->createQueryApi()->query(self::fluxAll($this->bucket->getName(), 'nothing'));

        self::assertSame([], $tables);
    }

    public function testQueryInvalidFlux(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(400);

        $this->client->createQueryApi()->query('from(bucket: "' . $this->bucket->getName() . '") |> range(start: ');
    }

    public function testQueryNotExistingBucket(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);

        $this->client->createQueryApi()->query('from(bucket: "IT-php-not-existing") |> range(start: 0)');
    }

    public function testWriteNotExistingBucket(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);

        $this->client->createWriteApi()->writeRaw('m value=1i 1', WritePrecision::S, 'IT-php-not-existing');
    }

    public function testWriteInvalidLineProtocol(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(400);

        $this->client->createWriteApi()->writeRaw('invalid line protocol', WritePrecision::S, $this->bucket->getName());
    }

    public function testInvalidToken(): void
    {
        $client = new Client(array_merge($this->options, ['token' => 'invalid-token']));

        try {
            $client->createWriteApi()->writeRaw('m value=1i 1', WritePrecision::S, $this->bucket->getName());
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(401, $e->getCode());
        }

        try {
            $client->createQueryApi()->query(self::fluxAll($this->bucket->getName(), 'm'));
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(401, $e->getCode());
        } finally {
            $client->close();
        }
    }

    public function testDeleteData(): void
    {
        $this->client->createWriteApi()->writeRaw(
            implode("\n", [
                'del,location=prague value=1i 10',
                'del,location=prague value=2i 20',
                'del,location=brno value=3i 10',
            ]),
            WritePrecision::S,
            $this->bucket->getName()
        );

        $request = new DeletePredicateRequest();
        $request->setStart(new DateTime('@0'))
            ->setStop(new DateTime('@15'))
            ->setPredicate('_measurement="del" AND location="prague"');

        /** @var DeleteService $deleteService */
        $deleteService = $this->client->createService(DeleteService::class);
        $deleteService->postDelete($request, null, $this->orgName(), $this->bucket->getName());

        $records = $this->queryRecords(self::fluxAll($this->bucket->getName(), 'del') . ' |> group()');
        $remaining = array_map(function (FluxRecord $record) {
            return $record['location'] . '=' . $record->getValue();
        }, $records);
        sort($remaining);

        self::assertSame(['brno=3', 'prague=2'], $remaining);
    }

    /**
     * @param string|Query $query
     * @return FluxRecord[]
     */
    private function queryRecords($query): array
    {
        $records = [];
        foreach ($this->client->createQueryApi()->query($query) as $table) {
            foreach ($table->records as $record) {
                $records[] = $record;
            }
        }
        return $records;
    }

    /**
     * @return array<string, mixed> values of the measurement indexed by field name
     */
    private function queryFieldValues(string $measurement): array
    {
        $values = [];
        foreach ($this->queryRecords(self::fluxAll($this->bucket->getName(), $measurement)) as $record) {
            $values[$record->getField()] = $record->getValue();
        }
        ksort($values);
        return $values;
    }
}
