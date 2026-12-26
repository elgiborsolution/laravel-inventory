<?php

use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\DTO\ReversalRequest;
use ESolution\Inventory\DTO\TransferData;
use ESolution\Inventory\Enums\DocumentStatus;
use ESolution\Inventory\Models\CostLayer;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Models\StockLedger;
use ESolution\Inventory\Services\InventoryManager;
use ESolution\Inventory\Support\Decimal;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->installInventorySchema();
    DB::table('inv_organizations')->insert([
        'id' => 2, 'type' => 'warehouse', 'code' => 'BRANCH', 'name' => 'Branch',
        'created_at' => now(), 'updated_at' => now(),
    ]);
});

function tentTransfer(float $qty = 3, string $key = 'TENT-1'): TransferData
{
    return new TransferData(1, 2, '2026-09-30', $key, [new LineData(1, 1, 1, $qty)], 'tent_schedule', '10');
}

it('transfers FIFO slices without changing total inventory value and retries once', function (): void {
    $this->postReceipt(2, 10);
    $this->postReceipt(4, 20, externalId: 'SECOND');
    $manager = app(InventoryManager::class);
    $transfer = $manager->transfer(tentTransfer());
    expect($manager->transfer(tentTransfer())->id)->toBe($transfer->id)
        ->and($manager->availability(1, 1)->onHandQty)->toBe('3.000000')
        ->and($manager->availability(1, 2)->onHandQty)->toBe('3.000000')
        ->and((float) DB::table('inv_stock_cards')->where('scope_id', 1)->value('running_value'))->toBe(60.0)
        ->and((float) DB::table('inv_stock_cards')->where('scope_id', 2)->value('running_value'))->toBe(40.0)
        ->and(CostLayer::where('scope_id', 2)->orderBy('id')->pluck('unit_cost')->map(fn($v) => (float) $v)->all())->toBe([10.0, 20.0])
        ->and(StockLedger::whereIn('document_line_id', $transfer->lines()->select('id'))->count())->toBe(4);
    expect(fn() => $manager->transfer(tentTransfer(4)))->toThrow(DomainException::class);
});

it('reverses a transfer exactly and prevents a second reversal', function (): void {
    $this->postReceipt(2, 10);
    $this->postReceipt(4, 20, externalId: 'SECOND');
    $manager = app(InventoryManager::class);
    $transfer = $manager->transfer(tentTransfer());
    $originalLedger = StockLedger::orderBy('id')->get()->toArray();
    $request = new ReversalRequest($transfer->id, 'Cancel schedule');
    $reversal = $manager->reverse($request);
    expect($manager->reverse($request)->id)->toBe($reversal->id)
        ->and($transfer->fresh()->status)->toBe(DocumentStatus::REVERSED)
        ->and($manager->availability(1, 1)->onHandQty)->toBe('6.000000')
        ->and($manager->availability(1, 2)->onHandQty)->toBe('0.000000')
        ->and((float) DB::table('inv_stock_cards')->where('scope_id', 1)->value('running_value'))->toBe(100.0)
        ->and((float) DB::table('inv_stock_cards')->where('scope_id', 2)->value('running_value'))->toBe(0.0)
        ->and(StockLedger::orderBy('id')->limit(count($originalLedger))->get()->toArray())->toBe($originalLedger);
    expect(fn() => $manager->reverse(new ReversalRequest($transfer->id, 'Other', 'another-key')))->toThrow(DomainException::class);
    expect(fn() => $manager->reverse(new ReversalRequest($reversal->id, 'Reverse reversal')))->toThrow(DomainException::class);
});

it('blocks cancellation after damage and allows it after damage reversal', function (): void {
    $this->postReceipt(8, 10);
    $manager = app(InventoryManager::class);
    $transfer = $manager->transfer(tentTransfer());
    $damage = $manager->post(new DocumentData('scrap', 1, '2026-09-30', [new LineData(1, 1, 2, 1)], 'DAMAGE-1'));
    $count = Document::count();
    expect(fn() => $manager->reverse(new ReversalRequest($transfer->id, 'Cancel')))->toThrow(DomainException::class)
        ->and(Document::count())->toBe($count)
        ->and($transfer->fresh()->status)->toBe(DocumentStatus::POSTED)
        ->and($manager->availability(1, 2)->onHandQty)->toBe('2.000000');
    $manager->reverse(new ReversalRequest($damage->id, 'Correct damage'));
    $manager->reverse(new ReversalRequest($transfer->id, 'Cancel'));
    expect($manager->availability(1, 1)->onHandQty)->toBe('8.000000');
});

it('reverses purchase receipts including blended bonus cost', function (): void {
    $receipt = $this->postReceipt(4, 15, 2);
    $manager = app(InventoryManager::class);
    $manager->reverse(new ReversalRequest($receipt->id, 'Wrong receipt'));
    expect($manager->availability(1, 1)->onHandQty)->toBe('0.000000')
        ->and((float) CostLayer::sum('remaining_qty'))->toBe(0.0)
        ->and((float) DB::table('inv_stock_cards')->value('running_value'))->toBe(0.0);
});

it('rolls back all transfer legs when a later line lacks stock', function (): void {
    $this->postReceipt(5, 10);
    $manager = app(InventoryManager::class);
    $input = new TransferData(1, 2, '2026-09-30', 'MULTI', [new LineData(1, 1, 1, 3), new LineData(1, 1, 1, 3)]);
    expect(fn() => $manager->transfer($input))->toThrow(DomainException::class)
        ->and(Document::count())->toBe(1)
        ->and(StockLedger::count())->toBe(1)
        ->and($manager->availability(1, 1)->onHandQty)->toBe('5.000000')
        ->and($manager->availability(1, 2)->onHandQty)->toBe('0.000000');
});

it('rolls back a schedule correction if its replacement fails', function (): void {
    $this->postReceipt(5, 10);
    $manager = app(InventoryManager::class);
    $transfer = $manager->transfer(tentTransfer());
    expect(fn() => DB::transaction(function () use ($manager, $transfer): void {
        $manager->reverse(new ReversalRequest($transfer->id, 'Edit'));
        $manager->transfer(tentTransfer(6, 'REVISION-2'));
    }))->toThrow(DomainException::class)
        ->and($transfer->fresh()->status)->toBe(DocumentStatus::POSTED)
        ->and(Document::whereNotNull('reversal_of_id')->count())->toBe(0)
        ->and($manager->availability(1, 2)->onHandQty)->toBe('3.000000');
});

it('protects reservations when transferring and reversing receipts', function (): void {
    $receipt = $this->postReceipt(5, 10);
    $manager = app(InventoryManager::class);
    $manager->reserve(1, 4, 1, 'sales_order', '1');
    expect(fn() => $manager->transfer(tentTransfer()))->toThrow(DomainException::class);
    expect(fn() => $manager->reverse(new ReversalRequest($receipt->id, 'Cancel')))->toThrow(DomainException::class);
    expect($manager->availability(1, 1)->onHandQty)->toBe('5.000000');
});

it('fails closed for a non-stock or inactive item', function (): void {
    $this->postReceipt();
    DB::table('inv_items')->insert(['id' => 7, 'sku' => 'SVC', 'name' => 'Service', 'item_type' => 'service', 'item_category_id' => 1, 'base_uom_id' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    expect(fn() => app(InventoryManager::class)->transfer(new TransferData(1, 2, '2026-09-30', 'SVC', [new LineData(7, 1, 1, 1)])))->toThrow(DomainException::class, 'stock item');
    DB::table('inv_items')->where('id', 1)->update(['is_active' => false]);
    expect(fn() => app(InventoryManager::class)->transfer(tentTransfer()))->toThrow(DomainException::class, 'stock item');
    expect(Document::count())->toBe(1);
});

it('rejects invalid warehouses quantities tracking and UOM', function (string $case): void {
    $this->postReceipt();
    $input = match ($case) {
        'same warehouse' => new TransferData(1, 1, '2026-09-30', 'BAD', [new LineData(1, 1, 1, 1)]),
        'negative' => tentTransfer(-1),
        'precision' => tentTransfer(0.0000001),
        'uom' => new TransferData(1, 2, '2026-09-30', 'BAD', [new LineData(1, 99, 1, 1)]),
        'unknown serial' => new TransferData(1, 2, '2026-09-30', 'BAD', [new LineData(1, 1, 1, 1, serialId: 1)]),
        'serial and batches' => new TransferData(1, 2, '2026-09-30', 'BAD', [new LineData(1, 1, 1, 1, meta: ['serial_ids' => [1], 'batches' => [['batch_id' => 1, 'qty' => 1]]])]),
        'unknown meta' => new TransferData(1, 2, '2026-09-30', 'BAD', [new LineData(1, 1, 1, 1, meta: ['disposition' => 'x'])]),
    };
    expect(fn() => app(InventoryManager::class)->transfer($input))->toThrow(DomainException::class)
        ->and(Document::count())->toBe(1);
})->with(['same warehouse', 'negative', 'precision', 'uom', 'unknown serial', 'serial and batches', 'unknown meta']);

it('reverses rack-scoped average-cost and batch-tracked documents exactly and rejects average reversals after a later movement', function (string $method): void {
    config(['inventory.costing.scope' => 'rack', 'inventory.costing.default_method' => $method]);
    DB::table('inv_storage_locations')->insert([
        'id' => 10, 'organization_id' => 1, 'type' => 'rack', 'code' => 'R-10', 'name' => 'R10', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('inv_items')->where('id', 1)->update(['tracking' => json_encode(['batch_required_on_receipt' => true])]);
    DB::table('inv_batches')->insert(['id' => 70, 'item_id' => 1, 'batch_no' => 'B70', 'status' => 'available', 'created_at' => now(), 'updated_at' => now()]);
    $post = fn(string $type, float $qty, ?float $cost, string $key) => app(InventoryManager::class)->post(new DocumentData(
        $type,
        1,
        '2026-09-01',
        [new LineData(1, 1, 1, $qty, 10, unitCost: $cost, batchId: 70)],
        $key,
    ));
    $post('purchase_receipt', 10, 40, 'REV-AVG-1');
    $second = $post('purchase_receipt', 10, 60, 'REV-AVG-2');
    $issue = $post('goods_issue', 4, null, 'REV-AVG-GI');
    $balance = fn() => app(InventoryManager::class)->valuation('rack', 10, 1)[0];

    $before = $balance();
    $reversal = app(InventoryManager::class)->reverse(new ReversalRequest($issue->id, 'Wrong quantity'));
    expect($reversal->reversal_of_id)->toBe($issue->id)
        ->and($balance())->toBe(['item_id' => 1, 'qty' => Decimal::add($before['qty'], 4), 'value' => '1000.000000'])
        ->and(DB::table('inv_stock_ledgers')->where('document_line_id', $reversal->lines()->value('id'))->value('storage_location_id'))->toBe(10);

    // An issue sits between receipt 2 and its reversal. FIFO restores receipt 2's untouched layer exactly;
    // average methods re-averaged the pool, so the reversal is rejected (correct with an adjustment instead).
    $reverseSecond = fn() => app(InventoryManager::class)->reverse(new ReversalRequest($second->id, 'Duplicate receipt'));
    if ($method === 'fifo') {
        $reverseSecond();
        expect($balance())->toBe(['item_id' => 1, 'qty' => '10.000000', 'value' => '400.000000'])
            ->and($second->fresh()->status->value)->toBe('reversed');
    } else {
        expect($reverseSecond)->toThrow(DomainException::class, 'has moved since')
            ->and($balance())->toBe(['item_id' => 1, 'qty' => '20.000000', 'value' => '1000.000000'])
            ->and($second->fresh()->status->value)->toBe('posted');
    }
    expect($issue->fresh()->status->value)->toBe('reversed');
})->with(['moving_average', 'weighted_average', 'fifo']);
