<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('inv_reorder_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('item_id')->constrained('inv_items');
            $table->foreignId('warehouse_id')->constrained('inv_organizations');
            $table->decimal('reorder_point', 24, 6);
            $table->decimal('reorder_qty', 24, 6)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['item_id', 'warehouse_id'], 'inv_reorder_rule_scope_unique');
        });

        Schema::create('inv_reorder_notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('reorder_rule_id')->constrained('inv_reorder_rules');
            $table->decimal('available_qty', 24, 6);
            $table->decimal('reorder_point', 24, 6);
            // Equals reorder_rule_id while open, NULL once resolved: at most one open notification per rule.
            $table->unsignedBigInteger('open_key')->nullable()->unique('inv_reorder_notification_open_unique');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inv_reorder_notifications');
        Schema::dropIfExists('inv_reorder_rules');
    }
};
