<?php

use ESolution\Inventory\Bridges\ExternalAccountingBridge;
use ESolution\Inventory\Bridges\ExternalApprovalBridge;
use ESolution\Inventory\Bridges\NullAccountingBridge;
use ESolution\Inventory\Contracts\AccountingBridge;
use ESolution\Inventory\Contracts\ApprovalBridge;
use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\Exceptions\AccountingMappingIncompleteException;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Services\InventoryManager;
use ESolution\Inventory\Tests\Support\RealApprovalFixture;
use Illuminate\Support\Facades\DB;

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
