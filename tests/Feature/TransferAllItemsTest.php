<?php

use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\DTO\ReversalRequest;
use ESolution\Inventory\DTO\TransferData;
use ESolution\Inventory\Models\Batch;
use ESolution\Inventory\Models\CostLayer;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Models\DocumentLine;
use ESolution\Inventory\Models\PolicyOverride;
use ESolution\Inventory\Models\Serial;
use ESolution\Inventory\Models\StockLedger;
use ESolution\Inventory\Services\InventoryManager;
use Illuminate\Support\Facades\DB;

// Item 1 FIFO, 3 moving average, 4 weighted average, 5 batch-tracked FIFO. Racks 10/11 in W1, 20 in W2.
beforeEach(function (): void {
    $this->installInventorySchema();
    DB::table('inv_organizations')->insert(['id' => 2, 'type' => 'warehouse', 'code' => 'BRANCH', 'name' => 'Branch']);
    foreach ([3 => 'AVG', 4 => 'WAVG', 5 => 'BATCH'] as $id => $sku) {
        DB::table('inv_items')->insert(['id' => $id, 'sku' => $sku, 'name' => $sku, 'item_type' => 'stock', 'item_category_id' => 1, 'base_uom_id' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }
    DB::table('inv_items')->where('id', 5)->update(['tracking' => json_encode(['batch_required_on_receipt' => true, 'expiry_required_on_receipt' => true])]);
    PolicyOverride::create(['policy_type' => 'costing', 'item_id' => 3, 'location_id' => null, 'value' => ['method' => 'moving_average']]);
    PolicyOverride::create(['policy_type' => 'costing', 'item_id' => 4, 'location_id' => null, 'value' => ['method' => 'weighted_average']]);
    DB::table('inv_storage_locations')->insert([
        ['id' => 10, 'organization_id' => 1, 'type' => 'rack', 'code' => 'R-10', 'name' => 'R10', 'created_at' => now(), 'updated_at' => now()],
        ['id' => 11, 'organization_id' => 1, 'type' => 'rack', 'code' => 'R-11', 'name' => 'R11', 'created_at' => now(), 'updated_at' => now()],
        ['id' => 20, 'organization_id' => 2, 'type' => 'rack', 'code' => 'R-20', 'name' => 'R20', 'created_at' => now(), 'updated_at' => now()],
    ]);
});

function allPost(string $type, array $lines, string $key, string $date = '2026-09-01'): Document
{
    return app(InventoryManager::class)->post(new DocumentData($type, 1, $date, $lines, $key));
}

function allTransfer(array $lines, string $key = 'TR-1', int $target = 2): Document
{
    return app(InventoryManager::class)->transfer(new TransferData(1, $target, '2026-09-02', $key, $lines));
}

/** @return array{string, string} quantity and value of an item at a warehouse (optionally a rack) */
function allBalance(int $itemId, int $warehouseId, ?int $locationId = null): array
{
    return StockLedger::signedTotals(StockLedger::query()->where('item_id', $itemId)->where('warehouse_id', $warehouseId)
        ->when($locationId !== null, fn($query) => $query->where('storage_location_id', $locationId)));
}

/** @return list<array{string, string, ?int}> open layers (remaining qty, unit cost, batch) of an item in a warehouse */
function allLayers(int $itemId, int $scopeId, string $scopeType = 'warehouse'): array
{
    return CostLayer::query()->where('item_id', $itemId)->where('scope_type', $scopeType)->where('scope_id', $scopeId)
        ->where('remaining_qty', '>', 0)->orderBy('id')->get()
        ->map(fn(CostLayer $layer): array => [$layer->remaining_qty, $layer->unit_cost, $layer->batch_id === null ? null : (int) $layer->batch_id])->all();
}

function allReverse(Document $document): Document
{
    return app(InventoryManager::class)->reverse(new ReversalRequest($document->id, 'correction'));
}

it('transfers named batches with their own FIFO layers and rejects an expired batch', function (): void {
    $a = Batch::create(['item_id' => 5, 'batch_no' => 'A', 'expires_at' => '2027-01-01']);
    $b = Batch::create(['item_id' => 5, 'batch_no' => 'B', 'expires_at' => '2027-06-01']);
    $old = Batch::create(['item_id' => 5, 'batch_no' => 'OLD', 'expires_at' => '2026-08-01']);
    allPost('purchase_receipt', [new LineData(5, 1, 1, 2, unitCost: 10, batchId: $a->id), new LineData(5, 1, 1, 4, unitCost: 20, batchId: $b->id)], 'GR-A1', '2026-07-01');
    allPost('purchase_receipt', [new LineData(5, 1, 1, 3, unitCost: 12, batchId: $a->id), new LineData(5, 1, 1, 1, unitCost: 5, batchId: $old->id)], 'GR-A2', '2026-07-02');

    $transfer = allTransfer([new LineData(5, 1, 1, 5, meta: ['batches' => [['batch_id' => $a->id, 'qty' => 4], ['batch_id' => $b->id, 'qty' => 1]]])]);

    // The destination receives the same batches, one layer per source layer slice, at the exact source value.
    expect(allLayers(5, 2))->toBe([['2.000000', '10.000000', $a->id], ['2.000000', '12.000000', $a->id], ['1.000000', '20.000000', $b->id]])
        ->and(allLayers(5, 1))->toBe([['3.000000', '20.000000', $b->id], ['1.000000', '12.000000', $a->id], ['1.000000', '5.000000', $old->id]])
        ->and(allBalance(5, 2))->toBe(['5.000000', '64.000000'])
        ->and(allBalance(5, 1))->toBe(['5.000000', '77.000000'])
        ->and(fn() => allTransfer([new LineData(5, 1, 1, 1, batchId: $old->id)], 'TR-EXPIRED'))->toThrow(DomainException::class, 'expired batch')
        ->and(fn() => allTransfer([new LineData(5, 1, 1, 4, batchId: $b->id)], 'TR-SHORT'))->toThrow(DomainException::class)
        ->and(fn() => allTransfer([new LineData(5, 1, 1, 2, meta: ['batches' => [['batch_id' => $a->id, 'qty' => 1]]])], 'TR-SUM'))->toThrow(DomainException::class, 'batches')
        ->and(CostLayer::query()->where('is_negative', true)->exists())->toBeFalse();

    allReverse($transfer);
    expect(allLayers(5, 2))->toBe([])
        ->and(allLayers(5, 1))->toBe([['2.000000', '10.000000', $a->id], ['4.000000', '20.000000', $b->id], ['3.000000', '12.000000', $a->id], ['1.000000', '5.000000', $old->id]])
        ->and(allBalance(5, 1))->toBe(['10.000000', '141.000000']);
});

function allSerials(int ...$ids): void
{
    DB::table('inv_items')->where('id', 1)->update(['tracking' => json_encode(['serial_required_on_receipt' => true, 'serial_required_on_issue' => true])]);
    foreach ($ids as $id) {
        Serial::create(['id' => $id, 'item_id' => 1, 'serial_no' => "SN-{$id}", 'status' => 'in_stock']);
        allPost('purchase_receipt', [new LineData(1, 1, 1, 1, 10, unitCost: 4 + $id, serialId: $id)], "GR-SN-{$id}");
    }
}

function allSerialState(int $id): array
{
    return Serial::query()->findOrFail($id)->only(['status', 'warehouse_id', 'storage_location_id']);
}

it('transfers listed serials rack to rack and lets only the destination issue them', function (): void {
    allSerials(1, 2, 3);

    expect(fn() => allTransfer([new LineData(1, 1, 1, 2, 10, meta: ['serial_ids' => [1]])], 'TR-COUNT'))->toThrow(DomainException::class, 'serial')
        ->and(fn() => allTransfer([new LineData(1, 1, 1, 1, meta: ['serial_ids' => [1]])], 'TR-NO-RACK'))->toThrow(DomainException::class, 'serial')
        ->and(fn() => allTransfer([new LineData(1, 1, 1, 1, 10, meta: ['serial_ids' => [1], 'target_storage_location_id' => 10])], 'TR-BAD-RACK'))->toThrow(DomainException::class, 'storage location');

    allTransfer([new LineData(1, 1, 1, 2, 10, meta: ['serial_ids' => [1, 2], 'target_storage_location_id' => 20])]);

    expect(allSerialState(1))->toBe(['status' => 'in_stock', 'warehouse_id' => 2, 'storage_location_id' => 20])
        ->and(allBalance(1, 2, 20))->toBe(['2.000000', '11.000000'])
        ->and(fn() => allPost('goods_issue', [new LineData(1, 1, 1, 1, 10, serialId: 2)], 'GI-OLD'))->toThrow(DomainException::class, 'serial');

    allPost('goods_issue', [new LineData(1, 1, 2, 1, 20, serialId: 1)], 'GI-NEW', '2026-09-03');
    expect(allSerialState(1)['status'])->toBe('issued')
        ->and(allBalance(1, 2, 20)[0])->toBe('1.000000');
});

it('reverses a serial transfer, restoring the serial rows and layers', function (): void {
    allSerials(1, 2);
    $transfer = allTransfer([new LineData(1, 1, 1, 1, 10, serialId: 2, meta: ['target_storage_location_id' => 20])]);
    allReverse($transfer);

    expect(allSerialState(2))->toBe(['status' => 'in_stock', 'warehouse_id' => 1, 'storage_location_id' => 10])
        ->and(allBalance(1, 1))->toBe(['2.000000', '11.000000'])
        ->and(allBalance(1, 2))->toBe(['0.000000', '0.000000']);
});

it('transfers moving-average stock at the exact pool value and conserves value to the last 0.000001', function (): void {
    allPost('purchase_receipt', [new LineData(3, 1, 1, 3, totalCost: '10')], 'GR-AVG');

    $first = allTransfer([new LineData(3, 1, 1, 2)], 'TR-AVG-1');
    expect(allBalance(3, 2))->toBe(['2.000000', '6.666667'])
        ->and(allBalance(3, 1))->toBe(['1.000000', '3.333333']);

    $second = allTransfer([new LineData(3, 1, 1, 1)], 'TR-AVG-2');
    expect(allBalance(3, 1))->toBe(['0.000000', '0.000000'])
        ->and(allBalance(3, 2))->toBe(['3.000000', '10.000000']);

    // An average reversal is allowed while it is the pool's last movement.
    expect(fn() => allReverse($first))->toThrow(DomainException::class, 'Average');
    allReverse($second);
    expect(allBalance(3, 1))->toBe(['1.000000', '3.333333'])
        ->and(allBalance(3, 2))->toBe(['2.000000', '6.666667']);
});

it('transfers weighted-average stock at the batch-basis and period-basis issue value', function (string $basis, string $value): void {
    config(['inventory.costing.weighted_average.basis' => $basis]);
    allPost('purchase_receipt', [new LineData(4, 1, 1, 2, unitCost: 10)], 'GR-W1');
    allPost('purchase_receipt', [new LineData(4, 1, 1, 1, totalCost: '13')], 'GR-W2');
    allPost('goods_issue', [new LineData(4, 1, 1, 1)], 'GI-W', '2026-09-01');
    [, $before] = allBalance(4, 1);

    $transfer = allTransfer([new LineData(4, 1, 1, 1)]);
    [, $after] = allBalance(4, 1);

    expect(allBalance(4, 2))->toBe(['1.000000', $value])
        ->and(bcadd($after, allBalance(4, 2)[1], 6))->toBe($before);

    allReverse($transfer);
    expect(allBalance(4, 1))->toBe(['2.000000', $before])
        ->and(allBalance(4, 2))->toBe(['0.000000', '0.000000']);
})->with([
    // Batch basis: the open layers 1 x 10 + 1 x 13 average 11.5 after the FIFO-ordered issue.
    'batch' => ['batch', '11.500000'],
    // Period basis: (2 x 10 + 13) / 3 = 11 for every issue in the period.
    'period' => ['period', '11.000000'],
]);

it('transfers rack to rack inside one warehouse and between warehouses, and reverses it', function (): void {
    allPost('purchase_receipt', [new LineData(1, 1, 1, 3, 10, unitCost: 10), new LineData(1, 1, 1, 2, 11, unitCost: 20)], 'GR-RACK');

    $inside = allTransfer([new LineData(1, 1, 1, 2, 10, meta: ['target_storage_location_id' => 11])], 'TR-INSIDE', 1);
    expect(allBalance(1, 1, 10))->toBe(['1.000000', '10.000000'])
        ->and(allBalance(1, 1, 11))->toBe(['4.000000', '60.000000'])
        ->and(allBalance(1, 1))->toBe(['5.000000', '70.000000'])
        ->and(fn() => allTransfer([new LineData(1, 1, 1, 1, 10, meta: ['target_storage_location_id' => 10])], 'TR-SAME', 1))->toThrow(DomainException::class)
        ->and(fn() => allTransfer([new LineData(1, 1, 1, 2, 10, meta: ['target_storage_location_id' => 20])], 'TR-SHORT'))->toThrow(DomainException::class, 'storage location');

    // Warehouse costing scope: FIFO takes the warehouse's oldest layer (rack 10's 10.00), whichever rack ships.
    $between = allTransfer([new LineData(1, 1, 1, 1, 11, meta: ['target_storage_location_id' => 20])], 'TR-BETWEEN');
    expect(allBalance(1, 2, 20))->toBe(['1.000000', '10.000000']);

    allReverse($between);
    allReverse($inside);
    expect(allBalance(1, 1, 10))->toBe(['3.000000', '30.000000'])
        ->and(allBalance(1, 1, 11))->toBe(['2.000000', '40.000000'])
        ->and(allBalance(1, 2))->toBe(['0.000000', '0.000000']);
});

it('transfers between racks under rack costing scope with moving average', function (): void {
    config(['inventory.costing.scope' => 'rack']);
    allPost('purchase_receipt', [new LineData(3, 1, 1, 3, 10, totalCost: '10')], 'GR-RACK-AVG');

    $transfer = allTransfer([new LineData(3, 1, 1, 1, 10, meta: ['target_storage_location_id' => 20])]);
    expect(allBalance(3, 2, 20))->toBe(['1.000000', '3.333333'])
        ->and(allBalance(3, 1, 10))->toBe(['2.000000', '6.666667'])
        ->and(allLayers(3, 20, 'rack'))->toBe([['1.000000', '3.333333', null]]);

    allReverse($transfer);
    expect(allBalance(3, 1, 10))->toBe(['3.000000', '10.000000']);
});

it('counts serials directly: missing serials are a count loss, known ones found are received, others rejected', function (): void {
    allSerials(1, 2, 3, 4, 5);
    // Serial 4 was lost in an earlier count (counted 1, 2, 3, 5 at rack 10), so it may be found again.
    allPost('stock_count', [new LineData(1, 1, 1, 4, 10, meta: ['serial_ids' => [1, 2, 3, 5]])], 'COUNT-LOSE-4', '2026-09-01');
    allTransfer([new LineData(1, 1, 1, 1, 10, serialId: 5, meta: ['target_storage_location_id' => 20])], 'TR-5');
    Serial::create(['id' => 6, 'item_id' => 3, 'serial_no' => 'OTHER-ITEM', 'status' => 'in_stock']);
    $count = fn(array $serials, string $key) => allPost('stock_count', [new LineData(1, 1, 1, count($serials), 10, unitCost: 7, meta: ['serial_ids' => $serials])], $key, '2026-09-05');

    expect(fn() => $count([1, 99], 'COUNT-UNKNOWN'))->toThrow(DomainException::class, 'serial')
        ->and(fn() => $count([1, 6], 'COUNT-OTHER-ITEM'))->toThrow(DomainException::class, 'serial')
        ->and(fn() => $count([1, 5], 'COUNT-ELSEWHERE'))->toThrow(DomainException::class, 'in stock')
        ->and(fn() => allPost('stock_count', [new LineData(1, 1, 1, 3, 10, meta: ['serial_ids' => [1]])], 'COUNT-QTY'))->toThrow(DomainException::class, 'serial');

    // In stock at rack 10: 1, 2, 3. Counted 1 and 4 (lost earlier): 2 and 3 are lost, 4 is found.
    $document = $count([1, 4], 'COUNT-SN');
    $line = DocumentLine::query()->where('document_id', $document->id)->where('line_no', 1)->sole();

    expect($line->meta['_stock_count'])->toEqual(['counted_qty' => '2.000000', 'system_qty' => '3.000000', 'difference' => '-1.000000', 'missing_serial_ids' => [2, 3], 'found_serial_ids' => [4]])
        ->and(allSerialState(2)['status'])->toBe('lost')
        ->and(allSerialState(3)['status'])->toBe('lost')
        ->and(allSerialState(4))->toBe(['status' => 'in_stock', 'warehouse_id' => 1, 'storage_location_id' => 10])
        ->and(allSerialState(1))->toBe(['status' => 'in_stock', 'warehouse_id' => 1, 'storage_location_id' => 10])
        ->and(allBalance(1, 1, 10)[0])->toBe('2.000000');
});

it('counts a kit with serial-tracked components by their counted serials', function (): void {
    DB::table('inv_items')->insert(['id' => 10, 'sku' => 'KIT', 'name' => 'Kit', 'item_type' => 'kit', 'item_category_id' => 1, 'base_uom_id' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    app(InventoryManager::class)->defineKit(10, [['item_id' => 1, 'qty' => 1, 'uom_id' => 1], ['item_id' => 3, 'qty' => 1, 'uom_id' => 1]]);
    allSerials(1, 2, 3);
    allPost('purchase_receipt', [new LineData(3, 1, 1, 3, 10, unitCost: 2)], 'GR-3');
    $kitCount = fn(array $serials, string $key) => allPost('stock_count', [new LineData(10, 1, 1, 2, 10, meta: ['mode' => 'replace', 'components' => [['item_id' => 1, 'serial_ids' => $serials]]])], $key, '2026-09-05');

    expect(fn() => $kitCount([1, 99], 'KIT-UNKNOWN'))->toThrow(DomainException::class, 'serial')
        ->and(fn() => $kitCount([1], 'KIT-SHORT'))->toThrow(DomainException::class, 'serial');

    $document = $kitCount([1, 2], 'KIT-COUNT');
    $component = fn(int $itemId) => DocumentLine::query()->where('document_id', $document->id)->where('item_id', $itemId)
        ->get()->first(fn(DocumentLine $line): bool => isset($line->meta['_stock_count']));

    expect($component(1)->meta['_stock_count'])->toEqual(['counted_qty' => '2.000000', 'system_qty' => '3.000000', 'difference' => '-1.000000', 'missing_serial_ids' => [3], 'found_serial_ids' => []])
        ->and($component(3)->meta['_stock_count']['difference'])->toBe('-1.000000')
        ->and(allSerialState(3)['status'])->toBe('lost')
        ->and(allSerialState(1)['status'])->toBe('in_stock');
});

it('does not resurrect a sold or reversed serial in a count; only a serial lost in a count can be found', function (): void {
    allSerials(1, 2, 3);
    allPost('goods_issue', [new LineData(1, 1, 1, 1, 10, serialId: 1)], 'GI-SOLD');
    $receipt = Document::query()->where('external_id', 'GR-SN-3')->sole();
    allReverse($receipt);
    $count = fn(array $serials, string $key) => allPost('stock_count', [new LineData(1, 1, 1, count($serials), 10, unitCost: 7, meta: ['serial_ids' => $serials])], $key, '2026-09-05');

    expect(fn() => $count([1, 2], 'COUNT-SOLD'))->toThrow(DomainException::class, 'not lost in a stock count')
        ->and(fn() => $count([2, 3], 'COUNT-REVERSED'))->toThrow(DomainException::class, 'not lost in a stock count')
        ->and(allSerialState(1)['status'])->toBe('issued');

    // Lost in one count, found in the next; reversing nothing else is needed for the states to line up.
    $count([], 'COUNT-LOSE-2');
    expect(allSerialState(2)['status'])->toBe('lost');
    $count([2], 'COUNT-FIND-2');
    expect(allSerialState(2))->toBe(['status' => 'in_stock', 'warehouse_id' => 1, 'storage_location_id' => 10]);
});

it('rejects a rack-level serial count while serials of the item have no rack in that warehouse', function (): void {
    allSerials(1, 2);
    Serial::create(['id' => 3, 'item_id' => 1, 'serial_no' => 'SN-3', 'status' => 'in_stock']);
    allPost('purchase_receipt', [new LineData(1, 1, 1, 1, unitCost: 9, serialId: 3)], 'GR-SN-3-NO-RACK');

    expect(fn() => allPost('stock_count', [new LineData(1, 1, 1, 2, 10, meta: ['serial_ids' => [1, 2]])], 'COUNT-RACK', '2026-09-05'))
        ->toThrow(DomainException::class, 'count it at warehouse level');

    // At warehouse level every serial in the warehouse counts: 3 (no rack) is missing.
    $document = allPost('stock_count', [new LineData(1, 1, 1, 2, meta: ['serial_ids' => [1, 2]])], 'COUNT-WH', '2026-09-05');
    expect(DocumentLine::query()->where('document_id', $document->id)->where('line_no', 1)->sole()->meta['_stock_count']['missing_serial_ids'])->toBe([3])
        ->and(allSerialState(3)['status'])->toBe('lost');
});

it('settles negative layers at the destination when a transfer arrives, like a receipt', function (): void {
    config(['inventory.policies.negative_stock' => ['mode' => 'allow', 'applies_to' => ['goods_issue']]]);
    allPost('purchase_receipt', [new LineData(1, 1, 2, 1, unitCost: 10)], 'GR-W2');
    allPost('goods_issue', [new LineData(1, 1, 2, 3)], 'GI-W2-NEG');
    allPost('purchase_receipt', [new LineData(1, 1, 1, 3, unitCost: 20)], 'GR-W1');

    $transfer = allTransfer([new LineData(1, 1, 1, 3)]);
    $in = StockLedger::query()->whereIn('document_line_id', $transfer->lines()->select('id'))->where('direction', 'in')->sole();
    $adjustment = \ESolution\Inventory\Models\CostAdjustment::query()->sole();

    expect($in->amount)->toBe('60.000000')
        ->and(CostLayer::query()->where('is_negative', true)->sole()->remaining_qty)->toBe('0.000000')
        ->and([$adjustment->settled_qty, $adjustment->provisional_unit_cost, $adjustment->actual_unit_cost, $adjustment->amount_delta])
        ->toBe(['2.000000', '10.000000', '20.000000', '20.000000'])
        ->and(allLayers(1, 2))->toBe([['1.000000', '20.000000', null]])
        ->and(allBalance(1, 2)[0])->toBe('1.000000');
});

it('backfills lost for issued serials whose last movement was a count loss', function (): void {
    allSerials(1, 2);
    allPost('goods_issue', [new LineData(1, 1, 1, 1, 10, serialId: 1)], 'GI-SOLD');
    allPost('stock_count', [new LineData(1, 1, 1, 0, 10, meta: ['serial_ids' => []])], 'COUNT-LOSE', '2026-09-05');
    // Data written before 4.3.0 marked a count loss `issued`.
    Serial::query()->whereKey(2)->update(['status' => 'issued']);

    (require dirname(__DIR__, 2) . '/database/migrations/2026_12_27_000015_mark_count_lost_inv_serials.php')->up();

    expect(allSerialState(1)['status'])->toBe('issued')
        ->and(allSerialState(2)['status'])->toBe('lost');
});
