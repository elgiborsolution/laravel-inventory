<?php

use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\DTO\ReversalRequest;
use ESolution\Inventory\DTO\TransferData;
use ESolution\Inventory\Models\CostLayer;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Models\DocumentLine;
use ESolution\Inventory\Models\StockLedger;
use ESolution\Inventory\Services\InventoryManager;
use ESolution\Inventory\Support\Decimal;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->installInventorySchema();
});

function exactPost(string $type, LineData $line, string $key): Document
{
    return app(InventoryManager::class)->post(new DocumentData($type, 1, '2026-08-31', [$line], $key));
}

function exactAmount(Document $document): string
{
    return Decimal::sum(StockLedger::query()->whereIn('document_line_id', $document->lines()->select('id'))->pluck('amount'));
}

it('books an exact total cost and a FIFO issue of the whole layer returns it exactly', function (): void {
    $receipt = exactPost('purchase_receipt', new LineData(1, 1, 1, 3, totalCost: '100'), 'GR-EXACT');
    exactPost('purchase_receipt', new LineData(1, 1, 1, 1, unitCost: 7), 'GR-LATER');
    $issue = exactPost('goods_issue', new LineData(1, 1, 1, 3), 'GI-EXACT');

    expect(exactAmount($receipt))->toBe('100.000000')
        ->and(Decimal::of(DocumentLine::query()->where('document_id', $receipt->id)->value('unit_cost')))->toBe('33.333333')
        ->and(exactAmount($issue))->toBe('100.000000');
});

it('keeps a FIFO layer exact when it is consumed in slices', function (): void {
    exactPost('purchase_receipt', new LineData(1, 1, 1, 3, totalCost: '100'), 'GR-EXACT');
    exactPost('purchase_receipt', new LineData(1, 1, 1, 1, unitCost: 7), 'GR-LATER');
    $first = exactPost('goods_issue', new LineData(1, 1, 1, 1), 'GI-1');
    $rest = exactPost('goods_issue', new LineData(1, 1, 1, 2), 'GI-2');

    expect(Decimal::add(exactAmount($first), exactAmount($rest)))->toBe('100.000000');
});

it('empties a moving average pool at exactly the received total', function (): void {
    config(['inventory.costing.default_method' => 'moving_average']);
    exactPost('purchase_receipt', new LineData(1, 1, 1, 3, totalCost: '100'), 'GR-EXACT');

    expect(exactAmount(exactPost('goods_issue', new LineData(1, 1, 1, 3), 'GI-EXACT')))->toBe('100.000000');
});

it('rejects a negative, invalid, inconsistent or outbound total cost', function (): void {
    exactPost('purchase_receipt', new LineData(1, 1, 1, 5, unitCost: 10), 'GR-STOCK');

    expect(fn() => exactPost('purchase_receipt', new LineData(1, 1, 1, 3, totalCost: '-1'), 'GR-NEG'))
        ->toThrow(DomainException::class, 'Total cost')
        ->and(fn() => exactPost('purchase_receipt', new LineData(1, 1, 1, 3, totalCost: '1e2'), 'GR-SCI'))
        ->toThrow(DomainException::class, 'Total cost')
        ->and(fn() => exactPost('purchase_receipt', new LineData(1, 1, 1, 3, unitCost: 40, totalCost: '100'), 'GR-MISMATCH'))
        ->toThrow(DomainException::class, 'Total cost')
        ->and(fn() => exactPost('goods_issue', new LineData(1, 1, 1, 1, totalCost: '10'), 'GI-TOTAL'))
        ->toThrow(DomainException::class, 'Total cost')
        ->and(DB::table('inv_documents')->count())->toBe(1);
});

it('hashes the total cost canonically and leaves hashes without it unchanged', function (): void {
    $id = exactPost('purchase_receipt', new LineData(1, 1, 1, 3, totalCost: '100'), 'GR-HASH')->id;

    expect(exactPost('purchase_receipt', new LineData(1, 1, 1, 3, totalCost: 100.0), 'GR-HASH')->id)->toBe($id)
        ->and(fn() => exactPost('purchase_receipt', new LineData(1, 1, 1, 3, totalCost: '100.000001'), 'GR-HASH'))
        ->toThrow(DomainException::class, 'different payload')
        ->and((new LineData(1, 1, 1, 3, unitCost: 4))->jsonSerialize())->not->toHaveKey('totalCost');
});

it('reverses an exact-total receipt to a zero value', function (): void {
    $receipt = exactPost('purchase_receipt', new LineData(1, 1, 1, 3, totalCost: '100'), 'GR-EXACT');
    $reversal = app(InventoryManager::class)->reverse(new ReversalRequest($receipt->id, 'wrong supplier'));

    expect(exactAmount($reversal))->toBe('100.000000');
});

it('carries the exact outbound value of a transfer to the destination', function (): void {
    DB::table('inv_organizations')->insert(['id' => 2, 'type' => 'warehouse', 'code' => 'BRANCH', 'name' => 'Branch']);
    exactPost('purchase_receipt', new LineData(1, 1, 1, 3, totalCost: '100'), 'GR-EXACT');
    exactPost('purchase_receipt', new LineData(1, 1, 1, 1, unitCost: 7), 'GR-LATER');
    app(InventoryManager::class)->transfer(new TransferData(1, 2, '2026-09-01', 'TR-EXACT', [new LineData(1, 1, 1, 3)]));
    $value = fn(int $warehouseId): string => StockLedger::signedTotals(StockLedger::query()->where('warehouse_id', $warehouseId))[1];

    expect($value(2))->toBe('100.000000')
        ->and($value(1))->toBe('7.000000')
        ->and(exactAmount(exactPost('goods_issue', new LineData(1, 1, 2, 3), 'GI-BRANCH')))->toBe('100.000000');
});

it('values batch-basis weighted average issues from the exact layer value, the last taking the remainder', function (): void {
    config(['inventory.costing.default_method' => 'weighted_average', 'inventory.costing.weighted_average.basis' => 'batch']);
    DB::table('inv_items')->where('id', 1)->update(['tracking' => json_encode(['batch_required_on_receipt' => true])]);
    DB::table('inv_batches')->insert([
        ['id' => 71, 'item_id' => 1, 'batch_no' => 'B71', 'status' => 'available', 'created_at' => now(), 'updated_at' => now()],
        ['id' => 72, 'item_id' => 1, 'batch_no' => 'B72', 'status' => 'available', 'created_at' => now(), 'updated_at' => now()],
    ]);
    exactPost('purchase_receipt', new LineData(1, 1, 1, 3, batchId: 71, totalCost: '100'), 'GR-B71');
    // Another batch keeps the warehouse pool non-empty, so only the batch pool empties.
    exactPost('purchase_receipt', new LineData(1, 1, 1, 1, unitCost: 7, batchId: 72), 'GR-B72');
    $amounts = array_map(
        fn(int $n): string => exactAmount(exactPost('goods_issue', new LineData(1, 1, 1, 1, batchId: 71), "GI-B71-{$n}")),
        [1, 2, 3],
    );

    expect(Decimal::sum($amounts))->toBe('100.000000');
});

function exactBatches(int ...$ids): void
{
    config(['inventory.costing.default_method' => 'weighted_average', 'inventory.costing.weighted_average.basis' => 'batch']);
    DB::table('inv_items')->where('id', 1)->update(['tracking' => json_encode(['batch_required_on_receipt' => true])]);
    foreach ($ids as $id) {
        DB::table('inv_batches')->insert(['id' => $id, 'item_id' => 1, 'batch_no' => "B{$id}", 'status' => 'available', 'created_at' => now(), 'updated_at' => now()]);
    }
}

/** @return array{string, string} remaining quantity and value of one batch's cost layers */
function exactBatchPool(int $batchId): array
{
    $layers = CostLayer::query()->where('batch_id', $batchId)->get();

    return [Decimal::sum($layers->pluck('remaining_qty')), Decimal::sum($layers->map(fn(CostLayer $layer): string => $layer->remainingValue()))];
}

it('empties a batch-basis weighted average batch at exactly zero value when its layers had different costs', function (): void {
    exactBatches(70, 71);
    exactPost('purchase_receipt', new LineData(1, 1, 1, 1, unitCost: 1, batchId: 70), 'GR-70-A');
    exactPost('purchase_receipt', new LineData(1, 1, 1, 1, unitCost: 3, batchId: 70), 'GR-70-B');
    exactPost('purchase_receipt', new LineData(1, 1, 1, 1, unitCost: 10, batchId: 71), 'GR-71');
    $first = exactPost('goods_issue', new LineData(1, 1, 1, 1, batchId: 70), 'GI-70-1');
    $last = exactPost('goods_issue', new LineData(1, 1, 1, 1, batchId: 70), 'GI-70-2');

    expect(exactAmount($first))->toBe('2.000000')
        ->and(exactAmount($last))->toBe('2.000000')
        ->and(exactBatchPool(70))->toBe(['0.000000', '0.000000'])
        ->and(exactAmount(exactPost('goods_issue', new LineData(1, 1, 1, 1, batchId: 71), 'GI-71')))->toBe('10.000000');
});

it('keeps every batch-basis weighted average batch non-negative and at zero value when empty (property)', function (): void {
    exactBatches(81, 82);
    mt_srand(20261226);
    $held = [81 => 0, 82 => 0];
    for ($step = 1; $step <= 40; $step++) {
        $batch = mt_rand(0, 1) === 0 ? 81 : 82;
        if ($held[$batch] === 0 || mt_rand(0, 2) === 0) {
            $qty = mt_rand(1, 4);
            $line = mt_rand(0, 1) === 0
                ? new LineData(1, 1, 1, $qty, unitCost: Decimal::div(mt_rand(1, 100000), 7), batchId: $batch)
                : new LineData(1, 1, 1, $qty, batchId: $batch, totalCost: Decimal::div(mt_rand(1, 100000), 3));
            exactPost('purchase_receipt', $line, "P-{$step}");
            $held[$batch] += $qty;
        } else {
            $qty = mt_rand(0, 2) === 0 ? $held[$batch] : mt_rand(1, $held[$batch]);
            exactPost('goods_issue', new LineData(1, 1, 1, $qty, batchId: $batch), "I-{$step}");
            $held[$batch] -= $qty;
        }
        foreach ([81, 82] as $id) {
            [$qty, $value] = exactBatchPool($id);
            expect(Decimal::cmp($qty, $held[$id]))->toBe(0, "step {$step} batch {$id} qty")
                ->and(Decimal::cmp($value, 0))->toBeGreaterThanOrEqual(0, "step {$step} batch {$id} value {$value}");
            if ($held[$id] === 0) {
                expect($value)->toBe('0.000000', "step {$step} batch {$id} empty");
            }
        }
    }
    expect(StockLedger::query()->get()->every(fn(StockLedger $entry): bool => Decimal::cmp($entry->amount, 0) >= 0))->toBeTrue();
});

it('never books a negative FIFO amount for sub-micro unit costs', function (): void {
    exactPost('purchase_receipt', new LineData(1, 1, 1, 10, totalCost: '0.000005'), 'GR-MICRO');
    exactPost('purchase_receipt', new LineData(1, 1, 1, 1, unitCost: 7), 'GR-LATER');
    $first = exactPost('goods_issue', new LineData(1, 1, 1, 9), 'GI-MICRO-1');
    $last = exactPost('goods_issue', new LineData(1, 1, 1, 1), 'GI-MICRO-2');

    expect(exactAmount($first))->toBe('0.000005')
        ->and(exactAmount($last))->toBe('0.000000');
});

it('never books a negative FIFO amount on a layer skewed by earlier average costing', function (): void {
    config(['inventory.costing.default_method' => 'moving_average']);
    exactPost('purchase_receipt', new LineData(1, 1, 1, 2, unitCost: 1), 'GR-AVG-A');
    exactPost('purchase_receipt', new LineData(1, 1, 1, 2, unitCost: 5), 'GR-AVG-B');
    // Average 3 booked against the first layer leaves it at qty 1 with value -1.
    exactPost('goods_issue', new LineData(1, 1, 1, 1), 'GI-AVG');
    config(['inventory.costing.default_method' => 'fifo']);
    $issue = exactPost('goods_issue', new LineData(1, 1, 1, 1), 'GI-FIFO');

    expect(Decimal::cmp(exactAmount($issue), 0))->toBeGreaterThanOrEqual(0);
});
