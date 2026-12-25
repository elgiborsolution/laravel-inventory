<?php

use ESolution\Inventory\Models\StockCard;
use ESolution\Inventory\Models\StockLedger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->installInventorySchema();
});

it('enforces scoped Stock Card uniqueness', function (): void {
    StockCard::create(['item_id' => 1, 'scope_type' => 'warehouse', 'scope_id' => 1, 'as_of' => '2026-08-31']);

    expect(fn() => StockCard::create(['item_id' => 1, 'scope_type' => 'warehouse', 'scope_id' => 1, 'as_of' => '2026-08-31']))
        ->toThrow(QueryException::class);
});

it('enforces reservation fulfillment idempotency at database level', function (): void {
    $reservationId = DB::table('inv_reservations')->insertGetId([
        'item_id' => 1,
        'warehouse_id' => 1,
        'source_type' => 'sales_order',
        'source_id' => 'SO-CONSTRAINT',
        'reserved_qty' => 5,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $row = ['reservation_id' => $reservationId, 'idempotency_key' => 'KEY-1', 'qty' => 1, 'created_at' => now()];
    DB::table('inv_reservation_consumptions')->insert($row);

    expect(fn() => DB::table('inv_reservation_consumptions')->insert($row))
        ->toThrow(QueryException::class);
});

it('exposes no model path for updating or deleting posted ledger entries', function (): void {
    $this->postReceipt(externalId: 'LEDGER-IMMUTABLE');
    $ledger = StockLedger::query()->firstOrFail();

    expect(fn() => $ledger->forceFill(['qty' => 2])->save())->toThrow(LogicException::class)
        ->and(fn() => $ledger->delete())->toThrow(LogicException::class);
});

test('database rejects reservation totals where consumed plus released exceeds reserved', function (): void {
    $row = ['item_id' => 1, 'warehouse_id' => 1, 'source_type' => 'sales_order', 'created_at' => now(), 'updated_at' => now()];
    $id = DB::table('inv_reservations')->insertGetId($row + ['source_id' => 'SO-OK', 'reserved_qty' => 0.3, 'consumed_qty' => 0.1, 'released_qty' => 0.2]);

    expect(fn() => DB::table('inv_reservations')->where('id', $id)->update(['consumed_qty' => 0.2]))->toThrow(QueryException::class)
        ->and(fn() => DB::table('inv_reservations')->insert($row + ['source_id' => 'SO-OVER', 'reserved_qty' => 1, 'consumed_qty' => 1, 'released_qty' => 0.5]))
        ->toThrow(QueryException::class)
        ->and(fn() => DB::table('inv_reservations')->insert($row + ['source_id' => 'SO-NEG', 'reserved_qty' => 1, 'released_qty' => -1]))
        ->toThrow(QueryException::class)
        ->and(fn() => DB::table('inv_reservations')->insert($row + ['source_id' => 'SO-ZERO', 'reserved_qty' => 0]))
        ->toThrow(QueryException::class)
        ->and(DB::table('inv_reservations')->count())->toBe(1);
});

test('database guarantees batch and serial ownership matches document item', function (): void {
    if (DB::getDriverName() === 'sqlite') {
        DB::statement('PRAGMA foreign_keys = ON'); // the in-memory test connection leaves SQLite's FK enforcement off
    }
    DB::table('inv_batches')->insert(['id' => 50, 'item_id' => 2, 'batch_no' => 'OTHER-ITEM', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('inv_serials')->insert(['id' => 60, 'item_id' => 2, 'serial_no' => 'S-OTHER', 'created_at' => now(), 'updated_at' => now()]);
    $documentId = DB::table('inv_documents')->insertGetId([
        'document_type' => 'purchase_receipt', 'organization_id' => 1, 'trx_date' => '2026-08-31', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $line = ['document_id' => $documentId, 'item_id' => 1, 'uom_id' => 1, 'warehouse_id' => 1, 'qty' => 1, 'created_at' => now(), 'updated_at' => now()];
    $layer = ['item_id' => 1, 'scope_type' => 'warehouse', 'scope_id' => 1, 'received_qty' => 1, 'remaining_qty' => 1, 'unit_cost' => 1,
        'received_at' => now(), 'created_at' => now(), 'updated_at' => now()];

    expect(fn() => DB::table('inv_document_lines')->insert($line + ['line_no' => 1, 'batch_id' => 50]))->toThrow(QueryException::class)
        ->and(fn() => DB::table('inv_document_lines')->insert($line + ['line_no' => 2, 'serial_id' => 60]))->toThrow(QueryException::class)
        ->and(fn() => DB::table('inv_cost_layers')->insert($layer + ['batch_id' => 50]))->toThrow(QueryException::class);

    DB::table('inv_document_lines')->insert(['item_id' => 2, 'line_no' => 3, 'batch_id' => 50, 'serial_id' => 60] + $line);
    DB::table('inv_cost_layers')->insert(['item_id' => 2, 'batch_id' => 50] + $layer);
    expect(DB::table('inv_document_lines')->count())->toBe(1)->and(DB::table('inv_cost_layers')->count())->toBe(1);
});

test('database restricts polymorphic costing and lock scopes to warehouse or rack', function (): void {
    $now = ['created_at' => now(), 'updated_at' => now()];
    expect(fn() => DB::table('inv_stock_cards')->insert(['item_id' => 1, 'scope_type' => 'zone', 'scope_id' => 1, 'as_of' => '2026-08-31'] + $now))
        ->toThrow(QueryException::class)
        ->and(fn() => DB::table('inv_stock_locks')->insert(['item_id' => 1, 'scope_type' => 'bin', 'scope_id' => 1] + $now))->toThrow(QueryException::class)
        ->and(fn() => DB::table('inv_cost_layers')->insert(['item_id' => 1, 'scope_type' => 'Warehouse', 'scope_id' => 1, 'received_qty' => 1,
            'remaining_qty' => 1, 'unit_cost' => 1, 'received_at' => now()] + $now))->toThrow(QueryException::class);

    DB::table('inv_stock_cards')->insert(['item_id' => 1, 'scope_type' => 'rack', 'scope_id' => 1, 'as_of' => '2026-08-31'] + $now);
    expect(DB::table('inv_stock_cards')->count())->toBe(1);
});

test('database enforces scoped document idempotency keys', function (): void {
    $document = ['document_type' => 'purchase_receipt', 'organization_id' => 1, 'trx_date' => '2026-08-31', 'external_id' => 'KEY-1',
        'created_at' => now(), 'updated_at' => now()];
    DB::table('inv_documents')->insert($document + ['source_type' => 'purchase_order']);
    DB::table('inv_documents')->insert($document + ['source_type' => 'sales_order']); // same key, other source: allowed

    expect(fn() => DB::table('inv_documents')->insert($document + ['source_type' => 'purchase_order']))->toThrow(QueryException::class);
});
