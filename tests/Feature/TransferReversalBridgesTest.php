<?php

use ESolution\Inventory\Bridges\ExternalAccountingBridge;
use ESolution\Inventory\Bridges\ExternalApprovalBridge;
use ESolution\Inventory\Bridges\Support\MappingKeyGuard;
use ESolution\Inventory\Bridges\Support\ServiceCodeResolver;
use ESolution\Inventory\Contracts\AccountingBridge;
use ESolution\Inventory\Contracts\AccountingJournalGateway;
use ESolution\Inventory\Contracts\ApprovalBridge;
use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\DTO\ReversalRequest;
use ESolution\Inventory\DTO\TransferData;
use ESolution\Inventory\Exceptions\AccountingMappingIncompleteException;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Models\Serial;
use ESolution\Inventory\Models\StockLedger;
use ESolution\Inventory\Services\InventoryManager;
use ESolution\Inventory\Services\PostingEngine;
use ESolution\Inventory\Tests\Fakes\FakeAccountingJournalGateway;
use ESolution\Inventory\Tests\Fakes\FakeApprovalWorkflowGateway;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->installInventorySchema();
    DB::table('inv_organizations')->insert(['id' => 2, 'type' => 'warehouse', 'code' => 'BRANCH', 'name' => 'Branch']);
    config([
        'inventory.accounting.service_code_map.warehouse_transfer' => 'STOCK_TRANSFER',
        'inventory.accounting.document_mapping_keys.warehouse_transfer' => [
            'inventory_debit' => 'stock_transfer_inventory_d', 'inventory_credit' => 'stock_transfer_inventory_k',
        ],
    ]);
});

function bridgeAccounting(): FakeAccountingJournalGateway
{
    $gateway = new FakeAccountingJournalGateway();
    config(['inventory.accounting.enabled' => true]);
    app()->instance(AccountingJournalGateway::class, $gateway);
    app()->instance(AccountingBridge::class, new ExternalAccountingBridge($gateway, app(ServiceCodeResolver::class), app(MappingKeyGuard::class)));
    app()->forgetInstance(PostingEngine::class);
    app()->forgetInstance(InventoryManager::class);

    return $gateway;
}

function bridgeApproval(): FakeApprovalWorkflowGateway
{
    $gateway = new FakeApprovalWorkflowGateway();
    app()->instance(ApprovalBridge::class, new ExternalApprovalBridge($gateway));
    app()->forgetInstance(PostingEngine::class);
    app()->forgetInstance(InventoryManager::class);

    return $gateway;
}

function bridgeReceipt(string $key = 'GR-1', ?int $serialId = null): Document
{
    return app(InventoryManager::class)->post(new DocumentData('purchase_receipt', 1, '2026-09-01', [
        $serialId === null ? new LineData(1, 1, 1, 3, totalCost: '100') : new LineData(1, 1, 1, 1, unitCost: 5, serialId: $serialId),
    ], $key, additionalJournalLines: [['mapping_key' => 'purchase_credit_ap_k', 'amount' => $serialId === null ? '100' : '5']]));
}

function bridgeTransfer(string $key = 'TR-1', int|float|string $qty = 3): Document
{
    return app(InventoryManager::class)->transfer(new TransferData(1, 2, '2026-09-02', $key, [new LineData(1, 1, 1, $qty)]));
}

it('posts one balanced transfer journal when the warehouses use different inventory accounts', function (): void {
    $gateway = bridgeAccounting();
    config(['inventory.accounting.warehouse_inventory_accounts' => [1 => 'ACC-INV-1', 2 => 'ACC-INV-2']]);
    bridgeReceipt();
    $transfer = bridgeTransfer()->refresh();

    $payload = end($gateway->posts)['payload'];
    expect($payload['service_code'])->toBe('STOCK_TRANSFER')
        ->and($payload['source_id'])->toBe((string) $transfer->id)
        ->and($payload['items'])->toEqual([
            ['mapping_key' => 'stock_transfer_inventory_d', 'amount' => '100.000000', 'account_id' => 'ACC-INV-2'],
            ['mapping_key' => 'stock_transfer_inventory_k', 'amount' => '100.000000', 'account_id' => 'ACC-INV-1'],
        ])
        ->and($transfer->accounting_journal_id)->toBe('journal-2')
        ->and($transfer->accounting_error)->toBeNull();
});

it('records a transfer between warehouses on the same inventory account as not requiring a journal', function (): void {
    $gateway = bridgeAccounting();
    config(['inventory.accounting.warehouse_inventory_accounts' => ['default' => 'ACC-INV']]);
    bridgeReceipt();
    $transfer = bridgeTransfer()->refresh();

    expect($gateway->posts)->toHaveCount(1)
        ->and($transfer->accounting_synced_at)->not->toBeNull()
        ->and($transfer->accounting_journal_id)->toBeNull();
});

it('rejects a transfer whose warehouse has no inventory account while the other has one', function (): void {
    bridgeAccounting();
    config(['inventory.accounting.warehouse_inventory_accounts' => [1 => 'ACC-INV-1']]);
    bridgeReceipt();

    expect(fn() => bridgeTransfer())->toThrow(ESolution\Inventory\Exceptions\AccountingMappingIncompleteException::class, 'warehouse 2')
        ->and(Document::query()->where('document_type', 'warehouse_transfer')->count())->toBe(0);
});

it('rejects a transfer whose mapping keys are not dynamic, so both legs cannot post to one fixed account', function (): void {
    $gateway = bridgeAccounting();
    $gateway->mappingKeys = [
        'stock_transfer_inventory_d' => ['is_dynamic' => false, 'account_id' => 'ACC-FIXED'],
        'stock_transfer_inventory_k' => ['is_dynamic' => true, 'account_id' => null],
    ];
    config(['inventory.accounting.warehouse_inventory_accounts' => [1 => 'ACC-INV-1', 2 => 'ACC-INV-2']]);
    bridgeReceipt();

    expect(fn() => bridgeTransfer())->toThrow(AccountingMappingIncompleteException::class, "'stock_transfer_inventory_d' must be dynamic");
    expect(Document::query()->where('document_type', 'warehouse_transfer')->exists())->toBeFalse()
        ->and($gateway->posts)->toHaveCount(1);
});

it('fails closed without a journal when both transfer legs resolve to one account at posting time', function (): void {
    $gateway = bridgeAccounting();
    config(['inventory.accounting.warehouse_inventory_accounts' => [1 => 'ACC-INV-1', 2 => 'ACC-INV-2']]);
    bridgeReceipt();
    $gateway->postException = new RuntimeException('accounting down');
    $transfer = bridgeTransfer();
    // The mapping changed to fixed accounts after the transfer posted; the retry must not book a no-op journal.
    $gateway->postException = null;
    $gateway->mappingKeys = [
        'stock_transfer_inventory_d' => ['is_dynamic' => false, 'account_id' => 'ACC-FIXED'],
        'stock_transfer_inventory_k' => ['is_dynamic' => false, 'account_id' => 'ACC-FIXED'],
    ];
    $this->artisan('inventory:accounting:sync');

    expect($transfer->refresh()->accounting_synced_at)->toBeNull()
        ->and($transfer->accounting_error)->toContain('ACC-FIXED')
        ->and($gateway->posts)->toHaveCount(1);
});

it('records a failed transfer journal and posts it once on retry', function (): void {
    $gateway = bridgeAccounting();
    config(['inventory.accounting.warehouse_inventory_accounts' => [1 => 'ACC-INV-1', 2 => 'ACC-INV-2']]);
    bridgeReceipt();
    $gateway->postException = new RuntimeException('accounting down');
    $transfer = bridgeTransfer()->refresh();

    expect($transfer->status->value)->toBe('posted')
        ->and($transfer->accounting_error)->toBe('accounting down')
        ->and($transfer->accounting_synced_at)->toBeNull();

    $gateway->postException = null;
    $this->artisan('inventory:accounting:sync')->assertSuccessful();
    $this->artisan('inventory:accounting:sync')->assertSuccessful();

    expect($transfer->refresh()->accounting_journal_id)->toBe('journal-2')
        ->and($gateway->posts)->toHaveCount(2);
});

it('posts a transfer when approval-flow is installed but no transfer workflow is configured', function (): void {
    $approval = bridgeApproval();
    bridgeReceipt();
    $transfer = bridgeTransfer();

    expect($transfer->status->value)->toBe('posted')
        ->and(collect($approval->checks)->pluck('module')->all())->toContain('warehouse_transfer');
});

it('pauses a transfer for a configured approval workflow and posts it on approval', function (): void {
    bridgeReceipt();
    $approval = bridgeApproval();
    $approval->requireApproval();
    $transfer = bridgeTransfer();

    expect($transfer->status->value)->toBe('waiting_approval')
        ->and(StockLedger::query()->whereIn('document_line_id', $transfer->lines()->select('id'))->count())->toBe(0)
        ->and(bridgeTransfer()->id)->toBe($transfer->id);

    $transfer->forceFill(['approval_status' => 'approved'])->save();

    expect($transfer->refresh()->status->value)->toBe('posted')
        ->and(app(InventoryManager::class)->availability(1, 2)->onHandQty)->toBe('3.000000');
});

it('pauses a reversal for a configured approval workflow and reverses on approval', function (): void {
    $receipt = bridgeReceipt();
    $approval = bridgeApproval();
    $approval->requireApproval();
    $reversal = app(InventoryManager::class)->reverse(new ReversalRequest($receipt->id, 'wrong supplier'));

    expect($reversal->status->value)->toBe('waiting_approval')
        ->and(app(InventoryManager::class)->availability(1, 1)->onHandQty)->toBe('3.000000');

    $reversal->forceFill(['approval_status' => 'approved'])->save();

    expect($reversal->refresh()->status->value)->toBe('posted')
        ->and($receipt->refresh()->status->value)->toBe('reversed')
        ->and(app(InventoryManager::class)->availability(1, 1)->onHandQty)->toBe('0.000000');
});

it('treats a rejected reversal as terminal so the original can be reversed again', function (): void {
    config(['inventory.approval.rejection_status_map.reversal' => 'draft']);
    $receipt = bridgeReceipt();
    $approval = bridgeApproval();
    $approval->requireApproval();
    $rejected = app(InventoryManager::class)->reverse(new ReversalRequest($receipt->id, 'wrong supplier'));
    $rejected->forceFill(['approval_status' => 'rejected'])->save();

    expect($rejected->refresh()->status->value)->toBe('cancelled')
        ->and($rejected->reversal_of_id)->toBeNull()
        ->and($rejected->source_id)->toBe((string) $receipt->id)
        ->and($rejected->meta['_cancelled_reversal'])->toEqual(['reversal_of_id' => $receipt->id, 'external_id' => 'reversal:' . $receipt->id]);

    // The same default key is free again; the new request pauses, is approved and posts.
    $again = app(InventoryManager::class)->reverse(new ReversalRequest($receipt->id, 'wrong supplier'));
    expect($again->id)->not->toBe($rejected->id)
        ->and($again->status->value)->toBe('waiting_approval');
    $again->forceFill(['approval_status' => 'approved'])->save();
    expect($again->refresh()->status->value)->toBe('posted')
        ->and($receipt->refresh()->status->value)->toBe('reversed');

    // Once one is posted, a new request is rejected and an identical retry returns it.
    expect(fn() => app(InventoryManager::class)->reverse(new ReversalRequest($receipt->id, 'again', 'REV-NEW')))->toThrow(DomainException::class);
    expect(app(InventoryManager::class)->reverse(new ReversalRequest($receipt->id, 'wrong supplier'))->id)->toBe($again->id)
        ->and(Document::query()->where('document_type', 'reversal')->count())->toBe(2);
});

it('rejects a second active reversal while one is pending approval', function (): void {
    $receipt = bridgeReceipt();
    bridgeApproval()->requireApproval();
    $pending = app(InventoryManager::class)->reverse(new ReversalRequest($receipt->id, 'first'));

    expect(fn() => app(InventoryManager::class)->reverse(new ReversalRequest($receipt->id, 'second', 'REV-2')))->toThrow(DomainException::class)
        ->and(Document::query()->where('reversal_of_id', $receipt->id)->pluck('id')->all())->toBe([$pending->id]);
});

it('reverses the original journal through the accounting reversal API, leaving the original untouched', function (): void {
    $gateway = bridgeAccounting();
    $receipt = bridgeReceipt()->refresh();
    $reversal = app(InventoryManager::class)->reverse(new ReversalRequest($receipt->id, 'wrong supplier'))->refresh();

    expect($gateway->reversals)->toHaveCount(1)
        ->and($gateway->reversals[0]['journal_id'])->toBe($receipt->accounting_journal_id)
        ->and($reversal->accounting_journal_id)->toBe('reversal-of-' . $receipt->accounting_journal_id)
        ->and($receipt->refresh()->accounting_journal_id)->toBe('journal-1')
        ->and($gateway->posts)->toHaveCount(1);

    // Idempotent re-sync: no second accounting reversal.
    expect(app(InventoryManager::class)->syncAccounting($reversal->id))->toBe($reversal->accounting_journal_id)
        ->and($gateway->reversals)->toHaveCount(1);
});

it('requires the original journal to settle before a reversal', function (): void {
    $gateway = bridgeAccounting();
    $gateway->postException = new RuntimeException('accounting down');
    $receipt = bridgeReceipt();

    expect(fn() => app(InventoryManager::class)->reverse(new ReversalRequest($receipt->id, 'wrong supplier')))
        ->toThrow(DomainException::class, 'inventory:accounting:sync')
        ->and(Document::query()->where('document_type', 'reversal')->count())->toBe(0);

    $gateway->postException = null;
    app(InventoryManager::class)->syncAccounting($receipt->id);
    $reversal = app(InventoryManager::class)->reverse(new ReversalRequest($receipt->id, 'wrong supplier'))->refresh();

    expect($reversal->accounting_journal_id)->toBe('reversal-of-journal-1');
});

it('rejects receiving a serial that is already in stock', function (): void {
    Serial::create(['id' => 1, 'item_id' => 1, 'serial_no' => 'SN-1', 'status' => 'in_stock']);
    bridgeReceipt('GR-SN-1', 1);

    expect(fn() => bridgeReceipt('GR-SN-1-AGAIN', 1))->toThrow(DomainException::class, 'already in stock')
        ->and(Serial::query()->findOrFail(1)->warehouse_id)->toBe(1);
});

it('falls back to the 4.2 defaults when the published config predates them, keeping host overrides', function (): void {
    $published = require dirname(__DIR__, 2) . '/config/inventory.php';
    unset($published['accounting']['service_code_map']['warehouse_transfer'], $published['accounting']['warehouse_inventory_accounts']);
    config(['inventory' => $published]);
    (new ESolution\Inventory\InventoryServiceProvider(app()))->register();

    expect(app(ServiceCodeResolver::class)->resolve('warehouse_transfer'))->toBe('STOCK_TRANSFER')
        ->and(config('inventory.accounting.warehouse_inventory_accounts'))->toBe([]);

    $published['accounting']['service_code_map']['warehouse_transfer'] = null;
    config(['inventory' => $published]);
    (new ESolution\Inventory\InventoryServiceProvider(app()))->register();
    expect(app(ServiceCodeResolver::class)->resolve('warehouse_transfer'))->toBeNull();
});

it('returns the existing transfer journal on re-sync even after the mapping changed', function (): void {
    $gateway = bridgeAccounting();
    config(['inventory.accounting.warehouse_inventory_accounts' => [1 => 'ACC-INV-1', 2 => 'ACC-INV-2']]);
    bridgeReceipt();
    $transfer = bridgeTransfer()->refresh();
    $gateway->mappingKeys = [
        'stock_transfer_inventory_d' => ['is_dynamic' => false, 'account_id' => 'ACC-FIXED'],
        'stock_transfer_inventory_k' => ['is_dynamic' => false, 'account_id' => 'ACC-FIXED'],
    ];

    expect($transfer->accounting_journal_id)->toBe('journal-2')
        ->and(app(InventoryManager::class)->syncAccounting($transfer->id))->toBe('journal-2')
        ->and($transfer->refresh()->accounting_error)->toBeNull()
        ->and($gateway->posts)->toHaveCount(2);
});
