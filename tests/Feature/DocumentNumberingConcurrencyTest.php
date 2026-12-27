<?php

use ElgiborSolution\Support\Numbering\Sequence;
use ESolution\Inventory\Models\Document;
use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__) . '/Support/concurrency.php';

// Separate PHP processes (tests/Support/concurrency.php) on a real MySQL/PostgreSQL database.
beforeEach(function (): void {
    if (! getenv('INVENTORY_TEST_DATABASE')) {
        $this->markTestSkipped('Requires an isolated MySQL/PostgreSQL database via INVENTORY_TEST_DATABASE.');
    }
    $this->installInventorySchema();
    foreach (range(3, 10) as $id) {
        DB::table('inv_items')->insert(['id' => $id, 'sku' => 'NUM-' . $id, 'name' => 'Numbered ' . $id, 'item_type' => 'stock',
            'item_category_id' => 1, 'base_uom_id' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }
});

test('concurrent postings get unique gapless numbers and a failed one releases its number', function (): void {
    $format = 'GR/{YEAR}/{MONTH}/{SEQ:4}';
    Sequence::prepare($format, '1', now()->setDate(2026, 9, 30));
    $operations = array_map(fn(int $item): array => ['numbered', $item . ($item === 6 ? ':bad' : ':ok')], range(3, 10));

    // Every worker (one item each, so no shared item lock) queues on the held counter row, then they race.
    $results = concurrentStockOperations(
        $operations,
        ['INVENTORY_WORKER_NUMBERING' => '1'],
        lock: fn() => DB::table('elgibor_sequences')->where('tenant', '1')->where('key', 'GR/2026/09/{SEQ}')->lockForUpdate()->sole(),
    );

    $numbers = Document::query()->orderBy('document_no')->pluck('document_no')->all();
    expect(count(array_filter($results, fn(array $result): bool => isset($result['id']))))->toBe(7)
        ->and(count(array_filter($results, fn(array $result): bool => isset($result['rejected']))))->toBe(1)
        ->and($numbers)->toBe(array_map(fn(int $n): string => sprintf('GR/2026/09/%04d', $n), range(1, 7)))
        ->and((int) DB::table('elgibor_sequences')->where('tenant', '1')->value('last_value'))->toBe(7);
});
