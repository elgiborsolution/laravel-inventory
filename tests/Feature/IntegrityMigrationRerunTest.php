<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('reruns the integrity constraints migration after a partial failure', function (): void {
    $this->artisan('migrate', ['--database' => 'testing'])->assertSuccessful();
    $migration = '2026_12_25_000011_add_inventory_integrity_constraints';
    $sqlite = DB::getDriverName() === 'sqlite';

    // Simulate a run that died halfway: early steps applied, later steps missing, not recorded.
    Schema::table('inv_cost_layers', fn($table) => $table->dropForeign($sqlite ? ['batch_id', 'item_id'] : 'inv_cost_layer_batch_item_fk'));
    if ($sqlite) {
        DB::unprepared('DROP TRIGGER inv_stock_lock_scope_check_insert');
        DB::unprepared('DROP TRIGGER inv_stock_lock_scope_check_update');
    } else {
        DB::statement('ALTER TABLE ' . DB::getTablePrefix() . 'inv_stock_locks DROP CONSTRAINT inv_stock_lock_scope_check');
    }
    DB::table('migrations')->where('migration', $migration)->delete();

    $this->artisan('migrate', ['--database' => 'testing'])->assertSuccessful();

    expect(DB::table('migrations')->where('migration', $migration)->exists())->toBeTrue()
        ->and(Schema::hasIndex('inv_batches', 'inv_batch_id_item_unique', 'unique'))->toBeTrue()
        ->and(collect(Schema::getForeignKeys('inv_cost_layers'))->contains('columns', ['batch_id', 'item_id']))->toBeTrue()
        ->and(collect(Schema::getForeignKeys('inv_document_lines'))->contains('columns', ['serial_id', 'item_id']))->toBeTrue();
    expect(fn() => DB::table('inv_stock_locks')->insert(['scope_type' => 'bogus', 'scope_id' => 1]))
        ->toThrow(\Illuminate\Database\QueryException::class);
});
