<?php

use ESolution\Inventory\Bridges\ExternalAccountingBridge;
use ESolution\Inventory\Bridges\ExternalApprovalBridge;
use ESolution\Inventory\Bridges\NullAccountingBridge;
use ESolution\Inventory\Contracts\AccountingBridge;
use ESolution\Inventory\Contracts\ApprovalBridge;
use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\DTO\ReversalRequest;
use ESolution\Inventory\DTO\TransferData;
use ESolution\Inventory\Exceptions\AccountingMappingIncompleteException;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Services\InventoryManager;
use ESolution\Inventory\Tests\Support\RealApprovalFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Runs only where the CI "Optional packages" job installs the real
 * elgibor-solution/laravel-accounting and e-solution/laravel-approval-flow.
 */
beforeEach(function (): void {
    if (! RealApprovalFixture::packagesInstalled()) {
        $this->markTestSkipped('Real laravel-accounting and laravel-approval-flow are not installed.');
    }
    RealApprovalFixture::boot($this->app);
    $this->installInventorySchema();
    RealApprovalFixture::seedAccounting();
});

function realReceipt(string $externalId, float $qty = 10, float $cost = 5): Document
{
    return app(InventoryManager::class)->post(new DocumentData(
        type: 'purchase_receipt',
        organizationId: 1,
        trxDate: now()->toDateString(),
        externalId: $externalId,
        lines: [new LineData(1, 1, 1, $qty, unitCost: $cost)],
        additionalJournalLines: [['mapping_key' => 'purchase_credit_ap_k', 'amount' => $qty * $cost]],
    ));
}

function journalFor(Document $document): ?object
{
    return DB::table('acc_journal_entries')
        ->where('source_type', $document->getMorphClass())
        ->where('source_id', (string) $document->getKey())
        ->where('is_reversal', false)
        ->first();
}

test('real accounting only posts a balanced journal through the real JournalService', function (): void {
    config()->set('inventory.accounting.enabled', true);

    $document = realReceipt('REAL-ACC-1')->refresh();

    $journal = journalFor($document);
    expect(app(AccountingBridge::class))->toBeInstanceOf(ExternalAccountingBridge::class)
        ->and(app(ApprovalBridge::class))->toBeInstanceOf(ExternalApprovalBridge::class)
        ->and($document->status->value)->toBe('posted')
        ->and($document->accounting_error)->toBeNull()
        ->and($document->accounting_journal_id)->toBe((string) $journal->id)
        ->and((float) DB::table('acc_journal_entry_details')->where('journal_entry_id', $journal->id)->sum('debit'))->toBe(50.0)
        ->and((float) DB::table('acc_journal_entry_details')->where('journal_entry_id', $journal->id)->sum('credit'))->toBe(50.0);

    // Idempotent re-sync returns the same journal.
    expect(app(InventoryManager::class)->syncAccounting($document->id))->toBe((string) $journal->id)
        ->and(DB::table('acc_journal_entries')->count())->toBe(1);
});

test('real accounting rejects an unmapped service code and records the failure without a journal', function (): void {
    config()->set('inventory.accounting.enabled', true);
    DB::table('acc_service_accounts')->where('mapping_key', 'purchase_credit_ap_k')->delete();

    $document = realReceipt('REAL-ACC-UNMAPPED')->refresh();

    expect($document->status->value)->toBe('posted')
        ->and($document->accounting_journal_id)->toBeNull()
        ->and($document->accounting_error)->toContain('purchase_credit_ap_k')
        ->and(DB::table('acc_journal_entries')->count())->toBe(0);
});

test('real accounting fails closed before posting when Core has no service mapping', function (): void {
    config()->set('inventory.accounting.enabled', true);
    config()->set('inventory.accounting.service_code_map', []);

    expect(fn() => app(InventoryManager::class)->post(new DocumentData(
        type: 'purchase_receipt',
        organizationId: 1,
        trxDate: now()->toDateString(),
        externalId: 'REAL-ACC-FAILCLOSED',
        lines: [new LineData(1, 1, 1, 1, unitCost: 5)],
        additionalJournalLines: [['mapping_key' => 'purchase_credit_ap_k', 'amount' => 5]],
    )))->toThrow(AccountingMappingIncompleteException::class);
    expect(Document::query()->count())->toBe(0)
        ->and(DB::table('acc_journal_entries')->count())->toBe(0);
});

test('real accounting reversal creates one linked reversing journal and rejects a second reversal', function (): void {
    config()->set('inventory.accounting.enabled', true);
    config()->set('accounting.locale', 'en'); // 5.x messages default to Indonesian; 4.x ignores this key
    $document = realReceipt('REAL-ACC-REV')->refresh();

    app(AccountingBridge::class)->reverse($document, 'Correction');

    $reversal = DB::table('acc_journal_entries')->where('is_reversal', true)->sole();
    expect((string) $reversal->reversal_of_id)->toBe((string) journalFor($document)->id);
    expect(fn() => app(AccountingBridge::class)->reverse($document, 'Again'))->toThrow('already been reversed');
    expect(DB::table('acc_journal_entries')->where('is_reversal', true)->count())->toBe(1);
});

test('real approval only pauses, then the real approve call resumes posting exactly once', function (): void {
    config()->set('inventory.accounting.enabled', false);
    RealApprovalFixture::requireApprovalFor('purchase_receipt');

    $document = realReceipt('REAL-APR-1');
    expect(app(AccountingBridge::class))->toBeInstanceOf(NullAccountingBridge::class)
        ->and($document->status->value)->toBe('waiting_approval')
        ->and($document->approval_status)->toBe('pending_approval')
        ->and(DB::table('inv_stock_ledgers')->count())->toBe(0)
        ->and(DB::table('approval_instances')->count())->toBe(1);

    // Idempotent retry of the same submission creates no second ApprovalInstance.
    expect(realReceipt('REAL-APR-1')->id)->toBe($document->id)
        ->and(DB::table('approval_instances')->count())->toBe(1);

    RealApprovalFixture::actOnPendingTask('approve');

    $document->refresh();
    expect($document->status->value)->toBe('posted')
        ->and($document->approval_status)->toBe('approved')
        ->and(DB::table('inv_stock_ledgers')->count())->toBe(1);

    // A duplicate status write (redelivered callback) does not post twice.
    $document->forceFill(['approval_status' => 'pending_approval'])->save();
    $document->forceFill(['approval_status' => 'approved'])->save();
    expect(DB::table('inv_stock_ledgers')->count())->toBe(1);
});

test('real approval rejection applies the configured Core rejection target', function (string $target): void {
    config()->set('inventory.approval.rejection_status_map.purchase_receipt', $target);
    RealApprovalFixture::requireApprovalFor('purchase_receipt');
    $document = realReceipt('REAL-APR-REJ-' . $target);

    RealApprovalFixture::actOnPendingTask('reject');

    expect($document->refresh()->status->value)->toBe($target)
        ->and($document->approval_status)->toBe('rejected')
        ->and(DB::table('inv_stock_ledgers')->count())->toBe(0);
})->with(['draft', 'cancelled']);

test('real approval and real accounting both enabled post the journal only after final approval', function (): void {
    config()->set('inventory.accounting.enabled', true);
    RealApprovalFixture::requireApprovalFor('purchase_receipt');

    $document = realReceipt('REAL-BOTH-1');
    expect($document->status->value)->toBe('waiting_approval')
        ->and(DB::table('acc_journal_entries')->count())->toBe(0);

    RealApprovalFixture::actOnPendingTask('approve');

    $document->refresh();
    expect($document->status->value)->toBe('posted')
        ->and($document->accounting_journal_id)->toBe((string) journalFor($document)->id)
        ->and(DB::table('acc_journal_entries')->count())->toBe(1)
        ->and(DB::table('inv_stock_ledgers')->count())->toBe(1);
});

/** A STOCK_TRANSFER service with dynamic inventory keys and a second inventory account for warehouse 2. */
function realTransferAccounting(): void
{
    $now = now();
    DB::table('inv_organizations')->insert(['id' => 2, 'type' => 'warehouse', 'code' => 'BRANCH', 'name' => 'Branch']);
    $category = (string) DB::table('acc_account_categories')->value('id');
    $branch = (string) Str::uuid();
    DB::table('acc_accounts')->insert(['id' => $branch, 'category_id' => $category, 'code' => '1310', 'name' => 'inventory branch', 'created_at' => $now, 'updated_at' => $now]);
    $service = (string) Str::uuid();
    DB::table('acc_services')->insert(['id' => $service, 'service_code' => 'STOCK_TRANSFER', 'service_name' => 'Stock transfer', 'module_name' => 'inventory', 'created_at' => $now, 'updated_at' => $now]);
    foreach ([['stock_transfer_inventory_d', 'D'], ['stock_transfer_inventory_k', 'K']] as [$key, $position]) {
        DB::table('acc_service_accounts')->insert(['id' => (string) Str::uuid(), 'service_id' => $service, 'mapping_key' => $key, 'mapping_name' => $key, 'position' => $position, 'account_id' => null, 'is_dynamic' => true, 'created_at' => $now, 'updated_at' => $now]);
    }
    config([
        'inventory.accounting.enabled' => true,
        'inventory.accounting.warehouse_inventory_accounts' => [1 => (string) DB::table('acc_accounts')->where('code', '1300')->value('id'), 2 => $branch],
        'inventory.accounting.document_mapping_keys.warehouse_transfer' => [
            'inventory_debit' => 'stock_transfer_inventory_d', 'inventory_credit' => 'stock_transfer_inventory_k',
        ],
    ]);
}

function realTransfer(string $externalId, float $qty = 4): Document
{
    return app(InventoryManager::class)->transfer(new TransferData(1, 2, now()->toDateString(), $externalId, [new LineData(1, 1, 1, $qty)]));
}

test('real accounting journals a transfer between inventory accounts and reverses it through the reversal API', function (): void {
    realTransferAccounting();
    realReceipt('REAL-TR-GR');

    // approval-flow is installed (ExternalApprovalBridge) but no transfer workflow exists: the transfer posts.
    $transfer = realTransfer('REAL-TR-1')->refresh();
    $journal = journalFor($transfer);
    $details = DB::table('acc_journal_entry_details')->where('journal_entry_id', $journal->id)->get();
    expect($transfer->status->value)->toBe('posted')
        ->and($transfer->accounting_error)->toBeNull()
        ->and($transfer->accounting_journal_id)->toBe((string) $journal->id)
        ->and($details)->toHaveCount(2)
        ->and((float) $details->firstWhere('account_id', config('inventory.accounting.warehouse_inventory_accounts.2'))->debit)->toBe(20.0)
        ->and((float) $details->firstWhere('account_id', config('inventory.accounting.warehouse_inventory_accounts.1'))->credit)->toBe(20.0);

    $reversal = app(InventoryManager::class)->reverse(new ReversalRequest($transfer->id, 'Wrong branch'))->refresh();
    $reversing = DB::table('acc_journal_entries')->where('is_reversal', true)->sole();
    expect((string) $reversing->reversal_of_id)->toBe((string) $journal->id)
        ->and($reversal->accounting_journal_id)->toBe((string) $reversing->id)
        ->and(app(InventoryManager::class)->syncAccounting($reversal->id))->toBe((string) $reversing->id)
        ->and(DB::table('acc_journal_entries')->where('is_reversal', true)->count())->toBe(1)
        ->and((bool) DB::table('acc_journal_entries')->where('id', $journal->id)->value('is_reversal'))->toBeFalse()
        ->and(DB::table('acc_journal_entries')->where('id', $journal->id)->exists())->toBeTrue();
});

test('real accounting skips the journal for a transfer within one inventory account', function (): void {
    realTransferAccounting();
    config()->set('inventory.accounting.warehouse_inventory_accounts.2', config('inventory.accounting.warehouse_inventory_accounts.1'));
    realReceipt('REAL-TR-SAME-GR');

    $transfer = realTransfer('REAL-TR-SAME')->refresh();
    expect($transfer->accounting_synced_at)->not->toBeNull()
        ->and($transfer->accounting_journal_id)->toBeNull()
        ->and(journalFor($transfer))->toBeNull();
});

test('real approval pauses a configured transfer and a receipt reversal, then posts them with their journals', function (): void {
    realTransferAccounting();
    $receipt = realReceipt('REAL-TR-APR-GR')->refresh();
    RealApprovalFixture::requireApprovalFor('warehouse_transfer');
    RealApprovalFixture::requireApprovalFor('reversal');

    $transfer = realTransfer('REAL-TR-APR', 10);
    expect($transfer->status->value)->toBe('waiting_approval')
        ->and(journalFor($transfer))->toBeNull();
    RealApprovalFixture::actOnPendingTask('approve');
    expect($transfer->refresh()->status->value)->toBe('posted')
        ->and($transfer->accounting_journal_id)->toBe((string) journalFor($transfer)->id);

    // The receipt's stock left W1, so reverse the transfer first, then the receipt.
    $undo = app(InventoryManager::class)->reverse(new ReversalRequest($transfer->id, 'Undo'));
    expect($undo->status->value)->toBe('waiting_approval');
    RealApprovalFixture::actOnPendingTask('approve');
    $reversal = app(InventoryManager::class)->reverse(new ReversalRequest($receipt->id, 'Wrong supplier'));
    RealApprovalFixture::actOnPendingTask('approve');

    $original = journalFor($receipt);
    $reversing = DB::table('acc_journal_entries')->where('is_reversal', true)->where('reversal_of_id', $original->id)->sole();
    expect($reversal->refresh()->status->value)->toBe('posted')
        ->and($receipt->refresh()->status->value)->toBe('reversed')
        ->and($reversal->accounting_journal_id)->toBe((string) $reversing->id)
        ->and((float) DB::table('acc_journal_entry_details')->where('journal_entry_id', $original->id)->sum('debit'))->toBe(50.0)
        ->and(app(InventoryManager::class)->availability(1, 1)->onHandQty)->toBe('0.000000');
});

test('real accounting validation and posting reject non-dynamic transfer keys with different warehouse accounts', function (): void {
    realTransferAccounting();
    // Only the services the fixture seeds, so the command reaches the transfer key check.
    config()->set('inventory.accounting.service_code_map', ['purchase_receipt' => 'PURCHASE_CREDIT', 'warehouse_transfer' => 'STOCK_TRANSFER']);
    $this->artisan('inventory:accounting:validate')->assertSuccessful();
    DB::table('acc_service_accounts')->where('mapping_key', 'like', 'stock_transfer_inventory_%')
        ->update(['is_dynamic' => false, 'account_id' => config('inventory.accounting.warehouse_inventory_accounts.1')]);
    realReceipt('REAL-TR-STATIC-GR');

    $this->artisan('inventory:accounting:validate')
        ->expectsOutputToContain('stock_transfer_inventory_d')
        ->assertFailed();
    expect(fn() => realTransfer('REAL-TR-STATIC'))->toThrow(AccountingMappingIncompleteException::class, 'must be dynamic');
    expect(Document::query()->where('document_type', 'warehouse_transfer')->exists())->toBeFalse()
        ->and(DB::table('acc_journal_entries')->count())->toBe(1);
});

/* laravel-accounting 5.x only (account roles, column tenancy); skipped against 4.x. */
function requireAccounting5(): void
{
    if (! class_exists('ESolution\\LaravelAccounting\\Services\\AccountRoleService')) {
        test()->markTestSkipped('Needs laravel-accounting 5.x.');
    }
}

test('real accounting 5.x resolves a mapping line without an account through its account role', function (): void {
    requireAccounting5();
    config()->set('inventory.accounting.enabled', true);
    config()->set('inventory.accounting.service_code_map', ['purchase_receipt' => 'PURCHASE_CREDIT']);
    $inventory = (string) DB::table('acc_accounts')->where('code', '1300')->value('id');
    DB::table('acc_service_accounts')->where('mapping_key', 'purchase_credit_inventory_d')->update(['account_id' => null, 'role_key' => 'persediaan']);

    $this->artisan('inventory:accounting:validate')
        ->expectsOutputToContain('purchase_credit_inventory_d (persediaan)')
        ->assertSuccessful();
    expect(app(ESolution\Inventory\Support\AccountingCatalog::class)->mappingKey('purchase_credit_inventory_d')['account_id'])->toBeNull();

    ESolution\LaravelAccounting\Models\AccountRole::query()->create(['role_key' => 'persediaan', 'account_id' => $inventory]);

    $this->artisan('inventory:accounting:validate')
        ->doesntExpectOutputToContain('purchase_credit_inventory_d (persediaan)')
        ->assertSuccessful();
    expect(app(ESolution\Inventory\Support\AccountingCatalog::class)->mappingKey('purchase_credit_inventory_d')['account_id'])->toBe($inventory);
    $journal = journalFor(realReceipt('REAL-ACC-ROLE')->refresh());
    expect(DB::table('acc_journal_entry_details')->where('journal_entry_id', $journal->id)->where('debit', '>', 0)->value('account_id'))->toBe($inventory);
});

test('real accounting 5.x column tenancy: the bridge only sees the current tenant\'s journals and mappings', function (): void {
    requireAccounting5();
    config()->set('inventory.accounting.enabled', true);
    config()->set('accounting.tenancy.mode', 'column');
    foreach (['account_categories', 'accounts', 'services', 'service_accounts'] as $table) {
        DB::table('acc_' . $table)->update(['tenant_id' => 't1']);
    }
    $tenants = app(ElgiborSolution\Support\Tenancy\TenantResolver::class);
    $gateway = app(ESolution\Inventory\Bridges\LaravelAccountingJournalGateway::class);
    $catalog = app(ESolution\Inventory\Support\AccountingCatalog::class);

    $document = $tenants->runAs('t1', fn() => realReceipt('REAL-ACC-T1')->refresh());
    $journalId = (string) DB::table('acc_journal_entries')->where('tenant_id', 't1')->value('id');

    expect($document->accounting_journal_id)->toBe($journalId)
        ->and($tenants->runAs('t1', fn() => $gateway->findOriginalJournalId($document->getMorphClass(), $document->id)))->toBe($journalId)
        ->and($tenants->runAs('t2', fn() => $gateway->findOriginalJournalId($document->getMorphClass(), $document->id)))->toBeNull()
        ->and($tenants->runAs('t2', fn() => $catalog->mappingKey('purchase_credit_ap_k')))->toBeNull()
        ->and($tenants->runAs('t2', fn() => $catalog->missingServiceCodes(['PURCHASE_CREDIT'])))->toBe(['PURCHASE_CREDIT'])
        ->and($tenants->runAs('t2', fn() => $catalog->hasAccountMappings('PURCHASE_CREDIT')))->toBeFalse()
        ->and($tenants->runAs('t1', fn() => $catalog->hasAccountMappings('PURCHASE_CREDIT')))->toBeTrue();

    $tenants->runAs('t1', fn() => app(AccountingBridge::class)->reverse($document, 'Correction'));
    $reversalId = (string) DB::table('acc_journal_entries')->where('tenant_id', 't1')->where('is_reversal', true)->value('id');
    expect($reversalId)->not->toBe('')
        ->and($tenants->runAs('t1', fn() => $gateway->findReversalJournalId($journalId)))->toBe($reversalId)
        ->and($tenants->runAs('t2', fn() => $gateway->findReversalJournalId($journalId)))->toBeNull();

    // No current tenant: fails closed instead of reading every tenant's rows.
    expect(fn() => $gateway->findOriginalJournalId($document->getMorphClass(), $document->id))->toThrow(ESolution\LaravelAccounting\Exceptions\TenantRequiredException::class)
        ->and(fn() => $gateway->findReversalJournalId($journalId))->toThrow(ESolution\LaravelAccounting\Exceptions\TenantRequiredException::class)
        ->and(fn() => $catalog->mappingKey('purchase_credit_ap_k'))->toThrow(ESolution\LaravelAccounting\Exceptions\TenantRequiredException::class);
});

test('real accounting 5.x column tenancy: sync posts each document as its recorded tenant, never the runner\'s', function (): void {
    requireAccounting5();
    config()->set('inventory.accounting.enabled', true);
    // Connection mode (the default): nothing recorded, sync unchanged (covered by Phase2AccountingBridgeTest).
    expect(realReceipt('REAL-ACC-SYNC-CONN')->meta['_accounting_context'])->not->toHaveKey('accounting_tenant');

    config()->set('accounting.tenancy.mode', 'column');
    foreach (['account_categories', 'accounts', 'services', 'service_accounts'] as $table) {
        DB::table('acc_' . $table)->update(['tenant_id' => 't1']);
    }
    $tenants = app(ElgiborSolution\Support\Tenancy\TenantResolver::class);
    $gateway = app(ESolution\Inventory\Bridges\LaravelAccountingJournalGateway::class);
    // An unmapped line makes the post-commit journal fail, so the documents stay pending for sync.
    $apLine = (array) DB::table('acc_service_accounts')->where('mapping_key', 'purchase_credit_ap_k')->first();
    DB::table('acc_service_accounts')->where('mapping_key', 'purchase_credit_ap_k')->delete();
    $document = $tenants->runAs('t1', fn() => realReceipt('REAL-ACC-SYNC-T1'))->refresh();
    $legacy = $tenants->runAs('t1', fn() => realReceipt('REAL-ACC-SYNC-LEGACY'))->refresh();
    DB::table('acc_service_accounts')->insert($apLine);
    $meta = $legacy->meta;
    unset($meta['_accounting_context']['accounting_tenant']);
    $legacy->forceFill(['meta' => $meta])->save();
    expect($document->accounting_synced_at)->toBeNull()
        ->and($document->meta['_accounting_context']['accounting_tenant'])->toBe('t1');

    // The gateway refuses to post t1's document as t2.
    expect(fn() => $tenants->runAs('t2', fn() => $gateway->post(['source_type' => $document->getMorphClass(), 'source_id' => (string) $document->id, 'items' => []])))
        ->toThrow(DomainException::class, "belongs to accounting tenant 't1'");

    // Run as t2: t1's document goes into t1's ledger; the legacy one (no recorded tenant) is skipped and fails closed.
    $tenants->runAs('t2', fn() => $this->artisan('inventory:accounting:sync')->assertFailed()->run());

    $document->refresh();
    $legacy->refresh();
    expect($document->accounting_synced_at)->not->toBeNull()
        ->and((string) DB::table('acc_journal_entries')->where('id', $document->accounting_journal_id)->value('tenant_id'))->toBe('t1')
        ->and(DB::table('acc_journal_entries')->where('tenant_id', 't2')->count())->toBe(0)
        ->and($legacy->accounting_synced_at)->toBeNull()
        ->and($legacy->accounting_error)->toContain('No stored accounting tenant')
        ->and(DB::table('acc_journal_entries')->where('source_id', (string) $legacy->id)->exists())->toBeFalse();
});

test('real accounting 5.x column tenancy: another tenant cannot reverse a document, and a hidden journal is never skipped', function (): void {
    requireAccounting5();
    config()->set('inventory.accounting.enabled', true);
    config()->set('accounting.tenancy.mode', 'column');
    foreach (['account_categories', 'accounts', 'services', 'service_accounts'] as $table) {
        DB::table('acc_' . $table)->update(['tenant_id' => 't1']);
    }
    $tenants = app(ElgiborSolution\Support\Tenancy\TenantResolver::class);
    $document = $tenants->runAs('t1', fn() => realReceipt('REAL-ACC-REV-T1'))->refresh();
    $legacy = $tenants->runAs('t1', fn() => realReceipt('REAL-ACC-REV-LEGACY'))->refresh();
    expect($document->accounting_journal_id)->not->toBeNull();
    $ledgerRows = DB::table('inv_stock_ledgers')->count();

    // Recorded under t1: t2 is refused before any stock change.
    expect(fn() => $tenants->runAs('t2', fn() => app(InventoryManager::class)->reverse(new ReversalRequest($document->id, 'Wrong tenant'))))
        ->toThrow(DomainException::class, "belongs to accounting tenant 't1'")
        ->and(fn() => $tenants->runAs('t2', fn() => app(AccountingBridge::class)->reverse($document, 'Wrong tenant')))
        ->toThrow(DomainException::class, "belongs to accounting tenant 't1'");
    expect(Document::query()->where('reversal_of_id', $document->id)->exists())->toBeFalse()
        ->and(DB::table('inv_stock_ledgers')->count())->toBe($ledgerRows);

    // No recorded tenant (pre-release document) but a journal t2 cannot see: an error, not "(none required)".
    $meta = $legacy->meta;
    unset($meta['_accounting_context']['accounting_tenant']);
    $legacy->forceFill(['meta' => $meta])->save();
    $reversal = $tenants->runAs('t2', fn() => app(InventoryManager::class)->reverse(new ReversalRequest($legacy->id, 'Hidden journal')))->refresh();
    expect($reversal->accounting_synced_at)->toBeNull()
        ->and($reversal->accounting_error)->toContain('refusing to skip its reversal')
        ->and(DB::table('acc_journal_entries')->where('is_reversal', true)->exists())->toBeFalse();
});

test('real accounting 5.x role context is opt-in: branch / product overrides apply only when enabled', function (): void {
    requireAccounting5();
    config()->set('inventory.accounting.enabled', true);
    $now = now();
    DB::table('inv_organizations')->insert(['id' => 10, 'type' => 'branch', 'code' => 'BR-10', 'name' => 'Branch 10']);
    DB::table('inv_organizations')->where('id', 1)->update(['parent_id' => 10]);
    DB::table('inv_items')->insert(['id' => 3, 'sku' => 'STOCK-3', 'name' => 'Stock Item 3', 'item_type' => 'stock', 'item_category_id' => 1, 'base_uom_id' => 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    $category = (string) DB::table('acc_account_categories')->value('id');
    $account = function (string $code) use ($category, $now): string {
        $id = (string) Str::uuid();
        DB::table('acc_accounts')->insert(['id' => $id, 'category_id' => $category, 'code' => $code, 'name' => $code, 'created_at' => $now, 'updated_at' => $now]);

        return $id;
    };
    $defaultAccount = (string) DB::table('acc_accounts')->where('code', '1300')->value('id');
    [$branchAccount, $productAccount] = [$account('1301'), $account('1302')];
    DB::table('acc_service_accounts')->where('mapping_key', 'purchase_credit_inventory_d')->update(['account_id' => null, 'role_key' => 'persediaan']);
    $roles = ESolution\LaravelAccounting\Models\AccountRole::query();
    $roles->create(['role_key' => 'persediaan', 'account_id' => $defaultAccount]);
    $roles->create(['role_key' => 'persediaan', 'scope_type' => 'branch', 'scope_id' => '10', 'account_id' => $branchAccount]);
    // Product beats branch (resolution order product, counterparty, branch, entity, default).
    $roles->create(['role_key' => 'persediaan', 'scope_type' => 'product', 'scope_id' => '1', 'account_id' => $productAccount]);
    $post = function (string $externalId, bool $branch, bool $product): object {
        config()->set('inventory.accounting.role_context', ['branch' => $branch, 'product' => $product]);
        $journal = journalFor(realReceipt($externalId)->refresh());

        return (object) ['branch_id' => $journal->branch_id === null ? null : (string) $journal->branch_id, 'account' => (string) DB::table('acc_journal_entry_details')
            ->where('journal_entry_id', $journal->id)->where('debit', '>', 0)->value('account_id')];
    };

    // Default config (env unset): neither is sent.
    $default = journalFor(realReceipt('REAL-ACC-CTX-DEFAULT')->refresh());
    expect($default->branch_id)->toBeNull()
        ->and((string) DB::table('acc_journal_entry_details')->where('journal_entry_id', $default->id)->where('debit', '>', 0)->value('account_id'))->toBe($defaultAccount);
    expect($post('REAL-ACC-CTX-OFF', false, false))->toEqual((object) ['branch_id' => null, 'account' => $defaultAccount])
        ->and($post('REAL-ACC-CTX-BRANCH', true, false))->toEqual((object) ['branch_id' => '10', 'account' => $branchAccount])
        ->and($post('REAL-ACC-CTX-PRODUCT', false, true))->toEqual((object) ['branch_id' => null, 'account' => $productAccount])
        ->and($post('REAL-ACC-CTX-BOTH', true, true))->toEqual((object) ['branch_id' => '10', 'account' => $productAccount]);

    // Mixed-item documents aggregate their lines, so they never send product_id: branch override, not product.
    config()->set('inventory.accounting.role_context', ['branch' => true, 'product' => true]);
    $mixed = app(InventoryManager::class)->post(new DocumentData(
        type: 'purchase_receipt',
        organizationId: 1,
        trxDate: now()->toDateString(),
        externalId: 'REAL-ACC-CTX-MIXED',
        lines: [new LineData(1, 1, 1, 10, unitCost: 5), new LineData(3, 1, 1, 10, unitCost: 5)],
        additionalJournalLines: [['mapping_key' => 'purchase_credit_ap_k', 'amount' => 100]],
    ))->refresh();
    expect($mixed->accounting_error)->toBeNull()
        ->and(DB::table('acc_journal_entry_details')->where('journal_entry_id', journalFor($mixed)->id)->where('debit', '>', 0)->pluck('account_id')->map(fn($id) => (string) $id)->unique()->values()->all())->toBe([$branchAccount]);
});

test('real accounting 5.x validate: a role mapped only per branch is unresolved unless role_context.branch is on', function (): void {
    requireAccounting5();
    config()->set('inventory.accounting.enabled', true);
    config()->set('inventory.accounting.service_code_map', ['purchase_receipt' => 'PURCHASE_CREDIT']);
    DB::table('acc_service_accounts')->where('mapping_key', 'purchase_credit_inventory_d')->update(['account_id' => null, 'role_key' => 'persediaan']);
    ESolution\LaravelAccounting\Models\AccountRole::query()->create(['role_key' => 'persediaan', 'scope_type' => 'branch', 'scope_id' => '10', 'account_id' => (string) DB::table('acc_accounts')->where('code', '1300')->value('id')]);

    $this->artisan('inventory:accounting:validate')->expectsOutputToContain('purchase_credit_inventory_d (persediaan)')->assertSuccessful();
    config()->set('inventory.accounting.role_context.branch', true);
    $this->artisan('inventory:accounting:validate')->doesntExpectOutputToContain('purchase_credit_inventory_d (persediaan)')->assertSuccessful();
});
