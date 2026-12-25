<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Database-level backstops for invariants the services already enforce:
 * - a batch/serial on a document line or cost layer belongs to the same item (composite foreign keys);
 * - reservation quantities are non-negative and consumed + released never exceeds reserved.
 */
return new class extends Migration {
    private const CHECK = 'inv_reservation_totals_check';

    public function up(): void
    {
        Schema::table('inv_batches', fn(Blueprint $table) => $table->unique(['id', 'item_id'], 'inv_batch_id_item_unique'));
        Schema::table('inv_serials', fn(Blueprint $table) => $table->unique(['id', 'item_id'], 'inv_serial_id_item_unique'));
        Schema::table('inv_document_lines', function (Blueprint $table): void {
            $table->foreign(['batch_id', 'item_id'], 'inv_document_line_batch_item_fk')->references(['id', 'item_id'])->on('inv_batches');
            $table->foreign(['serial_id', 'item_id'], 'inv_document_line_serial_item_fk')->references(['id', 'item_id'])->on('inv_serials');
        });
        Schema::table('inv_cost_layers', function (Blueprint $table): void {
            $table->foreign(['batch_id', 'item_id'], 'inv_cost_layer_batch_item_fk')->references(['id', 'item_id'])->on('inv_batches');
        });

        $table = DB::getTablePrefix() . 'inv_reservations';
        $invalid = 'reserved_qty <= 0 OR consumed_qty < 0 OR released_qty < 0 OR consumed_qty + released_qty > reserved_qty';
        if (DB::getDriverName() === 'sqlite') {
            // SQLite cannot add a CHECK to an existing table; triggers give the same guarantee (REAL tolerance).
            $sqliteInvalid = str_replace('> reserved_qty', '> reserved_qty + 0.0000005', $invalid);
            foreach (['INSERT', 'UPDATE'] as $event) {
                DB::unprepared("CREATE TRIGGER {$table}_totals_" . strtolower($event) . " BEFORE {$event} ON {$table} "
                    . 'WHEN ' . str_replace(['reserved_qty', 'consumed_qty', 'released_qty'], ['NEW.reserved_qty', 'NEW.consumed_qty', 'NEW.released_qty'], $sqliteInvalid)
                    . " BEGIN SELECT RAISE(ABORT, '" . self::CHECK . "'); END");
            }

            return;
        }
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT " . self::CHECK
            . ' CHECK (reserved_qty > 0 AND consumed_qty >= 0 AND released_qty >= 0 AND consumed_qty + released_qty <= reserved_qty)');
    }

    public function down(): void
    {
        $table = DB::getTablePrefix() . 'inv_reservations';
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_totals_insert");
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_totals_update");
        } else {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT " . self::CHECK);
        }
        // SQLite can only drop a foreign key by its columns; the other drivers need the name.
        $sqlite = DB::getDriverName() === 'sqlite';
        $drop = fn(Blueprint $table, string $name, array $columns) => $table->dropForeign($sqlite ? $columns : $name);
        Schema::table('inv_cost_layers', fn(Blueprint $table) => $drop($table, 'inv_cost_layer_batch_item_fk', ['batch_id', 'item_id']));
        Schema::table('inv_document_lines', function (Blueprint $table) use ($drop): void {
            $drop($table, 'inv_document_line_batch_item_fk', ['batch_id', 'item_id']);
            $drop($table, 'inv_document_line_serial_item_fk', ['serial_id', 'item_id']);
        });
        Schema::table('inv_serials', fn(Blueprint $table) => $table->dropUnique('inv_serial_id_item_unique'));
        Schema::table('inv_batches', fn(Blueprint $table) => $table->dropUnique('inv_batch_id_item_unique'));
    }
};
