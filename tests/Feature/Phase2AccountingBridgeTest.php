<?php

use ESolution\Inventory\Bridges\ExternalAccountingBridge;
use ESolution\Inventory\Bridges\NullAccountingBridge;
use ESolution\Inventory\Bridges\Support\MappingKeyGuard;
use ESolution\Inventory\Bridges\Support\ServiceCodeResolver;
use ESolution\Inventory\Contracts\AccountingBridge;
use ESolution\Inventory\Contracts\AccountingJournalGateway;
use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Services\InventoryManager;
use ESolution\Inventory\Services\PostingEngine;
use ESolution\Inventory\Tests\Fakes\FakeAccountingJournalGateway;
use Illuminate\Support\Facades\DB;

function bindRealAccountingStub(?FakeAccountingJournalGateway $gateway = null): FakeAccountingJournalGateway
{
    $gateway ??= new FakeAccountingJournalGateway();
    config()->set('inventory.accounting.enabled', true);
    app()->instance(AccountingJournalGateway::class, $gateway);
    app()->instance(AccountingBridge::class, new ExternalAccountingBridge(
        $gateway,
        app(ServiceCodeResolver::class),
        app(MappingKeyGuard::class),
    ));

    return $gateway;
}

beforeEach(function (): void {
    $this->installInventorySchema();
});

function postBalancedReceipt(string $externalId): Document
{
    return app(InventoryManager::class)->post(new DocumentData(
        type: 'purchase_receipt',
        organizationId: 1,
        trxDate: '2026-08-31',
        externalId: $externalId,
        lines: [new LineData(1, 1, 1, 10, unitCost: 5)],
        additionalJournalLines: [['mapping_key' => 'purchase_credit_ap_k', 'amount' => 50]],
    ));
}

test('AC2-01 disabled accounting uses Null Bridge and makes no external call', function (): void {
    config()->set('inventory.accounting.enabled', false);
    $gateway = new FakeAccountingJournalGateway();
    app()->instance(AccountingJournalGateway::class, $gateway);

    $this->postReceipt(externalId: 'AC2-01-GR');

    expect(app(AccountingBridge::class))->toBeInstanceOf(NullAccountingBridge::class)
        ->and($gateway->posts)->toBe([]);
});

test('AC2-01 absent optional package uses Null Bridge even when config is enabled', function (): void {
    if (class_exists('ESolution\\LaravelAccounting\\Services\\JournalService')) {
        $this->markTestSkipped('The optional accounting package is installed in this test environment.');
    }

    config()->set('inventory.accounting.enabled', true);

    expect(app(AccountingBridge::class))->toBeInstanceOf(NullAccountingBridge::class);
    expect($this->postReceipt(externalId: 'AC2-01-ABSENT')->status->value)->toBe('posted');
});

test('AC2-02 AC2-03 AC2-04 and AC2-05 forward mapped cost caller lines and tenant', function (): void {
    $gateway = bindRealAccountingStub();
    $document = app(InventoryManager::class)->post(new DocumentData(
        type: 'purchase_receipt',
        organizationId: 1,
        trxDate: '2026-09-01',
        externalId: 'AC2-02-GR',
        lines: [new LineData(1, 1, 1, 10, qtyBonus: 2, unitCost: 6)],
        additionalJournalLines: [
            ['mapping_key' => 'purchase_credit_ap_k', 'amount' => 60, 'description' => 'Caller AP'],
        ],
        tenantIdentity: 'tenant-77',
    ));

    $call = $gateway->posts[0];
    expect($call['payload']['service_code'])->toBe('PURCHASE_CREDIT')
        ->and($call['payload']['source_type'])->toBe($document->getMorphClass())
        ->and($call['payload']['source_id'])->toBe((string) $document->getKey())
        ->and($call['payload']['items'][0])->toMatchArray([
            'mapping_key' => 'purchase_credit_ap_k',
            'amount' => 60,
            'description' => 'Caller AP',
        ])
        ->and($call['payload']['items'][1])->toMatchArray([
            'mapping_key' => 'purchase_credit_inventory_d',
            'amount' => 60.0,
        ])
        ->and($call['tenant'])->toBe('tenant-77');
});

test('AC2-06 external failure after commit is recorded, keeps stock, and the sync command retries once', function (): void {
    $gateway = new FakeAccountingJournalGateway();
    $gateway->postException = new RuntimeException('Accounting period is locked.', 423);
    bindRealAccountingStub($gateway);
    $events = [];
    \Illuminate\Support\Facades\Event::listen(\ESolution\Inventory\Events\DocumentPosted::class, function () use (&$events): void {
        $events[] = 'posted';
    });
    \Illuminate\Support\Facades\Event::listen(\ESolution\Inventory\Events\AccountingSyncFailed::class, function ($event) use (&$events): void {
        $events[] = 'failed:' . $event->exception->getMessage();
    });

    $document = postBalancedReceipt('AC2-06-LOCKED')->refresh();
    expect($events)->toBe(['posted', 'failed:Accounting period is locked.'])
        ->and($document->status->value)->toBe('posted')
        ->and($document->accounting_synced_at)->toBeNull()
        ->and($document->accounting_error)->toBe('Accounting period is locked.')
        ->and(DB::table('inv_stock_ledgers')->count())->toBe(1)
        ->and($gateway->posts)->toBe([]);
    $this->artisan('inventory:accounting:sync', ['--list' => true])->expectsOutputToContain((string) $document->id)->assertSuccessful();
    $this->artisan('inventory:accounting:sync')->assertFailed();

    $gateway->postException = null;
    $this->artisan('inventory:accounting:sync')->expectsOutputToContain('journal-1')->assertSuccessful();
    $document->refresh();
    expect($document->accounting_journal_id)->toBe('journal-1')
        ->and($document->accounting_synced_at)->not->toBeNull()
        ->and($document->accounting_error)->toBeNull()
        ->and(app(InventoryManager::class)->syncAccounting($document->id))->toBe('journal-1')
        ->and($gateway->posts)->toHaveCount(1);
    // Nothing left to sync.
    $this->artisan('inventory:accounting:sync', ['--list' => true])->doesntExpectOutputToContain('purchase_receipt')->assertSuccessful();
});

test('syncAccounting refuses to run inside a transaction', function (): void {
    bindRealAccountingStub();
    $document = postBalancedReceipt('AC2-IN-TX');
    DB::beginTransaction();
    try {
        expect(fn() => app(InventoryManager::class)->syncAccounting($document->id))->toThrow(LogicException::class, 'outside');
    } finally {
        DB::rollBack();
    }
});

test('journal is posted only after the inventory transaction commits', function (): void {
    $gateway = bindRealAccountingStub();
    DB::beginTransaction();
    try {
        postBalancedReceipt('AC2-AFTER-COMMIT');
        expect($gateway->posts)->toBe([]);
        DB::commit();
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }
    expect($gateway->posts)->toHaveCount(1);
});

test('rolled back inventory posting never creates a journal', function (): void {
    $gateway = bindRealAccountingStub();
    DB::beginTransaction();
    try {
        postBalancedReceipt('AC2-ROLLED-BACK');
    } finally {
        DB::rollBack();
    }
    expect($gateway->posts)->toBe([])->and(Document::query()->count())->toBe(0);
});

test('journal posting is idempotent per source document', function (): void {
    $gateway = bindRealAccountingStub();
    $gateway->originalJournalId = 'journal-existing';

    $document = postBalancedReceipt('AC2-IDEMPOTENT');

    expect($gateway->posts)->toBe([])
        ->and(app(InventoryManager::class)->syncAccounting($document->id))->toBe('journal-existing');
});

test('inbound journal without caller credit lines fails closed and rolls back', function (): void {
    $gateway = bindRealAccountingStub();

    expect(fn() => $this->postReceipt(externalId: 'AC2-UNBALANCED'))
        ->toThrow(DomainException::class, 'credit side');
    expect($gateway->posts)->toBe([])->and(Document::query()->count())->toBe(0);
});

test('external validation errors after commit are recorded on the document', function (string $message): void {
    $gateway = new FakeAccountingJournalGateway();
    $gateway->postException = new DomainException($message);
    bindRealAccountingStub($gateway);

    $document = postBalancedReceipt('AC2-EXTERNAL-' . md5($message))->refresh();
    expect($document->accounting_error)->toBe($message)->and($document->accounting_synced_at)->toBeNull();
})->with(['Dynamic mapping requires account_id.', 'Required mapping key is missing.']);

test('AC2-08 missing mapping fails closed before the external call', function (): void {
    $gateway = bindRealAccountingStub();
    app(\ESolution\Inventory\Contracts\DocumentTypeRegistry::class)
        ->register('unmapped_receipt', new \ESolution\Inventory\Support\DocumentTypeDefinition('in'));

    expect(fn() => app(InventoryManager::class)->post(new DocumentData(
        type: 'unmapped_receipt',
        organizationId: 1,
        trxDate: '2026-09-01',
        externalId: 'AC2-08-MISSING',
        lines: [new LineData(1, 1, 1, 1, unitCost: 5)],
    )))->toThrow(DomainException::class, 'mapping is missing');
    expect($gateway->posts)->toBe([])
        ->and(Document::query()->count())->toBe(0);
});

test('AC2-09 unsafe caller mapping key is rejected before external call', function (): void {
    $gateway = bindRealAccountingStub();

    expect(fn() => app(InventoryManager::class)->post(new DocumentData(
        type: 'purchase_receipt',
        organizationId: 1,
        trxDate: '2026-09-01',
        externalId: 'AC2-09-INJECTION',
        lines: [new LineData(1, 1, 1, 1, unitCost: 5)],
        additionalJournalLines: [['mapping_key' => 'unrelated_cash_k', 'amount' => 5]],
    )))->toThrow(DomainException::class, 'must start with');
    expect($gateway->posts)->toBe([])
        ->and(Document::query()->count())->toBe(0);
});

test('explicit null mapping skips intra-company accounting call', function (): void {
    config()->set('inventory.accounting.service_code_map.internal_movement', null);
    app(\ESolution\Inventory\Contracts\DocumentTypeRegistry::class)
        ->register('internal_movement', new \ESolution\Inventory\Support\DocumentTypeDefinition('none', costing: false));
    $gateway = bindRealAccountingStub();

    app(InventoryManager::class)->post(new DocumentData(
        type: 'internal_movement',
        organizationId: 1,
        trxDate: '2026-09-01',
        externalId: 'AC2-TRANSFER-SKIP',
        lines: [new LineData(1, 1, 1, 1)],
    ));

    expect($gateway->posts)->toBe([]);
});

test('caller-selected sales service code must be allowed by project mapping', function (): void {
    // Opening stock posted before the stub is bound, so only the issue reaches it.
    app(InventoryManager::class)->post(new DocumentData('purchase_receipt', 1, '2026-09-01', [new LineData(1, 1, 1, 10, unitCost: 5)], 'AC2-SALES-GR'));
    app()->forgetInstance(PostingEngine::class);
    app()->forgetInstance(InventoryManager::class);
    $gateway = bindRealAccountingStub();

    app(InventoryManager::class)->post(new DocumentData(
        type: 'goods_issue',
        organizationId: 1,
        trxDate: '2026-09-01',
        externalId: 'AC2-SALES',
        lines: [new LineData(1, 1, 1, 2)],
        additionalJournalLines: [['mapping_key' => 'sales_credit_revenue_k', 'amount' => 20]],
        accountingServiceCode: 'SALES_CREDIT',
    ));

    expect($gateway->posts[0]['payload']['items'])->toContain(
        ['mapping_key' => 'sales_credit_cogs_d', 'amount' => '10.000000'],
        ['mapping_key' => 'sales_credit_inventory_k', 'amount' => '10.000000'],
    );

    expect(fn() => app(ServiceCodeResolver::class)->resolve('goods_issue', 'UNAPPROVED_CODE'))
        ->toThrow(DomainException::class, 'is not allowed');
});

test('AC2-07 reversal delegates to original external journal and rejects duplicate reversal', function (): void {
    $gateway = new FakeAccountingJournalGateway();
    $gateway->originalJournalId = 'journal-original-10';
    $bridge = new ExternalAccountingBridge($gateway, app(ServiceCodeResolver::class), app(MappingKeyGuard::class));
    $original = Document::create([
        'document_type' => 'purchase_receipt',
        'organization_id' => 1,
        'source_type' => 'inventory',
        'trx_date' => '2026-09-01',
        'status' => 'posted',
        'meta' => ['_accounting_context' => ['tenant_identity' => 'tenant-77']],
    ]);

    $bridge->reverse($original, 'Manual correction');

    expect($gateway->reversals)->toBe([[
        'journal_id' => 'journal-original-10',
        'reason' => 'Manual correction',
        'tenant' => 'tenant-77',
    ]]);
    expect(fn() => $bridge->reverse($original, 'Duplicate'))
        ->toThrow(RuntimeException::class, 'already been reversed');
});

test('accounting validation command succeeds when accounting is disabled', function (): void {
    config()->set('inventory.accounting.enabled', false);

    $this->artisan('inventory:accounting:validate')
        ->expectsOutput('Inventory accounting is disabled; Null Accounting Bridge is active.')
        ->assertSuccessful();
});

test('accounting validation command fails when enabled package is absent', function (): void {
    if (class_exists('ESolution\\LaravelAccounting\\Services\\JournalService')) {
        $this->markTestSkipped('The optional accounting package is installed in this test environment.');
    }

    config()->set('inventory.accounting.enabled', true);

    $this->artisan('inventory:accounting:validate')->assertFailed();
});

test('AC2-09 Core owns no internal journal engine or schema', function (): void {
    expect(class_exists('ESolution\\Inventory\\Services\\JournalManager'))->toBeFalse()
        ->and(class_exists('ESolution\\Inventory\\Models\\Journal'))->toBeFalse();

    foreach (glob(dirname(__DIR__, 2) . '/database/migrations/*.php') ?: [] as $migration) {
        expect(file_get_contents($migration))->not->toContain('inv_journal', 'acc_');
    }
});

test('Laravel accounting gateway honours accounting.table_prefix and string source ids', function (): void {
    config()->set('accounting.table_prefix', 'custom_');
    \Illuminate\Support\Facades\Schema::create('custom_journal_entries', function (\Illuminate\Database\Schema\Blueprint $table): void {
        $table->id();
        $table->string('source_type');
        $table->string('source_id');
        $table->boolean('is_reversal')->default(false);
    });
    DB::table('custom_journal_entries')->insert(['source_type' => 'inventory_document', 'source_id' => '42']);

    $gateway = app(\ESolution\Inventory\Bridges\LaravelAccountingJournalGateway::class);

    expect($gateway->findOriginalJournalId('inventory_document', 42))->toBe('1')
        ->and($gateway->findOriginalJournalId('inventory_document', '43'))->toBeNull();
});

test('journal posting re-checks for an existing journal under the document lock', function (): void {
    $gateway = bindRealAccountingStub();
    $document = postBalancedReceipt('AC2-RECHECK');
    // First lookup misses (another worker is posting); the re-check under the lock finds its journal.
    $gateway->lookupSequence = [null, 'journal-other-worker'];

    expect(app(InventoryManager::class)->syncAccounting($document->id))->toBe('journal-other-worker')
        ->and($gateway->posts)->toHaveCount(1);
});
