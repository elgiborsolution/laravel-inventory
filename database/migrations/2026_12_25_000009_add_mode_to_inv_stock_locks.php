<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('inv_stock_locks', function (Blueprint $table): void {
            // quantity = keep locked_qty unavailable for outbound movement; freeze = block every movement except counts.
            $table->string('mode', 16)->default('quantity');
        });
    }

    public function down(): void
    {
        Schema::table('inv_stock_locks', function (Blueprint $table): void {
            $table->dropColumn('mode');
        });
    }
};
