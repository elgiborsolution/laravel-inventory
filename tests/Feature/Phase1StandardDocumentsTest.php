<?php

use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\Enums\DocumentStatus;
use ESolution\Inventory\Models\StockLedger;
use ESolution\Inventory\Services\InventoryManager;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->installInventorySchema();
});

it('posts positive and negative adjustments through standard document definitions', function (): void {
    $manager = app(InventoryManager::class);
    $positive = $manager->post(new DocumentData(
        type: 'positive_adjustment',
        organizationId: 1,
        trxDate: '2026-08-31',
        externalId: 'ADJ-IN',
        lines: [new LineData(1, 1, 1, 5, unitCost: 4)],
    ));
    $negative = $manager->post(new DocumentData(
        type: 'negative_adjustment',
        organizationId: 1,
        trxDate: '2026-08-31',
        externalId: 'ADJ-OUT',
        lines: [new LineData(1, 1, 1, 2)],
    ));

    expect($positive->status)->toBe(DocumentStatus::POSTED)
        ->and($negative->status)->toBe(DocumentStatus::POSTED)
        ->and((float) DB::table('inv_stock_cards')->value('running_qty'))->toBe(3.0);
});

it('rejects an expired batch on outbound posting', function (): void {
    DB::table('inv_batches')->insert([
        'id' => 20,
        'item_id' => 1,
        'batch_no' => 'EXPIRED',
        'expires_at' => '2026-08-30',
        'status' => 'available',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(fn() => app(InventoryManager::class)->post(new DocumentData(
        type: 'goods_issue',
        organizationId: 1,
        trxDate: '2026-08-31',
        externalId: 'EXPIRED-ISSUE',
        lines: [new LineData(1, 1, 1, 1, batchId: 20)],
    )))->toThrow(DomainException::class, 'expired batch');
});

it('rejects recalled or blocked batches on outbound posting', function (string $status): void {
    DB::table('inv_batches')->insert([
        'id' => 21, 'item_id' => 1, 'batch_no' => 'HELD', 'status' => 'available', 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(InventoryManager::class)->post(new DocumentData(
        type: 'purchase_receipt',
        organizationId: 1,
        trxDate: '2026-08-01',
        externalId: 'HELD-GR',
        lines: [new LineData(1, 1, 1, 2, unitCost: 5, batchId: 21)],
    ));
    DB::table('inv_batches')->where('id', 21)->update(['status' => $status]);

    expect(fn() => app(InventoryManager::class)->post(new DocumentData(
        type: 'goods_issue',
        organizationId: 1,
        trxDate: '2026-08-31',
        externalId: 'HELD-ISSUE',
        lines: [new LineData(1, 1, 1, 1, batchId: 21)],
    )))->toThrow(DomainException::class, 'not available for issue')
        ->and(StockLedger::query()->where('direction', 'out')->count())->toBe(0);
})->with(['recalled', 'blocked']);

it('rejects reservation over-consumption and over-release', function (): void {
    $manager = app(InventoryManager::class);
    $reservation = $manager->reserve(1, 5, 1, 'sales_order', 'SO-LIMIT');

    expect(fn() => $manager->consume($reservation->getKey(), 6, 'OVER-CONSUME'))
        ->toThrow(DomainException::class);
    expect(fn() => $manager->release($reservation->getKey(), 6))
        ->toThrow(DomainException::class);
    expect(StockLedger::query()->count())->toBe(0);
});

test('standard transfer posts balanced outbound and inbound legs atomically', function (): void {
    $this->postReceipt(5, 10);
    DB::table('inv_organizations')->insert(['id' => 2, 'type' => 'warehouse', 'code' => 'WH-02', 'name' => 'Branch']);
    $document = app(InventoryManager::class)->transfer(new \ESolution\Inventory\DTO\TransferData(
        1,
        2,
        '2026-09-30',
        'TRANSFER',
        [new LineData(1, 1, 1, 3)],
    ));
    $entries = StockLedger::whereIn('document_line_id', $document->lines()->select('id'))->get();
    expect((float) $entries->where('direction', 'in')->sum('qty'))->toBe(3.0)
        ->and((float) $entries->where('direction', 'out')->sum('qty'))->toBe(3.0)
        ->and((float) $entries->where('direction', 'in')->sum('amount'))->toBe(30.0)
        ->and((float) $entries->where('direction', 'out')->sum('amount'))->toBe(30.0);
});
test('stock count posts only the calculated variance', function (): void {
    $this->postReceipt(10, 5);
    $document = app(InventoryManager::class)->post(new DocumentData(
        'stock_count',
        1,
        '2026-10-01',
        [new LineData(1, 1, 1, 7)],
        externalId: 'COUNT-VARIANCE',
    ));
    $entries = StockLedger::whereIn('document_line_id', $document->lines()->select('id'))->get();
    expect((float) $entries->sum('qty'))->toBe(3.0)
        ->and((float) $entries->sum('amount'))->toBe(15.0)
        ->and($entries->first()->direction)->toBe('out');
});
test('reversal creates opposite immutable effects', function (): void {
    $receipt = $this->postReceipt(5, 10);
    $original = StockLedger::firstOrFail()->toArray();
    $reversal = app(InventoryManager::class)->reverse(new \ESolution\Inventory\DTO\ReversalRequest($receipt->id, 'Correction'));
    expect((int) $reversal->reversal_of_id)->toBe((int) $receipt->id)
        ->and(StockLedger::firstOrFail()->toArray())->toBe($original)
        ->and(app(InventoryManager::class)->availability(1, 1)->onHandQty)->toBe('0.000000');
});
