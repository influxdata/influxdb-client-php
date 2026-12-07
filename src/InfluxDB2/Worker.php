<?php

namespace InfluxDB2;

use Exception;
use SplQueue;

class Worker
{
    private WriteApi $client;
    /** @var SplQueue<BatchItem> */
    private SplQueue $queue;
    private WriteOptions $writeOptions;

    public function __construct(WriteApi $client)
    {
        $this->client = $client;
        $this->writeOptions = $client->writeOptions;

        $this->queue = new SplQueue();
    }

    public function push(BatchItem $payload): void
    {
        $this->queue->enqueue($payload);

        if ($this->queue->count() >= $this->writeOptions->batchSize) {
            $this->checkBackgroundQueue(true);
        }
    }

    public function flush(): void
    {
        while ($this->queue->count() !== 0) {
            $this->checkBackgroundQueue(false);
        }
    }

    private function checkBackgroundQueue(bool $size): void
    {
        // destinations of the batches and their line protocol records
        $keys = [];
        $lines = [];
        $points = 0;

        if ($size && $this->queue->count() < $this->writeOptions->batchSize) {
            return;
        }

        while (($points < $this->writeOptions->batchSize) && $this->queue->count() !== 0) {
            try {
                $item = $this->queue->dequeue();

                $index = $this->existsKey($item->key, $keys);
                if ($index === null) {
                    $keys[] = $item->key;
                    $lines[] = [$item->data];
                } else {
                    $lines[$index][] = $item->data;
                }
                $points += 1;
            } catch (Exception $e) {
                return;
            }
        }

        foreach ($keys as $index => $key) {
            $this->client->writeRaw(implode("\n", $lines[$index]), $key->precision, $key->bucket, $key->org);
        }
    }

    /**
     * @param BatchItemKey[] $keys
     */
    private function existsKey(BatchItemKey $key, array $keys): ?int
    {
        foreach ($keys as $index => $itemKey) {
            if ($key->precision === $itemKey->precision &&
                $key->bucket === $itemKey->bucket &&
                $key->org === $itemKey->org) {
                return $index;
            }
        }

        return null;
    }
}
