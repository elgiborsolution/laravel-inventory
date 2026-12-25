<?php

use ESolution\Inventory\Models\Item;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * Starts one PHP process per operation (tests/Support/stock-operation-worker.php), each with its own
 * DB connection, and releases them together once all are ready while $lock holds the contended row lock
 * (default: item 1, the posting lock anchor).
 *
 * @param list<array{string, string|int}> $operations
 * @param array<string, string> $env
 * @param (callable(): mixed)|null $lock
 */
function concurrentStockOperations(array $operations, array $env = [], ?callable $lock = null): array
{
    DB::beginTransaction();
    $lock === null ? Item::query()->lockForUpdate()->findOrFail(1) : $lock();
    $workers = [];
    $readyFiles = [];
    try {
        foreach ($operations as [$operation, $argument]) {
            $readyFile = tempnam(sys_get_temp_dir(), 'inventory-ready-');
            unlink($readyFile);
            $readyFiles[] = $readyFile;
            $worker = new Process(
                [PHP_BINARY, __DIR__ . '/stock-operation-worker.php', $operation, (string) $argument],
                env: ['INVENTORY_WORKER_READY' => $readyFile] + $env,
            );
            $worker->setTimeout(30);
            $worker->start();
            $workers[] = $worker;
        }
        // Both independent processes must be ready while the stock lock is held.
        $deadline = microtime(true) + 20;
        foreach ($workers as $index => $worker) {
            while (! is_file($readyFiles[$index])) {
                if (! $worker->isRunning() || microtime(true) > $deadline) {
                    throw new RuntimeException('Stock worker did not become ready: ' . $worker->getErrorOutput() . $worker->getOutput());
                }
                usleep(10000);
                clearstatcache();
            }
        }
    } finally {
        DB::commit();
        foreach ($readyFiles as $readyFile) {
            if (is_file($readyFile)) {
                unlink($readyFile);
            }
        }
    }
    $results = [];
    foreach ($workers as $worker) {
        $worker->wait();
        if (! $worker->isSuccessful()) {
            throw new RuntimeException($worker->getErrorOutput() . $worker->getOutput());
        }
        $results[] = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    return $results;
}
