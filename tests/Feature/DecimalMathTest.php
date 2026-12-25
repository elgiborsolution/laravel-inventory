<?php

use ESolution\Inventory\Bridges\ExternalAccountingBridge;
use ESolution\Inventory\Bridges\Support\MappingKeyGuard;
use ESolution\Inventory\Bridges\Support\ServiceCodeResolver;
use ESolution\Inventory\Contracts\AccountingBridge;
use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\DTO\ReversalRequest;
use ESolution\Inventory\Models\StockCard;
use ESolution\Inventory\Models\StockLedger;
use ESolution\Inventory\Services\InventoryManager;
use ESolution\Inventory\Support\Decimal;
use ESolution\Inventory\Tests\Fakes\FakeAccountingJournalGateway;

// Magnitudes stay below 1e10 so SQLite (which stores decimal columns as REAL) still round-trips 6 decimals;
// MySQL and PostgreSQL run the same tests in CI.

beforeEach(function (): void {
    $this->installInventorySchema();
});

function decimalReceipt(int|float|string $qty, int|float|string $unitCost, string $key, int|float|string $bonus = 0.0): void
{
    app(InventoryManager::class)->post(new DocumentData(
        type: 'purchase_receipt',
        organizationId: 1,
        trxDate: '2026-08-31',
        externalId: $key,
        lines: [new LineData(1, 1, 1, $qty, null, $bonus, $unitCost)],
    ));
}

function decimalIssue(int|float|string $qty, string $key): int
{
    return (int) app(InventoryManager::class)->post(new DocumentData(
        type: 'goods_issue',
        organizationId: 1,
        trxDate: '2026-08-31',
        externalId: $key,
        lines: [new LineData(1, 1, 1, $qty)],
    ))->getKey();
}

it('persists a large IDR unit cost x quantity without losing digits', function (): void {
    decimalReceipt('3', '123456789.123457', 'GR-BIG');

    // float: 3 * 123456789.123457 persisted as 370370367.37037 (PHP casts floats to 14 significant digits)
    expect(app(InventoryManager::class)->movements(1, 'warehouse', 1)[0]['amount'])->toBe('370370367.370371')
        ->and(app(InventoryManager::class)->valuation('warehouse', 1)[0]['value'])->toBe('370370367.370371');
});

it('keeps the running value exact after many small movements', function (): void {
    foreach (range(1, 10) as $index) {
        decimalReceipt(1, '123456789.000001', "GR-{$index}");
    }
    decimalIssue('0.5', 'GI-HALF');

    // float: each receipt persisted as 123456789 (the 0.000001 was dropped), running value 1234567890
    $card = StockCard::query()->where('item_id', 1)->firstOrFail();
    $report = app(InventoryManager::class)->stockCard(1, 1);
    expect(Decimal::of($card->running_value))->toBe('1172839495.500009')
        ->and(Decimal::of($card->running_qty))->toBe('9.500000')
        ->and($report[9]['balance_amount'])->toBe('1234567890.000010')
        ->and(end($report)['balance_amount'])->toBe('1172839495.500009')
        ->and(end($report)['out_amount'])->toBe('61728394.500001');
});

it('allows reserving exactly the available quantity at a 0.3 - 0.2 boundary', function (): void {
    config()->set('inventory.policies.negative_stock.applies_to', ['goods_issue', 'reservation']);
    decimalReceipt(0.3, 10, 'GR-POINT3');
    decimalIssue(0.1, 'GI-1');
    decimalIssue(0.1, 'GI-2');
    $manager = app(InventoryManager::class);

    // float: 0.3 - 0.2 = 0.09999999999999998 < 0.1, so the reservation was refused.
    expect($manager->availability(1, 1)->availableQty())->toBe('0.100000')
        ->and(Decimal::of($manager->reserve(1, 0.1, 1, 'sales_order', 'SO-1')->remaining_qty))->toBe('0.100000')
        ->and($manager->availability(1, 1)->availableQty())->toBe('0.000000');
});

it('ends an emptied pool at value exactly zero by putting the remainder on the last issue', function (): void {
    // 2 paid + 1 bonus at 10: blended unit cost 6.666667, so 3 x 6.666667 would issue 20.000001.
    decimalReceipt(2, 10, 'GR-BONUS', 1);
    decimalIssue(3, 'GI-ALL');

    $out = StockLedger::query()->where('direction', 'out')->firstOrFail();
    expect(Decimal::of($out->amount))->toBe('20.000000')
        ->and(app(InventoryManager::class)->valuation('warehouse', 1)[0])->toBe(['item_id' => 1, 'qty' => '0.000000', 'value' => '0.000000']);
});

it('restores the exact value when an issue is reversed', function (): void {
    decimalReceipt(1, '12345678.123457', 'GR-REV');
    decimalReceipt(2, '87654321.654321', 'GR-REV-2');
    $issue = decimalIssue(2, 'GI-REV');
    $manager = app(InventoryManager::class);
    $before = $manager->valuation('warehouse', 1)[0]['value'];

    $manager->reverse(new ReversalRequest($issue, 'Wrong issue'));

    expect($before)->toBe('87654321.654321')
        ->and($manager->valuation('warehouse', 1)[0])->toBe(['item_id' => 1, 'qty' => '3.000000', 'value' => '187654321.432099']);
});

it('hands laravel-accounting amounts as exact decimal strings', function (): void {
    $gateway = new FakeAccountingJournalGateway();
    config()->set('inventory.accounting.enabled', true);
    app()->instance(AccountingBridge::class, new ExternalAccountingBridge($gateway, app(ServiceCodeResolver::class), app(MappingKeyGuard::class)));
    app(InventoryManager::class)->post(new DocumentData(
        type: 'purchase_receipt',
        organizationId: 1,
        trxDate: '2026-08-31',
        externalId: 'GR-ACC',
        lines: [new LineData(1, 1, 1, '3', unitCost: '123456789.123457')],
        additionalJournalLines: [['mapping_key' => 'purchase_credit_ap_k', 'amount' => '370370367.370371']],
    ));

    expect(collect($gateway->posts[0]['payload']['items'])->firstWhere('mapping_key', 'purchase_credit_inventory_d')['amount'])
        ->toBe('370370367.370371');
});
