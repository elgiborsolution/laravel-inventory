<?php

use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\Models\CostLayer;
use ESolution\Inventory\Models\StockLedger;
use ESolution\Inventory\Services\InventoryManager;
use ESolution\Inventory\Support\Decimal;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->installInventorySchema();
    DB::table('inv_uoms')->insert([
        ['id' => 2, 'code' => 'BOX', 'name' => 'Box of 12'],
        ['id' => 3, 'code' => 'PALLET', 'name' => 'Pallet'],
        ['id' => 4, 'code' => 'DOZEN', 'name' => 'Dozen'],
    ]);
    DB::table('inv_uom_conversions')->insert([
        ['item_id' => 1, 'from_uom_id' => 2, 'to_uom_id' => 1, 'factor' => 12],
        // Inverse direction: 1 PCS = 1/12 DOZEN.
        ['item_id' => 1, 'from_uom_id' => 1, 'to_uom_id' => 4, 'factor' => 1 / 12],
    ]);
});

function correctnessPost(string $type, string $key, LineData $line, ?string $sourceId = null, string $date = '2026-09-01'): ESolution\Inventory\Models\Document
{
    return app(InventoryManager::class)->post(new DocumentData(
        $type,
        1,
        $date,
        [$line],
        externalId: $key,
        sourceType: 'App\\Models\\SalesOrder',
        sourceId: $sourceId,
    ));
}

it('converts a received UOM to base quantity and base unit cost', function (): void {
    correctnessPost('purchase_receipt', 'GR-BOX', new LineData(1, 2, 1, 10, qtyBonus: 1, unitCost: 60));

    $entry = StockLedger::query()->sole();
    expect((float) $entry->qty)->toBe(132.0)
        ->and((float) $entry->qty_bonus)->toBe(12.0)
        ->and(round((float) $entry->amount, 6))->toBe(600.0)
        ->and((float) CostLayer::query()->sole()->remaining_qty)->toBe(132.0)
        ->and(app(InventoryManager::class)->availability(1, 1)->onHandQty)->toBe('132.000000');
});

it('receives 10 BOX of 12 as 120 base units at unit cost divided by 12', function (): void {
    correctnessPost('purchase_receipt', 'GR-BOX', new LineData(1, 2, 1, 10, unitCost: 60));

    $entry = StockLedger::query()->sole();
    expect((float) $entry->qty)->toBe(120.0)
        ->and((float) $entry->unit_cost)->toBe(5.0)
        ->and((float) $entry->amount)->toBe(600.0);
});

it('issues a converted UOM in base units and supports inverse conversion rows', function (): void {
    correctnessPost('purchase_receipt', 'GR-BOX', new LineData(1, 2, 1, 10, unitCost: 60));
    correctnessPost('goods_issue', 'GI-BOX', new LineData(1, 2, 1, 1));
    correctnessPost('goods_issue', 'GI-DOZEN', new LineData(1, 4, 1, 2));

    expect(app(InventoryManager::class)->availability(1, 1)->onHandQty)->toBe('84.000000')
        ->and((float) StockLedger::query()->where('direction', 'out')->sum('amount'))->toBe(180.0);
});

it('rejects a line whose UOM has no conversion path to the base UOM', function (): void {
    expect(fn() => correctnessPost('purchase_receipt', 'GR-PALLET', new LineData(1, 3, 1, 1, unitCost: 60)))
        ->toThrow(DomainException::class, 'no conversion');
    expect(StockLedger::query()->count())->toBe(0);
});

it('does not let a goods issue consume stock reserved for another source', function (): void {
    $this->postReceipt(10);
    $manager = app(InventoryManager::class);
    $manager->reserve(1, 8, 1, 'App\\Models\\SalesOrder', 'SO-A');

    expect(fn() => correctnessPost('goods_issue', 'GI-B-TOO-MUCH', new LineData(1, 1, 1, 3), 'SO-B'))
        ->toThrow(DomainException::class, 'unreserved');
    expect(fn() => correctnessPost('goods_issue', 'GI-NO-SOURCE', new LineData(1, 1, 1, 3)))
        ->toThrow(DomainException::class, 'unreserved');

    correctnessPost('goods_issue', 'GI-B', new LineData(1, 1, 1, 2), 'SO-B');
    // The reservation owner may issue its own reserved quantity.
    correctnessPost('goods_issue', 'GI-A', new LineData(1, 1, 1, 8), 'SO-A');

    expect($manager->availability(1, 1)->onHandQty)->toBe('0.000000');
});

it('dates a negative cost layer by the document date, not the wall clock', function (): void {
    config(['inventory.policies.negative_stock.mode' => 'allow']);
    correctnessPost('purchase_receipt', 'GR-OLD', new LineData(1, 1, 1, 1, unitCost: 5), date: '2026-08-01');
    correctnessPost('goods_issue', 'GI-BACKDATED', new LineData(1, 1, 1, 3), date: '2026-08-10');

    $negative = CostLayer::query()->where('is_negative', true)->sole();
    expect(substr((string) $negative->getRawOriginal('received_at'), 0, 10))->toBe('2026-08-10');
});

it('aggregates balances in SQL with the same result as summing every ledger row', function (): void {
    config(['inventory.policies.negative_stock.mode' => 'allow']);
    $this->postReceipt(10, 5.125, externalId: 'GR-1');
    $this->postIssue(3.5, externalId: 'GI-1');
    $this->postReceipt(7.25, 6.4, bonus: 1, externalId: 'GR-2');
    $this->postIssue(20, externalId: 'GI-NEG');
    $this->postReceipt(4, 7, externalId: 'GR-3');

    $qty = Decimal::of(0);
    $value = Decimal::of(0);
    foreach (StockLedger::query()->where('item_id', 1)->where('warehouse_id', 1)->get() as $entry) {
        $qty = $entry->direction === 'in' ? Decimal::add($qty, $entry->qty) : Decimal::sub($qty, $entry->qty);
        $value = $entry->direction === 'in' ? Decimal::add($value, $entry->amount) : Decimal::sub($value, $entry->amount);
    }
    $adjustments = Decimal::of(DB::table('inv_cost_adjustments')->sum('amount_delta'));

    expect(StockLedger::signedTotals(StockLedger::query()->where('item_id', 1)->where('warehouse_id', 1)))
        ->toBe([$qty, $value]);
    $card = DB::table('inv_stock_cards')->where('item_id', 1)->sole();
    expect(Decimal::of($card->running_qty))->toBe($qty)
        ->and(Decimal::of($card->running_value))->toBe(Decimal::sub($value, $adjustments));
});

it('still books stock counts and write-offs when stock is reserved', function (): void {
    $this->postReceipt(10);
    app(InventoryManager::class)->reserve(1, 8, 1, 'App\\Models\\SalesOrder', 'SO-A');

    correctnessPost('negative_adjustment', 'ADJ-DAMAGE', new LineData(1, 1, 1, 4));
    app(InventoryManager::class)->post(new DocumentData('stock_count', 1, '2026-09-02', [new LineData(1, 1, 1, 5)], externalId: 'COUNT'));

    expect(app(InventoryManager::class)->availability(1, 1)->onHandQty)->toBe('5.000000');
});

it('links a reservation to a converted UOM line in base units', function (): void {
    correctnessPost('purchase_receipt', 'GR-BOX', new LineData(1, 2, 1, 2, unitCost: 60));
    $reservation = app(InventoryManager::class)->reserve(1, 12, 1, 'App\\Models\\SalesOrder', 'SO-BOX');

    app(InventoryManager::class)->post(new DocumentData(
        'goods_issue',
        1,
        '2026-09-02',
        [new LineData(1, 2, 1, 1)],
        externalId: 'GI-BOX-RES',
        sourceType: 'App\\Models\\SalesOrder',
        sourceId: 'SO-BOX',
        reservationConsumptions: [new ESolution\Inventory\DTO\ReservationConsumptionData($reservation->id, 1, 12, 'SHIP-BOX')],
    ));

    expect((float) $reservation->refresh()->consumed_qty)->toBe(12.0);
});

it('rounds converted quantities to the ledger precision', function (): void {
    DB::table('inv_uoms')->insert(['id' => 5, 'code' => 'DECI', 'name' => 'Tenth']);
    DB::table('inv_uom_conversions')->insert(['item_id' => 1, 'from_uom_id' => 5, 'to_uom_id' => 1, 'factor' => 0.1]);

    expect(ESolution\Inventory\Models\Item::query()->findOrFail(1)->toBaseQty(3, 5))->toBe('0.300000');
});

it('requires the base UOM for batch- or serial-tracked lines', function (): void {
    DB::table('inv_items')->where('id', 1)->update(['tracking' => json_encode(['batch' => true])]);

    expect(fn() => correctnessPost('purchase_receipt', 'GR-TRACKED-BOX', new LineData(1, 2, 1, 1, unitCost: 60)))
        ->toThrow(DomainException::class, 'base UOM');
});
