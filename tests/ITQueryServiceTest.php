<?php

namespace InfluxDB2Test;

use InfluxDB2\ApiException;
use InfluxDB2\Model\AnalyzeQueryResponse;
use InfluxDB2\Model\ASTResponse;
use InfluxDB2\Model\Dialect;
use InfluxDB2\Model\FluxSuggestion;
use InfluxDB2\Model\FluxSuggestions;
use InfluxDB2\Model\LanguageRequest;
use InfluxDB2\Model\Package;
use InfluxDB2\Model\Query;
use InfluxDB2\Model\WritePrecision;
use InfluxDB2\Service\QueryService;

require_once('IntegrationBaseTestCase.php');

/**
 * @group integration
 */
class ITQueryServiceTest extends IntegrationBaseTestCase
{
    /** @var QueryService */
    private $queryService;

    public function setUp(): void
    {
        parent::setUp();
        /** @var QueryService $service */
        $service = $this->client->createService(QueryService::class);
        $this->queryService = $service;
    }

    public function testPostQueryRawCsv(): void
    {
        $bucket = $this->createTemporaryBucket();
        $this->client->createWriteApi()->writeRaw(
            "mem,host=a used=10i 1\nmem,host=b used=20i 2",
            WritePrecision::S,
            $bucket->getName()
        );

        $flux = self::fluxAll($bucket->getName(), 'mem')
            . ' |> group() |> sort(columns: ["host"]) |> keep(columns: ["host", "_value"])';
        $query = new Query(['query' => $flux, 'type' => Query::TYPE_FLUX]);

        // default dialect: header only, without annotations
        $csv = $this->queryService->postQuery(null, 'identity', 'application/json', $this->orgName(), null, $query);
        self::assertIsString($csv);
        self::assertSame(
            [',result,table,_value,host', ',_result,0,10,a', ',_result,0,20,b'],
            $this->lines($csv)
        );

        // query by organization ID
        $csvByOrgId = $this->queryService->postQuery(null, 'identity', 'application/json', null, $this->findMyOrg()->getId(), $query);
        self::assertSame($csv, $csvByOrgId);
    }

    public function testPostQueryDialect(): void
    {
        $query = new Query(['query' => $this->arrayFlux(), 'type' => Query::TYPE_FLUX]);
        $query->setDialect(new Dialect([
            'header' => true,
            'delimiter' => ';',
            'annotations' => [Dialect::ANNOTATIONS_DATATYPE, Dialect::ANNOTATIONS_GROUP, Dialect::ANNOTATIONS__DEFAULT],
            'comment_prefix' => '#'
        ]));

        $csv = $this->queryService->postQuery(null, 'identity', 'application/json', $this->orgName(), null, $query);
        self::assertIsString($csv);
        self::assertSame([
            '#datatype;string;long;long;string',
            '#group;false;false;false;false',
            '#default;_result;;;',
            ';result;table;a;b',
            ';;0;1;x',
            ';;0;2;y',
        ], $this->lines($csv));

        // without header
        $query->setDialect(new Dialect(['header' => false, 'annotations' => []]));
        $csv = $this->queryService->postQuery(null, 'identity', 'application/json', $this->orgName(), null, $query);
        self::assertIsString($csv);
        self::assertSame([',_result,0,1,x', ',_result,0,2,y'], $this->lines($csv));
    }

    public function testPostQueryGzip(): void
    {
        $query = new Query(['query' => $this->arrayFlux(), 'type' => Query::TYPE_FLUX]);

        $identity = $this->queryService->postQuery(null, 'identity', 'application/json', $this->orgName(), null, $query);
        $gzip = $this->queryService->postQuery(null, 'gzip', 'application/json', $this->orgName(), null, $query);
        self::assertIsString($gzip);
        if (substr($gzip, 0, 2) === "\x1f\x8b") {
            $gzip = gzdecode($gzip);
        }
        self::assertSame($identity, $gzip);
    }

    public function testPostQueryErrors(): void
    {
        $query = new Query(['query' => $this->arrayFlux(), 'type' => Query::TYPE_FLUX]);

        // missing organization
        try {
            $this->queryService->postQuery(null, 'identity', 'application/json', null, null, $query);
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(400, $e->getCode());
            self::assertStringContainsString('Please provide either orgID or org', $e->getMessage());
        }

        // not existing bucket
        $query = new Query(['query' => 'from(bucket: "IT-php-not-existing-' . uniqid() . '") |> range(start: -1h)']);
        try {
            $this->queryService->postQuery(null, 'identity', 'application/json', $this->orgName(), null, $query);
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(404, $e->getCode());
            self::assertStringContainsString('could not find bucket', $e->getMessage());
        }

        // syntax error
        $query = new Query(['query' => 'from(bucket: "x" |> range(start: -1h)']);
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(400);
        $this->queryService->postQuery(null, 'identity', 'application/json', $this->orgName(), null, $query);
    }

    public function testPostQueryAnalyze(): void
    {
        $valid = $this->queryService->postQueryAnalyze(
            null,
            'application/json',
            new Query(['query' => $this->arrayFlux(), 'type' => Query::TYPE_FLUX])
        );
        self::assertInstanceOf(AnalyzeQueryResponse::class, $valid);
        self::assertSame([], $valid->getErrors());

        $invalid = $this->queryService->postQueryAnalyze(
            null,
            'application/json',
            new Query(['query' => 'from(bucket: "b") |> range(start: -1h) |> filter(', 'type' => Query::TYPE_FLUX])
        );
        self::assertInstanceOf(AnalyzeQueryResponse::class, $invalid);
        $errors = $invalid->getErrors();
        self::assertCount(1, $errors);
        self::assertSame(1, $errors[0]->getLine());
        self::assertGreaterThan(1, $errors[0]->getColumn());
        self::assertSame('expected RPAREN, got EOF', $errors[0]->getMessage());

        $invalid = $this->queryService->postQueryAnalyze(
            null,
            'application/json',
            new Query(['query' => "x = 1\ny = 1 +", 'type' => Query::TYPE_FLUX])
        );
        self::assertInstanceOf(AnalyzeQueryResponse::class, $invalid);
        $errors = $invalid->getErrors();
        self::assertNotEmpty($errors);
        self::assertSame(2, $errors[0]->getLine());
        self::assertSame('missing right hand side of expression', $errors[0]->getMessage());
    }

    public function testPostQueryAst(): void
    {
        $response = $this->queryService->postQueryAst(
            null,
            'application/json',
            new LanguageRequest(['query' => "x = 1\ny = x + 2"])
        );
        self::assertInstanceOf(ASTResponse::class, $response);
        $package = $response->getAst();
        self::assertInstanceOf(Package::class, $package);
        self::assertSame('Package', $package->getType());
        self::assertSame('main', $package->getPackage());
        self::assertCount(1, $package->getFiles());
        self::assertSame('File', $package->getFiles()[0]->getType());
        self::assertCount(2, $package->getFiles()[0]->getBody());
    }

    public function testQuerySuggestions(): void
    {
        $suggestions = $this->queryService->getQuerySuggestions();
        self::assertInstanceOf(FluxSuggestions::class, $suggestions);
        $names = [];
        foreach ($suggestions->getFuncs() as $func) {
            $names[] = $func->getName();
        }
        self::assertGreaterThan(50, count($names));
        self::assertContains('from', $names);
        self::assertContains('range', $names);
        self::assertContains('filter', $names);

        $sum = $this->queryService->getQuerySuggestionsName('sum');
        self::assertInstanceOf(FluxSuggestion::class, $sum);
        self::assertSame('sum', $sum->getName());
        self::assertSame(['column' => 'string', 'tables' => 'stream'], $sum->getParams());

        $range = $this->queryService->getQuerySuggestionsName('range');
        self::assertInstanceOf(FluxSuggestion::class, $range);
        self::assertArrayHasKey('start', $range->getParams());
        self::assertArrayHasKey('stop', $range->getParams());

        // unknown function
        $this->expectException(ApiException::class);
        $this->queryService->getQuerySuggestionsName('itPhpNotExistingFunction');
    }

    private function arrayFlux(): string
    {
        return 'import "array"' . "\n" . 'array.from(rows: [{a: 1, b: "x"}, {a: 2, b: "y"}])';
    }

    /**
     * @return string[]
     */
    private function lines(string $csv): array
    {
        return array_values(array_filter(
            explode("\n", str_replace("\r", '', $csv)),
            function (string $line): bool {
                return $line !== '';
            }
        ));
    }
}
