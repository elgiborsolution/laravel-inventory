<?php

use ESolution\Inventory\Bridges\ExternalApprovalBridge;
use ESolution\Inventory\Contracts\AccountingBridge;
use ESolution\Inventory\Contracts\ApprovalBridge;
use ESolution\Inventory\Contracts\DocumentTypeRegistry;
use ESolution\Inventory\DTO\AccountingPostingData;
use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\Enums\DocumentStatus;
use ESolution\Inventory\Models\Batch;
use ESolution\Inventory\Models\Certificate;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Models\Item;
use ESolution\Inventory\Models\Organization;
use ESolution\Inventory\Models\Serial;
use ESolution\Inventory\Models\StockLedger;
use ESolution\Inventory\Models\StorageLocation;
use ESolution\Inventory\Services\ConfigurationDepthResolver;
use ESolution\Inventory\Services\InventoryManager;
use ESolution\Inventory\Support\DocumentTypeDefinition;
use ESolution\Inventory\Tests\Fakes\FakeApprovalWorkflowGateway;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->installInventorySchema();
});

test('AC-01 FIFO receipt and issue update quantity and value', function (): void {
    $this->postReceipt(10, 5, externalId: 'AC01-GR');
    $this->postIssue(4, externalId: 'AC01-GI');

    expect((float) DB::table('inv_stock_cards')->value('running_qty'))->toBe(6.0)
        ->and((float) DB::table('inv_stock_cards')->value('running_value'))->toBe(30.0);
});

function ac01Post(string $type, string $date, float $qty, ?float $cost, string $externalId): Document
{
    return app(InventoryManager::class)->post(new DocumentData(
        type: $type,
        organizationId: 1,
        trxDate: $date,
        externalId: $externalId,
        lines: [new LineData(1, 1, 1, $qty, unitCost: $cost)],
    ));
}

function ac01IssueAmount(Document $document): float
{
    return (float) StockLedger::query()->whereIn('document_line_id', $document->lines()->select('id'))->sum('amount');
}

test('AC-01 Weighted Average posts through the Posting Engine with the period basis', function (): void {
    config(['inventory.costing.default_method' => 'weighted_average']);
    ac01Post('purchase_receipt', '2026-08-01', 10, 40000, 'WA-OPEN');
    ac01Post('purchase_receipt', '2026-09-05', 10, 50000, 'WA-GR-1');
    // (400000 opening + 500000 received in September) / 20
    expect(ac01IssueAmount(ac01Post('goods_issue', '2026-09-10', 5, null, 'WA-GI-1')))->toBe(225000.0);

    ac01Post('purchase_receipt', '2026-09-15', 10, 60000, 'WA-GR-2');
    // Period average (400000 + 1100000) / 30 = 50000; Moving Average would value this issue at 51000.
    expect(ac01IssueAmount(ac01Post('goods_issue', '2026-09-20', 5, null, 'WA-GI-2')))->toBe(250000.0)
        ->and((float) DB::table('inv_stock_cards')->value('running_qty'))->toBe(20.0)
        ->and((float) DB::table('inv_stock_cards')->value('running_value'))->toBe(1025000.0);

    // Emptying the scope takes the exact remaining value.
    expect(ac01IssueAmount(ac01Post('goods_issue', '2026-09-25', 20, null, 'WA-GI-ALL')))->toBe(1025000.0)
        ->and((float) DB::table('inv_stock_cards')->value('running_value'))->toBe(0.0);
});

test('AC-01 Weighted Average uses the inventory calendar period when one is defined', function (): void {
    config(['inventory.costing.default_method' => 'weighted_average']);
    DB::table('inv_inventory_calendars')->insert([
        'organization_id' => 1, 'name' => 'P9', 'period_start' => '2026-09-10', 'period_end' => '2026-10-09',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    ac01Post('purchase_receipt', '2026-09-01', 10, 40000, 'WA-CAL-OPEN');
    ac01Post('purchase_receipt', '2026-09-12', 10, 60000, 'WA-CAL-GR');
    ac01Post('goods_issue', '2026-09-13', 10, null, 'WA-CAL-GI-1');
    ac01Post('purchase_receipt', '2026-09-14', 10, 20000, 'WA-CAL-GR-2');

    // Opening before 10 Sept = 10 @ 40000; receipts in period = 10 @ 60000 + 10 @ 20000 => 40000.
    expect(ac01IssueAmount(ac01Post('goods_issue', '2026-09-15', 5, null, 'WA-CAL-GI-2')))->toBe(200000.0);
});

test('AC-01 Weighted Average batch basis averages the remaining value of the layers being consumed', function (): void {
    config(['inventory.costing.default_method' => 'weighted_average', 'inventory.costing.weighted_average.basis' => 'batch']);
    ac01Post('purchase_receipt', '2026-09-01', 10, 40, 'WA-B-GR-1');
    ac01Post('purchase_receipt', '2026-09-02', 10, 50, 'WA-B-GR-2');

    expect(ac01IssueAmount(ac01Post('goods_issue', '2026-09-03', 5, null, 'WA-B-GI-1')))->toBe(225.0);
    // Remaining value 900 - 225 = 675 over 15 => 45 (since 4.0.1: value is conserved, so the pool empties at exactly 0).
    expect(ac01IssueAmount(ac01Post('goods_issue', '2026-09-04', 10, null, 'WA-B-GI-2')))->toBe(450.0);
});

test('AC-01 average methods reject an issue beyond on-hand stock even when negative stock is allowed', function (): void {
    config(['inventory.costing.default_method' => 'weighted_average', 'inventory.policies.negative_stock.mode' => 'allow']);
    ac01Post('purchase_receipt', '2026-09-01', 2, 10, 'WA-NEG-GR');

    expect(fn() => ac01Post('goods_issue', '2026-09-02', 3, null, 'WA-NEG-GI'))->toThrow(DomainException::class)
        ->and(StockLedger::query()->where('direction', 'out')->count())->toBe(0);
});
test('AC-01 Moving Average posts through the Posting Engine', function (): void {
    config(['inventory.costing.default_method' => 'moving_average']);
    $this->postReceipt(10, 40000, externalId: 'MA-1');
    $this->postReceipt(10, 50000, externalId: 'MA-2');
    $this->postIssue(5);
    expect((float) DB::table('inv_stock_cards')->value('running_value'))->toBe(675000.0);
});

test('AC-02 organization and storage depth retain mandatory minimums', function (): void {
    $resolver = app(ConfigurationDepthResolver::class);
    $valid = config('inventory');
    $invalid = $valid;
    $invalid['storage']['levels']['rack'] = false;

    expect($resolver->validate($valid))->toBe([])
        ->and($resolver->validate($invalid))->toContain('Storage warehouse and rack levels are mandatory.');
});

test('AC-02 organization and storage trees enforce enabled levels and parent/child order', function (): void {
    $resolver = app(ConfigurationDepthResolver::class);
    $unknown = config('inventory');
    $unknown['storage']['levels']['cupboard'] = true;
    expect($resolver->validate($unknown))->toContain('Storage levels contain unknown level(s): cupboard.');

    config(['inventory.organization.levels.company' => true, 'inventory.storage.levels.zone' => true]);
    $company = Organization::create(['type' => 'company', 'code' => 'CO', 'name' => 'Company']);
    $branch = Organization::create(['parent_id' => $company->id, 'type' => 'branch', 'code' => 'BR', 'name' => 'Branch']);
    $warehouse = Organization::create(['parent_id' => $branch->id, 'type' => 'warehouse', 'code' => 'WH-T', 'name' => 'WH']);
    $zone = StorageLocation::create(['organization_id' => $warehouse->id, 'type' => 'zone', 'code' => 'Z1', 'name' => 'Zone']);
    $rack = StorageLocation::create(['organization_id' => $warehouse->id, 'parent_id' => $zone->id, 'type' => 'rack', 'code' => 'R1', 'name' => 'Rack']);

    expect(fn() => Organization::create(['type' => 'holding', 'code' => 'H', 'name' => 'Disabled level']))->toThrow(DomainException::class, 'not enabled')
        ->and(fn() => Organization::create(['parent_id' => $warehouse->id, 'type' => 'branch', 'code' => 'BAD', 'name' => 'Child above parent']))
        ->toThrow(DomainException::class, 'higher level')
        ->and(fn() => StorageLocation::create(['organization_id' => $warehouse->id, 'parent_id' => $rack->id, 'type' => 'zone', 'code' => 'Z2', 'name' => 'Upside down']))
        ->toThrow(DomainException::class, 'higher level')
        ->and(fn() => StorageLocation::create(['organization_id' => $branch->id, 'type' => 'rack', 'code' => 'R9', 'name' => 'Not a warehouse']))
        ->toThrow(DomainException::class, 'warehouse organization')
        ->and(fn() => StorageLocation::create(['organization_id' => 1, 'parent_id' => $zone->id, 'type' => 'rack', 'code' => 'R8', 'name' => 'Other warehouse parent']))
        ->toThrow(DomainException::class, 'same warehouse');

    $zone->forceFill(['is_active' => false])->save();
    expect(fn() => StorageLocation::create(['organization_id' => $warehouse->id, 'parent_id' => $zone->id, 'type' => 'rack', 'code' => 'R2', 'name' => 'Inactive parent']))
        ->toThrow(DomainException::class, 'active parent');
});

test('AC-03 disabling a configured level does not delete historical rows', function (): void {
    config(['inventory.storage.levels.zone' => true]);
    $zone = StorageLocation::create(['organization_id' => 1, 'type' => 'zone', 'code' => 'Z-01', 'name' => 'Zone 01']);
    $rack = StorageLocation::create(['organization_id' => 1, 'parent_id' => $zone->id, 'type' => 'rack', 'code' => 'R-01', 'name' => 'Rack 01']);
    $this->postReceipt(externalId: 'AC03-GR', locationId: $rack->id);

    config(['inventory.storage.levels.zone' => false]);

    // Only new nodes are affected; existing nodes, their children, documents and ledger stay intact and usable.
    expect(fn() => StorageLocation::create(['organization_id' => 1, 'type' => 'zone', 'code' => 'Z-02', 'name' => 'New zone']))
        ->toThrow(DomainException::class, 'not enabled')
        ->and(StorageLocation::query()->whereKey([$zone->id, $rack->id])->count())->toBe(2)
        ->and(StockLedger::query()->where('storage_location_id', $rack->id)->count())->toBe(1);
    $zone->forceFill(['name' => 'Renamed'])->save();
    expect($this->postIssue(1, externalId: 'AC03-GI', locationId: $rack->id)->status)->toBe(DocumentStatus::POSTED)
        ->and(app(InventoryManager::class)->stockCard(1, 1, $rack->id))->toHaveCount(2);
});

test('AC-04 posted ledger entries reject mutation', function (): void {
    $this->postReceipt(externalId: 'AC04-GR');

    expect(fn() => StockLedger::query()->firstOrFail()->forceFill(['qty' => 99])->save())
        ->toThrow(LogicException::class);
});

test('AC-04 correction is represented by a linked reversal document', function (): void {
    $receipt = $this->postReceipt();
    $reversal = app(InventoryManager::class)->reverse(new \ESolution\Inventory\DTO\ReversalRequest($receipt->id, 'Correction'));
    expect((int) $reversal->reversal_of_id)->toBe((int) $receipt->id)
        ->and($reversal->reversal_reason)->toBe('Correction')
        ->and($receipt->fresh()->status->value)->toBe('reversed');
});

test('AC-05 document creation is idempotent and rejects payload conflict', function (): void {
    $first = $this->postReceipt(2, 7, externalId: 'AC05-GR');
    $retry = $this->postReceipt(2, 7, externalId: 'AC05-GR');

    expect($retry->getKey())->toBe($first->getKey())
        ->and(Document::query()->count())->toBe(1);

    expect(fn() => $this->postReceipt(3, 7, externalId: 'AC05-GR'))
        ->toThrow(DomainException::class, 'different payload');
});

test('AC-06 party and source references work without external foreign keys', function (): void {
    $document = app(InventoryManager::class)->post(new DocumentData(
        type: 'purchase_receipt',
        organizationId: 1,
        trxDate: '2026-08-31',
        lines: [new LineData(1, 1, 1, 1, unitCost: 5)],
        externalId: 'AC06-GR',
        sourceType: 'purchase_order',
        sourceId: 'PO-EXTERNAL-99',
        partyType: 'supplier',
        partyId: 'SUP-EXTERNAL-10',
    ));

    expect($document->source_type)->toBe('purchase_order')
        ->and($document->source_id)->toBe('PO-EXTERNAL-99')
        ->and($document->party_type)->toBe('supplier')
        ->and($document->party_id)->toBe('SUP-EXTERNAL-10');
});

test('AC-07 service lines do not affect stock ledger', function (): void {
    app(InventoryManager::class)->post(new DocumentData(
        type: 'goods_issue',
        organizationId: 1,
        trxDate: '2026-08-31',
        externalId: 'AC07-SERVICE',
        lines: [new LineData(2, 1, 1, 1)],
    ));

    expect(StockLedger::query()->count())->toBe(0);
});

test('AC-08 costing scope changes grouping without schema changes', function (): void {
    DB::table('inv_storage_locations')->insert([
        'id' => 10,
        'organization_id' => 1,
        'type' => 'rack',
        'code' => 'R-01',
        'name' => 'Rack 01',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    config()->set('inventory.costing.scope', 'rack');

    $this->postReceipt(locationId: 10, externalId: 'AC08-GR');

    expect(DB::table('inv_stock_cards')->value('scope_type'))->toBe('rack')
        ->and((int) DB::table('inv_stock_cards')->value('scope_id'))->toBe(10);
});

test('AC-09 batch and serial ownership mismatch is rejected', function (): void {
    DB::table('inv_batches')->insert([
        'id' => 20,
        'item_id' => 2,
        'batch_no' => 'WRONG-ITEM',
        'status' => 'available',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(fn() => app(InventoryManager::class)->post(new DocumentData(
        type: 'purchase_receipt',
        organizationId: 1,
        trxDate: '2026-08-31',
        externalId: 'AC09-GR',
        lines: [new LineData(1, 1, 1, 1, unitCost: 5, batchId: 20)],
    )))->toThrow(DomainException::class, 'different item');
});

test('AC-09 tracking is enforced only when configured', function (): void {
    // Untracked by default: no batch or serial is needed.
    expect($this->postReceipt(externalId: 'AC09-UNTRACKED')->status)->toBe(DocumentStatus::POSTED);

    // Category policy turns batch + expiry tracking on for every item in it.
    DB::table('inv_item_categories')->where('id', 1)->update(['policies' => json_encode([
        'tracking' => ['batch_required_on_receipt' => true, 'expiry_required_on_receipt' => true],
    ])]);
    expect(fn() => $this->postReceipt(externalId: 'AC09-NO-BATCH'))->toThrow(DomainException::class, 'requires a batch');
    DB::table('inv_batches')->insert(['id' => 30, 'item_id' => 1, 'batch_no' => 'NO-EXP', 'status' => 'available', 'created_at' => now(), 'updated_at' => now()]);
    expect(fn() => app(InventoryManager::class)->post(new DocumentData(
        type: 'purchase_receipt',
        organizationId: 1,
        trxDate: '2026-08-31',
        externalId: 'AC09-NO-EXPIRY',
        lines: [new LineData(1, 1, 1, 1, unitCost: 5, batchId: 30)],
    )))->toThrow(DomainException::class, 'requires batch expiry');

    // The item's own tracking overrides the category default key by key.
    DB::table('inv_items')->where('id', 1)->update(['tracking' => json_encode([
        'batch_required_on_receipt' => false, 'expiry_required_on_receipt' => false,
    ])]);
    expect($this->postReceipt(externalId: 'AC09-ITEM-OVERRIDE')->status)->toBe(DocumentStatus::POSTED);
});
test('AC-10 certificate requirements block invalid posting', function (): void {
    DB::table('inv_items')->where('id', 1)->update(['tracking' => json_encode([
        'batch_required_on_receipt' => true, 'required_batch_certificates_on_issue' => ['COA'],
    ])]);
    $batch = Batch::create(['id' => 40, 'item_id' => 1, 'batch_no' => 'COA-B', 'status' => 'available']);
    app(InventoryManager::class)->post(new DocumentData(
        type: 'purchase_receipt',
        organizationId: 1,
        trxDate: '2026-08-01',
        externalId: 'AC10-GR',
        lines: [new LineData(1, 1, 1, 5, unitCost: 5, batchId: 40)],
    ));
    $issue = fn(string $externalId) => app(InventoryManager::class)->post(new DocumentData(
        type: 'goods_issue',
        organizationId: 1,
        trxDate: '2026-08-31',
        externalId: $externalId,
        lines: [new LineData(1, 1, 1, 1, batchId: 40)],
    ));

    expect(fn() => $issue('AC10-MISSING'))->toThrow(DomainException::class, 'valid COA certificate');
    Certificate::create(['trackable_type' => $batch->getMorphClass(), 'trackable_id' => 40, 'type' => 'COA', 'number' => 'OLD', 'expires_at' => '2026-08-30']);
    expect(fn() => $issue('AC10-EXPIRED'))->toThrow(DomainException::class, 'valid COA certificate')
        ->and(StockLedger::query()->where('direction', 'out')->count())->toBe(0);

    Certificate::create(['trackable_type' => $batch->getMorphClass(), 'trackable_id' => 40, 'type' => 'COA', 'number' => 'NEW', 'expires_at' => '2027-08-30']);
    expect($issue('AC10-VALID')->status)->toBe(DocumentStatus::POSTED);
});

test('AC-11 purchase bonus quantity blends cost', function (): void {
    $this->postReceipt(10, 6, 2, 'AC11-GR');

    expect((float) DB::table('inv_cost_layers')->value('received_qty'))->toBe(12.0)
        ->and((float) DB::table('inv_cost_layers')->value('unit_cost'))->toBe(5.0)
        ->and((float) DB::table('inv_stock_ledgers')->value('amount'))->toBe(60.0);
});

test('AC-12 sale bonus consumes total quantity and remains reportable', function (): void {
    $this->postReceipt(12, 5, externalId: 'AC12-GR');
    $this->postIssue(10, 2, 'AC12-GI');
    $issueLedger = DB::table('inv_stock_ledgers')->where('direction', 'out')->first();

    expect((float) $issueLedger->qty)->toBe(12.0)
        ->and((float) $issueLedger->qty_bonus)->toBe(2.0)
        ->and((float) DB::table('inv_stock_cards')->value('running_qty'))->toBe(0.0);
});

test('AC-13 certificates cannot attach without a valid tracking identity', function (): void {
    $batch = Batch::create(['item_id' => 1, 'batch_no' => 'B-AC13', 'status' => 'available']);
    $serial = Serial::create(['item_id' => 1, 'serial_no' => 'S-AC13']);
    $certificate = fn(string $type, int $id, array $extra = []) => Certificate::create($extra + [
        'trackable_type' => $type, 'trackable_id' => $id, 'type' => 'COA', 'number' => 'C-' . $id,
    ]);

    expect(fn() => $certificate((new Item())->getMorphClass(), 1))->toThrow(DomainException::class, 'Batch or Serial')
        ->and(fn() => $certificate($batch->getMorphClass(), 999))->toThrow(DomainException::class, 'does not exist')
        ->and(fn() => $certificate($serial->getMorphClass(), 999))->toThrow(DomainException::class, 'does not exist')
        ->and(fn() => $certificate($batch->getMorphClass(), $batch->id, ['issued_at' => '2026-09-01', 'expires_at' => '2026-08-01']))
        ->toThrow(DomainException::class, 'precede')
        ->and(Certificate::query()->count())->toBe(0);

    $certificate($batch->getMorphClass(), $batch->id);
    $certificate($serial->getMorphClass(), $serial->id);
    expect(Certificate::query()->count())->toBe(2);
});
test('AC-14 reorder notification is deduplicated and creates no purchase document', function (): void {
    Illuminate\Support\Facades\Event::fake([ESolution\Inventory\Events\ReorderPointReached::class]);
    $this->postReceipt(4, 10, externalId: 'AC14-GR');
    ESolution\Inventory\Models\ReorderRule::create(['item_id' => 1, 'warehouse_id' => 1, 'reorder_point' => 5, 'reorder_qty' => 20]);
    $documents = Document::query()->count();
    $reorder = app(ESolution\Inventory\Services\ReorderService::class);

    expect($reorder->check())->toHaveCount(1)
        ->and($reorder->check())->toHaveCount(0);
    $this->artisan('inventory:reorder:check')->expectsOutput('0 reorder notification(s) opened.')->assertSuccessful();
    Illuminate\Support\Facades\Event::assertDispatchedTimes(ESolution\Inventory\Events\ReorderPointReached::class, 1);
    expect(DB::table('inv_reorder_notifications')->count())->toBe(1)
        ->and((float) DB::table('inv_reorder_notifications')->value('available_qty'))->toBe(4.0)
        ->and(Document::query()->count())->toBe($documents);

    // Recovery resolves the open notification; a later drop opens a new one.
    $this->postReceipt(10, 10, externalId: 'AC14-GR-2');
    expect($reorder->check())->toHaveCount(0)
        ->and(DB::table('inv_reorder_notifications')->whereNotNull('resolved_at')->count())->toBe(1);
    app(InventoryManager::class)->reserve(1, 10, 1, 'sales_order', 'AC14-SO');
    expect($reorder->check())->toHaveCount(1)
        ->and(DB::table('inv_reorder_notifications')->count())->toBe(2)
        ->and(DB::table('inv_reorder_notifications')->whereNotNull('open_key')->count())->toBe(1);
    Illuminate\Support\Facades\Event::assertDispatchedTimes(ESolution\Inventory\Events\ReorderPointReached::class, 2);
});

test('AC-15 negative stock requires history and settles at actual receipt cost', function (): void {
    expect(fn() => $this->postIssue(1, externalId: 'AC15-BLOCKED'))
        ->toThrow(DomainException::class, 'Insufficient stock');

    config()->set('inventory.policies.negative_stock.mode', 'allow');
    $this->postReceipt(1, 10, externalId: 'AC15-HISTORY');
    $this->postIssue(1, externalId: 'AC15-ZERO');
    $this->postIssue(2, externalId: 'AC15-NEGATIVE');
    $this->postReceipt(2, 12, externalId: 'AC15-SETTLE');

    expect((float) DB::table('inv_cost_adjustments')->value('settled_qty'))->toBe(2.0)
        ->and((float) DB::table('inv_cost_adjustments')->value('amount_delta'))->toBe(4.0);
});

test('AC-16 quantity locks keep locked stock out of outbound movement at warehouse and rack scope', function (): void {
    DB::table('inv_storage_locations')->insert([
        ['id' => 10, 'organization_id' => 1, 'type' => 'rack', 'code' => 'R-10', 'name' => 'R10', 'created_at' => now(), 'updated_at' => now()],
        ['id' => 11, 'organization_id' => 1, 'type' => 'rack', 'code' => 'R-11', 'name' => 'R11', 'created_at' => now(), 'updated_at' => now()],
    ]);
    $manager = app(InventoryManager::class);
    $this->postReceipt(5, 10, externalId: 'AC16-R10', locationId: 10);
    $this->postReceipt(5, 10, externalId: 'AC16-R11', locationId: 11);

    $lock = $manager->lock(1, 'rack', 10, 4, 'QC hold');
    expect($manager->availability(1, 1)->availableQty())->toBe('6.000000')
        ->and(fn() => $this->postIssue(2, externalId: 'AC16-R10-OUT', locationId: 10))->toThrow(DomainException::class, 'locked stock')
        ->and(fn() => $this->postIssue(7, externalId: 'AC16-WH-OUT'))->toThrow(DomainException::class, 'locked stock');
    // Another rack, and the unlocked rack quantity, remain usable.
    expect($this->postIssue(5, externalId: 'AC16-R11-OUT', locationId: 11)->status)->toBe(DocumentStatus::POSTED)
        ->and($this->postIssue(1, externalId: 'AC16-R10-FREE', locationId: 10)->status)->toBe(DocumentStatus::POSTED);

    $manager->unlock($lock->id);
    $manager->unlock($lock->id); // idempotent
    expect($this->postIssue(4, externalId: 'AC16-AFTER-UNLOCK', locationId: 10)->status)->toBe(DocumentStatus::POSTED)
        ->and(fn() => $manager->lock(1, 'rack', 999, 1))->toThrow(Illuminate\Database\Eloquent\ModelNotFoundException::class)
        ->and(fn() => $manager->lock(1, 'zone', 1, 1))->toThrow(DomainException::class, 'warehouse or rack')
        ->and(fn() => $manager->lock(1, 'warehouse', 1, 0))->toThrow(DomainException::class, 'positive');
});

test('AC-16 freeze blocks every movement at its scope except stock counts', function (): void {
    DB::table('inv_organizations')->insert(['id' => 2, 'type' => 'warehouse', 'code' => 'WH-02', 'name' => 'Branch', 'created_at' => now(), 'updated_at' => now()]);
    $manager = app(InventoryManager::class);
    $this->postReceipt(5, 10, externalId: 'AC16-F-GR');

    $freeze = $manager->freeze(null, 'warehouse', 1, 'Count session');
    expect(fn() => $this->postReceipt(1, 10, externalId: 'AC16-F-IN'))->toThrow(DomainException::class, 'frozen')
        ->and(fn() => $this->postIssue(1, externalId: 'AC16-F-OUT'))->toThrow(DomainException::class, 'frozen')
        ->and(fn() => $manager->transfer(new \ESolution\Inventory\DTO\TransferData(1, 2, '2026-08-31', 'AC16-F-TR', [new LineData(1, 1, 1, 1)])))
        ->toThrow(DomainException::class, 'frozen');

    // The count that the freeze protects can still post its variance.
    $count = $manager->post(new DocumentData(
        type: 'stock_count',
        organizationId: 1,
        trxDate: '2026-08-31',
        externalId: 'AC16-F-COUNT',
        lines: [new LineData(1, 1, 1, 4)],
    ));
    expect($count->status)->toBe(DocumentStatus::POSTED)
        ->and($manager->availability(1, 1)->onHandQty)->toBe('4.000000');

    // Other warehouses are unaffected; an expired freeze no longer applies.
    expect(app(InventoryManager::class)->post(new DocumentData(
        type: 'purchase_receipt',
        organizationId: 1,
        trxDate: '2026-08-31',
        externalId: 'AC16-F-WH2',
        lines: [new LineData(1, 1, 2, 1, unitCost: 10)],
    ))->status)->toBe(DocumentStatus::POSTED);
    $manager->unlock($freeze->id);
    $manager->freeze(1, 'warehouse', 1, 'Expired', now()->subMinute());
    expect($this->postIssue(1, externalId: 'AC16-F-AFTER')->status)->toBe(DocumentStatus::POSTED);
});

test('AC-17 custom document types register without patching Core', function (): void {
    app(DocumentTypeRegistry::class)->register('custom_receipt', new DocumentTypeDefinition('in'));
    $document = app(InventoryManager::class)->post(new DocumentData(
        type: 'custom_receipt',
        organizationId: 1,
        trxDate: '2026-08-31',
        externalId: 'AC17-CUSTOM',
        lines: [new LineData(1, 1, 1, 1, unitCost: 5)],
    ));

    expect($document->status)->toBe(DocumentStatus::POSTED);
});

test('AC-18 posting proceeds when approval is disabled', function (): void {
    config()->set('inventory.approval.enabled', false);

    expect($this->postReceipt(externalId: 'AC18-GR')->status)->toBe(DocumentStatus::POSTED);
});

test('AC-19 posting proceeds when accounting is disabled', function (): void {
    config()->set('inventory.accounting.enabled', false);

    expect($this->postReceipt(externalId: 'AC19-GR')->status)->toBe(DocumentStatus::POSTED);
});

test('AC-20 accounting failure after commit is recorded without losing the stock posting', function (): void {
    app()->instance(AccountingBridge::class, new class implements AccountingBridge {
        public function post(Document $document, AccountingPostingData $data): ?string
        {
            throw new DomainException('Stub accounting failure.');
        }

        public function reverse(Document $originalDocument, string $reason): void {}
    });

    // The journal is posted after commit; failures are recorded and retried by inventory:accounting:sync.
    expect($this->postReceipt(externalId: 'AC20-GR')->refresh()->accounting_error)->toBe('Stub accounting failure.');
    expect(Document::query()->count())->toBe(1)
        ->and(StockLedger::query()->count())->toBe(1)
        ->and(DB::table('inv_cost_layers')->count())->toBe(1);
});

test('AC-21 Core document status remains separate from approval status', function (): void {
    $approval = new FakeApprovalWorkflowGateway();
    $approval->requireApproval();
    app()->instance(ApprovalBridge::class, new ExternalApprovalBridge($approval));
    $document = $this->postReceipt(externalId: 'AC21-GR');

    expect($document->status)->toBe(DocumentStatus::WAITING_APPROVAL)
        ->and($document->approval_status)->toBe('pending_approval');
});

test('AC-22 domain events emit at documented lifecycle points', function (): void {
    $received = [];
    Illuminate\Support\Facades\Event::listen(ESolution\Inventory\Events\DocumentPosted::class, function ($event) use (&$received): void {
        // Delivered once per posted document, after commit, with the posted state visible.
        $received[] = [$event->document->external_id, $event->document->status->value, DB::transactionLevel(),
            DB::table('inv_documents')->where('id', $event->document->id)->value('status')];
    });

    $this->postReceipt(externalId: 'AC22-GR');
    $receipt = $this->postReceipt(externalId: 'AC22-GR-2');
    DB::table('inv_organizations')->insert(['id' => 2, 'type' => 'warehouse', 'code' => 'WH-02', 'name' => 'Branch', 'created_at' => now(), 'updated_at' => now()]);
    app(InventoryManager::class)->transfer(new ESolution\Inventory\DTO\TransferData(1, 2, '2026-08-31', 'AC22-TR', [new LineData(1, 1, 1, 1)]));
    app(InventoryManager::class)->reverse(new ESolution\Inventory\DTO\ReversalRequest($receipt->id, 'AC22 correction', 'AC22-REV'));
    $approval = new FakeApprovalWorkflowGateway();
    $approval->requireApproval();
    app()->instance(ApprovalBridge::class, new ExternalApprovalBridge($approval));
    app()->forgetInstance(ESolution\Inventory\Services\PostingEngine::class);
    app()->forgetInstance(InventoryManager::class);
    $paused = $this->postReceipt(externalId: 'AC22-PAUSED');
    expect(array_column($received, 0))->toBe(['AC22-GR', 'AC22-GR-2', 'AC22-TR', 'AC22-REV']); // waiting for approval: no posted event yet

    DB::table('inv_documents')->where('id', $paused->id)->update(['status' => 'approved']);
    app(InventoryManager::class)->resumeApproved($paused->id);
    app(InventoryManager::class)->resumeApproved($paused->id); // duplicate delivery: no second event

    expect(array_column($received, 0))->toBe(['AC22-GR', 'AC22-GR-2', 'AC22-TR', 'AC22-REV', 'AC22-PAUSED'])
        ->and(array_unique(array_column($received, 1)))->toBe(['posted'])
        ->and(array_unique(array_column($received, 2)))->toBe([0])
        ->and(array_unique(array_column($received, 3)))->toBe(['posted']);
});

test('AC-23 reservation changes availability state without ledger effects', function (): void {
    $manager = app(InventoryManager::class);
    $reservation = $manager->reserve(1, 10, 1, 'sales_order', 'AC23-SO');
    $reservation = $manager->consume($reservation->getKey(), 3, 'AC23-FULFILL');
    $reservation = $manager->release($reservation->getKey(), 2);

    expect($reservation->remaining_qty)->toBe('5.000000')
        ->and(StockLedger::query()->count())->toBe(0)
        ->and(DB::table('inv_cost_layers')->count())->toBe(0);
});
