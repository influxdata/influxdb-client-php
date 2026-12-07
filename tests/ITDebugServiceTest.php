<?php

namespace InfluxDB2Test;

use InfluxDB2\Service\DebugService;

require_once('IntegrationBaseTestCase.php');

/**
 * Tests only the cheap pprof endpoints (text profiles and short binary profiles).
 *
 * @group integration
 */
class ITDebugServiceTest extends IntegrationBaseTestCase
{
    /** @var DebugService */
    private $service;

    public function setUp(): void
    {
        parent::setUp();
        /** @var DebugService $service */
        $service = $this->client->createService(DebugService::class);
        $this->service = $service;
    }

    public function testCmdline(): void
    {
        $cmdline = $this->service->getDebugPprofCmdline();
        self::assertIsString($cmdline);
        // arguments are separated by NUL
        self::assertSame('influxd', explode("\0", $cmdline)[0]);
    }

    public function testGoroutine(): void
    {
        $content = self::readAndDelete($this->service->getDebugPprofGoroutine(null, 1));
        self::assertRegExp('/^goroutine profile: total \d+\n/', $content);
    }

    public function testHeap(): void
    {
        // the text form (debug=1) of the heap profile is huge, use the gzipped protobuf (after GC)
        $content = self::readAndDelete($this->service->getDebugPprofHeap(null, null, null, 1));
        self::assertSame("\x1f\x8b", substr($content, 0, 2));
        self::assertNotFalse(gzdecode($content));
    }

    public function testAllocs(): void
    {
        $content = self::readAndDelete($this->service->getDebugPprofAllocs());
        self::assertSame("\x1f\x8b", substr($content, 0, 2));
        self::assertNotFalse(gzdecode($content));
    }

    public function testBlock(): void
    {
        $content = self::readAndDelete($this->service->getDebugPprofBlock(null, 1));
        self::assertStringStartsWith("--- contention:\n", $content);
    }

    public function testMutex(): void
    {
        $content = self::readAndDelete($this->service->getDebugPprofMutex(null, 1));
        self::assertStringStartsWith("--- mutex:\n", $content);
    }

    public function testThreadCreate(): void
    {
        $content = self::readAndDelete($this->service->getDebugPprofThreadCreate(null, 1));
        self::assertRegExp('/^threadcreate profile: total \d+\n/', $content);
    }

    public function testBinaryProfile(): void
    {
        // without debug=1 the profile is a gzipped protobuf
        $content = self::readAndDelete($this->service->getDebugPprofGoroutine());
        self::assertSame("\x1f\x8b", substr($content, 0, 2));
    }

    public function testCpuProfile(): void
    {
        $content = self::readAndDelete($this->service->getDebugPprofProfile(null, '1'));
        self::assertSame("\x1f\x8b", substr($content, 0, 2));
    }

    public function testTrace(): void
    {
        $content = self::readAndDelete($this->service->getDebugPprofTrace(null, '1'));
        self::assertStringStartsWith('go 1.', $content);
    }

    public function testAllProfiles(): void
    {
        $content = self::readAndDelete($this->service->getDebugPprofAllProfiles());
        // tar archive of gzipped profiles
        self::assertSame('profiles/goroutine.pb.gz', rtrim(substr($content, 0, 100), "\0"));
        self::assertSame('ustar', substr($content, 257, 5));
        self::assertStringContainsString('profiles/heap.pb.gz', $content);
        self::assertStringContainsString('profiles/threadcreate.pb.gz', $content);
    }

    /**
     * @param \SplFileObject|string $file
     */
    public static function readAndDelete($file): string
    {
        self::assertInstanceOf(\SplFileObject::class, $file);
        $path = $file->getRealPath();
        self::assertIsString($path);
        $content = (string)file_get_contents($path);
        unlink($path);
        self::assertNotEmpty($content);
        return $content;
    }
}
