<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    // FIFO reads a layer's remaining value from its ledger rows. MySQL already indexes the foreign key;
    // PostgreSQL and SQLite do not.
    public function up(): void
    {
        if (! in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('inv_stock_ledgers', function (Blueprint $table): void {
                $table->index('cost_layer_id', 'inv_stock_ledgers_cost_layer_index');
            });
        }
    }

    public function down(): void
    {
        if (! in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('inv_stock_ledgers', function (Blueprint $table): void {
                $table->dropIndex('inv_stock_ledgers_cost_layer_index');
            });
        }
    }
};
