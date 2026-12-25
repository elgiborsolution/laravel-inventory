<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Method that costed the movement; NULL on rows written before 3.1.0.
        Schema::table('inv_stock_ledgers', function (Blueprint $table): void {
            $table->string('costing_method', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('inv_stock_ledgers', function (Blueprint $table): void {
            $table->dropColumn('costing_method');
        });
    }
};
