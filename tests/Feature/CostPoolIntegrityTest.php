<?php

use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\DTO\ReversalRequest;
use ESolution\Inventory\Models\PolicyOverride;
use ESolution\Inventory\Models\StockLedger;
use ESolution\Inventory\Services\InventoryManager;
use Illuminate\Support\Facades\DB;

// Regression tests for the PR #19 review: one cost pool must use one costing method, and an
// emptied pool must never keep value.

beforeEach(function (): void {
    $this->installInventorySchema();
    DB::table('inv_storage_locations')->insert([
        'id' => 10, 'organization_id' => 1, 'type' => 'rack', 'code' => 'R-10', 'name' => 'R10', 'created_at' => now(), 'updated_at' => now(),
    ]);
});

function poolPost(string $type, float $qty, ?float $cost, string $key, ?int $rack = null): void
{
    app(InventoryManager::class)->post(new DocumentData($type, 1, '2026-09-01', [new LineData(1, 1, 1, $qty, $rack, unitCost: $cost)], $key));
}

/** Every cost pool (warehouse or rack) holding zero quantity holds zero value. */
function assertEmptyPoolsHaveNoValue(): void
{
    foreach ([['warehouse', 1], ['rack', 10]] as [$scope, $id]) {
        foreach (app(InventoryManager::class)->valuation($scope, $id) as $row) {
            if (abs($row['qty']) < 0.0000001) {
                expect(abs($row['value']))->toBeLessThan(0.000001, "{$scope} {$id} has qty 0 but value {$row['value']}");
            }
        }
    }
}

test('a rack costing override cannot mix methods inside a warehouse cost pool', function (): void {
    config(['inventory.costing.scope' => 'warehouse', 'inventory.costing.default_method' => 'fifo']);

    expect(fn() => PolicyOverride::create(['policy_type' => 'costing', 'item_id' => null, 'location_id' => 10, 'value' => ['method' => 'moving_average']]))
        ->toThrow(DomainException::class, 'inventory.costing.scope = rack');

    // A row that bypassed the model guard (e.g. written while the scope was rack) fails closed.
    poolPost('purchase_receipt', 1, 1, 'MIX-1', 10);
    poolPost('purchase_receipt', 1, 100, 'MIX-2', 10);
    DB::table('inv_policy_overrides')->insert(['policy_type' => 'costing', 'location_id' => 10, 'value' => json_encode(['method' => 'moving_average']), 'created_at' => now(), 'updated_at' => now()]);
    expect(fn() => poolPost('goods_issue', 1, null, 'MIX-GI-RACK', 10))->toThrow(DomainException::class, 'inventory.costing.scope = rack');
    poolPost('goods_issue', 1, null, 'MIX-GI-WH');
    expect(fn() => poolPost('goods_issue', 1, null, 'MIX-GI-RACK-2', 10))->toThrow(DomainException::class);
    expect(app(InventoryManager::class)->valuation('warehouse', 1, 1)[0])->toBe(['item_id' => 1, 'qty' => '1.000000', 'value' => '100.000000']);

    assertEmptyPoolsHaveNoValue();
    $this->artisan('inventory:validate-config')->expectsOutputToContain('inventory.costing.scope = rack')->assertFailed();
});

test('rack costing overrides apply when each rack is its own cost pool', function (): void {
    config(['inventory.costing.scope' => 'rack', 'inventory.costing.default_method' => 'fifo']);
    PolicyOverride::create(['policy_type' => 'costing', 'item_id' => null, 'location_id' => 10, 'value' => ['method' => 'moving_average']]);
    poolPost('purchase_receipt', 1, 1, 'RACK-1', 10);
    poolPost('purchase_receipt', 1, 100, 'RACK-2', 10);
    poolPost('goods_issue', 1, null, 'RACK-GI-1', 10);
    poolPost('goods_issue', 1, null, 'RACK-GI-2', 10);

    expect((float) StockLedger::query()->where('direction', 'out')->sum('amount'))->toBe(101.0);
    assertEmptyPoolsHaveNoValue();
    $this->artisan('inventory:validate-config')->assertSuccessful();
});

test('an average-costed receipt cannot be reversed after a later movement re-averaged its pool', function (string $method): void {
    config(['inventory.costing.default_method' => $method]);
    poolPost('purchase_receipt', 1, 1, 'AVG-1');
    poolPost('purchase_receipt', 1, 100, 'AVG-2');
    $second = DB::table('inv_documents')->where('external_id', 'AVG-2')->value('id');
    poolPost('goods_issue', 1, null, 'AVG-GI');

    expect(fn() => app(InventoryManager::class)->reverse(new ReversalRequest((int) $second, 'Duplicate receipt')))
        ->toThrow(DomainException::class, 'has moved since');

    expect(app(InventoryManager::class)->valuation('warehouse', 1, 1)[0])->toBe(['item_id' => 1, 'qty' => '1.000000', 'value' => '50.500000']);
    poolPost('goods_issue', 1, null, 'AVG-GI-2');
    assertEmptyPoolsHaveNoValue();
})->with(['moving_average', 'weighted_average']);

test('weighted average period basis ignores reversed receipts and reversal movements', function (): void {
    config(['inventory.costing.default_method' => 'weighted_average', 'inventory.costing.weighted_average.basis' => 'period']);
    poolPost('purchase_receipt', 10, 10, 'WA-1');
    poolPost('purchase_receipt', 10, 20, 'WA-2');
    app(InventoryManager::class)->reverse(new ReversalRequest((int) DB::table('inv_documents')->where('external_id', 'WA-2')->value('id'), 'Wrong supplier'));
    poolPost('goods_issue', 5, null, 'WA-GI');

    // Only WA-1 is a genuine receipt: 5 x 10.
    expect((float) StockLedger::query()->whereIn('document_line_id', DB::table('inv_document_lines')->whereIn('document_id', DB::table('inv_documents')->where('external_id', 'WA-GI')->select('id'))->select('id'))->sum('amount'))->toBe(50.0);
    poolPost('goods_issue', 5, null, 'WA-GI-2');
    assertEmptyPoolsHaveNoValue();
});

test('posting locks the warehouses of all its lines in ascending id order', function (): void {
    DB::table('inv_organizations')->insert(['id' => 2, 'type' => 'warehouse', 'code' => 'WH-02', 'name' => 'Second', 'created_at' => now(), 'updated_at' => now()]);
    $manager = app(InventoryManager::class);
    $manager->post(new DocumentData('purchase_receipt', 1, '2026-09-01', [new LineData(1, 1, 2, 5, unitCost: 1), new LineData(1, 1, 1, 5, unitCost: 1)], 'LOCK-GR'));

    $locked = [];
    DB::listen(function ($query) use (&$locked): void {
        if (str_contains($query->sql, 'inv_organizations') && str_starts_with(strtolower($query->sql), 'select')) {
            $locked[] = array_map('intval', $query->bindings);
        }
    });
    $manager->post(new DocumentData('goods_issue', 1, '2026-09-01', [new LineData(1, 1, 2, 1), new LineData(1, 1, 1, 1)], 'LOCK-GI'));

    expect($locked[0] ?? null)->toBe([1, 2]);
});

test('the reversal guard uses the costing method recorded at posting, not the current one', function (): void {
    DB::table('inv_items')->where('id', 1)->update(['costing_method' => 'moving_average']);
    poolPost('purchase_receipt', 1, 1, 'SW-1');
    poolPost('purchase_receipt', 1, 100, 'SW-2');
    $second = (int) DB::table('inv_documents')->where('external_id', 'SW-2')->value('id');
    expect(StockLedger::query()->pluck('costing_method')->unique()->values()->all())->toBe(['moving_average']);

    DB::table('inv_items')->where('id', 1)->update(['costing_method' => 'fifo']);
    poolPost('goods_issue', 1, null, 'SW-GI');

    expect(fn() => app(InventoryManager::class)->reverse(new ReversalRequest($second, 'Duplicate receipt')))
        ->toThrow(DomainException::class, 'has moved since');
});

test('legacy ledger rows without a recorded method are reversible only when the pool was costed like FIFO', function (string $method): void {
    config(['inventory.costing.default_method' => $method]);
    poolPost('purchase_receipt', 1, 1, 'LEG-1');
    poolPost('purchase_receipt', 1, 100, 'LEG-2');
    poolPost('goods_issue', 1, null, 'LEG-GI');
    DB::table('inv_stock_ledgers')->update(['costing_method' => null]);
    config(['inventory.costing.default_method' => 'fifo']);
    $reverse = fn() => app(InventoryManager::class)->reverse(new ReversalRequest((int) DB::table('inv_documents')->where('external_id', 'LEG-2')->value('id'), 'Duplicate receipt'));

    if ($method === 'fifo') {
        expect($reverse()->reversal_of_id)->not->toBeNull();
    } else {
        expect($reverse)->toThrow(DomainException::class, 'has moved since');
    }
    assertEmptyPoolsHaveNoValue();
})->with(['moving_average', 'fifo']);
