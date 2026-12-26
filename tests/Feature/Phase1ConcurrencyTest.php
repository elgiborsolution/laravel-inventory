<?php

use ESolution\Inventory\Bridges\ExternalApprovalBridge;
use ESolution\Inventory\Contracts\ApprovalBridge;
use ESolution\Inventory\Contracts\ApprovalWorkflowGateway;
use ESolution\Inventory\Models\CostLayer;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Models\Reservation;
use ESolution\Inventory\Models\StockLedger;
use ESolution\Inventory\Services\InventoryManager;
use ESolution\Inventory\Support\Decimal;
use ESolution\Inventory\Tests\Fakes\FakeApprovalWorkflowGateway;
use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__) . '/Support/concurrency.php';

// Each worker is a separate PHP process with its own database connection (see tests/Support/concurrency.php).
beforeEach(function (): void {
    if (! getenv('INVENTORY_TEST_DATABASE')) {
        $this->markTestSkipped('Requires an isolated MySQL/PostgreSQL database via INVENTORY_TEST_DATABASE.');
    }
    $this->installInventorySchema();
    $this->postReceipt(5, 10);
});

test('two workers cannot consume the same FIFO layer quantity', function (): void {
    $results = concurrentStockOperations([['issue', 'GI-RACE-A:3'], ['issue', 'GI-RACE-B:3']]);

    expect(count(array_filter($results, fn($result) => isset($result['id']))))->toBe(1)
        ->and(count(array_filter($results, fn($result) => isset($result['rejected']))))->toBe(1)
        ->and((float) CostLayer::query()->sole()->remaining_qty)->toBe(2.0)
        ->and(app(InventoryManager::class)->availability(1, 1)->onHandQty)->toBe('2.000000');
});

test('two workers cannot over-consume one reservation', function (): void {
    $reservation = app(InventoryManager::class)->reserve(1, 4, 1, 'App\\Models\\SalesOrder', 'SO-RACE');

    $results = concurrentStockOperations([
        ['consume', $reservation->id . ':SHIP-A'],
        ['consume', $reservation->id . ':SHIP-B'],
    ], lock: fn() => Reservation::query()->lockForUpdate()->findOrFail($reservation->id));

    expect(count(array_filter($results, fn($result) => isset($result['rejected']))))->toBe(1)
        ->and((float) Reservation::query()->findOrFail($reservation->id)->consumed_qty)->toBe(3.0);
});

test('two workers cannot post the same negative-stock issue inconsistently', function (): void {
    $results = concurrentStockOperations(
        [['issue', 'GI-NEG:7'], ['issue', 'GI-NEG:7']],
        ['INVENTORY_WORKER_NEGATIVE_STOCK' => 'allow'],
    );

    expect($results[0]['id'] ?? null)->not->toBeNull()
        ->and($results[1]['id'] ?? null)->toBe($results[0]['id'])
        ->and(Document::query()->where('external_id', 'GI-NEG')->count())->toBe(1)
        ->and((float) StockLedger::query()->where('direction', 'out')->sum('qty'))->toBe(7.0)
        ->and((float) CostLayer::query()->where('is_negative', true)->sole()->remaining_qty)->toBe(-2.0);
});

test('two workers cannot create conflicting Stock Card rows', function (): void {
    concurrentStockOperations([['issue', 'GI-CARD-A:1'], ['issue', 'GI-CARD-B:1']]);

    $cards = DB::table('inv_stock_cards')->where('item_id', 1)->get();
    expect($cards)->toHaveCount(1)
        ->and((float) $cards[0]->running_qty)->toBe(3.0);
});

test('two workers resuming one approved document post it exactly once', function (): void {
    $gateway = new FakeApprovalWorkflowGateway();
    $gateway->requireApproval();
    app()->instance(ApprovalWorkflowGateway::class, $gateway);
    app()->instance(ApprovalBridge::class, new ExternalApprovalBridge($gateway));
    app()->forgetInstance(\ESolution\Inventory\Services\PostingEngine::class);
    app()->forgetInstance(InventoryManager::class);
    $document = $this->postReceipt(2, 10, externalId: 'GR-APPROVAL');
    // Simulate the approval callback without resuming in this process.
    DB::table('inv_documents')->where('id', $document->id)->update(['status' => 'approved']);

    $results = concurrentStockOperations(
        [['resume', $document->id], ['resume', $document->id]],
        lock: fn() => Document::query()->lockForUpdate()->findOrFail($document->id),
    );

    expect($results[0]['id'] ?? null)->toBe($document->id)
        ->and($results[1]['id'] ?? null)->toBe($document->id)
        ->and(StockLedger::query()->whereIn('document_line_id', $document->lines()->select('id'))->count())->toBe(1)
        ->and(app(InventoryManager::class)->availability(1, 1)->onHandQty)->toBe('7.000000');
});

test('two workers syncing one document to accounting create exactly one journal', function (): void {
    \Illuminate\Support\Facades\Schema::create('test_journals', function (\Illuminate\Database\Schema\Blueprint $table): void {
        $table->id();
        $table->string('source_type');
        $table->string('source_id');
    });
    // Accounting is disabled in this process, so the document is posted without a journal.
    $document = app(InventoryManager::class)->post(new \ESolution\Inventory\DTO\DocumentData(
        type: 'purchase_receipt',
        organizationId: 1,
        trxDate: '2026-09-01',
        lines: [new \ESolution\Inventory\DTO\LineData(1, 1, 1, 2, unitCost: 10)],
        externalId: 'GR-SYNC',
        additionalJournalLines: [['mapping_key' => 'purchase_credit_ap_k', 'amount' => 20]],
    ));

    $results = concurrentStockOperations(
        [['sync', $document->id], ['sync', $document->id]],
        ['INVENTORY_WORKER_DB_JOURNALS' => '1'],
        fn() => Document::query()->lockForUpdate()->findOrFail($document->id),
    );

    expect(DB::table('test_journals')->count())->toBe(1)
        ->and($results[0]['id'])->toBe($results[1]['id']);
});

test('a concurrent stock lock and issue never leave locked quantity above on-hand', function (): void {
    $results = concurrentStockOperations([['issue', 'GI-LOCK-RACE:3'], ['lock', 'QC-HOLD:3']]);

    expect(count(array_filter($results, fn($result) => isset($result['id']))))->toBe(1)
        ->and(count(array_filter($results, fn($result) => isset($result['rejected']))))->toBe(1);
    $availability = app(InventoryManager::class)->availability(1, 1);
    expect(Decimal::cmp($availability->onHandQty, $availability->lockedQty))->toBeGreaterThanOrEqual(0);
});

test('FR-07 concurrent kit issues sharing a component cannot oversell it', function (): void {
    DB::table('inv_items')->insert([
        ['id' => 3, 'sku' => 'STOCK-2', 'name' => 'Second Stock Item', 'item_type' => 'stock', 'item_category_id' => 1, 'base_uom_id' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ['id' => 10, 'sku' => 'KIT-1', 'name' => 'Gift Kit', 'item_type' => 'kit', 'item_category_id' => 1, 'base_uom_id' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
    $manager = app(InventoryManager::class);
    $manager->defineKit(10, [['item_id' => 1, 'qty' => 2, 'uom_id' => 1], ['item_id' => 3, 'qty' => 1, 'uom_id' => 1]]);
    $manager->post(new \ESolution\Inventory\DTO\DocumentData('purchase_receipt', 1, '2026-08-31', [new \ESolution\Inventory\DTO\LineData(3, 1, 1, 5, unitCost: 7)], 'GR-KIT-3'));

    // Item 1 has 5 on hand: each 2-kit issue needs 4 and the plain issue needs 3, so exactly one can post.
    $results = concurrentStockOperations([['kit', 'GI-KIT-A:2'], ['kit', 'GI-KIT-B:2'], ['issue', 'GI-PLAIN:3']]);

    $onHand = $manager->availability(1, 1)->onHandQty;
    expect(count(array_filter($results, fn($result) => isset($result['id']))))->toBe(1)
        ->and(count(array_filter($results, fn($result) => isset($result['rejected']))))->toBe(2)
        ->and(Decimal::cmp($onHand, 0))->toBeGreaterThanOrEqual(0)
        ->and(Decimal::of(CostLayer::query()->where('item_id', 1)->sum('remaining_qty')))->toBe($onHand)
        ->and(StockLedger::query()->where('item_id', 10)->exists())->toBeFalse();
});

test('FR-07 a concurrent kit transfer, kit issue and plain issue lock components in one order and cannot oversell', function (): void {
    DB::table('inv_organizations')->insert(['id' => 2, 'type' => 'warehouse', 'code' => 'BRANCH', 'name' => 'Branch']);
    DB::table('inv_items')->insert([
        ['id' => 3, 'sku' => 'STOCK-2', 'name' => 'Second Stock Item', 'item_type' => 'stock', 'item_category_id' => 1, 'base_uom_id' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ['id' => 10, 'sku' => 'KIT-1', 'name' => 'Gift Kit', 'item_type' => 'kit', 'item_category_id' => 1, 'base_uom_id' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
    $manager = app(InventoryManager::class);
    $manager->defineKit(10, [['item_id' => 1, 'qty' => 2, 'uom_id' => 1], ['item_id' => 3, 'qty' => 1, 'uom_id' => 1]]);
    $manager->post(new \ESolution\Inventory\DTO\DocumentData('purchase_receipt', 1, '2026-08-31', [new \ESolution\Inventory\DTO\LineData(3, 1, 1, 5, unitCost: 7)], 'GR-KIT-3'));

    // Item 1 has 5 on hand: a 2-kit transfer or issue needs 4 and the plain issue 3, so exactly one can post.
    $results = concurrentStockOperations([['kit-transfer', 'TR-KIT-A:2'], ['kit', 'GI-KIT-B:2'], ['issue', 'GI-PLAIN:3']]);

    expect(count(array_filter($results, fn($result) => isset($result['id']))))->toBe(1)
        ->and(count(array_filter($results, fn($result) => isset($result['rejected']))))->toBe(2)
        ->and(Decimal::cmp($manager->availability(1, 1)->onHandQty, 0))->toBeGreaterThanOrEqual(0)
        ->and(Decimal::of(CostLayer::query()->where('item_id', 1)->sum('remaining_qty')))
        ->toBe(Decimal::add($manager->availability(1, 1)->onHandQty, $manager->availability(1, 2)->onHandQty))
        ->and(StockLedger::query()->where('item_id', 10)->exists())->toBeFalse();
});
