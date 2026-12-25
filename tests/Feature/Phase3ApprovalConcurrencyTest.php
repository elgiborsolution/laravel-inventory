<?php

use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Tests\Support\RealApprovalFixture;
use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__) . '/Support/concurrency.php';

// Separate PHP processes against the REAL approval package (CI "Optional packages" job, MySQL/PostgreSQL).
beforeEach(function (): void {
    if (! getenv('INVENTORY_TEST_DATABASE') || ! RealApprovalFixture::packagesInstalled()) {
        $this->markTestSkipped('Requires the real approval package and an isolated MySQL/PostgreSQL database.');
    }
    RealApprovalFixture::boot($this->app);
    $this->installInventorySchema();
    RealApprovalFixture::requireApprovalFor('purchase_receipt');
});

test('two workers submitting one approval-gated document create one ApprovalInstance', function (): void {
    $results = concurrentStockOperations(
        [['submit', 'GR-APPROVAL-RACE'], ['submit', 'GR-APPROVAL-RACE']],
        ['INVENTORY_WORKER_REAL_PACKAGES' => '1'],
    );

    $document = Document::query()->sole();
    expect($results[0]['id'] ?? null)->toBe($document->id)
        ->and($results[1]['id'] ?? null)->toBe($document->id)
        ->and($document->status->value)->toBe('waiting_approval')
        ->and(DB::table('approval_instances')->count())->toBe(1)
        ->and(DB::table('inv_stock_ledgers')->count())->toBe(0);
});

test('two approval callbacks resume one document exactly once', function (): void {
    $document = $this->postReceipt(2, 10, externalId: 'GR-CALLBACK-RACE');
    expect($document->status->value)->toBe('waiting_approval');

    $results = concurrentStockOperations(
        [['approved-callback', $document->id], ['approved-callback', $document->id]],
        ['INVENTORY_WORKER_REAL_PACKAGES' => '1'],
        lock: fn() => Document::query()->lockForUpdate()->findOrFail($document->id),
    );

    expect(array_column($results, 'id'))->toBe([$document->id, $document->id])
        ->and($document->refresh()->status->value)->toBe('posted')
        ->and(DB::table('inv_stock_ledgers')->count())->toBe(1)
        ->and(DB::table('inv_cost_layers')->count())->toBe(1);
});
