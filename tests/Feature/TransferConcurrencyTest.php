<?php

use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\DTO\TransferData;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Models\Item;
use ESolution\Inventory\Services\InventoryManager;
use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__) . '/Support/concurrency.php';

beforeEach(function (): void {
    if (! getenv('INVENTORY_TEST_DATABASE')) {
        $this->markTestSkipped('Requires isolated MySQL/MariaDB via INVENTORY_TEST_DATABASE.');
    }
    $this->installInventorySchema();
    DB::table('inv_organizations')->insert(['id' => 2, 'type' => 'warehouse', 'code' => 'BRANCH', 'name' => 'Branch']);
    $this->postReceipt(5, 10);
});

it('serializes competing transfers without overselling', function (): void {
    $results = concurrentStockOperations([['transfer', 'RACE-A'], ['transfer', 'RACE-B']]);
    expect(count(array_filter($results, fn($result) => isset($result['id']))))->toBe(1)
        ->and(count(array_filter($results, fn($result) => isset($result['rejected']))))->toBe(1)
        ->and(app(InventoryManager::class)->availability(1, 1)->onHandQty)->toBe('2.000000')
        ->and(app(InventoryManager::class)->availability(1, 2)->onHandQty)->toBe('3.000000');
});

it('returns one transfer for simultaneous identical requests', function (): void {
    $results = concurrentStockOperations([['transfer', 'RACE-SAME'], ['transfer', 'RACE-SAME']]);
    expect($results[0]['id'])->toBe($results[1]['id'])
        ->and(Document::where('document_type', 'warehouse_transfer')->count())->toBe(1);
});

it('returns one reversal for simultaneous cancellation requests', function (): void {
    $transfer = app(InventoryManager::class)->transfer(new TransferData(1, 2, '2026-09-30', 'ORIGINAL', [new LineData(1, 1, 1, 3)]));
    $results = concurrentStockOperations([['reverse', $transfer->id], ['reverse', $transfer->id]]);
    expect($results[0]['id'])->toBe($results[1]['id'])
        ->and(Document::where('reversal_of_id', $transfer->id)->count())->toBe(1)
        ->and(app(InventoryManager::class)->availability(1, 1)->onHandQty)->toBe('5.000000');
});

it('lets only one of two concurrent reversal requests with different keys become active, also after a cancelled one', function (): void {
    $transfer = app(InventoryManager::class)->transfer(new TransferData(1, 2, '2026-09-30', 'ORIGINAL-KEYS', [new LineData(1, 1, 1, 3)]));
    $cancelled = Document::create([
        'document_type' => 'reversal', 'organization_id' => 1, 'source_type' => 'inventory_reversal', 'source_id' => (string) $transfer->id,
        'external_id' => 'REV-OLD', 'trx_date' => '2026-09-30', 'status' => 'waiting_approval', 'reversal_of_id' => $transfer->id, 'reversal_reason' => 'old',
    ]);
    app(\ESolution\Inventory\Services\WorkflowEngine::class)->transition($cancelled, \ESolution\Inventory\Enums\DocumentStatus::CANCELLED);

    $results = concurrentStockOperations([['reverse-key', $transfer->id . ':REV-A'], ['reverse-key', $transfer->id . ':REV-B']]);
    expect(count(array_filter($results, fn($result) => isset($result['id']))))->toBe(1)
        ->and(count(array_filter($results, fn($result) => isset($result['rejected']))))->toBe(1)
        ->and(Document::where('reversal_of_id', $transfer->id)->count())->toBe(1)
        ->and(app(InventoryManager::class)->availability(1, 1)->onHandQty)->toBe('5.000000');
});
