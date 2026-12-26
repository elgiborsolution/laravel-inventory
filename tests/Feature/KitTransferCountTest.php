<?php

use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\DTO\ReversalRequest;
use ESolution\Inventory\DTO\TransferData;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Models\DocumentLine;
use ESolution\Inventory\Models\PolicyOverride;
use ESolution\Inventory\Models\Serial;
use ESolution\Inventory\Models\StockLedger;
use ESolution\Inventory\Services\InventoryManager;
use ESolution\Inventory\Support\Decimal;
use Illuminate\Support\Facades\DB;

// Kit 10 = 2 x item 1 (FIFO) + 1 x item 3 (moving average); warehouse 2 is the transfer target.
beforeEach(function (): void {
    $this->installInventorySchema();
    DB::table('inv_organizations')->insert(['id' => 2, 'type' => 'warehouse', 'code' => 'BRANCH', 'name' => 'Branch']);
    DB::table('inv_items')->insert([
        ['id' => 3, 'sku' => 'STOCK-2', 'name' => 'Second Stock Item', 'item_type' => 'stock', 'item_category_id' => 1, 'base_uom_id' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ['id' => 10, 'sku' => 'KIT-1', 'name' => 'Gift Kit', 'item_type' => 'kit', 'item_category_id' => 1, 'base_uom_id' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
    PolicyOverride::create(['policy_type' => 'costing', 'item_id' => 3, 'location_id' => null, 'value' => ['method' => 'moving_average']]);
    app(InventoryManager::class)->defineKit(10, [['item_id' => 1, 'qty' => 2, 'uom_id' => 1], ['item_id' => 3, 'qty' => 1, 'uom_id' => 1]]);
});

function kitPost(string $type, array $lines, string $key): Document
{
    return app(InventoryManager::class)->post(new DocumentData($type, 1, '2026-09-01', $lines, $key));
}

function kitStock(): void
{
    kitPost('purchase_receipt', [new LineData(1, 1, 1, 3, totalCost: '100'), new LineData(3, 1, 1, 3, totalCost: '10')], 'GR-KIT-1');
    kitPost('purchase_receipt', [new LineData(1, 1, 1, 4, unitCost: 7), new LineData(3, 1, 1, 1, unitCost: 1)], 'GR-KIT-2');
}

/** @return array{string, string} quantity and value of an item at a warehouse */
function kitBalance(int $itemId, int $warehouseId): array
{
    return StockLedger::signedTotals(StockLedger::query()->where('item_id', $itemId)->where('warehouse_id', $warehouseId));
}

function kitTransfer(int|float|string $kits, string $key = 'TR-KIT', array $meta = []): Document
{
    return app(InventoryManager::class)->transfer(new TransferData(1, 2, '2026-09-02', $key, [new LineData(10, 1, 1, $kits, meta: $meta)]));
}

it('transfers kits as components and conserves FIFO and moving-average value exactly', function (): void {
    kitStock();
    $transfer = kitTransfer(3);

    // Item 1 (FIFO): 6 of 3 @ 100 total + 4 @ 7 = 100 + 21. Item 3 (moving average): pool 4 for 11 => 3 x 2.75.
    expect(kitBalance(1, 2))->toBe(['6.000000', '121.000000'])
        ->and(kitBalance(1, 1))->toBe(['1.000000', '7.000000'])
        ->and(kitBalance(3, 2))->toBe(['3.000000', '8.250000'])
        ->and(kitBalance(3, 1))->toBe(['1.000000', '2.750000'])
        ->and(StockLedger::query()->where('item_id', 10)->exists())->toBeFalse()
        ->and(DocumentLine::query()->where('document_id', $transfer->id)->where('item_id', 10)->sole()->meta['_kit_cost'])->toBe('129.250000');
});

it('reverses a kit transfer through its component lines', function (): void {
    kitStock();
    $transfer = kitTransfer(3);
    app(InventoryManager::class)->reverse(new ReversalRequest($transfer->id, 'wrong branch'));

    expect(kitBalance(1, 1))->toBe(['7.000000', '128.000000'])
        ->and(kitBalance(3, 1))->toBe(['4.000000', '11.000000'])
        ->and(kitBalance(1, 2))->toBe(['0.000000', '0.000000'])
        ->and(kitBalance(3, 2))->toBe(['0.000000', '0.000000']);
});

it('respects component reservations on a kit transfer', function (): void {
    kitStock();
    app(InventoryManager::class)->reserve(1, 2, 1, 'App\\Models\\SalesOrder', 'SO-1');

    expect(fn() => kitTransfer(3))->toThrow(DomainException::class, 'Insufficient available stock')
        ->and(Document::query()->where('document_type', 'warehouse_transfer')->count())->toBe(0);
});

it('counts kits as component count lines with a per-component variance', function (): void {
    // toEqual: MySQL JSON columns do not keep key order.
    kitStock();
    $count = kitPost('stock_count', [new LineData(10, 1, 1, 2, meta: ['mode' => 'replace'])], 'COUNT-KIT');
    $line = fn(int $itemId) => DocumentLine::query()->where('document_id', $count->id)->where('item_id', $itemId)->sole();

    expect($line(1)->meta['_stock_count'])->toEqual(['counted_qty' => '4.000000', 'system_qty' => '7.000000', 'difference' => '-3.000000'])
        ->and($line(3)->meta['_stock_count'])->toEqual(['counted_qty' => '2.000000', 'system_qty' => '4.000000', 'difference' => '-2.000000'])
        ->and(kitBalance(1, 1)[0])->toBe('4.000000')
        ->and(kitBalance(3, 1)[0])->toBe('2.000000')
        ->and(StockLedger::query()->where('item_id', 10)->exists())->toBeFalse();
});

it('rejects a count that counts a component both directly and through a kit', function (): void {
    kitStock();

    expect(fn() => kitPost('stock_count', [new LineData(10, 1, 1, 2, meta: ['mode' => 'replace']), new LineData(1, 1, 1, 5)], 'COUNT-AMBIGUOUS'))
        ->toThrow(DomainException::class, 'ambiguous')
        ->and(Document::query()->where('document_type', 'stock_count')->count())->toBe(0);
});

it('requires per-component batch tracking in the kit line meta for issue, transfer and count', function (): void {
    DB::table('inv_items')->where('id', 3)->update(['tracking' => json_encode(['batch_required_on_receipt' => true])]);
    DB::table('inv_batches')->insert(['id' => 70, 'item_id' => 3, 'batch_no' => 'B70', 'status' => 'available', 'created_at' => now(), 'updated_at' => now()]);
    kitPost('purchase_receipt', [new LineData(1, 1, 1, 10, unitCost: 5), new LineData(3, 1, 1, 6, unitCost: 2, batchId: 70)], 'GR-TRACKED');
    $meta = ['components' => [['item_id' => 3, 'batch_id' => 70]]];

    expect(fn() => kitPost('goods_issue', [new LineData(10, 1, 1, 1)], 'GI-NO-META'))->toThrow(DomainException::class, 'requires a batch')
        ->and(fn() => kitTransfer(1, 'TR-NO-META'))->toThrow(DomainException::class, 'requires a batch')
        ->and(fn() => kitPost('stock_count', [new LineData(10, 1, 1, 1, meta: ['mode' => 'replace'])], 'COUNT-NO-META'))->toThrow(DomainException::class, 'requires a batch')
        ->and(fn() => kitPost('goods_issue', [new LineData(10, 1, 1, 1, meta: ['components' => [['item_id' => 99, 'batch_id' => 70]]])], 'GI-BAD-META'))
        ->toThrow(DomainException::class, 'not a component');

    $issue = kitPost('goods_issue', [new LineData(10, 1, 1, 1, meta: $meta)], 'GI-META');
    kitTransfer(1, 'TR-META', $meta);
    $count = kitPost('stock_count', [new LineData(10, 1, 1, 3, meta: $meta + ['mode' => 'replace'])], 'COUNT-META');

    expect(DocumentLine::query()->where('document_id', $issue->id)->where('item_id', 3)->sole()->batch_id)->toBe(70)
        ->and(kitBalance(3, 2))->toBe(['1.000000', '2.000000'])
        // Batch 70 at warehouse 1: 6 - 1 issued - 1 transferred = 4 on hand, counted 3.
        ->and(DocumentLine::query()->where('document_id', $count->id)->where('item_id', 3)->sole()->meta['_stock_count'])
        ->toEqual(['counted_qty' => '3.000000', 'system_qty' => '4.000000', 'difference' => '-1.000000']);
});

it('requires one serial per unit for a serial-tracked component', function (): void {
    DB::table('inv_items')->where('id', 1)->update(['tracking' => json_encode(['serial_required_on_receipt' => true, 'serial_required_on_issue' => true])]);
    foreach ([1, 2, 3, 4] as $id) {
        Serial::create(['id' => $id, 'item_id' => 1, 'warehouse_id' => 1, 'serial_no' => "SN-{$id}", 'status' => 'in_stock']);
        kitPost('purchase_receipt', [new LineData(1, 1, 1, 1, unitCost: 5, serialId: $id)], "GR-SN-{$id}");
    }
    kitPost('purchase_receipt', [new LineData(3, 1, 1, 5, unitCost: 2)], 'GR-3');

    expect(fn() => kitPost('goods_issue', [new LineData(10, 1, 1, 1)], 'GI-NO-SERIAL'))->toThrow(DomainException::class, 'requires serial')
        ->and(fn() => kitPost('goods_issue', [new LineData(10, 1, 1, 1, meta: ['components' => [['item_id' => 1, 'serial_ids' => [1]]]])], 'GI-ONE-SERIAL'))
        ->toThrow(DomainException::class, 'one serial per unit')
        ->and(fn() => kitPost('stock_count', [new LineData(10, 1, 1, 1, meta: ['mode' => 'replace', 'components' => [['item_id' => 1, 'serial_ids' => [1]]]])], 'COUNT-SERIAL'))
        ->toThrow(DomainException::class, 'one distinct serial id per counted unit');

    $issue = kitPost('goods_issue', [new LineData(10, 1, 1, 1, meta: ['components' => [['item_id' => 1, 'serial_ids' => [1, 2]]]])], 'GI-SERIAL');
    $transfer = kitTransfer(1, 'TR-SERIAL', ['components' => [['item_id' => 1, 'serial_ids' => [3, 4]]]]);

    expect(DocumentLine::query()->where('document_id', $issue->id)->where('item_id', 1)->orderBy('line_no')->pluck('serial_id')->all())->toBe([1, 2])
        ->and(DocumentLine::query()->where('document_id', $transfer->id)->where('item_id', 1)->where('warehouse_id', 2)->orderBy('line_no')->pluck('serial_id')->all())->toBe([3, 4])
        ->and(kitBalance(1, 2))->toBe(['2.000000', '10.000000']);
});

it('receives a kit with serial-tracked components, splitting the component cost exactly over the serials', function (): void {
    config(['inventory.kits.explode_on_receipt' => true]);
    DB::table('inv_items')->where('id', 1)->update(['tracking' => json_encode(['serial_required_on_receipt' => true])]);
    foreach ([1, 2] as $id) {
        Serial::create(['id' => $id, 'item_id' => 1, 'warehouse_id' => 1, 'serial_no' => "SN-{$id}", 'status' => 'in_stock']);
    }

    expect(fn() => kitPost('purchase_receipt', [new LineData(10, 1, 1, 1, unitCost: 10)], 'GR-KIT-NO-SERIAL'))->toThrow(DomainException::class, 'requires serial');

    $receipt = kitPost('purchase_receipt', [new LineData(10, 1, 1, 1, unitCost: 10, meta: ['components' => [['item_id' => 1, 'serial_ids' => [1, 2]]]])], 'GR-KIT-SERIAL');
    $amounts = StockLedger::query()->whereIn('document_line_id', $receipt->lines()->where('item_id', 1)->select('id'))->orderBy('id')->pluck('amount')->all();

    // Equal cost shares: item 1 gets 5.000000, split 2.500000 per serial; item 3 gets 5.000000.
    expect($amounts)->toBe(['2.500000', '2.500000'])
        ->and(kitBalance(3, 1))->toBe(['1.000000', '5.000000']);
});

function kitSerials(int ...$ids): void
{
    DB::table('inv_items')->where('id', 1)->update(['tracking' => json_encode(['serial_required_on_receipt' => true, 'serial_required_on_issue' => true])]);
    foreach ($ids as $id) {
        Serial::create(['id' => $id, 'item_id' => 1, 'warehouse_id' => null, 'serial_no' => "SN-{$id}", 'status' => 'in_stock']);
        kitPost('purchase_receipt', [new LineData(1, 1, 1, 1, unitCost: 5, serialId: $id)], "GR-SN-{$id}");
    }
    kitPost('purchase_receipt', [new LineData(3, 1, 1, 5, unitCost: 2)], 'GR-3');
}

function kitSerialState(int $id): array
{
    return Serial::query()->findOrFail($id)->only(['status', 'warehouse_id', 'storage_location_id']);
}

it('moves the serial record with every posting, so a serial cannot be issued twice', function (): void {
    kitSerials(1, 2);
    expect(kitSerialState(1))->toBe(['status' => 'in_stock', 'warehouse_id' => 1, 'storage_location_id' => null]);

    kitPost('goods_issue', [new LineData(1, 1, 1, 1, serialId: 1)], 'GI-SN-1');

    expect(kitSerialState(1)['status'])->toBe('issued')
        ->and(fn() => kitPost('goods_issue', [new LineData(1, 1, 1, 1, serialId: 1)], 'GI-SN-1-AGAIN'))->toThrow(DomainException::class, 'serial');
});

it('moves serials with a kit transfer: the old warehouse can no longer issue them, the new one can', function (): void {
    kitSerials(1, 2, 3, 4);
    kitTransfer(1, 'TR-SN', ['components' => [['item_id' => 1, 'serial_ids' => [1, 2]]]]);

    expect(kitSerialState(1))->toBe(['status' => 'in_stock', 'warehouse_id' => 2, 'storage_location_id' => null])
        ->and(fn() => kitPost('goods_issue', [new LineData(1, 1, 1, 1, serialId: 1)], 'GI-OLD-WH'))->toThrow(DomainException::class, 'serial');

    app(InventoryManager::class)->post(new DocumentData('goods_issue', 1, '2026-09-03', [new LineData(1, 1, 2, 1, serialId: 1)], 'GI-NEW-WH'));
    expect(kitSerialState(1)['status'])->toBe('issued');
});

it('restores serial records on reversal', function (): void {
    kitSerials(1, 2, 3, 4);
    $issue = kitPost('goods_issue', [new LineData(1, 1, 1, 1, serialId: 3)], 'GI-SN-3');
    $transfer = kitTransfer(1, 'TR-SN', ['components' => [['item_id' => 1, 'serial_ids' => [1, 2]]]]);
    app(InventoryManager::class)->reverse(new ReversalRequest($issue->id, 'not shipped'));
    app(InventoryManager::class)->reverse(new ReversalRequest($transfer->id, 'wrong branch'));

    expect(kitSerialState(3))->toBe(['status' => 'in_stock', 'warehouse_id' => 1, 'storage_location_id' => null])
        ->and(kitSerialState(1))->toBe(['status' => 'in_stock', 'warehouse_id' => 1, 'storage_location_id' => null])
        ->and(kitSerialState(2))->toBe(['status' => 'in_stock', 'warehouse_id' => 1, 'storage_location_id' => null]);
});

it('hashes the kit tracking meta canonically', function (): void {
    $a = new LineData(10, 1, 1, 1, meta: ['components' => [['item_id' => 3, 'batch_id' => 70], ['item_id' => 1, 'serial_ids' => [2, 1]]]]);
    $b = new LineData(10, 1, 1, 1, meta: ['components' => [['item_id' => '1', 'serial_ids' => ['1', 2]], ['batch_id' => '70', 'item_id' => '3']]]);

    expect($a->jsonSerialize())->toBe($b->jsonSerialize())
        ->and($a->jsonSerialize())->not->toBe((new LineData(10, 1, 1, 1, meta: ['components' => [['item_id' => 3, 'batch_id' => 71]]]))->jsonSerialize());
});

it('transfers rack-located serial components between the given storage locations', function (): void {
    DB::table('inv_storage_locations')->insert([
        ['id' => 10, 'organization_id' => 1, 'type' => 'rack', 'code' => 'R-10', 'name' => 'R10', 'created_at' => now(), 'updated_at' => now()],
        ['id' => 20, 'organization_id' => 2, 'type' => 'rack', 'code' => 'R-20', 'name' => 'R20', 'created_at' => now(), 'updated_at' => now()],
    ]);
    DB::table('inv_items')->where('id', 1)->update(['tracking' => json_encode(['serial_required_on_receipt' => true, 'serial_required_on_issue' => true])]);
    foreach ([1, 2] as $id) {
        Serial::create(['id' => $id, 'item_id' => 1, 'serial_no' => "SN-{$id}", 'status' => 'in_stock']);
        kitPost('purchase_receipt', [new LineData(1, 1, 1, 1, 10, unitCost: 5, serialId: $id)], "GR-SN-{$id}");
    }
    kitPost('purchase_receipt', [new LineData(3, 1, 1, 5, unitCost: 2)], 'GR-3');
    $component = ['item_id' => 1, 'serial_ids' => [1, 2]];

    expect(fn() => kitTransfer(1, 'TR-NO-RACK', ['components' => [$component]]))->toThrow(DomainException::class, 'serial')
        ->and(fn() => kitTransfer(1, 'TR-BAD-RACK', ['components' => [$component + ['source_storage_location_id' => 20, 'target_storage_location_id' => 20]]]))
        ->toThrow(DomainException::class, 'storage location')
        ->and(fn() => kitPost('goods_issue', [new LineData(10, 1, 1, 1, meta: ['components' => [$component + ['source_storage_location_id' => 10]]])], 'GI-RACK'))
        ->toThrow(DomainException::class, 'transfer');

    $transfer = kitTransfer(1, 'TR-RACK', ['components' => [$component + ['source_storage_location_id' => 10, 'target_storage_location_id' => 20]]]);

    expect(kitSerialState(1))->toBe(['status' => 'in_stock', 'warehouse_id' => 2, 'storage_location_id' => 20])
        ->and(DocumentLine::query()->where('document_id', $transfer->id)->where('item_id', 1)->orderBy('line_no')->pluck('storage_location_id')->all())->toBe([10, 20, 10, 20]);
});

it('requires an explicit mode on a kit count line and adds counted loose units in add_to_loose mode', function (): void {
    kitStock();

    expect(fn() => kitPost('stock_count', [new LineData(10, 1, 1, 2)], 'COUNT-NO-MODE'))->toThrow(DomainException::class, 'mode')
        ->and(fn() => kitPost('stock_count', [new LineData(10, 1, 1, 2, meta: ['mode' => 'add_to_loose', 'components' => [['item_id' => 1, 'loose_qty' => 1]]])], 'COUNT-MISSING-LOOSE'))
        ->toThrow(DomainException::class, 'loose_qty');

    $count = kitPost('stock_count', [new LineData(10, 1, 1, 2, meta: ['mode' => 'add_to_loose', 'components' => [
        ['item_id' => 1, 'loose_qty' => 1], ['item_id' => 3, 'loose_qty' => '0.5'],
    ]])], 'COUNT-LOOSE');
    $line = fn(int $itemId) => DocumentLine::query()->where('document_id', $count->id)->where('item_id', $itemId)->sole();

    // Item 1: 2 kits x 2 + 1 loose = 5 of 7. Item 3: 2 x 1 + 0.5 = 2.5 of 4.
    expect($line(1)->meta['_stock_count'])->toEqual(['counted_qty' => '5.000000', 'system_qty' => '7.000000', 'difference' => '-2.000000'])
        ->and($line(3)->meta['_stock_count'])->toEqual(['counted_qty' => '2.500000', 'system_qty' => '4.000000', 'difference' => '-1.500000']);
});
