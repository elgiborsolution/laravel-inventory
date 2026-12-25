<?php

use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\DTO\ReservationConsumptionData;
use ESolution\Inventory\DTO\ReversalRequest;
use ESolution\Inventory\Enums\DocumentStatus;
use ESolution\Inventory\Models\CostLayer;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Models\DocumentLine;
use ESolution\Inventory\Models\Reservation;
use ESolution\Inventory\Models\StockCard;
use ESolution\Inventory\Models\StockLedger;
use ESolution\Inventory\Services\InventoryManager;
use Illuminate\Support\Facades\DB;

// Fixture: item 3 = second stock item, item 10 = kit of 2 x item 1 + 1 x item 3.
function installKitFixture(): void
{
    DB::table('inv_items')->insert([
        ['id' => 3, 'sku' => 'STOCK-2', 'name' => 'Second Stock Item', 'item_type' => 'stock', 'item_category_id' => 1, 'base_uom_id' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ['id' => 10, 'sku' => 'KIT-1', 'name' => 'Gift Kit', 'item_type' => 'kit', 'item_category_id' => 1, 'base_uom_id' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
    app(InventoryManager::class)->defineKit(10, [
        ['item_id' => 1, 'qty' => 2, 'uom_id' => 1],
        ['item_id' => 3, 'qty' => 1, 'uom_id' => 1],
    ]);
}

function receiveItem(int $itemId, float $qty, float $cost, string $key): Document
{
    return app(InventoryManager::class)->post(new DocumentData('purchase_receipt', 1, '2026-08-31', [new LineData($itemId, 1, 1, $qty, unitCost: $cost)], $key));
}

function issueKit(float $qty, string $key, ?string $sourceId = null, array $consumptions = [], string $type = 'goods_issue'): Document
{
    return app(InventoryManager::class)->post(new DocumentData(
        $type,
        1,
        '2026-08-31',
        [new LineData(10, 1, 1, $qty)],
        $key,
        sourceType: $sourceId === null ? 'inventory' : 'App\\Models\\SalesOrder',
        sourceId: $sourceId,
        reservationConsumptions: $consumptions,
    ));
}

beforeEach(function (): void {
    $this->installInventorySchema();
    installKitFixture();
});

test('FR-07 kit availability is the minimum whole kits over components, net of reservations', function (): void {
    receiveItem(1, 10, 5, 'GR-1');
    receiveItem(3, 3, 7, 'GR-3');
    $manager = app(InventoryManager::class);

    expect($manager->kitAvailability(10, 1))->toBe(3);

    $manager->reserve(1, 6, 1, 'App\\Models\\SalesOrder', 'SO-OTHER');
    expect($manager->kitAvailability(10, 1))->toBe(2);

    $manager->reserve(3, 3, 1, 'App\\Models\\SalesOrder', 'SO-OTHER');
    expect($manager->kitAvailability(10, 1))->toBe(0);
});

test('FR-07 issuing a kit explodes into FIFO component movements and the kit costs their sum', function (): void {
    receiveItem(1, 2, 5, 'GR-1A');
    receiveItem(1, 10, 6, 'GR-1B');
    receiveItem(3, 5, 7, 'GR-3');

    $document = issueKit(2, 'GI-KIT');

    $lines = $document->lines->sortBy('line_no')->values();
    expect($lines->pluck('item_id')->map(fn($id) => (int) $id)->all())->toBe([10, 1, 3])
        ->and((float) $lines[1]->qty)->toBe(4.0)
        ->and((float) $lines[2]->qty)->toBe(2.0)
        ->and($lines[1]->meta['_kit']['parent_line_no'])->toBe(1)
        ->and(StockLedger::query()->where('item_id', 10)->exists())->toBeFalse()
        ->and(StockCard::query()->where('item_id', 10)->exists())->toBeFalse()
        // Item 1: 2 @ 5 + 2 @ 6 = 22; item 3: 2 @ 7 = 14.
        ->and((float) StockLedger::query()->where('document_line_id', $lines[1]->id)->sum('amount'))->toBe(22.0)
        ->and((float) StockLedger::query()->where('document_line_id', $lines[2]->id)->sum('amount'))->toBe(14.0)
        ->and($lines[0]->meta['_kit_cost'])->toBe('36.000000')
        ->and(app(InventoryManager::class)->availability(1, 1)->onHandQty)->toBe('8.000000');
});

test('FR-07 issuing a kit uses each component costing method (Moving Average)', function (): void {
    config(['inventory.costing.default_method' => 'moving_average']);
    receiveItem(1, 2, 5, 'GR-1A');
    receiveItem(1, 2, 8, 'GR-1B');
    receiveItem(3, 4, 7, 'GR-3');

    $document = issueKit(1, 'GI-KIT-MA');

    $parent = $document->lines->firstWhere('line_no', 1);
    // Item 1 pool 4 @ 6.5 -> 2 x 6.5 = 13; item 3 -> 7.
    expect((float) StockLedger::query()->where('item_id', 1)->where('direction', 'out')->sum('amount'))->toBe(13.0)
        ->and((float) StockLedger::query()->where('item_id', 3)->where('direction', 'out')->sum('amount'))->toBe(7.0)
        ->and($parent->meta['_kit_cost'])->toBe('20.000000');
});

test('FR-07 a short component blocks negative stock and rolls back the whole kit posting', function (): void {
    receiveItem(1, 10, 5, 'GR-1');
    receiveItem(3, 1, 7, 'GR-3');

    expect(fn() => issueKit(2, 'GI-KIT-SHORT'))->toThrow(DomainException::class, 'Insufficient stock');

    expect(Document::query()->where('external_id', 'GI-KIT-SHORT')->exists())->toBeFalse()
        ->and(StockLedger::query()->where('direction', 'out')->count())->toBe(0)
        ->and((float) CostLayer::query()->where('item_id', 1)->sum('remaining_qty'))->toBe(10.0)
        ->and((float) CostLayer::query()->where('item_id', 3)->sum('remaining_qty'))->toBe(1.0);
});

test('FR-07 reversing a kit issue reverses its component movements', function (): void {
    receiveItem(1, 10, 5, 'GR-1');
    receiveItem(3, 5, 7, 'GR-3');
    $issue = issueKit(2, 'GI-KIT-REV');

    $reversal = app(InventoryManager::class)->reverse(new ReversalRequest($issue->id, 'Customer cancelled'));

    $manager = app(InventoryManager::class);
    expect($issue->refresh()->status)->toBe(DocumentStatus::REVERSED)
        ->and($manager->availability(1, 1)->onHandQty)->toBe('10.000000')
        ->and($manager->availability(3, 1)->onHandQty)->toBe('5.000000')
        ->and($manager->kitAvailability(10, 1))->toBe(5)
        ->and(DocumentLine::query()->where('document_id', $reversal->id)->where('item_id', 10)->exists())->toBeTrue()
        ->and(StockLedger::query()->where('item_id', 10)->exists())->toBeFalse()
        ->and(StockCard::query()->where('item_id', 10)->exists())->toBeFalse()
        ->and((float) StockLedger::query()->whereIn('document_line_id', $reversal->lines()->select('id'))->where('direction', 'in')->sum('amount'))->toBe(34.0);
});

test('FR-07 kit definitions reject self, cyclic, non-stock and non-positive components', function (): void {
    $manager = app(InventoryManager::class);

    expect(fn() => $manager->defineKit(10, [['item_id' => 10, 'qty' => 1, 'uom_id' => 1]]))->toThrow(DomainException::class, 'cannot contain itself')
        ->and(fn() => $manager->defineKit(10, [['item_id' => 2, 'qty' => 1, 'uom_id' => 1]]))->toThrow(DomainException::class, 'must be stock items')
        ->and(fn() => $manager->defineKit(10, [['item_id' => 1, 'qty' => 0, 'uom_id' => 1]]))->toThrow(DomainException::class, 'greater than zero')
        ->and(fn() => $manager->defineKit(10, [['item_id' => 1, 'qty' => -1, 'uom_id' => 1]]))->toThrow(DomainException::class, 'greater than zero')
        ->and(fn() => $manager->defineKit(10, [['item_id' => 1, 'qty' => 1, 'uom_id' => 1], ['item_id' => 1, 'qty' => 2, 'uom_id' => 1]]))->toThrow(DomainException::class, 'only appear once')
        ->and(fn() => $manager->defineKit(10, []))->toThrow(DomainException::class, 'at least one component')
        ->and(fn() => $manager->defineKit(1, [['item_id' => 3, 'qty' => 1, 'uom_id' => 1]]))->toThrow(DomainException::class, 'item of type kit');

    // Kit 11 contains kit 10 (as data); defining 10 to contain 11 would close a cycle.
    DB::table('inv_items')->insert(['id' => 11, 'sku' => 'KIT-2', 'name' => 'Outer Kit', 'item_type' => 'kit', 'item_category_id' => 1, 'base_uom_id' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('inv_kit_components')->insert(['kit_item_id' => 11, 'component_item_id' => 10, 'qty' => 1, 'uom_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
    expect(fn() => $manager->defineKit(10, [['item_id' => 11, 'qty' => 1, 'uom_id' => 1]]))->toThrow(DomainException::class, 'cannot form a cycle')
        ->and(DB::table('inv_kit_components')->where('kit_item_id', 10)->count())->toBe(2);
});

test('FR-07 receiving a kit is rejected unless explosion on receipt is enabled', function (): void {
    $receipt = fn(string $key) => app(InventoryManager::class)->post(new DocumentData('purchase_receipt', 1, '2026-08-31', [new LineData(10, 1, 1, 2, unitCost: 30)], $key));

    expect(fn() => $receipt('GR-KIT'))->toThrow(DomainException::class, 'receiving a kit is disabled')
        ->and(Document::query()->where('external_id', 'GR-KIT')->exists())->toBeFalse();

    config(['inventory.kits.explode_on_receipt' => true]);
    $document = $receipt('GR-KIT-ON');

    // 2 kits x 30 = 60, split equally per component line (not per unit): item 1 gets 30 over 4 units, item 3 gets 30 over 2.
    expect(app(InventoryManager::class)->availability(1, 1)->onHandQty)->toBe('4.000000')
        ->and(app(InventoryManager::class)->availability(3, 1)->onHandQty)->toBe('2.000000')
        ->and((float) StockLedger::query()->where('item_id', 1)->sum('amount'))->toBe(30.0)
        ->and((float) StockLedger::query()->where('item_id', 3)->sum('amount'))->toBe(30.0)
        ->and((float) StockLedger::query()->sum('amount'))->toBe(60.0)
        ->and(StockLedger::query()->where('item_id', 10)->exists())->toBeFalse()
        ->and($document->lines->firstWhere('line_no', 1)->meta['_kit_cost'])->toBe('60.000000');
});

test('FR-07 reserving a kit reserves its components and a fulfilment consumes them', function (): void {
    receiveItem(1, 10, 5, 'GR-1');
    receiveItem(3, 5, 7, 'GR-3');
    $manager = app(InventoryManager::class);

    expect(fn() => $manager->reserve(10, 1, 1, 'App\\Models\\SalesOrder', 'SO-KIT'))->toThrow(DomainException::class, 'reserveKit');

    [$first, $second] = $manager->reserveKit(10, 2, 1, 'App\\Models\\SalesOrder', 'SO-KIT');
    expect((int) $first->item_id)->toBe(1)->and((float) $first->reserved_qty)->toBe(4.0)
        ->and((int) $second->item_id)->toBe(3)->and((float) $second->reserved_qty)->toBe(2.0)
        ->and($manager->kitAvailability(10, 1))->toBe(3);

    // Another source cannot take the reserved component stock (10 on hand - 4 reserved < 7).
    expect(fn() => app(InventoryManager::class)->post(new DocumentData('goods_issue', 1, '2026-08-31', [new LineData(1, 1, 1, 7)], 'GI-OTHER', 'App\\Models\\SalesOrder', 'SO-OTHER')))
        ->toThrow(DomainException::class, 'unreserved');

    issueKit(2, 'GI-KIT-SO', 'SO-KIT', [
        new ReservationConsumptionData($first->id, 1, 4, 'SHIP-KIT-1'),
        new ReservationConsumptionData($second->id, 1, 2, 'SHIP-KIT-3'),
    ]);

    expect(Reservation::query()->findOrFail($first->id)->status)->toBe('consumed')
        ->and(Reservation::query()->findOrFail($second->id)->status)->toBe('consumed')
        ->and($manager->availability(1, 1)->availableQty())->toBe('6.000000');
});

test('FR-07 kit receipt cost follows cost_share weights with the rounding remainder on the last component', function (): void {
    config(['inventory.kits.explode_on_receipt' => true]);
    DB::table('inv_items')->insert(['id' => 4, 'sku' => 'STOCK-3', 'name' => 'Third Stock Item', 'item_type' => 'stock', 'item_category_id' => 1, 'base_uom_id' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $manager = app(InventoryManager::class);
    $receipt = fn(string $key, float $cost) => $manager->post(new DocumentData('purchase_receipt', 1, '2026-08-31', [new LineData(10, 1, 1, 1, unitCost: $cost)], $key));
    $amount = fn(int $itemId, string $key) => (float) StockLedger::query()->where('item_id', $itemId)
        ->whereIn('document_line_id', DocumentLine::query()->whereIn('document_id', Document::query()->where('external_id', $key)->select('id'))->select('id'))->sum('amount');

    $manager->defineKit(10, [
        ['item_id' => 1, 'qty' => 2, 'uom_id' => 1, 'cost_share' => 3],
        ['item_id' => 3, 'qty' => 1, 'uom_id' => 1, 'cost_share' => 1],
    ]);
    $receipt('GR-SHARE', 40);
    expect($amount(1, 'GR-SHARE'))->toBe(30.0)->and($amount(3, 'GR-SHARE'))->toBe(10.0);

    $manager->defineKit(10, [
        ['item_id' => 1, 'qty' => 1, 'uom_id' => 1],
        ['item_id' => 3, 'qty' => 1, 'uom_id' => 1],
        ['item_id' => 4, 'qty' => 1, 'uom_id' => 1],
    ]);
    $receipt('GR-THIRDS', 10);
    expect($amount(1, 'GR-THIRDS'))->toBe(3.333333)->and($amount(3, 'GR-THIRDS'))->toBe(3.333333)
        ->and($amount(4, 'GR-THIRDS'))->toBe(3.333334);

    expect(fn() => $manager->defineKit(10, [['item_id' => 1, 'qty' => 1, 'uom_id' => 1, 'cost_share' => 0]]))->toThrow(DomainException::class, 'cost share');
});

test('FR-07 a kit bill cannot change while its components have open reservations', function (): void {
    receiveItem(1, 10, 5, 'GR-1');
    receiveItem(3, 5, 7, 'GR-3');
    $manager = app(InventoryManager::class);
    $reservations = $manager->reserveKit(10, 1, 1, 'App\\Models\\SalesOrder', 'SO-BILL');

    expect(fn() => $manager->defineKit(10, [['item_id' => 1, 'qty' => 3, 'uom_id' => 1]]))->toThrow(DomainException::class, 'open reservations')
        ->and(DB::table('inv_kit_components')->where('kit_item_id', 10)->count())->toBe(2);

    foreach ($reservations as $reservation) {
        $manager->release($reservation->id);
    }
    $manager->defineKit(10, [['item_id' => 1, 'qty' => 3, 'uom_id' => 1]]);
    expect(DB::table('inv_kit_components')->where('kit_item_id', 10)->count())->toBe(1);
});

test('kit receipt shares sum exactly to the parent total when a share does not divide the component quantity', function (): void {
    config(['inventory.kits.explode_on_receipt' => true]);
    $manager = app(InventoryManager::class);
    $manager->defineKit(10, [
        ['item_id' => 1, 'qty' => 3, 'uom_id' => 1],
        ['item_id' => 3, 'qty' => 1, 'uom_id' => 1],
    ]);
    $receipt = $manager->post(new DocumentData('purchase_receipt', 1, '2026-08-31', [new LineData(10, 1, 1, 1, unitCost: 20)], 'GR-KIT-EXACT'));
    $amount = fn(int $itemId): string => ESolution\Inventory\Support\Decimal::sum(StockLedger::query()->where('item_id', $itemId)
        ->whereIn('document_line_id', $receipt->lines()->select('id'))->pluck('amount'));

    expect($amount(1))->toBe('10.000000')
        ->and($amount(3))->toBe('10.000000')
        ->and(DocumentLine::query()->where('document_id', $receipt->id)->where('item_id', 10)->firstOrFail()->meta['_kit_cost'])->toBe('20.000000');
});
