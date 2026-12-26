<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Database-level backstops for invariants the services already enforce:
 * - a batch/serial on a document line or cost layer belongs to the same item (composite foreign keys);
 * - reservation quantities are non-negative and consumed + released never exceeds reserved;
 * - polymorphic costing/lock scopes are only `warehouse` or `rack`.
 */
return new class extends Migration {
    private const CHECK = 'inv_reservation_totals_check';

    // Every step is guarded so a rerun after a partial failure (MySQL DDL is not transactional) completes.
    public function up(): void
    {
        $this->unique('inv_batches', 'inv_batch_id_item_unique');
        $this->unique('inv_serials', 'inv_serial_id_item_unique');
        $this->foreign('inv_document_lines', 'inv_document_line_batch_item_fk', 'batch_id', 'inv_batches');
        $this->foreign('inv_document_lines', 'inv_document_line_serial_item_fk', 'serial_id', 'inv_serials');
        $this->foreign('inv_cost_layers', 'inv_cost_layer_batch_item_fk', 'batch_id', 'inv_batches');

        foreach ($this->checks() as $name => [$table, $valid, $sqliteValid]) {
            $prefixed = DB::getTablePrefix() . $table;
            if (DB::getDriverName() === 'sqlite') {
                // SQLite cannot add a CHECK to an existing table; BEFORE triggers give the same guarantee.
                foreach (['insert', 'update'] as $event) {
                    DB::unprepared("CREATE TRIGGER IF NOT EXISTS {$name}_{$event} BEFORE " . strtoupper($event) . " ON {$prefixed} "
                        . 'WHEN NOT (' . str_replace('{c}', 'NEW.', $sqliteValid) . ") BEGIN SELECT RAISE(ABORT, '{$name}'); END");
                }

                continue;
            }
            if (! $this->hasCheck($prefixed, $name)) {
                DB::statement("ALTER TABLE {$prefixed} ADD CONSTRAINT {$name} CHECK (" . str_replace('{c}', '', $valid) . ')');
            }
        }
    }

    private function unique(string $table, string $name): void
    {
        if (! Schema::hasIndex($table, $name, 'unique')) {
            Schema::table($table, fn(Blueprint $blueprint) => $blueprint->unique(['id', 'item_id'], $name));
        }
    }

    private function foreign(string $table, string $name, string $column, string $on): void
    {
        // Match by columns too: SQLite reports foreign keys without a name.
        if (! $this->hasForeignKey($table, $name) && ! $this->hasForeignKey($table, [$column, 'item_id'])) {
            Schema::table($table, fn(Blueprint $blueprint) => $blueprint->foreign([$column, 'item_id'], $name)->references(['id', 'item_id'])->on($on));
        }
    }

    private function hasCheck(string $table, string $name): bool
    {
        return DB::selectOne(
            'SELECT 1 FROM information_schema.table_constraints WHERE table_schema = ? AND table_name = ? AND constraint_name = ? AND constraint_type = ?',
            [Schema::getCurrentSchemaName(), $table, $name, 'CHECK'],
        ) !== null;
    }

    /** @return array<string, array{string, string, string}> name => [table, valid condition, SQLite condition (REAL tolerance)] */
    private function checks(): array
    {
        $totals = '{c}reserved_qty > 0 AND {c}consumed_qty >= 0 AND {c}released_qty >= 0 AND {c}consumed_qty + {c}released_qty <= {c}reserved_qty';
        // Polymorphic scope: warehouse => inv_organizations.id, rack => inv_storage_locations.id.
        $scope = "{c}scope_type IN ('warehouse', 'rack')";

        return [
            self::CHECK => ['inv_reservations', $totals, str_replace('<= {c}reserved_qty', '<= {c}reserved_qty + 0.0000005', $totals)],
            'inv_cost_layer_scope_check' => ['inv_cost_layers', $scope, $scope],
            'inv_stock_card_scope_check' => ['inv_stock_cards', $scope, $scope],
            'inv_cost_adjustment_scope_check' => ['inv_cost_adjustments', $scope, $scope],
            'inv_stock_lock_scope_check' => ['inv_stock_locks', $scope, $scope],
        ];
    }

    public function down(): void
    {
        foreach ($this->checks() as $name => [$table]) {
            if (DB::getDriverName() === 'sqlite') {
                DB::unprepared("DROP TRIGGER IF EXISTS {$name}_insert");
                DB::unprepared("DROP TRIGGER IF EXISTS {$name}_update");
            } else {
                DB::statement('ALTER TABLE ' . DB::getTablePrefix() . "{$table} DROP CONSTRAINT {$name}");
            }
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

    // Schema::hasForeignKey() is missing on older Laravel 12; match by name or columns (SQLite has no names).
    private function hasForeignKey(string $table, string|array $key): bool
    {
        foreach (Schema::getForeignKeys($table) as $fk) {
            if (is_string($key) ? strcasecmp((string) ($fk['name'] ?? ''), $key) === 0 : $fk['columns'] === $key) {
                return true;
            }
        }

        return false;
    }
};
