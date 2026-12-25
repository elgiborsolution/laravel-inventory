<?php

use ESolution\Inventory\Contracts\CostingDriver;
use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\DTO\ReservationConsumptionData;
use ESolution\Inventory\Models\CostLayer;
use ESolution\Inventory\Models\DocumentLine;
use ESolution\Inventory\Models\StockCard;
use ESolution\Inventory\Models\StockLedger;
use ESolution\Inventory\Services\InventoryManager;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->installInventorySchema();
});

function contractReceipt(int|float|string $qty, int|float|string $cost, string $key = 'GR-HASH', int|float|string $discount = 0.0): int
{
    return (int) app(InventoryManager::class)->post(new DocumentData(
        'purchase_receipt',
        1,
        '2026-08-31',
        [new LineData(1, 1, 1, $qty, unitCost: $cost, discountPerUnit: $discount)],
        $key,
    ))->getKey();
}

it('hashes equal decimal values the same, so a retry in another numeric form returns the document', function (): void {
    $id = contractReceipt('5', '7.5');

    expect(contractReceipt(5, 7.5))->toBe($id)
        ->and(contractReceipt(5.0, '7.50'))->toBe($id)
        ->and(contractReceipt('5.000000', '7.500000', discount: '0'))->toBe($id)
        ->and(fn() => contractReceipt('6', '7.5'))->toThrow(DomainException::class, 'different payload')
        ->and(fn() => contractReceipt('5', '7.500001'))->toThrow(DomainException::class, 'different payload');
});

it('hashes reservation consumption quantities canonically', function (): void {
    expect((new ReservationConsumptionData(1, 1, '2', 'k'))->jsonSerialize())
        ->toBe((new ReservationConsumptionData(1, 1, 2.0, 'k'))->jsonSerialize())
        ->and((new LineData(1, 1, 1, '5', discountPerUnit: '0'))->jsonSerialize())
        ->toBe((new LineData(1, 1, 1, 5))->jsonSerialize());
});

it('multiplies the kit quantity before rounding an inverse-UOM component quantity', function (): void {
    DB::table('inv_uoms')->insert(['id' => 6, 'code' => 'THIRD', 'name' => 'Third']);
    // 1 PCS = 3 THIRD, so one THIRD is 1/3 PCS.
    DB::table('inv_uom_conversions')->insert(['item_id' => 1, 'from_uom_id' => 1, 'to_uom_id' => 6, 'factor' => 3]);
    DB::table('inv_items')->insert(['id' => 10, 'sku' => 'KIT-1', 'name' => 'Kit', 'item_type' => 'kit', 'item_category_id' => 1, 'base_uom_id' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $manager = app(InventoryManager::class);
    $manager->defineKit(10, [['item_id' => 1, 'qty' => 1, 'uom_id' => 6]]);
    contractReceipt(5, 10);

    $document = $manager->post(new DocumentData('goods_issue', 1, '2026-08-31', [new LineData(10, 1, 1, 3)], 'GI-KIT'));

    // Rounding 1/3 first gave 3 x 0.333333 = 0.999999.
    $component = DocumentLine::query()->where('document_id', $document->getKey())->where('item_id', 1)->sole();
    expect($component->qty)->toBe('1.000000');
});

it('returns decimal attributes as 6-decimal strings on every driver', function (): void {
    contractReceipt('5', '123456789.123457');

    expect(StockLedger::query()->sole()->amount)->toBe('617283945.617285')
        ->and(StockLedger::query()->sole()->qty)->toBe('5.000000')
        ->and(CostLayer::query()->sole()->remaining_qty)->toBe('5.000000')
        ->and(DocumentLine::query()->sole()->unit_cost)->toBe('123456789.123457')
        ->and(StockCard::query()->sole()->running_value)->toBe('617283945.617285');
});

it('declares numeric-string parameters on the costing driver contract', function (): void {
    $types = array_map(
        static fn(ReflectionParameter $parameter): string => (string) $parameter->getType(),
        [...(new ReflectionMethod(CostingDriver::class, 'issue'))->getParameters(), ...(new ReflectionMethod(CostingDriver::class, 'receipt'))->getParameters()],
    );

    expect($types)->toBe(['array', 'string', 'string', 'string', 'string', 'string']);
});
